#!/bin/bash
# core-04: idempotency keys on application texts (K6). Scratch database from the candidate's migrations, its code over HTTP.
. /hidden/kernel.sh
kernel_db_up || harness_abort "the scratch kernel database could not be built from db/*.sql"
kernel_server_up || harness_abort "the PHP server did not start"
php /hidden/test.php
