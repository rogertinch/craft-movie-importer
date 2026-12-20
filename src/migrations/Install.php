<?php

namespace tinch\movieimporter\migrations;

use craft\db\Migration;
use craft\db\Table;
use tinch\movieimporter\records\LinkRecord;

class Install extends Migration
{
    public function safeUp(): bool
    {
        (new m261220_000001_import_attempts(['db' => $this->getDb()]))->safeUp();
        (new m261220_000002_pending_uploads(['db' => $this->getDb()]))->safeUp();
        if ($this->getDb()->tableExists(LinkRecord::tableName())) {
            return true;
        }

        $this->createTable(LinkRecord::tableName(), [
            'id' => $this->primaryKey(),
            'tmdbId' => $this->integer()->notNull(),
            'elementId' => $this->integer()->notNull(),
            'type' => $this->string(16)->notNull(),
            'siteId' => $this->integer()->notNull(),
            'lastImported' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, LinkRecord::tableName(), ['tmdbId', 'type', 'siteId'], true);
        $this->createIndex(null, LinkRecord::tableName(), ['elementId'], false);

        // Deleting an imported entry must remove its link, so a later import
        // of the same TMDB ID creates a fresh entry instead of resurrecting
        // a soft-deleted one.
        $this->addForeignKey(null, LinkRecord::tableName(), ['elementId'], Table::ELEMENTS, ['id'], 'CASCADE', null);
        $this->addForeignKey(null, LinkRecord::tableName(), ['siteId'], Table::SITES, ['id'], 'CASCADE', 'CASCADE');

        return true;
    }

    public function safeDown(): bool
    {
        (new m261220_000001_import_attempts(['db' => $this->getDb()]))->safeDown();
        (new m261220_000002_pending_uploads(['db' => $this->getDb()]))->safeDown();
        $this->dropTableIfExists(LinkRecord::tableName());

        return true;
    }
}
