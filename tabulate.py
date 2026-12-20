#!/usr/bin/env python3
"""Tabulate task runs from results/runs/*.meta.

  tabulate.py <model> <label> <run#> [more "<model> <label> <run#>" triples ...] [--tasks] [--json]
              [--store] [--hardware=<id>]

--store reads results/store.jsonl (see results_store.py), which holds runs from every machine, and prints one
row per hardware. --hardware keeps one machine. Without --store only this machine's results/runs/ is read.

A run is named <task>-<model>-<label>-r<run#>. For each run set this prints tasks found, tasks passed (hidden
checks exit 0), tasks that hit the time limit (agent exit 124), total hours and the longest task. Turns and
output tokens are added when the harness wrote a Claude Code "result" event. --tasks lists every task.

A task that hit the time limit can still pass: the hidden checks run on whatever the agent left behind.
"""
import glob, json, os, re, sys

RUNS = os.path.join(os.path.dirname(os.path.abspath(__file__)), "results", "runs")


def read_run(meta):
    s = open(meta).read()
    m = re.search(r"task=(\S+) repo=(\S+) model=(\S+) thinking=(\S+) exit=(\d+) seconds=(\d+)", s)
    if not m:
        return None
    h = re.search(r"hidden_exit=(\d+) hidden_summary=(.*)", s)
    r = {"task": m.group(1), "repo": m.group(2), "model": m.group(3), "thinking": m.group(4), "exit": int(m.group(5)), "seconds": int(m.group(6)),
         "passed": bool(h) and h.group(1) == "0", "checks": h.group(2).strip() if h else "hidden checks not run",
         "timed_out": m.group(5) == "124", "turns": None, "output_tokens": None}
    try:
        for line in open(meta[:-5] + ".jsonl", errors="ignore"):
            if '"type":"result"' not in line.replace(" ", ""):
                continue
            e = json.loads(line)   # a session can write several result events: turns are per event, token usage is cumulative
            r["turns"] = (r["turns"] or 0) + (e.get("num_turns") or 0)
            r["output_tokens"] = sum(u.get("outputTokens", 0) for u in (e.get("modelUsage") or {}).values())
    except (OSError, ValueError):
        pass
    return r


def store_rows(model, label, run, hardware=None):
    """Rows for one run set from the shared store, grouped by hardware id."""
    by_hw = {}
    for line in open(os.path.join(os.path.dirname(RUNS), "store.jsonl")):
        r = json.loads(line)
        if r["label"] == f"{r['task']}-{model}-{label}-r{run}" and hardware in (None, r["hardware_id"]):
            by_hw.setdefault(r["hardware_id"], []).append(r)
    return by_hw


def summarise(model, label, run, rows=None, hardware="this machine"):
    if rows is None:
        rows = [r for r in (read_run(m) for m in sorted(glob.glob(os.path.join(RUNS, f"*-{model}-{label}-r{run}.meta")))) if r]
    known = lambda k: [r[k] for r in rows if r.get(k) is not None]
    one = lambda k: (lambda v: v[0] if len(v) == 1 else "mixed" if v else None)(sorted({str(r[k]) for r in rows if r.get(k) is not None}))
    return {"hardware": hardware, "pattern": one("pattern"), "task_set": one("task_set_hash"), "harness_version": one("harness_version"),
            "model": model, "label": label, "run": run, "tasks": len(rows), "passed": sum(r["passed"] for r in rows),
            "timed_out": sum(r["timed_out"] for r in rows), "timed_out_but_passed": sum(r["timed_out"] and r["passed"] for r in rows),
            "hours": round(sum(r["seconds"] for r in rows) / 3600, 2), "longest_minutes": round(max([r["seconds"] for r in rows] or [0]) / 60, 1),
            "turns": sum(known("turns")) or None, "output_tokens": sum(known("output_tokens")) or None,
            "failed_tasks": [r["task"] for r in rows if not r["passed"]], "rows": rows}


def main():
    args = [a for a in sys.argv[1:] if not a.startswith("--")]
    if not args or len(args) % 3:
        sys.exit(__doc__)
    triples = [args[i:i + 3] for i in range(0, len(args), 3)]
    if "--store" in sys.argv:
        hw = next((a.split("=", 1)[1] for a in sys.argv if a.startswith("--hardware=")), None)
        sets = [summarise(*t, rows=sorted(rows, key=lambda r: r["task"]), hardware=h) for t in triples for h, rows in sorted(store_rows(*t, hw).items())]
    else:
        sets = [summarise(*t) for t in triples]
    if "--json" in sys.argv:
        print(json.dumps(sets, indent=1)); return
    store = "--store" in sys.argv
    print("| Hardware | Pattern | Task set " * store + "| Model | Label | Run | Passed | Hit time limit (still passed) | Hours | Longest task (min) | Turns | Output tokens |")
    print("|---|---|---" * store + "|---|---|---|---|---|---|---|---|---|")
    for s in sets:
        print(f"| {s['hardware']} | {s['pattern'] or 'n/a'} | {s['task_set'] or 'not recorded'} " * store + f"| {s['model']} | {s['label']} | {s['run']} | {s['passed']}/{s['tasks']} | {s['timed_out']} ({s['timed_out_but_passed']}) | "
              f"{s['hours']} | {s['longest_minutes']} | {s['turns'] or 'n/a'} | {s['output_tokens'] or 'n/a'} |")
    for s in sets:
        if s["failed_tasks"]:
            print(f"\nFailed in {s['model']} {s['label']} r{s['run']}: {', '.join(s['failed_tasks'])}")
        if "--tasks" in sys.argv:
            print(f"\n{s['model']} {s['label']} r{s['run']}")
            for r in s["rows"]:
                print(f"  {r['task']:8} {'PASS' if r['passed'] else 'FAIL'} {r['seconds']:5d}s exit={r['exit']:<3} {r['checks']}")


if __name__ == "__main__":
    main()
