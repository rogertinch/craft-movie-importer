<?php

namespace tinch\movieimporter\migrations;

use craft\db\Migration;
use craft\db\Table;
use craft\helpers\Db;
use tinch\movieimporter\records\PendingUpload;

final class m261220_000002_pending_uploads extends Migration
{
    public function safeUp(): bool
    {
        $table = PendingUpload::tableName();
        if (!$this->getDb()->tableExists($table)) {
            $this->createTable($table, [
                'id' => $this->primaryKey(),
                'siteId' => $this->integer()->notNull(),
                'tmdbId' => $this->integer()->notNull(),
                'type' => $this->string(16)->notNull(),
                'volumeUid' => $this->string(36)->notNull(),
                'path' => $this->text()->notNull(),
                'digest' => $this->string(64)->notNull(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
        }
        // MySQL can commit the table before a later index or foreign key fails.
        $this->createIndexIfMissing($table, ['tmdbId', 'type', 'siteId'], true);
        if (Db::findForeignKey($table, 'siteId', $this->getDb()) === null) {
            $this->addForeignKey(null, $table, ['siteId'], Table::SITES, ['id'], 'CASCADE');
        }
        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(PendingUpload::tableName());
        return true;
    }
}
