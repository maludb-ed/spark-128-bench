#!/bin/bash
# core-02: the directory change feed and department memberships. Scratch database, the candidate's own code over HTTP.
. /hidden/kernel.sh
kernel_db_up || harness_abort "the scratch kernel database could not be built"
kernel_server_up || harness_abort "the PHP server did not start"
php /hidden/test.php
