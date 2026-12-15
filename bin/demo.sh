#!/usr/bin/env bash
# evo-saas-demo stand control.
#
#   bin/demo.sh up          checks, .env, secrets, build, start, seed, verify, then print every URL
#                           and sign-in; run it again at any time (idempotent)
#   bin/demo.sh reset       destroy, then up: the stand from scratch (built images are kept)
#   bin/demo.sh seed        run the seed again (idempotent)
#   bin/demo.sh verify      every stand URL, the teaser, lock and ads per level, a level change
#                           without a new sign-in, the page cache, no external hosts, the MCP tools,
#                           the store's demo orders, their payments and refunds, the mailed gift card
#   bin/demo.sh e2e         scenarios 11, 13, 14 on the running stand: a pack's download link, a course bought
#                           once, the refund taking both back (places and refunds test orders)
#   bin/demo.sh billing     the Stripe Billing mock through aFina and aFinaStripe: a subscription checkout,
#                           upgrade, downgrade, the clock, cancel (a fresh test subscriber each run)
#   bin/demo.sh credentials print the stand-local sign-ins and tokens
#   bin/demo.sh pin         move docker/evo/sources.lock to the current head of every package
#   bin/demo.sh down        stop the stand (volumes and secrets stay)
#   bin/demo.sh destroy     stop it and delete its volumes, secrets and seed state
#
# Scenario commands (docs/scenarios/):
#   bin/demo.sh tier EMAIL free|silver|gold   give a reader a level (the seed sets the EVO groups); the
#                                             reader's next request sees it, without a new sign-in
#   bin/demo.sh order [--as jana|silvia|gustav] [--items SKU:QTY,...] [--method card|giftcard]
#                     [--giftcard CODE|latest] [--unpaid]
#                                             a store order through the storefront, paid on the Stripe mock
#   bin/demo.sh status ORDER                  payment, ledger, refunds, gift cards and deliveries of ORDER
#   bin/demo.sh refund ORDER [AMOUNT|rest] [--twice]
#                                             the admin refunds the card payment on the order screen
#   bin/demo.sh subscribe [price_silver_monthly|price_silver_yearly|price_gold_monthly|price_gold_yearly]
#                                             a test subscription Checkout through aFina: prints the pay page
#   bin/demo.sh clock SUB advance_paid|advance_fail|retry_paid|retry_fail|cancel_at_period_end|keep|resend|replay
#                                             a button of the Billing mock's Subscriptions page
#   bin/demo.sh compose ...                   any docker compose command on this project
#
# Settings live in .env (copied from .env.example on first run); the environment wins over .env,
# e.g. COMPOSE_PROJECT_NAME=evo-saas-demo-2 DEMO_SITE_PORT=8731 ... for a second stand. Secrets are
# per project: secrets/ for evo-saas-demo, secrets/projects/<project>/ for any other.
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
docker="${DOCKER:-docker.exe}"
command -v "$docker" >/dev/null 2>&1 || docker=docker
export MSYS_NO_PATHCONV=1 # Git Bash / MSYS2: keep container paths such as /demo/seed.php unchanged

die() { echo "error: $*" >&2; exit 1; }

[ -f "$root/.env" ] || { cp "$root/.env.example" "$root/.env"; echo "Created .env from .env.example."; }

load_env() { # KEY=VALUE lines of .env, unless the environment already sets KEY
    local line key
    while IFS= read -r line || [ -n "$line" ]; do
        line="${line%$'\r'}"
        [[ "$line" =~ ^([A-Za-z_][A-Za-z0-9_]*)=(.*)$ ]] || continue
        key="${BASH_REMATCH[1]}"
        [ -n "${!key+x}" ] || export "$key=${BASH_REMATCH[2]}"
    done < "$root/.env"
}
load_env

project="${COMPOSE_PROJECT_NAME:-evo-saas-demo}"
[[ "$project" =~ ^[a-z0-9][a-z0-9_-]*$ ]] || die "COMPOSE_PROJECT_NAME may hold only a-z, 0-9, - and _ (got $project)"
export COMPOSE_PROJECT_NAME="$project" PACKAGES="${PACKAGES:-github}"

if [ "$project" = evo-saas-demo ]; then
    secrets_rel=secrets
else
    secrets_rel="secrets/projects/$project"
