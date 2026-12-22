#!/usr/bin/env bash
# Only use the fresh site produced by setup-craft.sh. Run before any import tests.
set -euo pipefail
cd "$(dirname "$0")/../.."
craft="${MITEST_CRAFT_BASE_PATH:?}/craft"
php tests/ci/lifecycle.php legacy
# This empty, generated installation has no site data to back up. Avoid
# depending on a matching pg_dump or mysqldump on the host runner.
php "$craft" migrate/all --interactive=0 --no-backup=1
php tests/ci/lifecycle.php upgraded
php "$craft" plugin/uninstall movie-importer --interactive=0
php tests/ci/lifecycle.php uninstalled
php "$craft" plugin/install movie-importer --interactive=0
php tests/ci/lifecycle.php reinstalled
