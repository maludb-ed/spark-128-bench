#!/usr/bin/env bash
# Run one spec through Pi inside the sandbox container against a local model endpoint.
#   run_task.sh <task-id> <repo-name> <model-id> <thinking-level> [run-label]
# Input:  specs/<task-id>.md   (frozen spec; the agent never sees hidden/<task-id>.*)
# Output: work/<label>/ (fresh clone with the agent's changes), results/runs/<label>.{jsonl,err,meta,record.json}
# Environment: HARNESS, LOCAL_ENDPOINT, TASK_TIMEOUT; HARDWARE_ID, PATTERN, CONCURRENCY, MODEL_BUILD (see run_record.py)
set -uo pipefail
B=${BENCH:-$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)}
TASK=$1; REPO=$2; MODEL=$3; THINK=$4; LABEL=${5:-$TASK-$MODEL-$THINK}
W=$B/work/$LABEL; mkdir -p $B/results/runs
rm -rf "$W" && git clone -q "$B/repos/$REPO" "$W"
# Bug-fix tasks start from pristine HEAD plus a patch that introduces the bug.
if [ -f "$B/tasks/$TASK/base.patch" ]; then
  git -C "$W" apply "$B/tasks/$TASK/base.patch" || { echo "base.patch did not apply for $TASK" >&2; exit 1; }
fi
# The agent gets the starting state as one commit with no earlier history. A commit holding only base.patch
# would show the introduced bug to anyone who ran `git show`; the origin remote and reflog go for the same reason.
# -f keeps files that are tracked upstream although .gitignore names them.
BR=$(git -C "$W" symbolic-ref --short HEAD 2>/dev/null || echo main)
rm -rf "$W/.git" && git -C "$W" init -q -b "$BR" && git -C "$W" add -A -f . \
  && git -C "$W" -c user.name=bench -c user.email=bench@localhost commit -qm "task starting state" \
  || { echo "could not build the starting state for $TASK" >&2; exit 1; }
BASE=$(git -C "$W" rev-parse HEAD)
python3 "$B/run_record.py" "$LABEL" "$TASK" "$REPO" "$MODEL" "$THINK" "${HARNESS:-pi}" > "$B/results/runs/$LABEL.record.json" 2>/dev/null || true
S=$(date +%s)
if [ "${HARNESS:-pi}" = claude-cloud ]; then
# Cloud control run: Claude Code on the subscription login, no local endpoint. Fresh config dir each task except the login file.
find "$B/cloud-cred" -mindepth 1 -not -name .credentials.json -delete 2>/dev/null; python3 "$B/cred_sync.py" >&2
docker run --rm --name "cloud-$LABEL" \
  -v "$W":/work -v "$B/tools/harness":/opt/harness:ro -v "$B/cloud-cred":/tmp/home/.claude -v "$B/specs/$TASK.md":/spec.md:ro \
  -e DISABLE_AUTOUPDATER=1 -e DISABLE_TELEMETRY=1 -e IS_SANDBOX=1 -e HOME=/tmp/home \
  maluos-agent-sandbox:1 bash -c 'cd /work && timeout '"${TASK_TIMEOUT:-2400}"' claude -p --model '"$MODEL"' --dangerously-skip-permissions --output-format stream-json --verbose < /spec.md' \
  > "$B/results/runs/$LABEL.jsonl" 2> "$B/results/runs/$LABEL.err"
