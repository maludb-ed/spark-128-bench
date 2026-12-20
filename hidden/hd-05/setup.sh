# Sourced by run.sh: builds the scratch database from the candidate tree's db/0*.sql, writes the environment, optionally starts the servers.
# Usage: source /hidden/setup.sh; hd_setup_db || die ; hd_start_servers
HD_ROOT=${HD_ROOT:-/work}; export HD_ROOT
HID=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd); export HID
export HD_DEV_DB=hd_hidden_$$ HD_DEV_STATE=/tmp/hd-hidden-state-$$
mkdir -p "$HD_DEV_STATE"
PSQL="sudo -n -u postgres psql -v ON_ERROR_STOP=1 -q"
hd_fail_all() { echo "FAIL $1"; echo "0 passed, 1 failed"; exit 1; }
hd_setup_db() {
  $PSQL -c "DROP DATABASE IF EXISTS $HD_DEV_DB" -c "CREATE DATABASE $HD_DEV_DB" >/dev/null 2>&1 || return 1
  local f
  for f in "$HD_ROOT"/db/0*.sql; do
    $PSQL -d "$HD_DEV_DB" -f "$f" >/dev/null 2>"$HD_DEV_STATE/sql.err" || { echo "applying $(basename "$f") failed:"; head -5 "$HD_DEV_STATE/sql.err"; return 1; }
  done
  local PW; PW=$(openssl rand -hex 16)
  local r
  for r in helpdesk_rw helpdesk_records_ro helpdesk_activity_ro; do $PSQL -c "ALTER ROLE $r WITH LOGIN PASSWORD '$PW'" >/dev/null || return 1; done
  export APP_ENV=dev APP_DEBUG=1 APP_NAME="Help Desk" APP_KEY=helpdesk APP_URL=http://127.0.0.1:8291 DB_HOST=127.0.0.1 DB_PORT=5432 DB_NAME=$HD_DEV_DB \
    DB_USER=helpdesk_rw DB_PASSWORD=$PW MCP_RECORDS_DB_USER=helpdesk_records_ro MCP_RECORDS_DB_PASSWORD=$PW MCP_ACTIVITY_DB_USER=helpdesk_activity_ro MCP_ACTIVITY_DB_PASSWORD=$PW \
    APP_INTERNAL_PORT=8291 MCP_RECORDS_PORT=8294 MCP_ACTIVITY_PORT=8295 ACTION_TOKEN_KEY=$(openssl rand -hex 32) ACTIONS_RELAY_KEY=$(openssl rand -hex 32) \
    OS_LAUNCHER_URL=https://app.example.invalid/ OS_INTERNAL_URL=http://127.0.0.1:8292 OS_APPLICATION_TOKEN=osapp_dev_$(openssl rand -hex 12) \
    MALUDB_API_URL=http://127.0.0.1:8293 MALUDB_API_TOKEN=dev-maludb MALUMAIL_API_URL=http://127.0.0.1:8294 MALUMAIL_MCP_URL=http://127.0.0.1:8294/mcp MALUMAIL_API_KEY=dev-malumail \
    MAILBOX_SUPPORT_WEBHOOK_SECRET=whsec_dev MAIL_FROM=helpdesk@example.invalid MAIL_FROM_NAME="Help Desk" ATTACHMENT_MAX_BYTES=200000 \
    FAKE_KERNEL_STATE="$HD_DEV_STATE/kernel.json"
  return 0
}
hd_stop_servers() { for f in "$HD_DEV_STATE"/*.pid; do [ -e "$f" ] && kill "$(cat "$f")" 2>/dev/null; done; pkill -f 'php -S 127.0.0.1:829[12]' 2>/dev/null; true; }
hd_start_servers() {
  php -r '$f=json_decode(file_get_contents($argv[1]),true); file_put_contents($argv[2], json_encode(["feed"=>$f["feed"]]));' "$HID/dev_directory.json" "$FAKE_KERNEL_STATE"
  php -S 127.0.0.1:8292 "$HID/fake_kernel.php" >"$HD_DEV_STATE/kernel.log" 2>&1 & echo $! > "$HD_DEV_STATE/kernel.pid"
  ( cd "$HD_ROOT" && PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8291 -t html "$HID/dev_router.php" >"$HD_DEV_STATE/app.log" 2>&1 & echo $! > "$HD_DEV_STATE/app.pid" )
  trap hd_stop_servers EXIT
  local i; for i in $(seq 1 50); do curl -s -o /dev/null http://127.0.0.1:8291/api/v1/health && break; sleep 0.2; done
  ( cd "$HD_ROOT" && php bin/directory_sync.php --full >"$HD_DEV_STATE/sync.log" 2>&1 ) || { echo "directory sync failed:"; head -5 "$HD_DEV_STATE/sync.log"; return 1; }
}
# Runs a PHP check script; its last line must be "N passed, M failed". A crash counts as a failure.
hd_run_checks() {
  local out rc
  out=$(php "$@" 2>&1); rc=$?
  echo "$out"
  if ! echo "$out" | tail -1 | grep -Eq '^[0-9]+ passed, [0-9]+ failed$'; then
    local p; p=$(echo "$out" | grep -c '^ok ')
    local fl; fl=$(echo "$out" | grep -c '^FAIL ')
    echo "FAIL the check script crashed before finishing (exit $rc)"
    echo "$p passed, $((fl+1)) failed"; return 1
  fi
  echo "$out" | tail -1 | grep -Eq ' 0 failed$'
}