fi
secrets="$root/$secrets_rel"
export DEMO_SECRETS_DIR="./$secrets_rel" # compose.yaml: the files behind the compose secrets
export DEMO_IMAGE_PREFIX="${DEMO_IMAGE_PREFIX:-$project}" DEMO_IMAGE_TAG="${DEMO_IMAGE_TAG:-dev}"

package_vars=(AFINA_SRC AFINASTRIPE_SRC AVOUCHER_SRC ALATTEX_SRC ASOCIALAUTH_SRC EMCP_SRC APAYWALL_SRC)

case "$PACKAGES" in
    github)
        # Everything comes from docker/evo/sources.lock: no local tree is read.
        for v in EVO_SRC "${package_vars[@]}"; do export "$v=docker/evo/no-package"; done
        ;;
    packagist)
        for v in "${package_vars[@]}"; do export "$v=docker/evo/no-package"; done
        ;;
    local)
        # A path package has no version of its own; aFinaStripe needs elcreator/afina ^0.1.8. Give the
        # copies in the image "<major>.<minor>.x-dev" from the checkout's latest tag.
        versions=""
        for pair in aFina:AFINA_SRC aFinaStripe:AFINASTRIPE_SRC aVoucher:AVOUCHER_SRC; do
            var="${pair#*:}"
            src="${!var:-}"
            tag="$( (cd "$root" && git -C "${src:-.}" describe --tags --abbrev=0) 2>/dev/null || true)" # relative: MSYS_NO_PATHCONV
            if [[ "$tag" =~ ^v?([0-9]+)\.([0-9]+) ]]; then versions+="${pair%%:*}=${BASH_REMATCH[1]}.${BASH_REMATCH[2]}.x-dev "; fi
        done
        export PACKAGE_VERSIONS="${versions% }"
        ;;
    *) die "PACKAGES is github, local or packagist (got $PACKAGES)" ;;
esac

compose() { # relative paths from the repository root, so no shell path conversion is involved
    (cd "$root" && "$docker" compose -p "$project" -f compose.yaml "$@")
}

random() { # $1 bytes -> url-safe text
    head -c "$1" /dev/urandom | base64 | tr -d '\n=' | tr '+/' '-_'
}

secret() { # $1 name, $2 value - written once, never overwritten
    local file="$secrets/$1"
    if [ ! -s "$file" ]; then
        printf '%s' "$2" > "$file"
        chmod 0644 "$file" # read by the container users (mysql, www-data); the folder is gitignored
    fi
}

secret_names=(evo_db_password evo_db_root_password evo_admin_password afina_secret stripe_secret_key stripe_webhook_secret
    manager_password jana_password silvia_password gustav_password term_password inspector_token)

remove_secrets() { # only this project's files: secrets/ also holds the folders of the other projects
    local name
    for name in "${secret_names[@]}"; do rm -f "$secrets/$name"; done
    if [ "$project" != evo-saas-demo ]; then rm -rf "$secrets"; fi
}

make_secrets() {
    mkdir -p "$secrets"
    # Files stay 0644 for the container users; closing the folders keeps other host users out (bind mounts ignore them).
    chmod 0700 "$root/secrets" "$secrets"
    secret evo_db_password "$(random 24)"
    secret evo_db_root_password "$(random 24)"
    secret evo_admin_password "$(random 12)"
    # aFina's credential key: 32 random bytes, base64 (aFina README, "Secrets").
    secret afina_secret "$(head -c 32 /dev/urandom | base64 | tr -d '\n')"
    # Fake Stripe credentials: stripe-mock accepts any sk_test_ key; the webhook secret is only
    # shared between the Checkout mock (which signs) and aFinaStripe (which verifies). Nothing is real.
    secret stripe_secret_key "sk_test_demo$(random 24 | tr -d '_-')"
    secret stripe_webhook_secret "whsec_demo$(random 24 | tr -d '_-')"
    # Sign-ins of the membership manager, the three tier readers, the browser terminal and the Inspector UI.
    secret manager_password "$(random 12)"
    secret jana_password "$(random 12)"
    secret silvia_password "$(random 12)"
    secret gustav_password "$(random 12)"
    secret term_password "$(random 12)"
    secret inspector_token "$(random 24)"
}

