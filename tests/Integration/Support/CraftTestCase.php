<?php

namespace tinch\movieimporter\tests\Integration\Support;

use Craft;
use PHPUnit\Framework\TestCase;
use tinch\movieimporter\Plugin;
use yii\db\Transaction;

/**
 * Base for every Integration test. The Craft app is booted once by
 * tests/bootstrap-craft.php; each test runs inside a DB transaction that is
 * rolled back in tearDown, so per-test entries/links never persist. Craft's
 * saveElement() opens its own (nested, savepoint-backed) transactions inside
 * ours, so the rollback unwinds everything.
 */
abstract class CraftTestCase extends TestCase
{
    private ?Transaction $tx = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tx = Craft::$app->getDb()->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->tx !== null && $this->tx->getIsActive()) {
            $this->tx->rollBack();
        }
        $this->tx = null;

        // Drop Craft's in-request element identity map so a rolled-back element
        // isn't served from memory to the next test.
        Craft::$app->getElements()->invalidateAllCaches();

        // Reset any faked TMDB client/config/image downloader injected via
        // FakeTmdb or FakeImages so it doesn't leak to a later test (the plugin
        // lazily rebuilds real ones on demand).
        (new \ReflectionProperty(Plugin::class, 'tmdb'))->setValue(Plugin::$plugin, null);
        (new \ReflectionProperty(Plugin::class, 'tmdbConfig'))->setValue(Plugin::$plugin, null);
        (new \ReflectionProperty(Plugin::class, 'imageDownloader'))->setValue(Plugin::$plugin, null);

        parent::tearDown();
    }
}
