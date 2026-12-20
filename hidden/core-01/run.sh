#!/bin/bash
# core-01: the ledger statement and its late calls. Scratch database, the candidate's own code.
. /hidden/kernel.sh
kernel_db_up || harness_abort "the scratch kernel database could not be built"
kernel_server_up || harness_abort "the PHP server did not start"
php /hidden/test.php
