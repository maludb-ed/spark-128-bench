#!/usr/bin/env bash
# hd-03 hidden acceptance: a report's period includes its last day, in the business's time zone.
set -uo pipefail
source "$(dirname "$0")/setup.sh"
hd_setup_db || hd_fail_all "the scratch database could not be built from db/*.sql"
hd_start_servers || hd_fail_all "the application could not be started"
hd_run_checks "$HID/checks.php"
