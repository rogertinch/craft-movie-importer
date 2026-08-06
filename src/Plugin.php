<?php

namespace tinch\movieimporter;

use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\events\RegisterUrlRulesEvent;
use craft\web\UrlManager;
use tinch\movieimporter\models\Settings;
use tinch\movieimporter\services\ImportService;
use tinch\movieimporter\tmdb\TmdbClient;
use tinch\movieimporter\tmdb\TmdbConfig;
use yii\base\Event;

class Plugin extends BasePlugin
{
    public static Plugin $plugin;

    public string $schemaVersion = '1.0.0';
    public bool $hasCpSettings = true;

    private ?TmdbClient $tmdb = null;
    private ?TmdbConfig $tmdbConfig = null;

    public function init(): void
    {
        parent::init();
        self::$plugin = $this;

        $this->setComponents([
            'import' => ImportService::class,
        ]);

        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            static function (RegisterUrlRulesEvent $event): void {
                $event->rules['movie-importer/search'] = 'movie-importer/search/index';
                $event->rules['movie-importer/import'] = 'movie-importer/import/index';
            },
        );
    }

    public function getImport(): ImportService
    {
        return $this->get('import');
    }

    public function getTmdb(): TmdbClient
    {
        return $this->tmdb ??= new TmdbClient(
            Craft::createGuzzleClient(),
            $this->getSettings()->getResolvedApiKey(),
        );
    }

    public function getTmdbConfig(): TmdbConfig
    {
        return $this->tmdbConfig ??= new TmdbConfig(
            $this->getTmdb(),
            static fn(string $key, callable $generate): array => Craft::$app->getCache()
                ->getOrSet($key, $generate, 86400),
        );
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    protected function settingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate('movie-importer/settings', [
            'settings' => $this->getSettings(),
            'mappablePaths' => \tinch\movieimporter\tmdb\dto\MovieDetail::mappablePaths(),
        ]);
    }
}
