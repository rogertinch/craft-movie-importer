<?php

// Outside Pest transactions: MySQL commits DDL even when the outer test rolls back.
use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use tinch\movieimporter\migrations\Install;
use tinch\movieimporter\migrations\m261220_000004_warning_details;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\ImportAttempt;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\records\PendingUpload;
use tinch\movieimporter\tests\Integration\Support\Seeder;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/fixture.php';
$_SERVER['SCRIPT_FILENAME'] = $base . '/craft';
require $base . '/vendor/autoload.php';
$app = require $base . '/vendor/craftcms/cms/bootstrap/console.php';
$db = $app->getDb();
$plugin = $app->getPlugins()->getPlugin('movie-importer');
$config = $app->getProjectConfig();
$path = 'plugins.movie-importer';
$state = $base . '/.mi-entry';
$tables = [LinkRecord::tableName(), ImportAttempt::tableName(), PendingUpload::tableName()];

function checkFixture(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function fixtureSchemaComplete(craft\db\Connection $db): bool
{
    foreach ([
        LinkRecord::tableName() => ['tmdbId', 'type', 'elementId', 'siteId', 'lastImported', 'artworkSource'],
        ImportAttempt::tableName() => ['uid', 'actorId', 'siteId', 'state', 'reason', 'warningDetails'],
        PendingUpload::tableName() => ['volumeUid', 'path', 'digest'],
    ] as $name => $columns) {
        $schema = $db->getSchema()->getTableSchema($name, true);
        if (!$schema || array_diff($columns, $schema->getColumnNames())) {
            return false;
        }
    }
    foreach ([LinkRecord::tableName(), PendingUpload::tableName()] as $table) {
        if (Db::findIndex($table, ['tmdbId', 'type', 'siteId'], true, $db) === null) {
            return false;
        }
    }
    return Db::findIndex(ImportAttempt::tableName(), ['uid'], true, $db) !== null
        && Db::findIndex(ImportAttempt::tableName(), ['dateCreated'], false, $db) !== null
        && Db::findIndex(LinkRecord::tableName(), ['elementId'], false, $db) !== null
        && Db::findForeignKey(LinkRecord::tableName(), ['elementId'], $db) !== null
        && Db::findForeignKey(LinkRecord::tableName(), ['siteId'], $db) !== null
        && Db::findForeignKey(ImportAttempt::tableName(), ['actorId'], $db) !== null
        && Db::findForeignKey(ImportAttempt::tableName(), ['siteId'], $db) !== null
        && Db::findForeignKey(PendingUpload::tableName(), ['siteId'], $db) !== null;
}

assertFixtureDatabase($db);
printf("PHP %s, Craft %s, %s %s, prefix %s\n", PHP_VERSION, $app->getVersion(), $driver, $db->getServerVersion(), $prefix ?: '(none)');
checkFixture(str_starts_with($app->getVersion(), '5.'), 'Expected a Craft 5 test host.');
$step = $argv[1] ?? '';
if ($step === 'uninstalled') {
    checkFixture(!$plugin, 'Plugin remains installed.');
    foreach ($tables as $table) {
        checkFixture(!$db->tableExists($table), "Uninstall left $table.");
    }
} else {
    $expected = json_decode(file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true)['extra']['schemaVersion'];
    checkFixture($plugin && $plugin->schemaVersion === $expected && $config->get("$path.schemaVersion") === $expected,
        'Source, installed package and project schema versions must match.');
    checkFixture(fixtureSchemaComplete($db), 'Missing plugin table or required metadata column.');
}

if ($step === 'legacy') {
    checkFixture(!file_exists($state) && !LinkRecord::find()->exists() && !PendingUpload::find()->exists()
        && !ImportAttempt::find()->exists(), 'Upgrade rehearsal requires an unused fixture.');
    Seeder::run();
    $entry = Seeder::movieEntry('Retained movie');
    $link = Seeder::movieLink(990861, (int)$entry->id);
    $link->refresh();
    file_put_contents($state, json_encode([$entry->id, $entry->uid, $link->uid, $link->lastImported], JSON_THROW_ON_ERROR));

    // Re-running Install on a partial schema can perform DDL. Keep that
    // recovery check and the no-op repeat outside the transactional suite.
    (new m261220_000004_warning_details(['db' => $db]))->safeDown();
    checkFixture($db->tableExists($tables[1]) && !$db->columnExists($tables[1], 'warningDetails')
        && !fixtureSchemaComplete($db), 'Failed to detect a partially migrated attempts table.');
    $install = new Install(['db' => $db]);
    checkFixture($install->safeUp() && fixtureSchemaComplete($db), 'Install did not repair the missing column.');
    // Simulate committed CREATE TABLE statements followed by interrupted DDL.
    foreach ($tables as $table) {
        $keys = $table === ImportAttempt::tableName() ? ['uid'] : ['tmdbId', 'type', 'siteId'];
        Db::dropIndexIfExists($table, $keys, true, $db);
        Db::dropForeignKeyIfExists($table, ['siteId'], $db);
        $db->getSchema()->refreshTableSchema($table);
        checkFixture(Db::findIndex($table, $keys, true, $db) === null
            && Db::findForeignKey($table, ['siteId'], $db) === null, 'Failed to stage interrupted DDL.');
    }
    checkFixture(!$db->getTransaction() && !fixtureSchemaComplete($db), 'Incomplete constraints were not detected.');
    checkFixture($install->safeUp() && fixtureSchemaComplete($db), 'Missing indexes or foreign keys after repair.');
    checkFixture($install->safeUp() && fixtureSchemaComplete($db), 'Repeated install failed.');

    // Reconstruct the pre-attempt schema and legacy settings. Roll back only
    // the four known test migrations, never the plugin install or Craft core.
    $migrator = $plugin->getMigrator();
    foreach (['m261220_000004_warning_details', 'm261220_000003_artwork_source',
        'm261220_000002_pending_uploads', 'm261220_000001_import_attempts'] as $migration) {
        $migrator->migrateDown($migration);
    }
    $config->set("$path.settings", ProjectConfigHelper::packAssociativeArrays([
        'apiKey' => '$TMDB_API_KEY',
        'defaultSectionId' => Seeder::moviesSectionId(),
        'defaultEntryTypeHandle' => Seeder::moviesEntryTypeHandle(),
        'movieMap' => [Seeder::TEXT_FIELD => 'tagline'],
        'genreFieldHandle' => Seeder::GENRES_FIELD,
    ]));
    $config->set("$path.schemaVersion", '1.1.1');
    $config->flush();
    checkFixture(!$db->columnExists($tables[0], 'artworkSource') && !$db->tableExists($tables[1])
        && !$db->tableExists($tables[2]), 'Legacy schema was not staged.');
    exit(0);
}

[$id, $uid, $linkUid, $lastImported] = json_decode(file_get_contents($state), true, flags: JSON_THROW_ON_ERROR);
$entry = Entry::find()->id($id)->status(null)->one();
checkFixture($entry && $entry->uid === $uid && $entry->title === 'Retained movie', 'Retained movie changed.');
if ($step === 'upgraded') {
    $s = Plugin::$plugin->getSettings()->resolved();
    checkFixture($s->defaultSectionId === Seeder::moviesSectionId() && $s->defaultEntryTypeHandle === Seeder::moviesEntryTypeHandle()
        && $s->movieMap === [Seeder::TEXT_FIELD => 'tagline'] && $s->genreFields() === [Seeder::GENRES_FIELD],
        'Legacy mappings or destination changed.');
    $link = LinkRecord::forTmdbId(990861, 'movie', $app->getSites()->getPrimarySite()->id);
    checkFixture($link && $link->uid === $linkUid && (int)$link->elementId === $id
        && $link->lastImported === $lastImported && $link->artworkSource === null, 'Upgrade changed the original identity or timestamp.');
} elseif ($step === 'reinstalled') {
    checkFixture(!LinkRecord::find()->exists() && !ImportAttempt::find()->exists()
        && !PendingUpload::find()->exists(), 'Reinstall silently adopted retained content.');
} elseif ($step !== 'uninstalled') {
    throw new RuntimeException('Unknown lifecycle step.');
}
echo "Verified $step with the original movie.\n";
