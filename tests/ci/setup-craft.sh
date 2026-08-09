#!/usr/bin/env bash
#
# Provision a throwaway Craft 5 install with the movie-importer plugin installed,
# for the Integration suite to boot against in CI (no DDEV). This mirrors the
# local DDEV testsite the suite normally runs against: a real Craft app on MySQL,
# the plugin required via a path repo (symlinked), and the install migration run
# so {{%movieimporter_links}} exists.
#
# The Integration bootstrap (tests/bootstrap-craft.php) then points at this
# install via MITEST_CRAFT_BASE_PATH and reads MITEST_DB_* for the connection.
# Every value here is env-overridable; the defaults match .github/workflows/
# tests.yml (MySQL service on 127.0.0.1:3306, database "craft", root/root).
set -euo pipefail

# The plugin working tree (this repo). Defaults to the current directory, which
# is the checkout root when the workflow runs this script.
PLUGIN_DIR="${PLUGIN_DIR:-$(pwd)}"
# Where the throwaway Craft install is created. Must equal MITEST_CRAFT_BASE_PATH
# in the test step so the suite boots this exact install.
CRAFT_DIR="${CRAFT_DIR:-$HOME/ci-craft}"

# DB connection used for `craft install`. Must match the MITEST_DB_* the suite
# reads at runtime (see tests/bootstrap-craft.php) — same server, same database.
export CRAFT_DB_DRIVER="${MITEST_DB_DRIVER:-mysql}"
export CRAFT_DB_SERVER="${MITEST_DB_SERVER:-127.0.0.1}"
export CRAFT_DB_PORT="${MITEST_DB_PORT:-3306}"
export CRAFT_DB_DATABASE="${MITEST_DB_DATABASE:-craft}"
export CRAFT_DB_USER="${MITEST_DB_USER:-root}"
export CRAFT_DB_PASSWORD="${MITEST_DB_PASSWORD:-root}"
export CRAFT_DB_TABLE_PREFIX="${MITEST_DB_TABLE_PREFIX:-}"

echo "==> Creating Craft project at ${CRAFT_DIR}"
# --no-scripts: the starter's post-create-project step is interactive-ish
# (setup/welcome); we drive setup explicitly below instead.
composer create-project craftcms/craft "${CRAFT_DIR}" --no-interaction --no-scripts

cd "${CRAFT_DIR}"

# The starter ships env templates but --no-scripts skips copying one into place.
# .env must exist for setup/app-id + setup/security-key to write into it, and its
# CRAFT_APP_ID/CRAFT_SECURITY_KEY are what the suite loads when it boots Craft.
if [ ! -f .env ]; then
    if [ -f .env.example.dev ]; then
        cp .env.example.dev .env
    elif [ -f .env.example ]; then
        cp .env.example .env
    else
        : > .env
    fi
fi

echo "==> Requiring the plugin from the working tree (path repo, symlinked)"
composer config repositories.movieimporter path "${PLUGIN_DIR}"
composer require "tinch/craft-movie-importer:@dev" --no-interaction

echo "==> Generating app id + security key"
php craft setup/app-id
php craft setup/security-key

echo "==> Installing Craft (Solo, no license required)"
php craft install/craft \
    --interactive=0 \
    --username="${CRAFT_ADMIN_USER:-admin}" \
    --email="${CRAFT_ADMIN_EMAIL:-admin@example.test}" \
    --password="${CRAFT_ADMIN_PASSWORD:-Password123!}" \
    --siteName="CI" \
    --siteUrl="http://localhost:8080" \
    --language="en-US"

echo "==> Installing the movie-importer plugin (runs the install migration)"
php craft plugin/install movie-importer

echo "==> Craft install ready at ${CRAFT_DIR}"
