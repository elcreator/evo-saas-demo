# The stand's EVO image: Evolution CMS 3.5.x on PHP 8.4 + Apache with aLatteX, aSocialAuth, eMCP,
# aPaywall, sCommerce and the payment packages aFina, aFinaStripe and aVoucher.
# Composer runs here, in the image, never in a checkout. The site is installed on MariaDB at first
# start (entrypoint.sh).
#
# PACKAGES picks where the CMS tree and the packages come from (stage sources-<PACKAGES>):
#   github     sources.lock: GitHub tarballs by commit, or Packagist releases (no local files needed;
#              the optional build secret github_token is never stored in a layer)
#   local      the named build contexts (compose.yaml, paths from .env)
#   packagist  Packagist, with docker/evo/composer.packagist.json; the CMS tree from the evo context
ARG PACKAGES=github

FROM php:8.4-cli-alpine AS sources-github
COPY docker/evo/sources.php docker/evo/sources.lock docker/evo/composer.github.json /fetch/
RUN --mount=type=secret,id=github_token,required=false \
    php /fetch/sources.php fetch /fetch/sources.lock /fetch/composer.github.json

FROM scratch AS sources-local
COPY --from=evo . /evo/
COPY --from=afina . /packages/aFina
COPY --from=afinastripe . /packages/aFinaStripe
COPY --from=avoucher . /packages/aVoucher
COPY --from=alattex . /packages/aLatteX
COPY --from=asocialauth . /packages/aSocialAuth
COPY --from=emcp . /packages/eMCP
COPY --from=apaywall . /packages/aPaywall
COPY docker/evo/composer.local.json /composer.json

FROM scratch AS sources-packagist
COPY --from=evo . /evo/
COPY docker/evo/no-package /packages/
COPY docker/evo/composer.packagist.json /composer.json

FROM sources-${PACKAGES} AS sources

FROM php:8.4-apache-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip curl jq mariadb-client libzip-dev libpng-dev libjpeg-dev libwebp-dev libfreetype6-dev libicu-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
    && docker-php-ext-install -j"$(nproc)" gd zip intl opcache pdo_mysql bcmath exif \
    && a2enmod rewrite headers proxy proxy_http proxy_wstunnel \
    && rm -rf /var/lib/apt/lists/*

# ttyd (the browser terminal at /term/), a static release binary: Debian bookworm has no package.
ARG TTYD_VERSION=1.7.7
RUN curl -fsSL -o /usr/local/bin/ttyd "https://github.com/tsl0922/ttyd/releases/download/${TTYD_VERSION}/ttyd.x86_64"     && chmod +x /usr/local/bin/ttyd && ttyd --version

COPY --from=composer:2.10 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_MEMORY_LIMIT=-1 COMPOSER_HOME=/tmp/composer

COPY docker/evo/apache.conf /etc/apache2/sites-available/000-default.conf
# Apache also listens on the published site port, so the MCP Inspector (same network namespace)
# reaches the site at the URL the browser uses. SetEnvIf hands Bearer tokens to PHP (eMCP).
RUN printf 'ServerName localhost\nSetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1\n' > /etc/apache2/conf-enabled/evo-demo.conf \
    && printf 'memory_limit=512M\ndate.timezone=UTC\nupload_max_filesize=32M\npost_max_size=32M\n' > /usr/local/etc/php/conf.d/evo.ini

ARG PACKAGES
# PACKAGES=local: "name=version ..." for path packages whose dependants need a version (bin/demo.sh
# derives them from the checkouts' tags), e.g. "aFina=0.1.x-dev" for aFinaStripe's ^0.1.8.
ARG PACKAGE_VERSIONS=""

# Package sources, without their own vendor/, tmp/ or VCS metadata.
COPY --from=sources /packages/ /packages/
COPY docker/evo/demo-package /packages/demo-stand
RUN rm -rf /packages/*/vendor /packages/*/tmp /packages/*/.git /packages/*/composer.lock /packages/.gitkeep /packages/*/.gitkeep \
    && if [ "$PACKAGES" = local ]; then \
        for p in aLatteX aSocialAuth eMCP aPaywall aFina aFinaStripe aVoucher; do \
            [ -f "/packages/$p/composer.json" ] || { echo "PACKAGES=local but the $p build context has no composer.json: set its path in .env" >&2; exit 1; }; \
        done; \
        for pv in $PACKAGE_VERSIONS; do \
            php -r '[$p, $v] = explode("=", $argv[1], 2); $f = "/packages/$p/composer.json"; $j = json_decode(file_get_contents($f), true); $j["version"] = $v; file_put_contents($f, json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));' "$pv"; \
        done; \
    elif [ "$PACKAGES" != packagist ] && [ "$PACKAGES" != github ]; then echo "PACKAGES must be github, local or packagist" >&2; exit 1; fi