port() { # $1 variable, $2 default: the environment, then .env (loaded above), then the default
    printf '%s' "${!1:-$2}"
}

site_url() { echo "http://localhost:$(port DEMO_SITE_PORT 8631)"; }

stand_ports() { # 8632, 8633 and 8638 are reserved for later slices (.env.example) and not checked yet
    echo "$(port DEMO_SITE_PORT 8631) $(port DEMO_STRIPE_CHECKOUT_PORT 8634) $(port DEMO_MAILPIT_PORT 8635)" \
        "$(port DEMO_INSPECTOR_PORT 8636) $(port DEMO_INSPECTOR_SANDBOX_PORT 8637)"
}

check_docker() {
    command -v "$docker" >/dev/null 2>&1 || die "Docker is not installed (https://docs.docker.com/get-docker/)."
    "$docker" info >/dev/null 2>&1 || die "Docker is installed but not running, or this user may not use it."
    "$docker" compose version >/dev/null 2>&1 || die "Docker Compose v2 (\`docker compose\`) is missing; update Docker."
}

check_disk() { # the first build needs room for the images; later runs only a little
    local need=4 free dir
    [ -n "$("$docker" image ls -q "$DEMO_IMAGE_PREFIX-evo:$DEMO_IMAGE_TAG" 2>/dev/null)" ] && need=1
    for dir in "$root" "$("$docker" info --format '{{.DockerRootDir}}' 2>/dev/null || true)"; do
        if [ -z "$dir" ] || [ ! -d "$dir" ]; then continue; fi
        free="$(df -Pk "$dir" 2>/dev/null | awk 'NR==2 {print int($4 / 1048576)}')"
        [ -n "$free" ] || continue
        [ "$free" -ge "$need" ] || die "only $free GB free on the disk of $dir; the stand needs about $need GB more."
    done
}

check_ports() { # refuse to start when a port is taken by something that is not this stand
    local p owner
    for p in "$@"; do
        owner="$("$docker" ps --filter "publish=$p" --format '{{.Label "com.docker.compose.project"}} {{.Names}}' | head -n1)"
        if [ -n "$owner" ] && [ "${owner%% *}" != "$project" ]; then
            die "port $p is used by container ${owner#* }; set another port in .env (DEMO_*_PORT)."
        fi
        if [ -z "$owner" ] && (exec 3<>"/dev/tcp/127.0.0.1/$p") 2>/dev/null; then
            die "port $p is used by another program; set another port in .env (DEMO_*_PORT)."
        fi
    done
}

github_token() { # GITHUB_TOKEN, else the token of a signed-in gh; optional, only ever passed as the build secret
    if [ -z "${GITHUB_TOKEN:-}" ] && command -v gh >/dev/null 2>&1; then
        GITHUB_TOKEN="$(gh auth token 2>/dev/null || true)"
    fi
    export GITHUB_TOKEN="${GITHUB_TOKEN:-}"
}

seed() { compose run --rm --no-deps evo-seed php /demo/seed.php "$@"; }

failures=0
ok() { printf '  ok    %-30s %s\n' "$1" "$2"; }
bad() { printf '  FAIL  %-30s %s\n' "$1" "$2"; failures=$((failures + 1)); }

fetch() { # $1 URL, extra curl options after it -> body, then a last line with the HTTP code
    local url="$1"
    shift
    curl -sS -m 30 -w '\n%{http_code}' "$@" "$url" 2>&1 || true
}
code_of() { printf '%s' "${1##*$'\n'}"; }
slots_in() { { grep -o 'data-ad-slot=' <<<"$1" || true; } | wc -l | tr -d ' '; }
# The article text between the template's markers, the same for every reader of a free article.
body_of() { sed -n '/<!--article-body-->/,/<!--\/article-body-->/p' <<<"$1" | md5sum | cut -c1-12; }

check_url() { # $1 label, $2 URL, $3 text the page must contain, or "HTTP <code>"; extra curl options after that
    local label="$1" url="$2" expect="$3" page code
    shift 3
    page="$(fetch "$url" "$@")"
    code="$(code_of "$page")"
    if [[ "$expect" == "HTTP "* ]]; then
        if [ "$code" = "${expect#HTTP }" ]; then ok "$label" "$url (HTTP $code)"; else bad "$label" "$url (HTTP $code, expected $expect)"; fi
    elif [ "$code" = 200 ] && grep -qF -- "$expect" <<<"$page"; then
        ok "$label" "$url (HTTP $code)"
    else
        bad "$label" "$url (HTTP $code, expected \"$expect\")"
    fi
}

