#!/usr/bin/env bash
# Provision one ephemeral site from the exact dependencies Pest and the plugin use.
set -euo pipefail
umask 077
root="$(cd "$(dirname "$0")/../.." && pwd)"
base="${MITEST_CRAFT_BASE_PATH:?Set a new absolute path outside the checkout}"
vendor="${MITEST_VENDOR_PATH:-$root/vendor}"
[[ "$base" = /* && "$base" != "$root"/* && -f "$vendor/craftcms/plugins.php" ]]
mkdir "$base"
php "$root/tests/ci/fixture.php"
mkdir "$base"/{config,storage,templates,web,migrations}
ln -s "$vendor" "$base/vendor"
ln -s "$root/tests/ci" "$base/tests-ci"
cat > "$base/config/general.php" <<'PHP'
<?php
return \craft\config\GeneralConfig::create()->devMode(true)->runQueueAutomatically(false);
PHP
cat > "$base/config/movie-importer.php" <<'PHP'
<?php
return is_file(dirname(__DIR__) . '/.mi-refresh') ? ['selectiveRefresh' => true] : [];
PHP
cat > "$base/craft" <<'PHP'
<?php
require __DIR__ . '/tests-ci/fixture.php';
require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/vendor/craftcms/cms/bootstrap/console.php';
exit($app->run());
PHP
cd "$base"
php craft install/craft --interactive=0 --username=admin --email=admin@example.test \
    --password="$(cat .mi-password)" --siteName=CI --siteUrl=http://127.0.0.1:8080/ --language=en-US
php craft plugin/install movie-importer --interactive=0
