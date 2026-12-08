#!/usr/bin/env bash
# The stand's EVO worker: the CMS task queue and the CMS scheduler (`schedule:run`). aFina's
# deliveries join it when the paid slices add aFina. A new PHP process per round, so a setting the
# seed saved is picked up within seconds.
cd /var/www/html/core || exit 1
as_www() { su -s /bin/sh www-data -c "$1"; }
while true; do
    as_www 'php artisan system:task-worker --once --silent' >/dev/null 2>&1 || true
    as_www 'php artisan schedule:run' >/dev/null 2>&1 || true
    sleep "${EVO_WORKER_INTERVAL:-5}"
done
