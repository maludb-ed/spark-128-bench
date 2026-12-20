#!/usr/bin/env bash
# hd-04 hidden acceptance: merging one tag into another (SQL function + handler).
set -uo pipefail
source "$(dirname "$0")/setup.sh"
hd_setup_db || hd_fail_all "the scratch database could not be built from db/*.sql"
hd_start_servers || hd_fail_all "the application could not be started"
hd_run_checks "$HID/checks.php"
