<?php

use tinch\movieimporter\migrations\Install;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\tests\Integration\Support\Seeder;
use yii\db\IntegrityException;

/**
 * Coverage for the Install migration's contract against the real applied schema.
 *
 * The migration already ran when the plugin was installed, so these assert the
 * live schema and exercise its constraints with DML (which rolls back with the
 * per-test transaction). We deliberately never run safeDown() or a table-creating
 * safeUp() here: MySQL DDL implicitly commits and cannot be rolled back, so doing
 * so would destroy the shared install's table for every other test. safeDown()
 * (a one-line dropTableIfExists) is therefore left framework-trusted.
 */

/** A throwaway entry to satisfy links.elementId (NOT NULL FK); rolls back with the test. */
function mig_makeEntry(): \craft\elements\Entry
{
    $entry = new \craft\elements\Entry();
    $entry->sectionId = Seeder::moviesSectionId();
    $entry->typeId = Craft::$app->getEntries()->getEntryTypeByHandle(Seeder::moviesEntryTypeHandle())->id;
    $entry->title = 'Migration Fixture';
    Craft::$app->getElements()->saveElement($entry, false);
    return $entry;
}

function mig_makeLink(int $tmdbId, int $elementId): LinkRecord
{
    $link = new LinkRecord();
    $link->tmdbId = $tmdbId;
    $link->elementId = $elementId;
    $link->type = LinkRecord::TYPE_MOVIE;
    $link->siteId = Craft::$app->getSites()->getPrimarySite()->id;
    $link->lastImported = new DateTime();
    $link->save(false);
    return $link;
}

it('created the links table with the expected columns', function () {
    $schema = Craft::$app->getDb()->getSchema()->getTableSchema(LinkRecord::tableName());
    expect($schema)->not->toBeNull();

    $cols = $schema->getColumnNames();
    sort($cols);
    expect($cols)->toBe([
        'dateCreated', 'dateUpdated', 'elementId', 'id',
        'lastImported', 'siteId', 'tmdbId', 'type', 'uid',
    ]);
});

it('enforces a unique index on (tmdbId, type, siteId)', function () {
    $entry = mig_makeEntry();
    mig_makeLink(990700, (int)$entry->id);

    // A second link with the same tmdbId/type/siteId violates the unique index.
    expect(fn() => mig_makeLink(990700, (int)$entry->id))->toThrow(IntegrityException::class);
});

it('cascades the link away when the linked element is hard-deleted', function () {
    $entry = mig_makeEntry();
    mig_makeLink(990701, (int)$entry->id);
    expect(LinkRecord::find()->where(['tmdbId' => 990701])->exists())->toBeTrue();

    // Craft soft-deletes by default (keeps the elements row); only a HARD delete
    // removes it and fires the elementId ON DELETE CASCADE.
    Seeder::prepareHardDelete($entry->id);
    Craft::$app->getElements()->deleteElement($entry, true);

    expect(LinkRecord::find()->where(['tmdbId' => 990701])->exists())->toBeFalse();
});

it('declares ON DELETE CASCADE foreign keys onto the right tables', function () {
    $schema = Craft::$app->getDb()->getSchema();
    $references = [];
    foreach ($schema->getTableForeignKeys($schema->getRawTableName(LinkRecord::tableName())) as $key) {
        $references[implode(',', $key->columnNames)] = [$key->foreignTableName, $key->onDelete];
    }
    expect($references['elementId'])->toBe([$schema->getRawTableName('{{%elements}}'), 'CASCADE']);
    expect($references['siteId'])->toBe([$schema->getRawTableName('{{%sites}}'), 'CASCADE']);
});

it('keeps approvals separate from permanent links and cleans them up with their owner or site', function () {
    $schema = Craft::$app->getDb()->getSchema();
    $table = \tinch\movieimporter\records\ImportAttempt::tableName();
    $references = [];
    foreach ($schema->getTableForeignKeys($schema->getRawTableName($table)) as $key) {
        $references[implode(',', $key->columnNames)] = [$key->foreignTableName, $key->onDelete];
    }
    expect($references)->toHaveCount(2);
    expect($references['actorId'])->toBe([$schema->getRawTableName('{{%users}}'), 'CASCADE']);
    expect($references['siteId'])->toBe([$schema->getRawTableName('{{%sites}}'), 'CASCADE']);
});

it('is idempotent — safeUp() returns true when the table already exists', function () {
    // The table exists (plugin installed), so safeUp() hits its early return and
    // runs no DDL — safe to call against the shared install.
    expect((new Install())->safeUp())->toBeTrue();
});