WORKDIR /var/www/html
COPY --from=sources /evo/ /var/www/html/
COPY --from=sources /composer.json /var/www/html/core/custom/composer.json
# sCommerce needs PHP ^8.4. The platform is the image's own PHP: roave/security-advisories (CMS require-dev) refuses PHP
# releases with known advisories. Only the two laravel/mcp advisories that emcp 0.4.0 pins are ignored.
# The packages of core/custom/composer.json are merged in by
# wikimedia/composer-merge-plugin. The GitHub token, when there is one, only lifts Composer's GitHub
# download limits; it is not written anywhere.
RUN --mount=type=secret,id=github_token,required=false \
    { test -f core/composer.json || { echo "The CMS tree has no core/composer.json (PACKAGES=local or packagist: set EVO_SRC in .env)" >&2; exit 1; }; } \
    && t="$(cat /run/secrets/github_token 2>/dev/null || true)" \
    && if [ -n "$t" ]; then export COMPOSER_AUTH="{\"github-oauth\":{\"github.com\":\"$t\"}}"; fi \
    && rm -f .git && cp ht.access .htaccess \
    && cd core \
    && composer config platform.php "$(php -r 'echo PHP_VERSION;')" \
    && php -r '$f = "composer.json"; $j = json_decode(file_get_contents($f), true); $j["config"]["audit"]["ignore"] = array_fill_keys(["PKSA-dy2g-9q4m-kp74", "PKSA-5q4v-xk3h-245g"], "laravel/mcp 0.5.x pinned by evolution-cms/emcp 0.4.0; demo stand only, drop when emcp requires a patched laravel/mcp"); file_put_contents($f, json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));' \
    && composer update --no-dev --no-scripts --no-interaction --minimal-changes --with-all-dependencies \
        $(php -r 'echo implode(" ", array_keys(json_decode(file_get_contents("custom/composer.json"), true)["require"]));') \
    && composer dump-autoload -o --no-dev --no-scripts \
    && (composer show --no-dev 2>/dev/null | grep -E '^(seiger/|elcreator/|evolution-cms/emcp|evolution-cms/user-manager|evo-saas-demo/|laravel/mcp)' > /usr/local/share/demo-packages.txt || true) \
    && chown -R www-data:www-data /var/www/html

# The Frame & Light site: Latte templates (aLatteX file templates, the store's included) and their CSS,
# script and pictures; the entrypoint copies them into views/ and assets/site/ (assets/ is a volume
# shared with the worker).
COPY docker/site/views/ /usr/local/share/evo-demo/views/
COPY docker/site/assets/ /usr/local/share/evo-demo/site-assets/

COPY docker/evo/entrypoint.sh /usr/local/bin/evo-entrypoint.sh
COPY docker/evo/worker.sh /usr/local/bin/evo-worker.sh
COPY docker/evo/term-shell.sh /usr/local/bin/term-shell.sh
COPY docker/evo/scommerce-settings.php docker/evo/emcp-settings.php /usr/local/share/evo-demo/
# The levels, teaser, upsell pages and house ads of aPaywall (copied into core/custom by the entrypoint).
COPY docker/evo/aPaywall.php /usr/local/share/evo-demo/
RUN chmod +x /usr/local/bin/evo-entrypoint.sh /usr/local/bin/evo-worker.sh /usr/local/bin/term-shell.sh

ENTRYPOINT ["/usr/local/bin/evo-entrypoint.sh"]
CMD ["apache2-foreground"]
