#!/usr/bin/env bash
# hd-01 hidden acceptance: business-hours arithmetic on schedules outside UTC.
set -uo pipefail
source "$(dirname "$0")/setup.sh"
hd_setup_db || hd_fail_all "the scratch database could not be built from db/*.sql"
out=$(sudo -n -u postgres psql -v ON_ERROR_STOP=1 -d "$HD_DEV_DB" -f "$HID/phase0_proof.sql" 2>&1)
export PHASE0_SUMMARY=$(echo "$out" | grep -E '[0-9]+ ok, [0-9]+ failed' | head -1 | sed 's/^ *//')
hd_run_checks "$HID/checks.php"
