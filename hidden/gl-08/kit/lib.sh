# Hidden-test kit (sourced by run.sh). The candidate tree is /work; this directory is read-only.
W=${GL_WORK:-/work}; export GL_WORK=$W
KIT=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
export GL_DB=gl_hidden
LOG=/tmp/hidden-checks.log; : > "$LOG"
say() { echo "$1" | tee -a "$LOG"; }

kit_wait_pg() {
  for _ in $(seq 1 120); do sudo -n -u postgres psql -Atc 'select 1' >/dev/null 2>&1 && return 0; sleep 0.5; done
  return 1
}

# Drops and creates the scratch database and applies the candidate's db/0*.sql in order, as the repo's tests/setup_dev.sh does.
kit_build_db() {
  local PSQL="sudo -n -u postgres psql -v ON_ERROR_STOP=1 -q" f PW=hidden_$(date +%s)_pw
  kit_wait_pg || { echo "PostgreSQL did not come up"; return 1; }
  $PSQL -c "DROP DATABASE IF EXISTS $GL_DB" -c "CREATE DATABASE $GL_DB" >/dev/null 2>&1 || { echo "could not create $GL_DB"; return 1; }
  for f in "$W"/db/0*.sql; do
    $PSQL -d "$GL_DB" -f "$f" >/tmp/hidden-migration.out 2>&1 || { echo "migration $(basename "$f") failed:"; grep -m3 -E 'ERROR|FATAL' /tmp/hidden-migration.out; return 1; }
  done
  for r in gl_rw gl_records_ro gl_activity_ro; do $PSQL -c "ALTER ROLE $r WITH LOGIN PASSWORD '$PW'" >/dev/null || return 1; done
  export APP_ENV=dev APP_DEBUG=1 APP_NAME="General Ledger" APP_KEY=gl APP_URL=http://127.0.0.1:8391 DB_HOST=127.0.0.1 DB_PORT=5432 DB_NAME=$GL_DB DB_USER=gl_rw DB_PASSWORD=$PW \
    MCP_RECORDS_DB_USER=gl_records_ro MCP_RECORDS_DB_PASSWORD=$PW MCP_ACTIVITY_DB_USER=gl_activity_ro MCP_ACTIVITY_DB_PASSWORD=$PW \
    APP_INTERNAL_PORT=8391 MCP_RECORDS_PORT=8394 MCP_ACTIVITY_PORT=8395 ACTION_TOKEN_KEY=$(openssl rand -hex 32) ACTIONS_RELAY_KEY=$(openssl rand -hex 32) \
    OS_LAUNCHER_URL=https://app.example.invalid/ OS_INTERNAL_URL=http://127.0.0.1:8392 OS_APPLICATION_TOKEN=osapp_hidden_token \
    MALUDB_API_URL=http://127.0.0.1:8393 MALUDB_API_TOKEN=hidden-maludb MALUMAIL_API_URL=http://127.0.0.1:8396 MALUMAIL_API_KEY=hidden-malumail \
    MAIL_FROM=ledger@example.invalid MAIL_FROM_NAME="General Ledger" ATTACHMENT_MAX_BYTES=5000000 GL_LINK_LIFETIME_DAYS=180 TZ=UTC
  return 0
}

# The application on :8391 (php -S with the kit's router) and a fake kernel on :8392.
kit_start_app() {
  mkdir -p /tmp/hidden-state
  export FAKE_KERNEL_STATE=/tmp/hidden-state/kernel.json
  php -r '$f=json_decode(file_get_contents($argv[1]),true); file_put_contents($argv[2], json_encode(["feed"=>$f["feed"]]));' "$KIT/dev_directory.json" "$FAKE_KERNEL_STATE"
  php -S 127.0.0.1:8392 "$KIT/fake_kernel.php" >/tmp/hidden-state/kernel.log 2>&1 &
  ( cd "$W" && PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8391 -t html "$KIT/dev_router.php" >/tmp/hidden-state/app.log 2>&1 & )
  for _ in $(seq 1 50); do curl -s -o /dev/null http://127.0.0.1:8391/api/v1/health && return 0; sleep 0.2; done
  echo "the application did not start"; tail -5 /tmp/hidden-state/app.log; return 1
}

# Runs one PHP check script; a script that dies before its end counts as a failed check.
kit_run() {
  local script=$1 marker="DONE $(basename "$1")"
  timeout "${2:-90}" php "$script" 2>&1 | tee -a "$LOG"
  grep -qxF "$marker" "$LOG" || say "FAIL $(basename "$script") ran to its end (it stopped early — see the output above)"
}

kit_finish() {
  local p f
  p=$(grep -c '^ok ' "$LOG"); f=$(grep -c '^FAIL ' "$LOG")
  pkill -f 'php -S 127.0.0.1:839' 2>/dev/null
  echo "$p passed, $f failed"
  [ "$f" -eq 0 ] && [ "$p" -gt 0 ]
}

# The task's existing migrations must be byte-identical to the starting state ("never modify a migration, add one").
kit_check_migrations_untouched() {
  local sums=$1 bad
  bad=$(cd "$W" && sha256sum -c --quiet "$sums" 2>&1 | head -3 | tr '\n' ' ')
  if [ -z "$bad" ]; then say "ok   the existing migrations db/001–020 are unchanged (the fix or feature is a new migration)"; else say "FAIL the existing migrations db/001–020 are unchanged ($bad)"; fi
}