# Paths of the seeded pages the checks use (natural keys: aliases).
basics=/basics/light-and-exposure/
critiques=/critiques/a-street-portrait-at-dusk/
course=/courses/night-photography/
lesson=/courses/night-photography/long-exposures-after-dark/

verify_urls() {
    local site page
    site="$(site_url)"
    echo "== Stand URLs"
    check_url "home" "$site/" "Frame &amp; Light"
    check_url "section Basics" "$site/basics/" "Light and exposure"
    check_url "free article" "$site$basics" "article-body"
    check_url "course page (public)" "$site$course" "Included in Gold"
    check_url "pricing" "$site/pricing/" "No ads"
    check_url "sign in" "$site/login/" "password"
    check_url "Free sign-up form" "$site/register/" "password_confirmation"
    check_url "Google sign-in button" "$site/login/" "/asocialauth/google"
    page="$(curl -sS -m 30 -I "$site/asocialauth/google/?return=%2Faccount%2F" 2>&1 | tr -d '\r' | grep -iE '^(HTTP/|location:)' || true)"
    if grep -q ' 302' <<<"$page" && grep -qi '^location: https://accounts.google.com/o/oauth2/.*client_id=demo-client-id' <<<"$page"; then
        ok "Google sign-in" "302 to accounts.google.com (placeholder client id)"
    else
        bad "Google sign-in" "${page:-no answer}"
    fi
    check_url "manager" "$site/manager/" "Evolution"
    check_url "terminal (no password)" "$site/term/" "HTTP 401"
    check_url "terminal" "$site/term/" "ttyd" -u "term:$(cat "$secrets/term_password")"
    check_url "Mailpit" "http://localhost:$(port DEMO_MAILPIT_PORT 8635)/" "Mailpit"
    check_url "MCP Inspector" "http://localhost:$(port DEMO_INSPECTOR_PORT 8636)/?MCP_INSPECTOR_API_TOKEN=$(cat "$secrets/inspector_token")" "<div id=\"root\""
    check_url "eMCP (no token)" "$site/mcp/content" "HTTP 401" -X POST
    check_url "store" "$site/store/" "Golden hour"
    check_url "product page" "$site/store/pack-golden-hour/" "PACK-GOLDEN-HOUR"
    check_url "course for sale" "$site$course" "data-course-product=\"COURSE-NIGHT\""
    check_url "cart (uncached, CSRF token)" "$site/cart/" "csrf-token"
    check_url "Stripe Checkout mock" "http://localhost:$(port DEMO_STRIPE_CHECKOUT_PORT 8634)/health" "ok"
    check_url "Billing mock: subscriptions" "http://localhost:$(port DEMO_STRIPE_CHECKOUT_PORT 8634)/subscriptions" "Subscriptions"
    check_url "Billing mock: prices (EUR)" "http://localhost:$(port DEMO_STRIPE_CHECKOUT_PORT 8634)/v1/prices/price_gold_monthly" '"unit_amount":1490' \
        -H "Authorization: Bearer $(cat "$secrets/stripe_secret_key")"
}

expect_page() { # $1 label, $2 page (fetch output), $3 HTTP code, $4 ad slots, then +TEXT (must contain) or -TEXT (must not)
    local label="$1" page="$2" want_code="$3" want_slots="$4" code slots arg miss=""
    shift 4
    code="$(code_of "$page")"
    slots="$(slots_in "$page")"
    for arg in "$@"; do
        case "$arg" in
            +*) grep -qF -- "${arg#+}" <<<"$page" || miss="$miss; no \"${arg#+}\"" ;;
            -*) if grep -qF -- "${arg#-}" <<<"$page"; then miss="$miss; has \"${arg#-}\""; fi ;;
        esac
    done
    if [ "$code" = "$want_code" ] && [ "$slots" = "$want_slots" ] && [ -z "$miss" ]; then
        ok "$label" "HTTP $code, $slots ad slot(s)"
    else
        bad "$label" "HTTP $code, $slots ad slot(s)$miss; expected HTTP $want_code, $want_slots ad slot(s)"
    fi
}

