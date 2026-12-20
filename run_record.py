#!/usr/bin/env python3
"""Describe the conditions of one task run, as JSON on stdout. run_task.sh calls this before the agent starts.

  run_record.py <label> <task> <repo> <model> <thinking> <harness>

Environment (all optional):
  HARDWARE_ID     name for this machine in the results store. Default: the file hardware.id in the bench
                  directory, else the machine's product name. Set it when two machines share a product name.
  PATTERN         deployment pattern: A dedicated device, B shared and queued, C one developer with parallel
                  tasks, D several developers at once. Default A.
  CONCURRENCY     number of tasks running at once on this machine during the run. Default 1.
  MODEL_BUILD     free text naming the weights and quantisation, when the server does not report it.
  LOCAL_ENDPOINT  the model server, when it is not one of the ports in ENDPOINTS.
  ENDPOINTS       space-separated server URLs to look for the model on.

Nothing here may stop a run: every probe that fails leaves a null.
"""
import glob, hashlib, json, os, platform, re, subprocess, sys, time, urllib.request

B = os.environ.get("BENCH") or os.path.dirname(os.path.abspath(__file__))
IMAGE = os.environ.get("SANDBOX_IMAGE", "maluos-agent-sandbox:1")
DEFAULT_ENDPOINTS = "http://127.0.0.1:8000 http://127.0.0.1:8001 http://127.0.0.1:8002 http://127.0.0.1:11434"


def out(cmd, timeout=20):
    try:
        return subprocess.run(cmd, capture_output=True, text=True, timeout=timeout).stdout.strip()
    except Exception:
        return ""


def get(url):
    try:
        with urllib.request.urlopen(url, timeout=4) as r:
            return json.load(r)
    except Exception:
        return None


def read(path):
    try:
        return open(path).read().strip()
    except OSError:
        return ""


def slug(s):
    return re.sub(r"[^a-z0-9]+", "-", s.lower()).strip("-")


def digest(paths):
    """One hash over file names and contents, so any change to a spec, a starting patch or a check shows."""
    h = hashlib.sha256()
    for p in sorted(paths):
        if os.path.isfile(p):
            h.update(os.path.relpath(p, B).encode() + b"\0" + open(p, "rb").read() + b"\0")
    return h.hexdigest()[:12]


def task_files(task="*"):
    """Everything that defines a task except reference.patch, which never reaches a run."""
    files = glob.glob(f"{B}/specs/{task}.md") + glob.glob(f"{B}/tasks/{task}/task.json") + glob.glob(f"{B}/tasks/{task}/base.patch")
    for d in glob.glob(f"{B}/hidden/{task}"):
        files += [os.path.join(r, f) for r, _, fs in os.walk(d) for f in fs]
    return files


def hardware():
    product = read("/sys/class/dmi/id/product_name")
    cpus = sorted(set(re.findall(r"Model name:\s+(.+)", out(["lscpu"]))))
    mem_kb = re.search(r"MemTotal:\s+(\d+)", read("/proc/meminfo") or "")
    gpu = out(["nvidia-smi", "--query-gpu=name,driver_version,memory.total", "--format=csv,noheader"])
    return {
        "id": os.environ.get("HARDWARE_ID") or read(f"{B}/hardware.id") or slug(product) or "unnamed",
        "product": product or None, "arch": platform.machine(), "cpu": cpus or None, "cores": os.cpu_count(),
        "memory_gib": round(int(mem_kb.group(1)) / 2**20) if mem_kb else None,
        "gpu": [g.strip() for g in gpu.splitlines()] or None, "kernel": platform.release(),
    }


def server(model):
    urls = ([os.environ["LOCAL_ENDPOINT"]] if os.environ.get("LOCAL_ENDPOINT") else []) + os.environ.get("ENDPOINTS", DEFAULT_ENDPOINTS).split()
    for url in dict.fromkeys(urls):
        entry = next((m for m in (get(url + "/v1/models") or {}).get("data", []) if m.get("id") == model), None)
        if not entry:
            continue
        vllm, ollama = get(url + "/version"), get(url + "/api/version")
        kind, version = ("vllm", vllm.get("version")) if vllm else ("ollama", ollama.get("version")) if ollama else (None, None)
        return {"endpoint": url, "kind": kind, "version": version, "max_model_len": entry.get("max_model_len"), "root": entry.get("root")}
    return None


