<?php
// Boots a real Craft app once for the Integration suite, from the HOST against
// the DDEV testsite's Craft install + its host-exposed MySQL. (It cannot run
// inside the 8.3 container: Pest 3's own deps — Symfony 8.x — require PHP >=8.4,
// so pest only runs on the host's newer PHP.) Every path/DB value is MITEST_*-
// overridable so CI can point at its own Craft + MySQL. Deliberately separate
// from tests/Pest.php so the Unit suite never loads this file (see
// phpunit.integration.xml bootstrap vs phpunit.xml).

// Match the control panel's Twig strictness. App::devMode() is just YII_DEBUG,
// and Craft turns on `strict_variables` only when it is true (View.php ~2577).
// Without this the suite renders templates in LENIENT mode while every real CP
// runs strict — so an undefined Twig variable resolves to null in a test and
// throws a 500 in the browser. That is not hypothetical: the settings screen
// referenced a `targetType` variable that had been moved into PHP, every render
// test passed, and the live CP returned a Twig RuntimeError. Defined before
// Craft's bootstrap so the Twig options are built with it already set.
defined('YII_DEBUG') || define('YII_DEBUG', true);

use tinch\movieimporter\tests\Integration\Support\Seeder;

$env = static fn(string $k, string $default): string => getenv($k) !== false ? (string)getenv($k) : $default;

$basePath = rtrim($env('MITEST_CRAFT_BASE_PATH', getenv('HOME') . '/Repos/craft-movie-importer-testsite'), '/');

if (!is_dir($basePath)) {
    fwrite(STDERR, "Integration suite: MITEST_CRAFT_BASE_PATH not found at {$basePath}.\n" .
        "Point it at a Craft install with the plugin, or start the DDEV testsite.\n");
    exit(1);
}

// DB connection: DDEV injects these in-container, but we run from the host, so
// set them to the host-exposed endpoint. Defaults match DDEV's pinned port
// (see .ddev/config.movieimporter.yaml -> host_db_port); MITEST_* overrides
// for CI or a moved port.
putenv('CRAFT_DB_DRIVER=' . $env('MITEST_DB_DRIVER', 'mysql'));
putenv('CRAFT_DB_SERVER=' . $env('MITEST_DB_SERVER', '127.0.0.1'));
putenv('CRAFT_DB_PORT=' . $env('MITEST_DB_PORT', '32929'));
putenv('CRAFT_DB_DATABASE=' . $env('MITEST_DB_DATABASE', 'db'));
putenv('CRAFT_DB_USER=' . $env('MITEST_DB_USER', 'db'));
putenv('CRAFT_DB_PASSWORD=' . $env('MITEST_DB_PASSWORD', 'db'));
putenv('CRAFT_DB_TABLE_PREFIX=' . $env('MITEST_DB_TABLE_PREFIX', ''));

// Point Craft at the testsite root (its .env for APP_ID / SECURITY_KEY, its
// config/, storage/, and — because the plugin is symlinked into its vendor —
// the plugin's templates and classes).
putenv('CRAFT_BASE_PATH=' . $basePath);
putenv('CRAFT_VENDOR_PATH=' . $basePath . '/vendor');
putenv('CRAFT_ENVIRONMENT=' . $env('MITEST_CRAFT_ENVIRONMENT', 'dev'));
$_SERVER['SCRIPT_FILENAME'] = $basePath . '/craft';

// Also require the testsite autoloader so Craft's classes resolve. In-container
// the plugin symlink resolves, so this single loader serves both Craft and the
// plugin. Re-prepend the plugin's own loader afterwards so, in any environment
// where the testsite symlink doesn't resolve (e.g. host execution), the plugin
// namespace still resolves to the working-tree src without a failed include.
$pluginLoader = require __DIR__ . '/../vendor/autoload.php';
require $basePath . '/vendor/autoload.php';
// Force the plugin's loader to the front of the spl chain. On the host the
// testsite's symlink (vendor/tinch/craft-movie-importer -> a container path)
// doesn't resolve, so its loader would try — and fail to include — the plugin's
// classes first, emitting an E_WARNING before falling through to ours.
// register(true) alone is a no-op once registered (spl dedupes), so unregister
// first to actually re-prepend.
if ($pluginLoader instanceof \Composer\Autoload\ClassLoader) {
    $pluginLoader->unregister();
    $pluginLoader->register(true);
}

/** @var \craft\console\Application $app */
$app = require $basePath . '/vendor/craftcms/cms/bootstrap/console.php';

// Craft's app registers Yii's error/exception/shutdown handlers on boot; left
// in place they fight PHPUnit's own handlers and abort the run (exit 255, no
// output). Hand error handling back to PHPUnit.
Craft::$app->getErrorHandler()->unregister();

// Sanity: plugin must be installed in the testsite.
if (Craft::$app->getPlugins()->getPlugin('movie-importer') === null) {
    fwrite(STDERR, "Integration suite: movie-importer plugin is not installed in the testsite.\n");
    exit(1);
}

// One-time schema seed (idempotent). Implemented in Task 2; until then this is
// a no-op stub so the smoke test can run.
if (class_exists(Seeder::class)) {
    Seeder::run();
}
