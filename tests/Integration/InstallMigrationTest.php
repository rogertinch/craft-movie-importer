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
    Craft::$app->getElements()->deleteElement($entry, true);

    expect(LinkRecord::find()->where(['tmdbId' => 990701])->exists())->toBeFalse();
});

it('declares ON DELETE CASCADE foreign keys onto the right tables', function () {
    $db = Craft::$app->getDb();
    $table = $db->getSchema()->getRawTableName(LinkRecord::tableName());

    // Returns [referenced_table, delete_rule] for the FK on the given column, so
    // the assertion pins both the target table and the cascade rule — a FK to the
    // wrong table would otherwise pass a rule-only check.
    $fk = fn(string $column): array => $db->createCommand(
        'SELECT kcu.REFERENCED_TABLE_NAME AS ref, rc.DELETE_RULE AS rule
           FROM information_schema.REFERENTIAL_CONSTRAINTS rc
           JOIN information_schema.KEY_COLUMN_USAGE kcu
             ON rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
            AND rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA
          WHERE rc.CONSTRAINT_SCHEMA = DATABASE()
            AND kcu.TABLE_NAME = :t
            AND kcu.COLUMN_NAME = :c
          LIMIT 1',
        [':t' => $table, ':c' => $column],
    )->queryOne();

    expect($fk('elementId'))->toBe(['ref' => $db->getSchema()->getRawTableName('{{%elements}}'), 'rule' => 'CASCADE']);
    expect($fk('siteId'))->toBe(['ref' => $db->getSchema()->getRawTableName('{{%sites}}'), 'rule' => 'CASCADE']);
});

it('is idempotent — safeUp() returns true when the table already exists', function () {
    // The table exists (plugin installed), so safeUp() hits its early return and
    // runs no DDL — safe to call against the shared install.
    expect((new Install())->safeUp())->toBeTrue();
});