RCC=$?; docker run --rm -v "$B/cloud-cred":/c --entrypoint chown maluos-agent-sandbox:1 -R "$(id -u):$(id -g)" /c; python3 "$B/cred_sync.py" >&2; (exit $RCC)
elif [ "${HARNESS:-pi}" = claude ]; then
docker run --rm --name "cc-$LABEL" --network host \
  -v "$W":/work -v "$B/tools/harness":/opt/harness:ro -v "$B/specs/$TASK.md":/spec.md:ro \
  -e ANTHROPIC_BASE_URL=${LOCAL_ENDPOINT:-http://127.0.0.1:8001} -e ANTHROPIC_AUTH_TOKEN=local -e ANTHROPIC_MODEL="$MODEL" -e ANTHROPIC_SMALL_FAST_MODEL="$MODEL" \
  -e ANTHROPIC_DEFAULT_HAIKU_MODEL="$MODEL" -e CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC=1 -e DISABLE_AUTOUPDATER=1 -e IS_SANDBOX=1 -e HOME=/tmp/home \
  maluos-agent-sandbox:1 bash -c 'mkdir -p /tmp/home && cd /work && timeout '"${TASK_TIMEOUT:-2400}"' claude -p --effort '"${CC_EFFORT:-xhigh}"' --dangerously-skip-permissions --output-format stream-json --verbose < /spec.md' \
  > "$B/results/runs/$LABEL.jsonl" 2> "$B/results/runs/$LABEL.err"
elif [ "${HARNESS:-pi}" = opencode ]; then
docker run --rm --name "oc-$LABEL" --network host \
  -v "$W":/work -v "$B/oc-config/opencode.json":/oc/opencode.json:ro -v "$B/specs/$TASK.md":/spec.md:ro \
  -e OPENCODE_CONFIG=/oc/opencode.json -e OPENCODE_DISABLE_AUTOUPDATE=1 \
  maluos-agent-sandbox:1 bash -c 'cd /work && timeout '"${TASK_TIMEOUT:-2400}"' opencode run --auto --format json -m spark/'"$MODEL"' < /spec.md' \
  > "$B/results/runs/$LABEL.jsonl" 2> "$B/results/runs/$LABEL.err"
else
docker run --rm --name "pi-$LABEL" --network host \
  -v "$W":/work -v "$B/pi-agent":/pi-agent-src:ro -v "$B/specs/$TASK.md":/spec.md:ro \
  -e PI_CODING_AGENT_DIR=/tmp/pi-agent -e PI_CODING_AGENT_SESSION_DIR=/tmp/pi-sessions -e PI_OFFLINE=1 \
  maluos-agent-sandbox:1 bash -c 'cp -r /pi-agent-src /tmp/pi-agent && cd /work && timeout '"${TASK_TIMEOUT:-2400}"' pi -p --approve --provider spark --model '"$MODEL"' --thinking '"$THINK"' --no-session --mode json < /spec.md' \
  > "$B/results/runs/$LABEL.jsonl" 2> "$B/results/runs/$LABEL.err"
fi
RC=$?; E=$(( $(date +%s) - S ))
docker run --rm -v "$W":/work --entrypoint chown maluos-agent-sandbox:1 -R "$(id -u):$(id -g)" /work
echo "task=$TASK repo=$REPO model=$MODEL thinking=$THINK exit=$RC seconds=$E" | tee "$B/results/runs/$LABEL.meta"
git -C "$W" status --short | head -20
# Diff against the starting commit, so the record is complete when the agent committed its own work.
git -C "$W" add -A -N . 2>/dev/null; git -C "$W" diff "$BASE" > "$B/results/runs/$LABEL.diff"
# Hidden acceptance test, in a fresh sandbox container the agent never saw.
if [ -f "$B/hidden/$TASK/run.sh" ]; then
  timeout 600 docker run --rm -v "$W":/work -v "$B/hidden/$TASK":/hidden:ro maluos-agent-sandbox:1 bash /hidden/run.sh > "$B/results/runs/$LABEL.hidden.log" 2>&1
  HRC=$?
  docker run --rm -v "$W":/work --entrypoint chown maluos-agent-sandbox:1 -R "$(id -u):$(id -g)" /work
  echo "hidden_exit=$HRC hidden_summary=$(grep -E '[0-9]+ passed, [0-9]+ failed' "$B/results/runs/$LABEL.hidden.log" | tail -1)" | tee -a "$B/results/runs/$LABEL.meta"
fi