sign_in() { # $1 cookie jar, $2 e-mail, $3 password: aSocialAuth's e-mail and password form, like a browser
    local jar="$1" site token account
    site="$(site_url)"
    rm -f "$jar"
    token="$(curl -sS -m 30 -c "$jar" -b "$jar" "$site/login/")"
    token="$(grep -o 'name="_token" value="[^"]*"' <<<"$token" | head -n1 | cut -d'"' -f4)"
    # The shell's /dev/null: a native Windows curl cannot open the path /dev/null itself.
    curl -sS -m 30 -c "$jar" -b "$jar" -X POST "$site/asocialauth/credentials/login" \
        --data-urlencode "_token=$token" --data-urlencode "login=$2" --data-urlencode "password=$3" -d return=/account/ >/dev/null
    account="$(curl -sS -m 30 -c "$jar" -b "$jar" "$site/account/")"
    grep -qF "Signed in as" <<<"$account"
}

# Sentences of the seeded texts: the first paragraph of the Critiques article is its teaser, the second and
# third must never reach a reader below Silver; the lesson's last paragraph only Gold.
teaser_text="The reader sent a portrait of a flower seller"
hidden_text="A red shop sign sits right next to her head"
hidden_end="Warming it by a few hundred kelvin"
lesson_text="Focus manually: autofocus hunts in the dark"

# What each reader must get, by level: the free article, the Critiques article, the Gold lesson.
expect_free_article() { expect_page "$1: free article" "$2" 200 "$3" "+article-body" "+Every photograph is a measured amount of light"; }
expect_teaser() { # $1 label, $2 page, $3 ad slots, $4 "visitor" when the upgrade block must offer to sign in
    expect_page "$1: Critiques, teaser" "$2" 200 "$3" "+$teaser_text" "+Upgrade to Silver" "-$hidden_text" "-$hidden_end" \
        "$([ "${4:-}" = visitor ] && echo "+Already a member? Sign in" || echo "-Already a member? Sign in")"
}
expect_full_article() { expect_page "$1: Critiques, full text" "$2" 200 "$3" "+$teaser_text" "+$hidden_text" "+$hidden_end" "-paywall-upsell"; }
expect_locked_lesson() { # $1 label, $2 page, $3 ad slots, more +/-TEXT: 401 and the Members only page with aPaywall's upgrade block
    local label="$1" page="$2" slots="$3"
    shift 3
    expect_page "$label: Gold lesson, 401" "$page" 401 "$slots" "+Members only" "+is for Gold members" "+Upgrade to Gold"         "+href=\"/pricing/\"" "-$lesson_text" "$@"
}
expect_open_lesson() { expect_page "$1: Gold lesson" "$2" 200 "$3" "+lesson-body" "+$lesson_text" "-paywall-upsell"; }

# A reader who bought the night course on her own (scenario 13) keeps its lessons: the lock checks follow that.
owns_night_course() { [ "$(seed has-group "$1" "Course: Night photography" 2>/dev/null | tail -n1 | tr -d '\r')" = 1 ]; }
expect_jana_lesson() { # label slots
    if owns_night_course jana.test@example.test; then
        expect_open_lesson "$1, owns the night course" "$(fetch "$site$lesson" -b "$jar")" "$2"
    else
        expect_locked_lesson "$1" "$(fetch "$site$lesson" -b "$jar")" "$2" "${@:3}"
    fi
}

verify_tiers() {
    local site jar who email password
    site="$(site_url)"
    echo "== Teaser, lock and ads by level (visitor requests carry no cookie)"
    expect_free_article "visitor" "$(fetch "$site$basics")" 3
    expect_teaser "visitor" "$(fetch "$site$critiques")" 3 visitor
    expect_locked_lesson "visitor" "$(fetch "$site$lesson")" 3 "+/login/?return=%2Fcourses%2Fnight-photography%2Flong-exposures-after-dark%2F"
    # A relative path: curl may be a native Windows build, which MSYS paths such as /tmp do not reach.
    mkdir -p "$root/tmp" && cd "$root"
    for who in jana silvia gustav; do
        email="$who.test@example.test"
        password="$(cat "$secrets/${who}_password")"
        jar="tmp/cookies-$project-$who.txt"
        if ! sign_in "$jar" "$email" "$password"; then
            bad "$who: sign in" "$email could not sign in"
            continue
        fi
        case "$who" in
            jana)
                expect_free_article "jana (Free)" "$(fetch "$site$basics" -b "$jar")" 3
                expect_teaser "jana (Free)" "$(fetch "$site$critiques" -b "$jar")" 3
                expect_jana_lesson "jana (Free)" 3 "-Already a member? Sign in"
                ;;
            silvia)
                expect_free_article "silvia (Silver)" "$(fetch "$site$basics" -b "$jar")" 0
                expect_full_article "silvia (Silver)" "$(fetch "$site$critiques" -b "$jar")" 0
                expect_locked_lesson "silvia (Silver)" "$(fetch "$site$lesson" -b "$jar")" 0
                ;;
            gustav)
                expect_free_article "gustav (Gold)" "$(fetch "$site$basics" -b "$jar")" 0
                expect_full_article "gustav (Gold)" "$(fetch "$site$critiques" -b "$jar")" 0
                expect_open_lesson "gustav (Gold)" "$(fetch "$site$lesson" -b "$jar")" 0
                ;;
        esac
    done
}

