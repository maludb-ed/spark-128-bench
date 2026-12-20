#!/usr/bin/env python3
"""Stage-1 engine benchmark against an OpenAI-compatible endpoint.

Measures, per prompt size: time to first token (cold), time to first token on a
second turn that shares the prefix (prefix-cache hit), and decode tokens/sec.
Also runs a decode-speed test by content type and a forced tool-call check.

Usage: bench_engine.py --base http://127.0.0.1:8000/v1 --model qwen3.8-27b \
           --sizes 2000,32000,100000 --out results/engine-<name>.json
"""
import argparse, glob, json, os, random, sys, time
import httpx


def stream_chat(base, payload, timeout=1800):
    """Returns dict(ttft, total, completion_tokens, prompt_tokens, text, tool_calls)."""
    payload = dict(payload, stream=True, stream_options={"include_usage": True})
    t0 = time.perf_counter()
    ttft = None
    text, reasoning, tool_args = [], [], []
    usage = {}
    with httpx.stream("POST", f"{base}/chat/completions", json=payload, timeout=timeout) as r:
        if r.status_code != 200:
            return {"error": f"{r.status_code} {r.read().decode()[:500]}"}
        for line in r.iter_lines():
            if not line.startswith("data: "):
                continue
            data = line[6:]
            if data.strip() == "[DONE]":
                break
            ev = json.loads(data)
            if ev.get("usage"):
                usage = ev["usage"]
            for ch in ev.get("choices", []):
                d = ch.get("delta", {})
                piece = d.get("content") or ""
                rpiece = d.get("reasoning_content") or d.get("reasoning") or ""
                tcs = d.get("tool_calls") or []
                if (piece or rpiece or tcs) and ttft is None:
                    ttft = time.perf_counter() - t0
                text.append(piece)
                reasoning.append(rpiece)
                for tc in tcs:
                    fn = tc.get("function", {})
                    tool_args.append((fn.get("name") or "") + (fn.get("arguments") or ""))
    total = time.perf_counter() - t0
    ct = usage.get("completion_tokens", 0)
    decode_time = total - (ttft or 0)
    return {
        "ttft_s": round(ttft, 3) if ttft is not None else None,
        "total_s": round(total, 3),
        "prompt_tokens": usage.get("prompt_tokens"),
        "cached_tokens": (usage.get("prompt_tokens_details") or {}).get("cached_tokens"),
        "completion_tokens": ct,
        "decode_tps": round(ct / decode_time, 2) if ct and decode_time > 0 else None,
        "text": "".join(text),
        "reasoning_chars": len("".join(reasoning)),
        "tool_calls": "".join(tool_args),
    }


