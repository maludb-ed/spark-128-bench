#!/bin/bash
# core-06: the business-hours endpoint for applications and the open/closed calculation. Scratch database, HTTP + the function.
. /hidden/kernel.sh
kernel_db_up || harness_abort "the scratch kernel database could not be built"
kernel_server_up || harness_abort "the PHP server did not start"
php /hidden/test.php
