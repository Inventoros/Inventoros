#!/bin/sh
# Runs scripts/install.sh end to end inside an official bash image, with a stub
# `docker` so no daemon or image is needed. Bash 3.2 (what macOS ships) is the
# oldest version the installer supports.
#
#   docker run --rm -e EXPECT_BASH=3.2 -v "$PWD:/src:ro" bash:3.2 sh /src/tests/installer/smoke.sh
#
# Exits non-zero on the first failed expectation.
set -eu

apk add --no-cache -q curl openssl coreutils >/dev/null

bash --version | head -n1
expect="${EXPECT_BASH:-3.2}"
actual="$(bash -c 'echo ${BASH_VERSINFO[0]}.${BASH_VERSINFO[1]}')"
[ "$actual" = "$expect" ] || { echo "expected Bash $expect, got $actual"; exit 1; }

stub=/tmp/stub-bin
mkdir -p "$stub"
cat > "$stub/docker" <<'EOF'
#!/bin/sh
echo "$* image=${INVENTOROS_IMAGE:-}" >> /tmp/docker-calls
case "$1" in
    info) exit 0 ;;
    version) echo 29.0.0 ;;
    image) [ ! -f /tmp/pull-fails ] || exit 1 ;;
    inspect) case "$3" in *Health*) echo healthy ;; *) echo running ;; esac ;;
    compose)
        shift
        case "$1" in
            version) if [ "${2:-}" = --short ]; then echo 2.30.0; else echo "Docker Compose version v2.30.0"; fi ;;
            ps)
                if [ "${2:-}" = -q ]; then echo stubcontainer; fi
                if [ "${2:-}" = --status ] && [ -f /tmp/stack-running ]; then printf 'app\ndb\nscheduler\nworker\n'; fi ;;
            exec)
                case "$*" in
                    *pg_dump*) [ ! -f /tmp/dump-fails ] || exit 1; echo stub-dump ;;
                    *pg_restore*) grep -q stub-dump ;;
                esac ;;
            pull|-f) [ ! -f /tmp/pull-fails ] || exit 1 ;;
            *) exit 0 ;;
        esac ;;
esac
EOF
chmod +x "$stub/docker"
export PATH="$stub:$PATH"
export INVENTOROS_SOURCE_DIR=/src INVENTOROS_SKIP_PULL=true INVENTOROS_HEALTH_TIMEOUT=30

fail() { echo "FAIL: $*"; exit 1; }

# Argument validation
bash /src/scripts/install.sh --help | grep -q "Usage: sudo bash install.sh" || fail "--help"
if bash /src/scripts/install.sh --port 99999 2>/tmp/err; then fail "bad --port accepted"; fi
grep -q -- "--port must be a number" /tmp/err || fail "bad --port message"

# Fresh install
out="$(bash /src/scripts/install.sh --version 2.4.0 --dir /tmp/inv --port 8090 --yes 2>&1)" || { echo "$out"; fail "fresh install"; }
echo "$out" | grep -q "Inventoros 2.4.0 is ready" || { echo "$out"; fail "fresh install did not finish"; }
grep -q '^APP_KEY=base64:' /tmp/inv/.env || fail "APP_KEY not generated"
grep -q '^DB_PASSWORD=' /tmp/inv/.env || fail "DB_PASSWORD not generated"
grep -Eq '^INVENTOROS_SETUP_TOKEN=[0-9a-f]{48}$' /tmp/inv/.env || fail "setup token not generated"
echo "$out" | grep -q "sudo grep INVENTOROS_SETUP_TOKEN /tmp/inv/.env" || { echo "$out"; fail "setup token instructions"; }
if echo "$out" | grep -q "$(grep '^INVENTOROS_SETUP_TOKEN=' /tmp/inv/.env | cut -d= -f2)"; then fail "setup token printed"; fi
grep -q '^APP_PORT=8090$' /tmp/inv/.env || fail "APP_PORT not set"
grep -q '^INVENTOROS_IMAGE=ghcr.io/inventoros/inventoros:2.4.0$' /tmp/inv/.env || fail "image not pinned"
key="$(grep '^APP_KEY=' /tmp/inv/.env)"
setup_token="$(grep '^INVENTOROS_SETUP_TOKEN=' /tmp/inv/.env)"

[ ! -d /tmp/inv/backups ] || fail "fresh install made a backup"
touch /tmp/stack-running

# Re-running the same version does not stop the app or make a backup
: > /tmp/docker-calls
bash /src/scripts/install.sh --version 2.4.0 --dir /tmp/inv --yes >/dev/null 2>&1 || fail "re-run"
[ ! -d /tmp/inv/backups ] || fail "same-version re-run made a backup"
if grep -q '^compose stop' /tmp/docker-calls; then fail "same-version re-run stopped the app"; fi

# A release that cannot be downloaded changes nothing
echo "# installed" >> /tmp/inv/docker-compose.prod.yml
touch /tmp/pull-fails
: > /tmp/docker-calls
if INVENTOROS_SKIP_PULL=false bash /src/scripts/install.sh --version 2.5.0 --dir /tmp/inv --yes >/dev/null 2>&1; then fail "failed download accepted"; fi
rm /tmp/pull-fails
grep -q 'image=ghcr.io/inventoros/inventoros:2.5.0$' /tmp/docker-calls || fail "did not try to pull the new image"
if grep -q '^compose stop' /tmp/docker-calls; then fail "failed download stopped the app"; fi
grep -q ':2.4.0$' /tmp/inv/.env || fail "failed download changed the version"
grep -q '^# installed$' /tmp/inv/docker-compose.prod.yml || fail "failed download changed the Compose file"

