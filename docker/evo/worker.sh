#!/usr/bin/env bash
# The stand's EVO worker: aFina's deliveries (the sCommerce ledger, aVoucher's gift cards), the CMS
# task queue and the CMS scheduler (`schedule:run`). A new PHP process per round, so a setting the
# seed saved is picked up within seconds.
cd /var/www/html/core || exit 1
as_www() { su -s /bin/sh www-data -c "$1"; }
round=0
while true; do
    as_www 'php artisan afina:deliver --limit=100' | grep -v 'claimed 0,' || true
    as_www 'php artisan system:task-worker --once --silent' >/dev/null 2>&1 || true
    # Abandoned checkouts free their gift card holds (aVoucher README).
    [ $((round % 12)) -eq 0 ] && { as_www 'php artisan avoucher:giftcards:release-holds' >/dev/null 2>&1 || true; }
    as_www 'php artisan schedule:run' >/dev/null 2>&1 || true
    round=$((round + 1))
    sleep "${EVO_WORKER_INTERVAL:-5}"
done
