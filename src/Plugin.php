<?php

namespace tinch\movieimporter;

use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\events\RegisterUrlRulesEvent;
use craft\models\EntryType;
use craft\web\UrlManager;
use tinch\movieimporter\models\ImageMap;
use tinch\movieimporter\models\Settings;
use tinch\movieimporter\services\ImportAccess;
use tinch\movieimporter\services\ImportFailure;
use tinch\movieimporter\services\ImportMappingPolicy;
use tinch\movieimporter\services\ImportService;
use tinch\movieimporter\services\MappingOptionsBuilder;
use tinch\movieimporter\tmdb\ImageDownloader;
use tinch\movieimporter\tmdb\TmdbClient;
use tinch\movieimporter\tmdb\TmdbConfig;
use tinch\movieimporter\web\EntryIndexHook;
use yii\base\Event;

class Plugin extends BasePlugin
{
    public static Plugin $plugin;

    public string $schemaVersion = '1.1.1';
    public bool $hasCpSettings = true;
    public bool $hasCpSection = true;

    private ?TmdbClient $tmdb = null;
    private ?TmdbConfig $tmdbConfig = null;
    private ?ImageDownloader $imageDownloader = null;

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
                // Without this, a bare `movie-importer` CP request never
                // reaches DefaultController: craft\web\UrlManager has no
                // Yii-style "unmatched path becomes the route" fallback, so
                // an unmatched request falls through to _getTemplateRoute()
                // and renders src/templates/index.twig directly via
                // templates/render — bypassing requireImportPermission()
                // entirely. This rule is what makes the controller (and its
                // permission check) the thing that actually runs.
                $event->rules['movie-importer/bulk'] = 'movie-importer/default/bulk';
                $event->rules['movie-importer'] = 'movie-importer/default/index';
            },
        );

        // Craft has no PHP API for adding a button to an element index toolbar,
        // so this registers the client module that adds one — see EntryIndexHook
        // for why this hook cannot simply emit the markup.
        Craft::$app->getView()->hook(
            'cp.layouts.elementindex',
            [new EntryIndexHook(), 'handle'],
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
            fn(): string => $this->getSettings()->getResolvedApiKey(),
        );
    }

    public function beginImageOperation(): void
    {
        $this->tmdbConfig?->reset();
    }

    public function getTmdbConfig(): TmdbConfig
    {
        return $this->tmdbConfig ??= new TmdbConfig(
            $this->getTmdb(),
            static fn(string $key, callable $generate): array => Craft::$app->getCache()
                ->getOrSet($key, $generate, 86400),
        );
    }

    public function getImageDownloader(): ImageDownloader
    {
        // Bounded timeouts: image downloads run synchronously inside the queue
        // job, so a hung or slow TMDB image CDN would otherwise block the
        // worker on the socket for the OS default. Craft::createGuzzleClient()
        // sets no timeout of its own.
        return $this->imageDownloader ??= new ImageDownloader(
            Craft::createGuzzleClient(['timeout' => ImageDownloader::TIMEOUT, 'connect_timeout' => 5]),
        );
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    protected function settingsHtml(): ?string
    {
        $this->beginImageOperation();
        // What to fall back to is TmdbConfig's to know; when to fall back is
        // this method's, because only it knows an unreachable TMDB must still
        // render a usable settings screen.
        //
        // ImageMap's type values double as the group names TmdbConfig builds
        // "{$group}_sizes" from, which is what lets one list drive both. A
        // future image type whose TMDB configuration key differs from its
        // mapping value would break that silently.
        // 'profile' is deliberately NOT an ImageMap type. A headshot is written
        // to the PERSON entry by PersonRelationService, never to the movie via
        // applyImages(), so it has no place in the poster/backdrop/logo mapping
        // vocabulary — but its size names come from the same /configuration
        // payload under TMDB's own group name, so it rides the same lookup
        // rather than growing a second one.
        $sizeGroups = [...ImageMap::types(), 'profile'];

        $imageSizes = [];
        foreach ($sizeGroups as $group) {
            $imageSizes[$group] = TmdbConfig::fallbackSizes($group);
        }

        $settings = $this->getSettings()->resolved();
        $overrides = Craft::$app->getConfig()->getConfigFromFile('movie-importer');
        $overrideKeys = array_keys(array_intersect_key($overrides, $settings->getAttributes()));

        // Image sizes are shared across credentials. A cache hit says nothing about auth.
        $tmdbError = null;
        if ($settings->getResolvedApiKey() === '') {
            $tmdbError = Craft::t('movie-importer', 'The TMDB API key is missing in this environment. Check the environment variable.');
        } else {
            try {
                foreach ($sizeGroups as $group) {
                    $imageSizes[$group] = $this->getTmdbConfig()->sizes($group) ?: $imageSizes[$group];
                }
            } catch (\Throwable $e) {
                $reason = ImportFailure::reason($e);
                ImportFailure::report('settings', $reason);
                $tmdbError = ImportFailure::message($reason);
            }
        }

        // Never repopulate the form with a literal key from a file or rejected POST.
        if (!$settings->hasApiKeyReference()) {
            $settings->apiKey = '';
        }

        // One policy, shared. The builder consults it for every row and the
        // template consults it for the headshot cascade; it is a stateless set
        // of predicates, so a second instance bought nothing.
        $policy = new ImportMappingPolicy();
        $builder = new MappingOptionsBuilder($policy);

        // Null whenever the section or entry type is unset or has been deleted —
        // the three states the template already renders explanatory copy for.
        $targetType = $this->resolveTargetEntryType($settings);

        return Craft::$app->getView()->renderTemplate('movie-importer/settings', [
            'settings' => $settings,
            'siteWarnings' => ImportAccess::siteWarnings($settings),
            'policy' => $policy,
            'tmdbError' => $tmdbError,
            'overrideKeys' => $overrideKeys,
            'imageSizes' => $imageSizes,
            'mappingTables' => $targetType !== null
                ? $builder->tablesForEntryType($targetType, $settings)
                : [],
        ]);
    }

    /**
     * The SAVED movie entry type, or null when the section or entry type is
     * unset or no longer exists. Resolved here rather than in Twig so the
     * template and the table builder cannot disagree about which entry type
     * they describe.
     */
    private function resolveTargetEntryType(Settings $settings): ?EntryType
    {
        if ($settings->defaultSectionId === null || !$settings->defaultEntryTypeHandle) {
            return null;
        }

        $section = Craft::$app->getEntries()->getSectionById($settings->defaultSectionId);

        if ($section === null) {
            return null;
        }

        foreach ($section->getEntryTypes() as $entryType) {
            if ($entryType->handle === $settings->defaultEntryTypeHandle) {
                return $entryType;
            }
        }

        return null;
    }
}
