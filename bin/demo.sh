#!/usr/bin/env bash
# evo-saas-demo stand control.
#
#   bin/demo.sh up          checks, .env, secrets, build, start, seed, verify, then print every URL
#                           and sign-in; run it again at any time (idempotent)
#   bin/demo.sh reset       destroy, then up: the stand from scratch (built images are kept)
#   bin/demo.sh seed        run the seed again (idempotent)
#   bin/demo.sh verify      every stand URL, the paywall and the ads per tier, the page cache, no
#                           external hosts, the MCP tools of both tokens
#   bin/demo.sh credentials print the stand-local sign-ins and tokens
#   bin/demo.sh pin         move docker/evo/sources.lock to the current head of every package
#   bin/demo.sh down        stop the stand (volumes and secrets stay)
#   bin/demo.sh destroy     stop it and delete its volumes, secrets and seed state
#
# Scenario commands (docs/scenarios/):
#   bin/demo.sh tier EMAIL free|silver|gold   give a reader a tier (the seed sets the EVO groups)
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

package_vars=(ALATTEX_SRC ASOCIALAUTH_SRC EMCP_SRC)

case "$PACKAGES" in
    github)
        # Everything comes from docker/evo/sources.lock: no local tree is read.
        for v in EVO_SRC "${package_vars[@]}"; do export "$v=docker/evo/no-package"; done
        ;;
    packagist)
        for v in "${package_vars[@]}"; do export "$v=docker/evo/no-package"; done
        ;;
    local) ;;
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

secret_names=(evo_db_password evo_db_root_password evo_admin_password manager_password jana_password silvia_password
    gustav_password term_password inspector_token)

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

stand_ports() { # 8632-8634 and 8638 are reserved for later slices (.env.example) and not checked yet
    echo "$(port DEMO_SITE_PORT 8631) $(port DEMO_MAILPIT_PORT 8635) $(port DEMO_INSPECTOR_PORT 8636)" \
        "$(port DEMO_INSPECTOR_SANDBOX_PORT 8637)"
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
}

expect_page() { # $1 label, $2 page (fetch output), $3 HTTP code, $4 ad slots, $5 text the page must contain
    local code slots
    code="$(code_of "$2")"
    slots="$(slots_in "$2")"
    if [ "$code" = "$3" ] && [ "$slots" = "$4" ] && grep -qF -- "$5" <<<"$2"; then
        ok "$1" "HTTP $code, $slots ad slot(s)"
    else
        bad "$1" "HTTP $code, $slots ad slot(s); expected HTTP $3, $4 ad slot(s) and \"$5\""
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

verify_tiers() {
    local site jar who email password
    site="$(site_url)"
    echo "== Paywall and ads by tier (visitor requests carry no cookie)"
    expect_page "visitor: free article" "$(fetch "$site$basics")" 200 3 "article-body"
    expect_page "visitor: Critiques article" "$(fetch "$site$critiques")" 401 3 "Members only"
    expect_page "visitor: Gold lesson" "$(fetch "$site$lesson")" 401 3 "Members only"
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
                expect_page "jana (Free): free article" "$(fetch "$site$basics" -b "$jar")" 200 3 "article-body"
                expect_page "jana (Free): Critiques" "$(fetch "$site$critiques" -b "$jar")" 401 3 "Members only"
                ;;
            silvia)
                expect_page "silvia (Silver): free article" "$(fetch "$site$basics" -b "$jar")" 200 0 "article-body"
                expect_page "silvia (Silver): Critiques" "$(fetch "$site$critiques" -b "$jar")" 200 0 "article-body"
                expect_page "silvia (Silver): Gold lesson" "$(fetch "$site$lesson" -b "$jar")" 401 0 "Members only"
                ;;
            gustav)
                expect_page "gustav (Gold): free article" "$(fetch "$site$basics" -b "$jar")" 200 0 "article-body"
                expect_page "gustav (Gold): Critiques" "$(fetch "$site$critiques" -b "$jar")" 200 0 "article-body"
                expect_page "gustav (Gold): Gold lesson" "$(fetch "$site$lesson" -b "$jar")" 200 0 "lesson-body"
                ;;
        esac
    done
}

verify_cache() { # the free article is cacheable: the cached page must not hand one reader's variant to another
    local site jar a g b ga gb id file
    site="$(site_url)"
    jar="tmp/cookies-$project-gustav.txt"
    echo "== Page cache: one free article, visitor -> Gold -> visitor, then Gold first after a cache clear"
    seed clear-cache >/dev/null 2>&1
    a="$(fetch "$site$basics")"
    g="$(fetch "$site$basics" -b "$jar")"
    b="$(fetch "$site$basics")"
    # The core's page cache file of the article: core/storage/bootstrap/docid_<id>[_<hash of the query>].pageCache.php
    id="$(seed page-id "$basics" 2>/dev/null | tail -n1 | tr -d '\r')"
    file="$(compose exec -T evo sh -c "ls core/storage/bootstrap/ | grep -E '^docid_${id}[._]' || true" | tr -d '\r' | head -n1)"
    if [ -n "$file" ]; then ok "page served from the cache" "$file"; else bad "page served from the cache" "no page cache file for $basics (#$id)"; fi
    if [ "$(slots_in "$a")/$(slots_in "$g")/$(slots_in "$b")" = 3/0/3 ] && [ "$(body_of "$a")" = "$(body_of "$g")" ] && [ "$(body_of "$a")" = "$(body_of "$b")" ]; then
        ok "visitor, Gold, visitor" "3/0/3 ad slots, same article text ($(body_of "$a"))"
    else
        bad "visitor, Gold, visitor" "$(slots_in "$a")/$(slots_in "$g")/$(slots_in "$b") ad slots, text $(body_of "$a")/$(body_of "$g")/$(body_of "$b")"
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
    compose build evo inspector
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
    credentials)
        credentials
        ;;
    tier)
        [ $# -eq 3 ] || die "usage: bin/demo.sh tier EMAIL free|silver|gold"
        seed tier "$2" "$3"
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
        sed -n '2,22p' "$0" | sed 's/^# \{0,1\}//'
        ;;
    *)
        echo "Unknown command $1; see bin/demo.sh help" >&2
        exit 2
        ;;
esac
