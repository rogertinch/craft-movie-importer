#!/usr/bin/env bash
# One local session per run. Never use a project database or queue.
set -euo pipefail
umask 077
cd "$(dirname "$0")/../.."
case "${1:-}" in
    '') mode=--editorial ;;
    --rehearse) mode=--rehearse ;;
    *) echo 'Usage: bash tests/pilot/start-editorial.sh [--rehearse]' >&2; exit 2 ;;
esac
if [[ -z "${1:-}" && ! -t 0 ]]; then
    echo 'Start a facilitated session in an interactive terminal.' >&2
    exit 2
fi
for tool in initdb pg_ctl createdb php node; do
    command -v "$tool" >/dev/null || { echo "Missing $tool" >&2; exit 1; }
done
if [[ ! -e vendor/craftcms/plugins.php || ! -d node_modules/playwright ]]; then
    echo 'Install the test dependencies with composer install and npm ci first.' >&2
    exit 1
fi

if [[ -z "${MITEST_BROWSER_CHANNEL:-}" && -d "/Applications/Google Chrome.app" ]]; then
    export MITEST_BROWSER_CHANNEL=chrome
fi

session=$(mktemp -d /tmp/mi-editor.XXXXXXXX)
echo "Private session files: $session"
# Craft reads path and database overrides before it installs the fixture.
isolated=(env -i LC_ALL=C "PATH=$PATH" "HOME=$HOME" "TMPDIR=${TMPDIR:-/tmp}"
    MITEST_DB_DRIVER=pgsql "MITEST_DB_SERVER=$session" MITEST_DB_PORT=5432
    MITEST_DB_USER=editorial MITEST_DB_PASSWORD= MITEST_DB_TABLE_PREFIX=mi_
    MITEST_DB_DATABASE=mitest_editorial MITEST_DISPOSABLE_DATABASE=mitest_editorial
    "MITEST_CRAFT_BASE_PATH=$session/site" "MITEST_VENDOR_PATH=$PWD/vendor")
for name in DISPLAY XAUTHORITY WAYLAND_DISPLAY XDG_RUNTIME_DIR DBUS_SESSION_BUS_ADDRESS PLAYWRIGHT_BROWSERS_PATH MITEST_BROWSER_CHANNEL; do
    if [[ -n "${!name:-}" ]]; then
        isolated+=("$name=${!name}")
    fi
done

"${isolated[@]}" initdb -D "$session/pg" -U editorial -A trust --locale=C -E UTF8 > "$session/init.log"
"${isolated[@]}" pg_ctl -D "$session/pg" -l "$session/pg.log" -o "-k $session -p 5432 -c listen_addresses=''" -w start
trap '"${isolated[@]}" pg_ctl -D "$session/pg" -m fast -w stop' EXIT
"${isolated[@]}" createdb -h "$session" -p 5432 -U editorial mitest_editorial
"${isolated[@]}" tests/ci/setup-craft.sh > "$session/setup.log" 2>&1
"${isolated[@]}" node tests/ci/cp.mjs "$mode"
