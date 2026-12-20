#!/usr/bin/env bash
# Hidden acceptance test for gl-08 (the budgets slice: table, guard, view, function, screen, action, menu, manifest). Run as: bash /hidden/run.sh
set -uo pipefail
HID=$(cd "$(dirname "$0")" && pwd)
. "$HID/kit/lib.sh"
if ! kit_build_db; then say "FAIL the scratch database builds from db/0*.sql"; kit_finish; exit 1; fi
say "ok   the scratch database builds from db/0*.sql"
kit_check_migrations_untouched "$HID/migrations.sha256"
if kit_start_app; then say "ok   the application starts"; else say "FAIL the application starts"; fi
kit_run "$HID/checks.php"
echo "== the manifest and the registry"
if (cd "$W" && php bin/build_action_registry.php --check >/tmp/hidden-registry.out 2>&1); then say "ok   php bin/build_action_registry.php --check passes (the registry matches the manifest)"; else say "FAIL php bin/build_action_registry.php --check passes ($(tail -1 /tmp/hidden-registry.out))"; fi
if (cd "$W" && php bin/sync_approvals.php --check >/tmp/hidden-approvals.out 2>&1); then say "ok   php bin/sync_approvals.php --check passes"; else say "FAIL php bin/sync_approvals.php --check passes ($(tail -1 /tmp/hidden-approvals.out))"; fi
kit_run "$HID/registry.php"
kit_finish
