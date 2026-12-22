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
    private array $transports = [];
    private array $priorConfig;

    protected function configureDestination(): void
    {
        $settings = Plugin::$plugin->getSettings();
        $settings->setAttributes((new \tinch\movieimporter\models\Settings())->getAttributes(), false);
        $settings->apiKey = 'fixture';
        $settings->defaultSectionId = Seeder::moviesSectionId();
        $settings->defaultEntryTypeHandle = Seeder::moviesEntryTypeHandle();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->priorConfig = Plugin::$plugin->getSettings()->getAttributes();
        $this->transports = array_intersect_key(Plugin::$plugin->getComponents(), array_flip([
            'tmdbHttp', 'tmdb', 'tmdbConfig', 'imageDownloader',
        ]));
        Plugin::$plugin->setComponents($this->transports);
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

        Plugin::$plugin->setComponents($this->transports);
        Plugin::$plugin->getSettings()->setAttributes($this->priorConfig, false);
        parent::tearDown();
    }
}