# A failed backup stops the upgrade and starts the old version again
touch /tmp/dump-fails
: > /tmp/docker-calls
if bash /src/scripts/install.sh --version 2.5.0 --dir /tmp/inv --yes >/tmp/out 2>&1; then fail "failed backup accepted"; fi
rm /tmp/dump-fails
grep -q "backup failed, so nothing was upgraded" /tmp/out || { cat /tmp/out; fail "failed backup message"; }
grep -q '^compose start app worker scheduler' /tmp/docker-calls || fail "failed backup did not start the app again"
grep -q ':2.4.0$' /tmp/inv/.env || fail "failed backup changed the version"
grep -q '^# installed$' /tmp/inv/docker-compose.prod.yml || fail "failed backup changed the Compose file"
[ -z "$(find /tmp/inv/backups -name database.dump)" ] || fail "failed backup left a dump behind"
rm -r /tmp/inv/backups

# Re-run upgrades, backs up first and keeps secrets
: > /tmp/docker-calls
bash /src/scripts/install.sh --version 2.5.0 --dir /tmp/inv --yes >/dev/null 2>&1 || fail "upgrade"
[ "$(grep '^APP_KEY=' /tmp/inv/.env)" = "$key" ] || fail "APP_KEY changed on re-run"
[ "$(grep '^INVENTOROS_SETUP_TOKEN=' /tmp/inv/.env)" = "$setup_token" ] || fail "setup token changed on re-run"
grep -q ':2.5.0$' /tmp/inv/.env || fail "upgrade did not pin 2.5.0"
backup="$(find /tmp/inv/backups -mindepth 1 -maxdepth 1 -name '*-from-2.4.0')"
[ -n "$backup" ] || fail "upgrade made no backup"
grep -q stub-dump "$backup/database.dump" || fail "backup has no database dump"
grep -q ':2.4.0$' "$backup/.env" || fail "backup .env does not name the old version"
grep -q '^# installed$' "$backup/docker-compose.prod.yml" || fail "backup has no old Compose file"
[ "$(stat -c %a "$backup")" = 700 ] || fail "backup directory is not private"
[ "$(stat -c %a "$backup/database.dump")" = 600 ] || fail "dump is not private"
order="$(grep -oE '^compose (stop|exec -T db sh -c exec pg_dump|up -d --remove)' /tmp/docker-calls | cut -d' ' -f2 | tr '\n' ' ')"
[ "$order" = "stop exec up " ] || fail "expected stop, dump, up; got: $order"

# An upgrade of an instance installed without a setup token does not add one
sed -i '/^INVENTOROS_SETUP_TOKEN=/d' /tmp/inv/.env
out="$(bash /src/scripts/install.sh --version 2.5.0 --dir /tmp/inv --yes 2>&1)" || { echo "$out"; fail "upgrade without token"; }
if grep -q '^INVENTOROS_SETUP_TOKEN=' /tmp/inv/.env; then fail "upgrade generated a setup token"; fi
if echo "$out" | grep -q "setup token"; then echo "$out"; fail "upgrade mentioned the setup token"; fi

# --no-backup upgrades without one
bash /src/scripts/install.sh --version 2.6.0 --dir /tmp/inv --yes --no-backup >/dev/null 2>&1 || fail "upgrade with --no-backup"
[ "$(find /tmp/inv/backups -name database.dump | wc -l)" -eq 1 ] || fail "--no-backup made a backup"

# Downgrade is refused
if bash /src/scripts/install.sh --version 2.4.0 --dir /tmp/inv --yes >/dev/null 2>&1; then fail "downgrade accepted"; fi

# A new major version needs --allow-major, whether it is asked for or is the latest
: > /tmp/docker-calls
if bash /src/scripts/install.sh --version 3.0.0 --dir /tmp/inv --yes >/tmp/out 2>&1; then fail "major jump accepted"; fi
grep -q -- "--allow-major" /tmp/out || { cat /tmp/out; fail "major jump message"; }
grep -q ':2.6.0$' /tmp/inv/.env || fail "refused major jump changed the version"
if grep -q '^compose stop' /tmp/docker-calls; then fail "refused major jump stopped the app"; fi
mkdir -p /tmp/latest-stub
cat > /tmp/latest-stub/curl <<'EOF'
#!/bin/sh
echo '{"tag_name": "v3.0.0"}'
EOF
chmod +x /tmp/latest-stub/curl
if PATH="/tmp/latest-stub:$PATH" bash /src/scripts/install.sh --dir /tmp/inv --yes >/tmp/out 2>&1; then fail "re-run moved to a new major version"; fi
grep -q -- "--allow-major" /tmp/out || { cat /tmp/out; fail "latest major jump message"; }
grep -q ':2.6.0$' /tmp/inv/.env || fail "refused latest major jump changed the version"
PATH="/tmp/latest-stub:$PATH" bash /src/scripts/install.sh --dir /tmp/inv --yes --allow-major >/tmp/out 2>&1 || { cat /tmp/out; fail "--allow-major"; }
grep -q ':3.0.0$' /tmp/inv/.env || fail "--allow-major did not upgrade"
[ -n "$(find /tmp/inv/backups -mindepth 1 -maxdepth 1 -name '*-from-2.6.0')" ] || fail "major upgrade made no backup"

echo "Installer works under Bash $actual"
