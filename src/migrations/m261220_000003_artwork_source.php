<?php

namespace tinch\movieimporter\migrations;

use craft\db\Migration;
use craft\db\Table;
use craft\helpers\Db;
use tinch\movieimporter\records\LinkRecord;

final class m261220_000003_artwork_source extends Migration
{
    public function safeUp(): bool
    {
        $table = LinkRecord::tableName();
        if (!$this->getDb()->columnExists($table, 'artworkSource')) {
            // Historic links have no trustworthy source. Do not guess or contact TMDB.
            $this->addColumn($table, 'artworkSource', $this->string(64));
        }
        // MySQL can commit the table before a later index or foreign key fails.
        $this->createIndexIfMissing($table, ['tmdbId', 'type', 'siteId'], true);
        $this->createIndexIfMissing($table, ['elementId']);
        if (Db::findForeignKey($table, 'elementId', $this->getDb()) === null) {
            $this->addForeignKey(null, $table, ['elementId'], Table::ELEMENTS, ['id'], 'CASCADE');
        }
        if (Db::findForeignKey($table, 'siteId', $this->getDb()) === null) {
            $this->addForeignKey(null, $table, ['siteId'], Table::SITES, ['id'], 'CASCADE', 'CASCADE');
        }
        return true;
    }

    public function safeDown(): bool
    {
        $this->dropColumn(LinkRecord::tableName(), 'artworkSource');
        return true;
    }
}
