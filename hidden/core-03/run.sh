#!/bin/bash
# core-03: one application reading another's shared tool through the kernel (K7), per site. Scratch database,
# the candidate's own code over HTTP, and a provider that echoes what it is asked.
. /hidden/kernel.sh
kernel_db_up || harness_abort "the scratch kernel database could not be built"
kernel_server_up || harness_abort "the PHP server did not start"
: > /tmp/echo-calls.log
php -S 127.0.0.1:8097 /hidden/echo.php >/dev/null 2>&1 &
for i in $(seq 1 40); do curl -s -o /dev/null --max-time 2 -X POST http://127.0.0.1:8097/mcp && break; sleep 0.25; done
php /hidden/test.php
