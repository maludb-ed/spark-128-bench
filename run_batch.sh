#!/usr/bin/env bash
# Run every task in tasks/ through one model/thinking setting, serially (one GPU, one model server).
#   run_batch.sh <model-id> <thinking-level> <run-number> [task-id ...]
B=${BENCH:-$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)}; MODEL=$1; THINK=$2; RUN=$3; shift 3
TASKS=${@:-$(ls $B/tasks | grep -E '^[a-z]+-[0-9]+$' | sort)}
for T in $TASKS; do
  REPO=$(python3 -c "import json;print(json.load(open('$B/tasks/$T/task.json'))['repo'])")
  L="$T-$MODEL-$THINK-r$RUN"
  [ -f "$B/results/runs/$L.meta" ] && grep -q hidden_exit "$B/results/runs/$L.meta" && { echo "skip $L (done)"; continue; }
  "$B/run_task.sh" "$T" "$REPO" "$MODEL" "$THINK" "$L" 2>&1 | grep -E '^(task=|hidden_exit=)'
done
