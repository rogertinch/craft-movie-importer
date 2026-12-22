<?php

// Fixture-only preview. Avoid booting a full Craft app or seeding a site during a scan.
use tinch\movieimporter\tests\pilot\LinkInventory;
use yii\db\Connection;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if ($argc < 3 || $argc > 5 || !ctype_digit($argv[1]) || !ctype_digit($argv[3] ?? '50')) {
    fwrite(STDERR, "Usage: php tests/pilot/inventory.php SITE_ID YYYY-MM-DD [LIMIT [CHECKPOINT]]\n");
    exit(1);
}

try {
    require dirname(__DIR__) . '/ci/fixture.php';
    require $base . '/vendor/autoload.php';
    require $base . '/vendor/yiisoft/yii2/Yii.php';
    $db = new Connection([
        'dsn' => "$driver:host=$server;port=$port;dbname=$dbName",
        'username' => getenv('MITEST_DB_USER'),
        'password' => getenv('MITEST_DB_PASSWORD'),
        'tablePrefix' => $prefix,
    ]);
    $db->open();
    $db->pdo->exec('START TRANSACTION READ ONLY');
    try {
        $page = LinkInventory::page($db, (int)$argv[1], $argv[2], (int)($argv[3] ?? 50), $argv[4] ?? null);
    } finally {
        $db->pdo->exec('ROLLBACK');
    }
    $page['counts'] = (object)$page['counts'];
    echo json_encode($page, JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, "Inventory unavailable. Check the disposable test host and database settings.\n");
    exit(1);
}
