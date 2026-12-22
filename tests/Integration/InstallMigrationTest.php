<?php

use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\records\PendingUpload;
use tinch\movieimporter\tests\Integration\Support\Seeder;
use yii\db\IntegrityException;

/**
 * Coverage for the Install migration's contract against the real applied schema.
 *
 * The migration already ran when the plugin was installed, so these assert the
 * live schema and exercise its constraints with DML (which rolls back with the
 * per-test transaction). We deliberately never run safeDown() or a table-creating
 * safeUp() here: MySQL DDL implicitly commits and cannot be rolled back, so doing
 * so would destroy the shared install. tests/ci/lifecycle.sh verifies uninstall
 * and reinstall in a separate disposable application before this suite runs.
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
        'artworkSource', 'dateCreated', 'dateUpdated', 'elementId', 'id',
        'lastImported', 'siteId', 'tmdbId', 'type', 'uid',
    ]);
});

it('adds optional warning details without requiring a historical backfill', function () {
    $schema = Craft::$app->getDb()->getSchema()->getTableSchema(
        \tinch\movieimporter\records\ImportAttempt::tableName(),
    );
    expect($schema->getColumn('warningDetails')->allowNull)->toBeTrue();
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

it('keeps at most one pending file per identity and removes it with its site', function () {
    $schema = Craft::$app->getDb()->getSchema();
    $name = $schema->getRawTableName(PendingUpload::tableName());
    $foreignKeys = $schema->getTableForeignKeys($name);
    expect($foreignKeys)->toHaveCount(1);
    $site = reset($foreignKeys);
    expect($site->columnNames)->toBe(['siteId']);
    expect($site->foreignTableName)->toBe($schema->getRawTableName('{{%sites}}'));
    expect($site->onDelete)->toBe('CASCADE');
    $unique = [];
    foreach ($schema->getTableIndexes($name) as $index) {
        if ($index->isUnique) {
            $unique[] = $index->columnNames;
        }
    }
    expect($unique)->toContain(['tmdbId', 'type', 'siteId']);
});
