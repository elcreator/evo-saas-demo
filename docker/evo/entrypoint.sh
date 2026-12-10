#!/usr/bin/env bash
# EVO container start. Roles share core/custom and assets/ (named volumes: the package provider
# list, the seed state, the readiness marker, the article pictures):
#   web (default)  installs Evolution CMS on MariaDB at first start, publishes and migrates the
#                  packages, installs the Latte templates of the site, starts ttyd (/term/), runs Apache
#   worker, seed   wait for the web container, then run their command
# Every role writes its own DB config (the database outlives the container), the aFina key and the
# demo settings.
set -euo pipefail

SITE=/var/www/html
CORE=$SITE/core
ROLE="${EVO_ROLE:-web}"
PREFIX="${EVO_DB_PREFIX:-evo_}"
READY="$CORE/custom/.demo-ready"
SHARE=/usr/local/share/evo-demo

log() { printf '[evo %s] %s\n' "$ROLE" "$*" >&2; }
secret() { tr -d '\r\n' < "$1"; }
# put FILE [MODE]: stdin to FILE by atomic rename, untouched when the content is the same.
put() {
    local tmp; tmp="$(mktemp "$(dirname "$1")/.put.XXXXXX")" && cat > "$tmp" || return 1
    if cmp -s "$tmp" "$1"; then rm -f "$tmp"; else chmod "${2:-0644}" "$tmp" && mv -f "$tmp" "$1"; fi
}
as_www() { su -s /bin/bash www-data -c "$*"; }
artisan() { (cd "$CORE" && as_www "php artisan $*"); }

DB_PASSWORD="$(secret "$EVO_DB_PASSWORD_FILE")"
db() { MYSQL_PWD="$DB_PASSWORD" mariadb -h "$EVO_DB_HOST" -u "$EVO_DB_USER" -N -B "$EVO_DB_NAME" "$@"; }

until db -e 'SELECT 1' >/dev/null 2>&1; do log "waiting for MariaDB"; sleep 2; done

installed() { [ -n "$(db -e "SHOW TABLES LIKE '${PREFIX}site_content'")" ]; }

write_db_config() {
    # shellcheck disable=SC2016 # PHP code: its variables are PHP's, not the shell's
    php -r '
        $tpl = @file_get_contents("/var/www/html/install/stubs/files/config/database/connections/default.tpl")
            ?: file_get_contents("/usr/local/share/evo-demo/default.tpl");
        $values = ["database_type" => "mysql", "database_server" => getenv("EVO_DB_HOST"), "database_port" => "3306",
            "database_name" => getenv("EVO_DB_NAME"), "user_name" => getenv("EVO_DB_USER"), "password" => $argv[1],
            "connection_charset" => "utf8mb4", "connection_collation" => "utf8mb4_unicode_520_ci",
            "table_prefix" => getenv("EVO_DB_PREFIX") ?: "evo_"];
        foreach ($values as $k => $v) { $tpl = str_replace("[+$k+]", addcslashes((string) $v, "\x27\\\\"), $tpl); }
        $tpl = str_replace("[+database_engine+]", ", \x27innodb\x27", $tpl); // PHP code, not a quoted value
        file_put_contents("/var/www/html/core/config/database/connections/default.php", $tpl);
    ' "$DB_PASSWORD"
}

# Keep the config template: the installer's folder is removed on the web container.
mkdir -p "$SHARE"
[ -f "$SITE/install/stubs/files/config/database/connections/default.tpl" ] \
    && cp "$SITE/install/stubs/files/config/database/connections/default.tpl" "$SHARE/default.tpl"

if [ "$ROLE" = web ]; then
    rm -f "$READY"
    if ! installed; then
        log "installing Evolution CMS on MariaDB"
        rm -f "$CORE/config/database/connections/default.php"
        (cd "$SITE/install" && php cli-install.php --typeInstall=1 --databaseType=mysql \
            --databaseServer="$EVO_DB_HOST" --database="$EVO_DB_NAME" --databaseUser="$EVO_DB_USER" \
            --databasePassword="$DB_PASSWORD" --tablePrefix="$PREFIX" \
            --cmsAdmin="${EVO_ADMIN_USER:-admin}" --cmsAdminEmail="${EVO_ADMIN_EMAIL:-admin@example.test}" \
            --cmsPassword="$(secret "$EVO_ADMIN_PASSWORD_FILE")" --language=en --removeInstall=n --skipComposer=y < /dev/null)
    fi
else
    until [ -f "$READY" ]; do log "waiting for the web container"; sleep 3; done
fi

[ -f "$CORE/config/database/connections/default.php" ] || write_db_config
# The CMS boots only with the installer's marker, which a fresh container of an installed site lacks.
[ -f "$CORE/.install" ] || date +%s > "$CORE/.install"
rm -rf "$SITE/install"

