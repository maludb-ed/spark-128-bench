#!/usr/bin/env bash
# hd-02 hidden acceptance: a canned response inserted at the caret of a draft with non-ASCII text.
set -uo pipefail
source "$(dirname "$0")/setup.sh"
hd_setup_db || hd_fail_all "the scratch database could not be built from db/*.sql"
hd_start_servers || hd_fail_all "the application could not be started"
hd_run_checks "$HID/checks.php"
