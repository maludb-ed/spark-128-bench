#!/bin/bash
# core-07: the agent runner's cron evaluator (mcp/agent_runner/cron.py) — nicknames, L, upcoming(). Pure Python, no database.
export PYTHONDONTWRITEBYTECODE=1 TZ=UTC
cd /tmp && timeout 100 python3 -B /hidden/test_cron.py
rc=$?
if [ $rc -ne 0 ] && [ $rc -ne 1 ]; then echo "FAIL the test did not finish (exit $rc)"; echo "0 passed, 1 failed"; exit 1; fi
exit $rc
