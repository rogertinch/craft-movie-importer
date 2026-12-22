<?php

namespace tinch\movieimporter\migrations;

use craft\db\Migration;
use tinch\movieimporter\records\ImportAttempt;

final class m261220_000004_warning_details extends Migration
{
    public function safeUp(): bool
    {
        $table = ImportAttempt::tableName();
        if (!$this->getDb()->columnExists($table, 'warningDetails')) {
            // Pre-upgrade attempts retain the generic warning. Never replay a job to fill this in.
            $this->addColumn($table, 'warningDetails', $this->text());
        }
        return true;
    }

    public function safeDown(): bool
    {
        $this->dropColumn(ImportAttempt::tableName(), 'warningDetails');
        return true;
    }
}
