<?php

namespace tinch\movieimporter\tests\Integration\Support;

use Craft;
use yii\log\Logger;

/** Count each profiled SELECT once, without printing SQL or bound values. */
final class QueryProfile
{
    public int $reads = 0;
    public int $links = 0;
    public int $attempts = 0;
    public int $queue = 0;
    public int $writes = 0;

    public function measure(callable $operation): mixed
    {
        $db = Craft::$app->getDb();
        $log = Craft::getLogger();
        $interval = $log->flushInterval;
        $enabled = $db->enableProfiling;
        $log->flushInterval = 0;
        $db->enableProfiling = true;
        $start = count($log->messages);
        try {
            $result = $operation();
            foreach (array_slice($log->messages, $start) as [$sql, $level, $category]) {
                if ($level !== Logger::LEVEL_PROFILE_BEGIN) {
                    continue;
                }
                if ($category === 'yii\db\Command::query') {
                    $this->reads++;
                    $this->links += (int)str_contains($sql, 'movieimporter_links');
                    $this->attempts += (int)str_contains($sql, 'movieimporter_attempts');
                    $this->queue += (int)str_contains($sql, 'queue');
                } elseif ($category === 'yii\db\Command::execute' && preg_match('/^(INSERT|UPDATE|DELETE)/i', $sql)) {
                    $this->writes++;
                }
            }
            return $result;
        } finally {
            $db->enableProfiling = $enabled;
            $log->flushInterval = $interval;
        }
    }
}
