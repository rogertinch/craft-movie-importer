<?php

// Used only by the generated test site. The marker binds each invocation to
// the same server and database that setup verified were empty before install.
$base = getenv('MITEST_CRAFT_BASE_PATH');
$dbName = getenv('MITEST_DB_DATABASE');
$driver = getenv('MITEST_DB_DRIVER');
$server = getenv('MITEST_DB_SERVER');
$port = getenv('MITEST_DB_PORT');
$prefix = getenv('MITEST_DB_TABLE_PREFIX') ?: '';
if (getenv('CRAFT_DB_DSN') || getenv('CRAFT_DB_URL') || getenv('CRAFT_DB_UNIX_SOCKET')
    || !$base || !is_dir($base) || !$dbName || !preg_match('/^mitest_[a-z0-9_]+$/D', $dbName)
    || getenv('MITEST_DISPOSABLE_DATABASE') !== $dbName
    || !in_array($driver, ['mysql', 'pgsql'], true) || !ctype_digit((string)$port)
    || !preg_match('/^[a-z0-9_]*$/D', $prefix)
    || ($server !== '127.0.0.1' && !($driver === 'pgsql' && preg_match('#^/tmp/[\w.-]+$#D', (string)$server)))) {
    throw new RuntimeException('An explicit local disposable mitest_ database is required.');
}
$marker = $base . '/.mi-fixture';
$target = implode('|', [$driver, $server, $port, $dbName, $prefix]);
if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $pdo = new PDO("$driver:host=$server;port=$port;dbname=$dbName", getenv('MITEST_DB_USER'), getenv('MITEST_DB_PASSWORD'));
    $sql = $driver === 'pgsql'
        ? "SELECT count(*) FROM information_schema.tables WHERE table_schema NOT IN ('information_schema', 'pg_catalog')"
        : 'SELECT count(*) FROM information_schema.tables WHERE table_schema=DATABASE()';
    if (file_exists($marker) || (int)$pdo->query($sql)->fetchColumn() !== 0) {
        throw new RuntimeException('Refusing to provision an existing fixture or occupied database.');
    }
    file_put_contents($marker, $target);
    file_put_contents($base . '/.mi-key', bin2hex(random_bytes(32)));
    file_put_contents($base . '/.mi-password', bin2hex(random_bytes(24)));
}
if (!is_file($marker) || file_get_contents($marker) !== $target) {
    throw new RuntimeException('Run setup-craft.sh first. The disposable host and database must match.');
}
foreach (['DRIVER', 'SERVER', 'PORT', 'DATABASE', 'USER', 'PASSWORD', 'TABLE_PREFIX'] as $part) {
    putenv("CRAFT_DB_$part=" . getenv("MITEST_DB_$part"));
}
putenv("CRAFT_WEBROOT=$base/web");
putenv("CRAFT_BASE_PATH=$base");
putenv("CRAFT_VENDOR_PATH=$base/vendor");
putenv('CRAFT_APP_ID=movie-importer-' . $dbName);
putenv('CRAFT_SECURITY_KEY=' . file_get_contents($base . '/.mi-key'));
putenv('CRAFT_ENVIRONMENT=dev');
putenv('CRAFT_ALLOW_ADMIN_CHANGES=true');
putenv('TMDB_API_KEY=fixture');

// Check the actual Craft connection before any fixture seeds or worker writes.
function assertFixtureDatabase(\craft\db\Connection $db): void
{
    $driver = getenv('MITEST_DB_DRIVER');
    $database = $db->createCommand($driver === 'pgsql' ? 'SELECT current_database()' : 'SELECT DATABASE()')->queryScalar();
    if ($db->getDriverName() !== $driver || $db->tablePrefix !== (getenv('MITEST_DB_TABLE_PREFIX') ?: '')
        || $database !== getenv('MITEST_DISPOSABLE_DATABASE')) {
        throw new RuntimeException('Refusing to use a different database or prefix.');
    }
}
