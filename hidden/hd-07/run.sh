#!/usr/bin/env bash
# hd-07 hidden acceptance: md_render() gains strikethrough, task-list items and pipe tables; everything else renders as before. No database.
set -uo pipefail
HID=$(cd "$(dirname "$0")" && pwd)
out=$(php "$HID/checks.php" "${HD_ROOT:-/work}" 2>&1); rc=$?
echo "$out"
if ! echo "$out" | tail -1 | grep -Eq '^[0-9]+ passed, [0-9]+ failed$'; then
  echo "FAIL the check script crashed before finishing (exit $rc)"; echo "$(echo "$out" | grep -c '^ok ') passed, $(( $(echo "$out" | grep -c '^FAIL ') + 1 )) failed"; exit 1
fi
echo "$out" | tail -1 | grep -Eq ' 0 failed$'