def containers():
    """Running containers other than agent sandboxes. With one model served at a time this is the model server,
    and its mounts usually carry the weights revision."""
    rows = []
    for line in out(["docker", "ps", "--format", "{{.Names}}\t{{.Image}}"]).splitlines():
        name, image = line.split("\t")
        if image == IMAGE:
            continue
        info = out(["docker", "inspect", name, "--format", "{{.Image}}\t{{range .Mounts}}{{.Source}} {{end}}"]).split("\t")
        mounts = info[1].split() if len(info) > 1 else []
        # Weights fetched with the Hugging Face downloader keep their revision beside them.
        revs = {os.path.basename(m): read(f"{m}/.cache/huggingface/download/config.json.metadata").split("\n")[0] for m in mounts}
        rows.append({"name": name, "image": image, "image_id": info[0][:19] if info[0] else None,
                     "mounts": [m.replace(os.path.expanduser("~"), "~") for m in mounts],
                     "weights_revision": {k: v for k, v in revs.items() if v} or None})
    return rows


def sandbox():
    image_id = out(["docker", "image", "inspect", IMAGE, "--format", "{{.Id}}"])
    # Claude Code is not in the image; run_task.sh mounts it from tools/harness, so its package file is part of the key.
    cache = f"{B}/cache/harness-versions-{image_id[7:19]}-{digest(glob.glob(f'{B}/tools/harness/package*.json'))}.json"
    try:
        versions = json.load(open(cache))
    except (OSError, ValueError):
        raw = out(["docker", "run", "--rm", "--network", "none", "--entrypoint", "", "-v", f"{B}/tools/harness:/opt/harness:ro", IMAGE, "sh", "-c",
                   "for h in pi opencode claude; do echo \"$h=$($h --version 2>/dev/null | head -1)\"; done"], timeout=60)
        versions = dict(l.split("=", 1) for l in raw.splitlines() if "=" in l)
        if image_id and all(versions.get(h) for h in ("pi", "opencode", "claude")):
            os.makedirs(os.path.dirname(cache), exist_ok=True)
            json.dump(versions, open(cache, "w"))
    return {"image": IMAGE, "image_id": image_id[:19] or None, "harness_versions": versions}


def main():
    label, task, repo, model, thinking, harness = sys.argv[1:7]
    run = re.search(r"-r(\d+)$", label)
    sb = sandbox()
    key = {"pi": "pi", "opencode": "opencode", "claude": "claude", "claude-cloud": "claude"}.get(harness, harness)
    rec = {
        "label": label, "task": task, "repo": repo, "model": model, "thinking": thinking, "harness": harness,
        "harness_version": sb["harness_versions"].get(key) or None,
        "run": int(run.group(1)) if run else None, "started": time.strftime("%Y-%m-%dT%H:%M:%S%z"),
        "time_limit_seconds": int(os.environ.get("TASK_TIMEOUT", 2400)),
        "pattern": os.environ.get("PATTERN", "A"), "concurrency": int(os.environ.get("CONCURRENCY", 1)),
        "starting_state": "snapshot",   # one commit, no earlier history; see run_task.sh
        "hardware": hardware(),
        "server": None if harness == "claude-cloud" else server(model),
        "model_build": os.environ.get("MODEL_BUILD") or None,
        "containers": containers(), "sandbox": {k: sb[k] for k in ("image", "image_id")},
        "repo_commit": out(["git", "-C", f"{B}/repos/{repo}", "rev-parse", "HEAD"])[:12] or None,
        "task_hash": digest(task_files(task)), "task_set_hash": digest(task_files()),
        "bench_version": read(f"{B}/VERSION").split()[0] if read(f"{B}/VERSION") else None,
        "bench_hash": digest([f"{B}/run_task.sh", f"{B}/run_batch.sh", f"{B}/run_record.py", f"{B}/sandbox/Dockerfile"]),
    }
    json.dump(rec, sys.stdout, indent=1)


if __name__ == "__main__":
    main()
