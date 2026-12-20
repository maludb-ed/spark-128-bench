#!/bin/bash
# core-05: filters, paging and a single-member read on the directory API's members endpoint. Scratch database, HTTP.
. /hidden/kernel.sh
kernel_db_up || harness_abort "the scratch kernel database could not be built"
kernel_server_up || harness_abort "the PHP server did not start"
php /hidden/test.php
