#!/usr/bin/env bash
# Secrets are per compose project: a second stand's destroy or reset leaves the first stand's secrets
# alone, and the other way round. Runs bin/demo.sh in a temporary copy against a stub docker, so no
# container, volume or network is touched.
#
#   bin/tests/demo-secrets-test.sh [path/to/demo.sh]
set -euo pipefail

repo="$(cd "$(dirname "$0")/../.." && pwd)"
script="${1:-$repo/bin/demo.sh}"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

mkdir -p "$work/stand/bin" "$work/stub"
cp "$script" "$work/stand/bin/demo.sh"
cp "$repo/.env.example" "$work/stand/.env.example"
stand="$work/stand"
log="$work/docker.log"

# Logs every call; `volume ls` lists the volumes named in STUB_VOLUMES; everything else succeeds silently.
cat > "$work/stub/docker" <<'EOF'
#!/usr/bin/env bash
printf '%s|%s\n' "${DEMO_SECRETS_DIR:-}" "$*" >> "$STUB_LOG"
if [ "${1:-}" = volume ] && [ "${2:-}" = ls ]; then
    for v in ${STUB_VOLUMES:-}; do echo "$v"; done
fi
exit 0
EOF
chmod +x "$work/stub/docker"

failures=0
check() { # $1 label, then a command that must succeed
    local label="$1"
    shift
    if "$@"; then echo "  ok    $label"; else echo "  FAIL  $label"; failures=$((failures + 1)); fi
}

demo() { # $1 compose project ("" = none set), then the bin/demo.sh arguments
    local project="$1"
    shift
    env -u DEMO_SECRETS_DIR -u DEMO_IMAGES -u COMPOSE_PROJECT_NAME ${project:+COMPOSE_PROJECT_NAME=$project} \
        PATH="$work/stub:$PATH" DOCKER="$work/stub/docker" STUB_LOG="$log" PACKAGES=packagist \
        DEMO_SITE_PORT=1 DEMO_STRIPE_CHECKOUT_PORT=1 DEMO_MAILPIT_PORT=1 DEMO_INSPECTOR_PORT=1 DEMO_INSPECTOR_SANDBOX_PORT=1 bash "$stand/bin/demo.sh" "$@"
}
refused() { ! demo "$@" >/dev/null 2>&1; }
# up writes the secrets, then stops at verify: nothing answers on the stub's ports.
up() { demo "$1" up >/dev/null 2>&1 || true; }

same() { cmp -s "$1" "$2"; }
differ() { ! cmp -s "$1" "$2"; }
absent() { [ ! -e "$1" ]; }
logged() { grep -qF -- "$1" "$log"; }

# Every file compose.yaml mounts as a secret, e.g. evo_db_password.
mapfile -t names < <(grep -oE 'file: \$\{DEMO_SECRETS_DIR:-\./secrets\}/[a-z_]+' "$repo/compose.yaml" | sed 's#.*/##')
none_of() { # $1 directory: holds none of the secret files
    local n
    for n in "${names[@]}"; do [ ! -e "$1/$n" ] || return 1; done
}
all_of() {
    local n
    for n in "${names[@]}"; do [ -s "$1/$n" ] || return 1; done
}

echo "== per-project secrets"
check "compose.yaml mounts its secrets from DEMO_SECRETS_DIR" [ "${#names[@]}" -ge 9 ]

up ""
check "the stub docker was used" logged "|compose -p evo-saas-demo -f compose.yaml"
check "default project: secrets/ (as before)" all_of "$stand/secrets"
check "default project: compose reads ./secrets" logged "./secrets|compose -p evo-saas-demo"
cp "$stand/secrets/evo_db_password" "$work/default-db"

up demo-b
check "second project: secrets/projects/demo-b" all_of "$stand/secrets/projects/demo-b"
check "second project: compose reads its own folder" logged "./secrets/projects/demo-b|compose -p demo-b"
check "second project: its own passwords" differ "$stand/secrets/evo_db_password" "$stand/secrets/projects/demo-b/evo_db_password"
check "credentials of the second project are its own" \
    grep -qF "$(cat "$stand/secrets/projects/demo-b/silvia_password")" <(demo demo-b credentials)

demo demo-b destroy >/dev/null
check "second project's destroy keeps the default's secrets" same "$work/default-db" "$stand/secrets/evo_db_password"
check "second project's destroy removes its own" absent "$stand/secrets/projects/demo-b"

up demo-b
cp "$stand/secrets/projects/demo-b/evo_db_password" "$work/b-db"
demo "" destroy >/dev/null
check "default destroy removes the default's secrets" none_of "$stand/secrets"
check "default destroy keeps the second project's secrets" same "$work/b-db" "$stand/secrets/projects/demo-b/evo_db_password"

up ""
cp "$stand/secrets/evo_db_password" "$work/default-db"
# reset = destroy + up; up stops at verify, after the new secrets.
demo demo-b reset >/dev/null 2>&1 || true
check "second project's reset keeps the default's secrets" same "$work/default-db" "$stand/secrets/evo_db_password"
check "second project's reset makes new secrets of its own" all_of "$stand/secrets/projects/demo-b"
check "  (not the old ones)" differ "$work/b-db" "$stand/secrets/projects/demo-b/evo_db_password"

echo "== project names"
check "a name with a path in it is refused" refused "../x" destroy
check "and removes nothing" same "$work/default-db" "$stand/secrets/evo_db_password"

[ "$failures" -eq 0 ] || { echo "$failures check(s) failed" >&2; exit 1; }
echo "all checks passed"
