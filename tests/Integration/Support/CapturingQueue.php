<?php

namespace tinch\movieimporter\tests\Integration\Support;

use yii\queue\Queue;

/**
 * A queue that records pushed jobs instead of persisting them, so controller
 * tests can assert dispatch (job class + payload) without the DB queue table.
 * Extends yii\queue\Queue because Application::getQueue(): Queue is typed to it.
 */
final class CapturingQueue extends Queue
{
    /** @var object[] */
    public array $pushed = [];
    public int $statusCalls = 0;

    public function push($job)
    {
        $this->pushed[] = $job;
        return '0';
    }

    public function status($id)
    {
        $this->statusCalls++;
        return self::STATUS_WAITING;
    }

    protected function pushMessage($message, $ttr, $delay, $priority)
    {
        return '0';
    }
}