verify_level_change() { # bin/demo.sh tier on a signed-in reader: the same session sees the new level on its next request
    local site jar email=jana.test@example.test before after
    site="$(site_url)"
    jar="tmp/cookies-$project-jana.txt"
    echo "== A level change counts on the next request of the same session (Jana, no new sign-in)"
    if [ ! -s "$jar" ]; then
        bad "jana: session" "no signed-in cookie jar"
        return
    fi
    # Jana gets back the level she has now, whatever happens below.
    before="$(seed level "$email" 2>/dev/null | tail -n1 | tr -d '\r')"
    if ! [[ "$before" =~ ^[a-z][a-z0-9_-]*$ ]]; then
        bad "jana: level before" "cannot read it (${before:-nothing}); the level change is not tried"
        return
    fi
    # shellcheck disable=SC2064 # expanded now: $email and $before are local
    trap "seed tier $email $before >/dev/null 2>&1 || true" EXIT
    seed tier "$email" silver >/dev/null 2>&1 || bad "tier $email silver" "the seed refused"
    expect_full_article "jana, now Silver" "$(fetch "$site$critiques" -b "$jar")" 0
    expect_jana_lesson "jana, now Silver" 0
    seed tier "$email" gold >/dev/null 2>&1 || bad "tier $email gold" "the seed refused"
    expect_open_lesson "jana, now Gold" "$(fetch "$site$lesson" -b "$jar")" 0
    seed tier "$email" free >/dev/null 2>&1 || bad "tier $email free" "the seed refused"
    expect_teaser "jana, Free again" "$(fetch "$site$critiques" -b "$jar")" 3
    expect_jana_lesson "jana, Free again" 3
    if [ "$before" != free ]; then
        seed tier "$email" "$before" >/dev/null 2>&1 || bad "tier $email $before" "Jana's level could not be restored"
    fi
    trap - EXIT
    after="$(seed level "$email" 2>/dev/null | tail -n1 | tr -d '\r')"
    if [ "$after" = "$before" ]; then ok "jana: level restored" "$before"; else bad "jana: level restored" "$after, expected $before"; fi
}

# A page without what depends on the reader: aPaywall's ad slots and the header's account links.
without_reader() { perl -0pe 's#<aside class="paywall-ad.*?</aside>##gs; s#(<div class="masthead__tools">).*?(</div>)#$1$2#s' <<<"$1"; }
# awk reads to the end: sed '/^$/q' quit early, and under pipefail tr's broken pipe failed verify at random.
headers_of() { curl -sS -m 30 -i "$@" 2>&1 | tr -d '\r' | awk '!done { print } /^$/ { done = 1 }'; }

