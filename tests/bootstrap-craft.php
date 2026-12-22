<?php

// Boot a real Craft instance once per Pest process. CI provisions an isolated
// site that shares the plugin's Composer tree. Explicit MITEST_* overrides
// also support separate local development installs.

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

if (is_file($basePath . '/.mi-fixture')) {
    require_once __DIR__ . '/ci/fixture.php';
}

// Retain local DDEV defaults for existing contributors. CI supplies every value.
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

// Pest and standalone workers always load this checkout. Only a separate
// development site needs a second loader. Keep local plugin classes first
// when a container path in the host's Composer map is unavailable here.
$pluginLoader = require __DIR__ . '/../vendor/autoload.php';
if (!is_file($basePath . '/.mi-fixture')) {
    require $basePath . '/vendor/autoload.php';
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

if (function_exists('assertFixtureDatabase')) {
    assertFixtureDatabase($app->getDb());
}

// Seed real sections and fields once. Individual test writes roll back.
Seeder::run();
