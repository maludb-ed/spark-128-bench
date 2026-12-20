#!/usr/bin/env python3
"""One store for run results from every machine: results/store.jsonl, one JSON object per run.

  results_store.py build                 rebuild this machine's rows from results/runs/
  results_store.py merge <store.jsonl>   add rows brought from another machine
  results_store.py list                  one line per hardware, model, label and run number

A row is the run's result (from <label>.meta and the harness output) joined to its conditions (from
<label>.record.json). Rows are keyed by hardware id and label, so the same label run on two machines stays
two rows. `build` replaces this machine's rows and keeps rows merged from elsewhere.

Runs made before run records existed have no record file. `build` fills in this machine's hardware and marks
the row "backfilled": true; their server, harness version and task-set hash are unknown and stay null.
Those runs also started from a two-commit history, not a snapshot (see run_task.sh).

To move results: copy results/store.jsonl from the other machine and `merge` it here. tabulate.py --store reads
the result.
"""
import collections, glob, json, os, sys

import run_record
from tabulate import RUNS, read_run

STORE = os.path.join(os.path.dirname(RUNS), "store.jsonl")


def load(path=STORE):
    try:
        return {(r["hardware_id"], r["label"]): r for r in map(json.loads, open(path)) if r}
    except OSError:
        return {}


def save(rows):
    with open(STORE + ".tmp", "w") as f:
        for k in sorted(rows):
            f.write(json.dumps(rows[k], sort_keys=True) + "\n")
    os.replace(STORE + ".tmp", STORE)


def build():
    here = run_record.hardware()
    rows = {k: r for k, r in load().items() if k[0] != here["id"]}
    for meta in sorted(glob.glob(os.path.join(RUNS, "*.meta"))):
        result = read_run(meta)
        if not result:
            continue
        label = os.path.basename(meta)[:-5]
        try:
            rec = json.load(open(meta[:-5] + ".record.json"))
        except (OSError, ValueError):
            rec = {"label": label, "hardware": here, "pattern": "A", "concurrency": 1, "starting_state": "two-commit history", "backfilled": True}
        row = {**rec, **result, "label": label, "hardware_id": rec["hardware"]["id"]}
        rows[(row["hardware_id"], label)] = row
    save(rows)
    return rows


def main():
    cmd = sys.argv[1] if len(sys.argv) > 1 else ""
    if cmd == "build":
        rows = build()
    elif cmd == "merge" and len(sys.argv) == 3:
        rows, new = load(), load(sys.argv[2])
        clash = [k for k in new if k in rows and rows[k] != new[k]]
        if clash:
            sys.exit(f"{len(clash)} rows differ from rows already stored under the same hardware id and label, e.g. {clash[0]}. "
                     "Two machines probably share a hardware id: set HARDWARE_ID on one and rebuild its store.")
        rows.update(new); save(rows)
    elif cmd == "list":
        rows = load()
    else:
        sys.exit(__doc__)
    print(f"{len(rows)} runs in {STORE}")
    if cmd == "list":
        sets = collections.Counter((k[0], r["label"][len(r["task"]) + 1:], r.get("backfilled", False)) for k, r in rows.items())
        for (hw, name, old), n in sorted(sets.items()):
            print(f"  {hw:20} {name:55} {n:3} tasks{'  (no run record)' if old else ''}")

if __name__ == "__main__":
    main()
