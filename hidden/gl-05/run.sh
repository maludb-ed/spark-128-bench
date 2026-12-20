#!/usr/bin/env bash
# Hidden acceptance test for gl-05 (a customer credit limit: the column, the trigger, the view, the customer screens). Run as: bash /hidden/run.sh
set -uo pipefail
HID=$(cd "$(dirname "$0")" && pwd)
. "$HID/kit/lib.sh"
if ! kit_build_db; then say "FAIL the scratch database builds from db/0*.sql"; kit_finish; exit 1; fi
say "ok   the scratch database builds from db/0*.sql"
kit_check_migrations_untouched "$HID/migrations.sha256"
if kit_start_app; then say "ok   the application starts"; else say "FAIL the application starts"; fi
kit_run "$HID/checks.php"
kit_finish
