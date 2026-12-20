# Hidden-test harness (sourced by run.sh): a scratch kernel database built from the candidate tree's own
# migrations, the environment the kernel reads instead of config/.env, and a PHP dev server on html/.
export DB_HOST=127.0.0.1 DB_PORT=5432 DB_NAME=kbench DB_USER=app_rw DB_PASSWORD=benchpw
export ACTION_TOKEN_KEY=0123456789abcdef0123456789abcdef0123456789abcdef
export ACTIONS_RELAY_KEY=fedcba9876543210fedcba9876543210fedcba98
export APP_TOTP_KEY=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
export SECRETS_KEY=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb SECRETS_KEY_VERSION=1
export APP_ENV=dev APP_DEBUG=0 APP_URL=http://127.0.0.1:8089 OS_HOST= APP_HOST= SESSION_COOKIE_DOMAIN=
export MALUMAIL_API_KEY= TZ=UTC BENCH_URL=http://127.0.0.1:8089 PYTHONDONTWRITEBYTECODE=1
WORK=${WORK:-/work}

psqlk() { sudo -n -u postgres psql -X -q -v ON_ERROR_STOP=1 -d "$DB_NAME" "$@"; }

# Create the scratch database and run every migration of the candidate tree in order. 1 on failure.
kernel_db_up() {
  sudo -n -u postgres psql -X -q -c "DROP DATABASE IF EXISTS $DB_NAME" >/dev/null 2>&1
  sudo -n -u postgres psql -X -q -c "CREATE DATABASE $DB_NAME" >/dev/null || return 1
  local f
  for f in "$WORK"/db/*.sql; do
    psqlk -f "$f" >/dev/null 2>/tmp/migrate.err || { echo "migration failed: ${f##*/}: $(grep -m1 -E 'ERROR|FATAL' /tmp/migrate.err)"; return 1; }
  done
  sudo -n -u postgres psql -X -q -c "ALTER ROLE app_rw PASSWORD 'benchpw'" -c "DROP ROLE IF EXISTS bench_su" -c "CREATE ROLE bench_su LOGIN SUPERUSER PASSWORD 'benchpw'" >/dev/null 2>&1
  (cd "$WORK" && php bin/bootstrap_organizer.php --email owner@example.test --name "Olive Owner" --password 'correct-horse-battery' >/dev/null 2>/tmp/bootstrap.err) \
    || { echo "bootstrap_organizer failed: $(head -c 300 /tmp/bootstrap.err)"; return 1; }
}

kernel_server_up() {
  (cd "$WORK/html" && exec php -d display_errors=0 -d log_errors=1 -S 127.0.0.1:8089 >/tmp/php-server.log 2>&1) &
  local i
  for i in $(seq 1 60); do
    curl -s -o /dev/null --max-time 2 http://127.0.0.1:8089/api/v1/health.php && return 0
    sleep 0.25
  done
  echo "the PHP server did not start"; return 1
}

# When the harness itself cannot get going, the run is a failure with one check.
harness_abort() { echo "FAIL harness: $1"; echo "0 passed, 1 failed"; exit 1; }