def build_corpus(paths, approx_tokens, seed):
    """Concatenate real source files up to roughly approx_tokens (4 chars/token guess)."""
    files = []
    for p in paths:
        files += glob.glob(os.path.join(p, "**", "*.php"), recursive=True)
        files += glob.glob(os.path.join(p, "**", "*.sql"), recursive=True)
        files += glob.glob(os.path.join(p, "**", "*.py"), recursive=True)
    files = [f for f in files if "/.venv" not in f and "/site-packages/" not in f and "/vendor/" not in f]
    random.Random(seed).shuffle(files)
    out, n = [], 0
    target = approx_tokens * 3.3
    for f in files:
        try:
            s = open(f, errors="ignore").read()
        except OSError:
            continue
        out.append(f"### FILE: {f}\n{s}\n")
        n += len(s)
        if n >= target:
            break
    return "".join(out)[: int(target)]


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--base", default="http://127.0.0.1:8000/v1")
    ap.add_argument("--model", required=True)
    ap.add_argument("--sizes", default="2000,32000,100000")
    ap.add_argument("--corpus", nargs="+", required=True, help="directories of real source code")
    ap.add_argument("--out", required=True)
    ap.add_argument("--no-think", action="store_true", help="disable thinking via chat_template_kwargs")
    a = ap.parse_args()
    extra = {"chat_template_kwargs": {"enable_thinking": False}} if a.no_think else {}
    res = {"model": a.model, "base": a.base, "no_think": a.no_think, "started": time.strftime("%F %T"), "prompt_sizes": [], "content": [], "tool": None}

    # 1. Prefill / TTFT cold and with a shared prefix (second turn).
    for i, size in enumerate(int(s) for s in a.sizes.split(",")):
        corpus = build_corpus(a.corpus, size, seed=1000 + i + int(time.time()) % 100000)
        msgs = [
            {"role": "system", "content": "You are a senior engineer reviewing a PHP/PostgreSQL codebase."},
            {"role": "user", "content": corpus + "\n\nList three file paths from the code above. Answer in one short line."},
        ]
        base_payload = {"model": a.model, "messages": msgs, "max_tokens": 64, "temperature": 0, **extra}
        cold = stream_chat(a.base, base_payload)
        if "error" in cold:
            res["prompt_sizes"].append({"target": size, "error": cold["error"]}); print(size, cold["error"], flush=True); continue
        msgs2 = msgs + [{"role": "assistant", "content": cold["text"] or "ok"},
                        {"role": "user", "content": "Now name one function defined in those files. One short line."}]
        warm = stream_chat(a.base, dict(base_payload, messages=msgs2))
        row = {"target": size, "prompt_tokens": cold["prompt_tokens"],
               "cold_ttft_s": cold["ttft_s"],
               "cold_prefill_tps": round(cold["prompt_tokens"] / cold["ttft_s"], 1) if cold["ttft_s"] else None,
               "warm_ttft_s": warm.get("ttft_s"), "warm_cached_tokens": warm.get("cached_tokens"),
               "decode_tps_at_depth": cold["decode_tps"]}
        res["prompt_sizes"].append(row); print(row, flush=True)

    # 2. Decode speed by content type (short prompt, long output).
    tasks = {
        "php_code": "Write a complete vanilla PHP 8 class `InvoiceRepository` using PDO for PostgreSQL with methods find, findByCustomer, insert, update, delete and a paginated search. Include docblocks. Code only.",
        "plpgsql": "Write a PL/pgSQL function post_journal_entry(p_entry jsonb) that validates debits equal credits, inserts into gl_journal and gl_journal_line, and raises exceptions on error, plus a trigger that keeps account balances up to date. Code only.",
        "prose": "Explain in about 400 words how HTMX's hx-swap and hx-target attributes work and when to use out-of-band swaps.",
    }
    for name, prompt in tasks.items():
        r = stream_chat(a.base, {"model": a.model, "messages": [{"role": "user", "content": prompt}], "max_tokens": 700, "temperature": 0, **extra})
        row = {"task": name, **{k: r.get(k) for k in ("ttft_s", "total_s", "completion_tokens", "decode_tps", "reasoning_chars", "error")}}
        res["content"].append(row); print(row, flush=True)

    # 3. Forced tool call.
    tools = [{"type": "function", "function": {"name": "read_file", "description": "Read a file from the repository",
              "parameters": {"type": "object", "properties": {"path": {"type": "string"}, "start_line": {"type": "integer"}}, "required": ["path"]}}}]
    r = stream_chat(a.base, {"model": a.model, "messages": [{"role": "user", "content": "Open lib/auth.php starting at line 40."}],
                             "tools": tools, "tool_choice": "required", "max_tokens": 300, "temperature": 0, **extra})
    res["tool"] = {"tool_calls": r.get("tool_calls"), "text": (r.get("text") or "")[:200], "error": r.get("error")}
    print(res["tool"], flush=True)

    os.makedirs(os.path.dirname(a.out), exist_ok=True)
    json.dump(res, open(a.out, "w"), indent=1)
    print("wrote", a.out)


if __name__ == "__main__":
    sys.exit(main())