verify_cache() { # the free article is cacheable: the cached page must not hand one reader's variant to another
    local site jar a g b ga gb id files headers
    site="$(site_url)"
    jar="tmp/cookies-$project-gustav.txt"
    echo "== Page cache: one free article, visitor -> Gold -> visitor, then Gold first after a cache clear"
    seed clear-cache >/dev/null 2>&1
    a="$(fetch "$site$basics")"
    g="$(fetch "$site$basics" -b "$jar")"
    b="$(fetch "$site$basics")"
    # The core's page cache files of the article: core/storage/bootstrap/docid_<id>_<hash>.pageCache.php. With
    # cache_type = 2, aPaywall puts the sign-in state, level and document groups into the hash: one file per variant.
    id="$(seed page-id "$basics" 2>/dev/null | tail -n1 | tr -d '\r')"
    files="$(compose exec -T evo sh -c "ls core/storage/bootstrap/ | grep -E '^docid_${id}[._]' || true" | tr -d '\r')"
    if [ -n "$files" ]; then ok "page served from the cache" "$(wc -l <<<"$files" | tr -d ' ') file(s): $(tr '\n' ' ' <<<"$files")"
    else bad "page served from the cache" "no page cache file for $basics (#$id)"; fi
    if [ "$(slots_in "$a")/$(slots_in "$g")/$(slots_in "$b")" = 3/0/3 ] && [ "$(body_of "$a")" = "$(body_of "$g")" ] && [ "$(body_of "$a")" = "$(body_of "$b")" ]; then
        ok "visitor, Gold, visitor" "3/0/3 ad slots, same article text ($(body_of "$a"))"
    else
        bad "visitor, Gold, visitor" "$(slots_in "$a")/$(slots_in "$g")/$(slots_in "$b") ad slots, text $(body_of "$a")/$(body_of "$g")/$(body_of "$b")"
    fi
    if [ "$a" = "$b" ]; then ok "visitor before and after Gold" "identical responses"; else bad "visitor before and after Gold" "the responses differ"; fi
    if [ "$(without_reader "$a" | md5sum)" = "$(without_reader "$g" | md5sum)" ] && ! grep -q 'paywall-ad' <<<"$g"; then
        ok "visitor and Gold differ only so" "the 3 ad slots and the header's account links; no ad markup for Gold"
    else
        bad "visitor and Gold differ only so" "more than the ad slots and the account links differ"
    fi
    headers="$(headers_of "$site$basics")"
    if grep -qi '^cache-control: private' <<<"$headers" && grep -qi '^vary: .*cookie' <<<"$headers"; then
        ok "headers" "$(grep -i '^cache-control:' <<<"$headers" | head -n1); $(grep -i '^vary:' <<<"$headers" | head -n1)"
    else
        bad "headers" "expected Cache-Control: private and Vary: Cookie; got $(grep -iE '^(cache-control|vary):' <<<"$headers" | tr '\n' ' ')"
    fi
    seed clear-cache >/dev/null
    ga="$(fetch "$site$basics" -b "$jar")"
    gb="$(fetch "$site$basics")"
    if [ "$(slots_in "$ga")/$(slots_in "$gb")" = 0/3 ] && ! grep -qiE 'gustav|Signed in|_token' <<<"$gb"; then
        ok "Gold primes, then visitor" "0/3 ad slots; no name, sign-in state or token in the visitor's page"
    else
        bad "Gold primes, then visitor" "$(slots_in "$ga")/$(slots_in "$gb") ad slots, or Gold's name or a token leaked"
    fi
}

verify_hosts() { # no src or href to another host; the Google button is the site's own /asocialauth/google
    local site path hits
    site="$(site_url)"
    echo "== No requests to other hosts"
    for path in / /basics/ "$basics" "$critiques" "$course" "$lesson" /pricing/ /login/ /register/; do
        hits="$(curl -sS -m 30 "$site$path" | grep -oiE '(src|href|action)="(https?:)?//[^"]*"' | grep -viE '="(https?:)?//localhost(:[0-9]+)?/' || true)"
        if [ -z "$hits" ]; then ok "$path" "only the site's own URLs"; else bad "$path" "$(tr '\n' ' ' <<<"$hits")"; fi
    done
}

