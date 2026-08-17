<?php

namespace tinch\movieimporter;

use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\events\RegisterUrlRulesEvent;
use craft\web\UrlManager;
use tinch\movieimporter\models\ImageMap;
use tinch\movieimporter\models\PeopleMap;
use tinch\movieimporter\models\Settings;
use tinch\movieimporter\services\ImportMappingPolicy;
use tinch\movieimporter\services\ImportService;
use tinch\movieimporter\tmdb\dto\Credit;
use tinch\movieimporter\tmdb\dto\MovieDetail;
use tinch\movieimporter\tmdb\ImageDownloader;
use tinch\movieimporter\tmdb\TmdbClient;
use tinch\movieimporter\tmdb\TmdbConfig;
use tinch\movieimporter\web\EntryIndexHook;
use yii\base\Event;

class Plugin extends BasePlugin
{
    public static Plugin $plugin;

    public string $schemaVersion = '1.0.0';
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

    public function getImageDownloader(): ImageDownloader
    {
        // Bounded timeouts: image downloads run synchronously inside the queue
        // job, so a hung or slow TMDB image CDN would otherwise block the
        // worker on the socket for the OS default. Craft::createGuzzleClient()
        // sets no timeout of its own.
        return $this->imageDownloader ??= new ImageDownloader(
            Craft::createGuzzleClient(['timeout' => 15, 'connect_timeout' => 5]),
        );
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    protected function settingsHtml(): ?string
    {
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

        // One try around the whole loop, not one per type: TmdbConfig::config()
        // memoizes only on success, so per-type catches would fire one failed
        // HTTP request per image type where this fires one in total — on the
        // screen whose whole point is to stay usable when TMDB is unreachable.
        try {
            foreach ($sizeGroups as $group) {
                $imageSizes[$group] = $this->getTmdbConfig()->sizes($group) ?: $imageSizes[$group];
            }
        } catch (\Throwable) {
            // Keep the fallbacks assigned above.
        }

        return Craft::$app->getView()->renderTemplate('movie-importer/settings', [
            'settings' => $this->getSettings(),
            'mappablePaths' => MovieDetail::mappablePaths(),
            'policy' => new ImportMappingPolicy(),
            'imageSizes' => $imageSizes,
            // Values come from ImageMap (the single source shared with the
            // import and LinkRecord); only the labels live here.
            'imageTypeOptions' => [
                ['label' => Craft::t('movie-importer', 'Poster'), 'value' => ImageMap::TYPE_POSTER],
                ['label' => Craft::t('movie-importer', 'Backdrop'), 'value' => ImageMap::TYPE_BACKDROP],
                ['label' => Craft::t('movie-importer', 'Logo'), 'value' => ImageMap::TYPE_LOGO],
            ],
            'roleOptions' => self::roleOptions(),
        ]);
    }

    /**
     * The credit-role vocabulary the People region's per-field <select> offers,
     * in Craft's optgroup-flavoured options shape (an entry carrying `optgroup`
     * opens a group — see _includes/forms/select.twig).
     *
     * Built by walking PeopleMap::roles() rather than PeopleMap::JOBS and
     * ::DEPARTMENTS directly, for the same reason imageTypeOptions takes its
     * values from ImageMap: roles() is the list PeopleMap::fromArray()
     * validates against, so deriving the UI from it makes "offered" and
     * "accepted" the same set by construction. A role offered here but rejected
     * there would be silently dropped on save; a role accepted there but never
     * offered would be unreachable.
     *
     * Only the labels live here. The values stay Credit's own prefixed strings,
     * because those are compared verbatim against TMDB's job and department
     * names by Credit::matchesRole().
     *
     * @return list<array<string, string>>
     */
    private static function roleOptions(): array
    {
        $cast = [];
        $jobs = [];
        $departments = [];

        foreach (PeopleMap::roles() as $role) {
            if ($role === Credit::ROLE_CAST) {
                $cast[] = ['label' => Craft::t('movie-importer', 'Cast'), 'value' => $role];
            } elseif (str_starts_with($role, Credit::JOB_PREFIX)) {
                $jobs[] = [
                    'label' => Craft::t('movie-importer', substr($role, strlen(Credit::JOB_PREFIX))),
                    'value' => $role,
                ];
            } elseif (str_starts_with($role, Credit::DEPT_PREFIX)) {
                $departments[] = [
                    'label' => Craft::t('movie-importer', substr($role, strlen(Credit::DEPT_PREFIX))),
                    'value' => $role,
                ];
            }
        }

        return [
            ['optgroup' => Craft::t('movie-importer', 'Cast')],
            ...$cast,
            ['optgroup' => Craft::t('movie-importer', 'By job')],
            ...$jobs,
            ['optgroup' => Craft::t('movie-importer', 'By department')],
            ...$departments,
        ];
    }
}
