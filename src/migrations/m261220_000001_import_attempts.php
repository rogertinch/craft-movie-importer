<?php

namespace tinch\movieimporter\migrations;

use craft\db\Migration;
use craft\db\Table;
use craft\helpers\Db;
use tinch\movieimporter\records\ImportAttempt;

final class m261220_000001_import_attempts extends Migration
{
    public function safeUp(): bool
    {
        $table = ImportAttempt::tableName();
        if (!$this->getDb()->tableExists($table)) {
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
        }
        // MySQL can commit the table before a later index or foreign key fails.
        $this->createIndexIfMissing($table, ['uid'], true);
        $this->createIndexIfMissing($table, ['dateCreated']);
        if (Db::findForeignKey($table, 'actorId', $this->getDb()) === null) {
            $this->addForeignKey(null, $table, ['actorId'], Table::USERS, ['id'], 'CASCADE');
        }
        if (Db::findForeignKey($table, 'siteId', $this->getDb()) === null) {
            $this->addForeignKey(null, $table, ['siteId'], Table::SITES, ['id'], 'CASCADE');
        }
        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(ImportAttempt::tableName());
        return true;
    }
}
