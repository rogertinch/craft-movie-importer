<?php

namespace tinch\movieimporter\migrations;

use craft\db\Migration;
use craft\db\Table;
use tinch\movieimporter\records\ImportAttempt;

final class m261220_000001_import_attempts extends Migration
{
    public function safeUp(): bool
    {
        $table = ImportAttempt::tableName();
        if ($this->getDb()->tableExists($table)) {
            return true;
        }

        $this->createTable($table, [
            'id' => $this->primaryKey(),
            'uid' => $this->uid(),
            'tmdbId' => $this->integer()->notNull(),
            'actorId' => $this->integer()->notNull(),
            'siteId' => $this->integer()->notNull(),
            // Intentionally no element FK. Deletion must never turn refresh into create.
            'expectedId' => $this->integer(),
            'fingerprint' => $this->string(64)->notNull(),
            'elementId' => $this->integer(),
            'state' => $this->string(24)->notNull(),
            'reason' => $this->string(24),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
        ]);
        $this->createIndex(null, $table, ['uid'], true);
        $this->createIndex(null, $table, ['dateCreated']);
        $this->addForeignKey(null, $table, ['actorId'], Table::USERS, ['id'], 'CASCADE');
        $this->addForeignKey(null, $table, ['siteId'], Table::SITES, ['id'], 'CASCADE');
        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(ImportAttempt::tableName());
        return true;
    }
}