verify_inspector() { # the MCP Inspector, as the AI client, lists the tools each token may use
    local who tools names
    echo "== MCP Inspector (CLI mode of the same Inspector, servers from its catalogue)"
    for who in manager admin; do
        tools="$(compose exec -T inspector mcp-inspector --cli --server "evo-saas-$who" --method tools/list 2>&1 || true)"
        names="$(grep -o '"name": *"evo\.[^"]*"' <<<"$tools" | cut -d'"' -f4 | tr '\n' ' ')"
        if [ -n "$names" ]; then ok "$who token" "$names"; else bad "$who token" "no evo.* tool: ${tools:0:300}"; fi
    done
}

verify() {
    failures=0
    verify_urls
    verify_tiers
    verify_level_change
    verify_cache
    verify_hosts
    verify_inspector
    echo "== Seed state"
    seed verify || failures=$((failures + 1))
    [ "$failures" -eq 0 ] || { echo "$failures check(s) failed" >&2; exit 1; }
    echo "All checks passed."
}

credentials() {
    local site
    site="$(site_url)"
    echo "Site           $site/"
    echo "  Free         jana.test@example.test / $(cat "$secrets/jana_password")"
    echo "  Silver       silvia.test@example.test / $(cat "$secrets/silvia_password")"
    echo "  Gold         gustav.test@example.test / $(cat "$secrets/gustav_password")"
    echo "EVO manager    $site/manager/"
    echo "  admin        admin / $(cat "$secrets/evo_admin_password")"
    echo "  manager      manager / $(cat "$secrets/manager_password")   (role Membership manager: content, readers and their groups)"
    echo "Terminal       $site/term/   term / $(cat "$secrets/term_password")"
    echo "Store          $site/store/   (demo readers pay test orders on the Stripe Checkout mock, card 4242)"
    echo "Stripe mock    http://localhost:$(port DEMO_STRIPE_CHECKOUT_PORT 8634)/"
    echo "  Billing      http://localhost:$(port DEMO_STRIPE_CHECKOUT_PORT 8634)/subscriptions   (subscriptions and their clock; bin/demo.sh billing)"
    echo "Mailpit        http://localhost:$(port DEMO_MAILPIT_PORT 8635)/"
    echo "MCP Inspector  http://localhost:$(port DEMO_INSPECTOR_PORT 8636)/?MCP_INSPECTOR_API_TOKEN=$(cat "$secrets/inspector_token")"
    echo "eMCP endpoint  $site/mcp/content   (Authorization: Bearer <token>)"
    seed tokens | sed 's/^/  token /'
}

up() {
    check_docker
    check_disk
    make_secrets
    # shellcheck disable=SC2046
    check_ports $(stand_ports)
    if [ "$PACKAGES" = github ]; then github_token; fi
    compose build evo stripe-checkout inspector
    compose up -d --no-build --wait --wait-timeout 900
    seed seed
    verify
    echo
    echo "== The stand is ready (compose project $project)"
    credentials
}

host_path() { # a directory as the docker client sees it (Git Bash: a Windows drive path)
    (cd "$1" && { pwd -W 2>/dev/null || pwd; })
}

case "${1:-help}" in
    up)
        up
        ;;
    reset)
        compose down -v
        remove_secrets
        up
        ;;
    seed)
        seed seed
        ;;
    verify)
        verify
        ;;
    e2e)
        seed e2e
        ;;
    billing)
        seed billing
        ;;
    subscribe)
        seed subscribe "${2:-price_silver_monthly}"
        ;;
    clock)
        [ $# -eq 3 ] || die "usage: bin/demo.sh clock SUB advance_paid|advance_fail|retry_paid|retry_fail|cancel_at_period_end|keep|resend|replay"
        seed clock "$2" "$3"
        ;;
    credentials)
        credentials
        ;;
    tier)
        [ $# -eq 3 ] || die "usage: bin/demo.sh tier EMAIL free|silver|gold"
        seed tier "$2" "$3"
        ;;
    order | status | refund)
        seed "$@"
        ;;
    pin)
        github_token
        "$docker" run --rm -e GITHUB_TOKEN -v "$(host_path "$root/docker/evo"):/w" -w /w php:8.4-cli-alpine \
            php sources.php pin sources.lock
        ;;
    down)
        compose down
        ;;
    destroy)
        compose down -v
        remove_secrets
        ;;
    compose)
        shift
        compose "$@"
        ;;
    help | -h | --help)
        sed -n '2,37p' "$0" | sed 's/^# \{0,1\}//'
        ;;
    *)
        echo "Unknown command $1; see bin/demo.sh help" >&2
        exit 2
        ;;
esac
