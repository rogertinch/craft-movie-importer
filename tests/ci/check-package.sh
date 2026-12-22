#!/usr/bin/env bash
# Check a Git tree, independently of vendor/, local changes or a running Craft site.
# Usage: tests/ci/check-package.sh [ref] [expected stable version]
set -euo pipefail
export LC_ALL=C
cd "$(git rev-parse --show-toplevel)"
tree=$(git rev-parse --verify --end-of-options "${1:-HEAD}^{tree}")
tmp=$(mktemp -d)
trap 'rm -rf -- "$tmp"' EXIT

git archive --format=zip -o "$tmp/plugin.zip" "$tree"
unzip -q "$tmp/plugin.zip" -d "$tmp/package"
{
    git ls-tree -r --name-only "$tree" -- src/
    printf '%s\n' CHANGELOG.md LICENSE.md README.md composer.json config.php
} | sort > "$tmp/expected"

cd "$tmp/package"
find . ! -type d | sed 's|^\./||' | sort > "$tmp/actual"
diff -u "$tmp/expected" "$tmp/actual"
if [[ -n "$(find . -type l -print -quit)" ]]; then
    echo 'The package must contain regular files, not symlinks.' >&2
    exit 1
fi
for file in src/Plugin.php src/icon.svg src/icon-mask.svg src/migrations/Install.php \
    src/templates/settings.twig src/templates/index.twig src/templates/bulk.twig; do
    [[ -s "$file" ]] || { echo "Missing runtime file $file" >&2; exit 1; }
done
# An unpacked ZIP has no Git metadata from which Composer can infer a version.
COMPOSER_ROOT_VERSION="${2:-dev-archive}" composer --no-plugins --no-scripts validate --strict
RELEASE_VERSION="${2:-}" php <<'PHP'
<?php
$package = json_decode(file_get_contents("composer.json"), true, flags: JSON_THROW_ON_ERROR);
$extra = $package["extra"] ?? [];
if ($package["name"] !== "tinch/craft-movie-importer" || $package["type"] !== "craft-plugin"
    || $package["license"] !== "proprietary" || isset($package["version"])
    || ($extra["handle"] ?? null) !== "movie-importer" || ($extra["name"] ?? null) !== "Movie Importer"
    || ($extra["class"] ?? null) !== "tinch\\movieimporter\\Plugin"
    || empty($extra["schemaVersion"]) || empty($package["require"]["craftcms/cms"])
    || !filter_var($package["support"]["email"] ?? '', FILTER_VALIDATE_EMAIL) || empty($package["support"]["issues"])
    || empty($extra["changelogUrl"]) || empty($extra["documentationUrl"])
    || $extra["documentationUrl"] !== ($package["support"]["docs"] ?? null)) {
    file_put_contents('php://stderr', "Check package identity, schema, licensing and support metadata.\n");
    exit(1);
}
echo "Schema ", $extra["schemaVersion"], PHP_EOL;
$version = getenv('RELEASE_VERSION');
if ($version !== '') {
    $notes = file_get_contents("CHANGELOG.md");
    preg_match('/^## (.+)$/m', $notes, $heading);
    if (!preg_match('/^(\d+\.\d+\.\d+) - (\d{4})-(\d{2})-(\d{2})$/D', $heading[1] ?? '', $m)
        || $m[1] !== $version || !checkdate((int)$m[3], (int)$m[4], (int)$m[2])
        || stripos(file_get_contents("README.md"), "unreleased") !== false) {
        file_put_contents('php://stderr', "Finalize README.md and date the changelog for $version.\n");
        exit(1);
    }
}
PHP
printf 'Verified %d files in Git tree %s\n' "$(wc -l < "$tmp/actual")" "$tree"