# aFina's credential key (aFina README, "Secrets") as a file, so web and CLI both see it.
secret "$AFINA_SECRET_FILE" | put "$CORE/custom/afina.secret" 0640
settings="$CORE/custom/config/cms/settings"
mkdir -p "$settings"
public_url="${EVO_PUBLIC_URL:-http://localhost:8631}"
put "$settings/aFina.php" <<PHP
<?php
// Written by the demo entrypoint. Demo only: short delivery retries, so a refused event settles in
// seconds instead of minutes. Stripe Checkout returns the reader to the store's thank-you page, or
// on cancel to the order's pay page; the site URL is the published one (the CMS site_url is the
// container's).
return ['delivery' => ['backoff_base_seconds' => 5, 'backoff_max_seconds' => 60, 'max_attempts' => 30],
    'scommerce' => ['enabled' => true, 'site_url' => '$public_url/',
        'return_urls' => ['success' => '/thank-you/?order={identifier}', 'cancel' => '/pay/?order={identifier}']]];
PHP
put "$settings/aVoucher.php" <<PHP
<?php
// Written by the demo entrypoint: the gift card SKU, and the page where a reader pays the rest of an
// order the gift card did not cover.
\$c = require '/var/www/html/core/vendor/elcreator/avoucher/config/aVoucher.php';
\$c['gift_cards']['skus'] = ['GIFT-25'];
\$c['redeem']['rest_url'] = '$public_url/pay/?order={order}';
return ['gift_cards' => \$c['gift_cards'], 'redeem' => \$c['redeem']];
PHP
put "$settings/demoStand.php" <<'PHP'
<?php
// Written by the demo entrypoint: the readers whose store orders are test orders, paid on the local
// Stripe mock (docker/evo/demo-package TestUsers). Any other account's order is live and refused.
return ['test_users' => ['jana.test@example.test', 'silvia.test@example.test', 'gustav.test@example.test']];
PHP
put "$settings/aSocialAuth.php" <<'PHP'
<?php
// Written by the demo entrypoint. Demo only:
// - e-mail and password sign-in for readers, and the Free sign-up form (credentials.register; the
//   package default is off). New accounts get role 0 and no groups: the Free tier.
// - registration.enable stays off: it only creates users on a provider sign-in, and the Google
//   button here has placeholder keys, so Google refuses the unknown client (no OAuth app on a
//   local stand).
// - password reset mails link to the stand's reset page and land in Mailpit.
$c = require '/var/www/html/core/vendor/elcreator/asocialauth/config/aSocialAuth.php';
$c['enable'] = true;
$c['context'] = 'web';
$c['registration']['enable'] = false;
$c['credentials']['register'] = true;
$c['credentials']['reset_path'] = '/reset-password/';
$c['redirects']['web'] = '/account/';
$c['providers']['google']['enabled'] = true;
$c['providers']['google']['keys'] = ['id' => 'demo-client-id.apps.googleusercontent.com', 'secret' => 'demo-secret'];
return $c;
PHP
# Levels Free < Silver < Gold on the EVO groups, the teaser, the upsell pages and the house ads.
put "$settings/aPaywall.php" < "$SHARE/aPaywall.php"
chown -R www-data:www-data "$CORE/custom" "$CORE/storage" "$CORE/config" "$SITE/assets"

rm -f "$CORE/storage/cache/env.php"
# Quiet: its provider list would land in every bin/demo.sh command's output.
(cd "$CORE" && as_www "php artisan package:discover" >/dev/null)

if [ "$ROLE" = web ]; then
    log "publishing package assets and migrating"
    artisan "vendor:publish --provider='Seiger\\sCommerce\\sCommerceServiceProvider' --force" >/dev/null
    artisan "vendor:publish --provider='Seiger\\sGallery\\sGalleryServiceProvider'" >/dev/null
    artisan "vendor:publish --tag=stask" >/dev/null
    artisan "vendor:publish --tag=evo-ui --force" >/dev/null
    artisan "vendor:publish --provider='EvolutionCMS\\eMCP\\eMCPServiceProvider' --tag=emcp-config" | tail -n 1
    artisan "vendor:publish --provider='EvolutionCMS\\eMCP\\eMCPServiceProvider' --tag=emcp-mcp-config" | tail -n 1
    as_www "php $SHARE/scommerce-settings.php"
    as_www "php $SHARE/emcp-settings.php"
    # The Latte templates of the site (aLatteX file templates) and their CSS and pictures; sCommerce's
    # publish above re-creates its Blade product view, which the Latte one replaces.
    mkdir -p "$SITE/views" "$SITE/assets/site"
    cp "$SHARE"/views/*.latte "$SITE/views/" && rm -f "$SITE/views/s_commerce_product.blade.php"
    cp -R "$SHARE"/site-assets/. "$SITE/assets/site/"
    chown -R www-data:www-data "$SITE/views" "$SITE/assets/site"
    artisan "migrate --force"
    artisan "cache:clear-full" >/dev/null 2>&1 || true
    rm -f "$CORE/storage/cache/env.php" # the config cache, rebuilt with the settings above

    if [ -n "${TERM_PASSWORD_FILE:-}" ] && [ -f "$TERM_PASSWORD_FILE" ]; then
        su -s /bin/sh www-data -c "ttyd -i lo -p 7681 -b /term -W -c 'term:$(secret "$TERM_PASSWORD_FILE")' \
            -t fontSize=15 -t disableLeaveAlert=true -t titleFixed='evo-saas-demo core shell' /usr/local/bin/term-shell.sh" \
            > /tmp/ttyd.log 2>&1 &
    fi

    touch "$READY" && chown www-data:www-data "$READY"
    log "ready on ${EVO_PUBLIC_URL:-http://localhost}/ (manager: /manager/)"
fi

exec "$@"
