#!/usr/bin/env bash
# Start the container's private PostgreSQL 17 cluster, then run the given command.
set -e
pg_ctlcluster 17 main start >/dev/null 2>&1 || service postgresql start >/dev/null
for i in $(seq 1 30); do sudo -n -u postgres psql -Atc 'select 1' >/dev/null 2>&1 && break; sleep 0.5; done
exec "$@"
