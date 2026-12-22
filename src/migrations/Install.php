<?php

namespace tinch\movieimporter\migrations;

use craft\db\Migration;
use tinch\movieimporter\records\LinkRecord;

class Install extends Migration
{
    public function safeUp(): bool
    {
        (new m261220_000001_import_attempts(['db' => $this->getDb()]))->safeUp();
        (new m261220_000002_pending_uploads(['db' => $this->getDb()]))->safeUp();
        (new m261220_000004_warning_details(['db' => $this->getDb()]))->safeUp();
        if (!$this->getDb()->tableExists(LinkRecord::tableName())) {
            $this->createTable(LinkRecord::tableName(), [
                'id' => $this->primaryKey(),
                'tmdbId' => $this->integer()->notNull(),
                'elementId' => $this->integer()->notNull(),
                'type' => $this->string(16)->notNull(),
                'siteId' => $this->integer()->notNull(),
                'artworkSource' => $this->string(64),
                'lastImported' => $this->dateTime(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
        }
        return (new m261220_000003_artwork_source(['db' => $this->getDb()]))->safeUp();
    }

    public function safeDown(): bool
    {
        (new m261220_000001_import_attempts(['db' => $this->getDb()]))->safeDown();
        (new m261220_000002_pending_uploads(['db' => $this->getDb()]))->safeDown();
        $this->dropTableIfExists(LinkRecord::tableName());

        return true;
    }
}
