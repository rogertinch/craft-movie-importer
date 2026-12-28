<?php

namespace tinch\movieimporter\models;

use Craft;
use craft\base\Model;
use craft\helpers\App;
use tinch\movieimporter\services\Destination;
use tinch\movieimporter\services\RefreshReview;

class Settings extends Model
{
    /**
     * The relation role meaning "this field receives the movie's genres".
     *
     * Lives here rather than on PeopleMap because relationMap is the setting
     * that spans both vocabularies. It can never collide with a credit role:
     * PeopleMap::roles() is Credit::ROLE_CAST ('cast') plus job:/dept:-prefixed
     * strings, so 'genre' is not among them.
     */
    public const ROLE_GENRE = 'genre';

    /**
     * TMDB API key. Accepts an env placeholder such as $TMDB_API_KEY.
     */
    public string $apiKey = '';

    /** Opt-in field review. Full imports retain their existing rules and review tokens. */
    public bool $selectiveRefresh = false;

    /**
     * Section that imported movies are created in.
     */
    public ?int $defaultSectionId = null;

    /**
     * Entry type handle used for new movie entries.
     */
    public ?string $defaultEntryTypeHandle = null;

    /**
     * Craft field handle => TMDB path.
     */
    public array $movieMap = [];

    /**
     * Craft Assets field handle => 'poster' | 'backdrop' | 'logo'.
     */
    public array $imageMap = [];

    public const ARTWORK_REUSE = 'reuse';
    public const ARTWORK_PRESERVE = 'preserve';
    public const ARTWORK_REFRESH = 'refresh';
    public string $artworkPolicy = self::ARTWORK_REUSE;

    /**
     * Section that imported genres are created in as related entries.
     */
    public ?int $genreSectionId = null;

    /**
     * Entry type handle used for new genre entries.
     */
    public ?string $genreEntryTypeHandle = null;

    /**
     * Entries field on the movie entry type that holds the genre relation.
     */
    public ?string $genreFieldHandle = null;

    /**
     * Section that imported people are created in as related entries.
     */
    public ?int $peopleSectionId = null;

    /**
     * Entry type handle used for new person entries.
     */
    public ?string $peopleEntryTypeHandle = null;

    /**
     * Craft Entries field handle on the movie entry type => credit role
     * ('cast' | 'job:<Job>' | 'dept:<Department>').
     */
    public array $peopleMap = [];

    /**
     * Craft field handle on the movie entry type => relation role.
     * 'genre' | 'cast' | 'job:<Job>' | 'dept:<Department>'.
     *
     * Supersedes genreFieldHandle and peopleMap, which remain declared only so
     * an install saved before this key existed can be folded forward by
     * resolveRelationMap(). Both are dropped from project config on the first
     * save made through the current settings screen, because the form does not
     * post them and Plugins::savePluginSettings() serialises
     * toArray(array_keys($settings)) — the posted keys only.
     */
    public array $relationMap = [];

    /**
     * Maximum people related per role slot, applied after dedup by person id.
     * A film's crew runs to hundreds of entries (measured: 736 on Inception),
     * so this is not optional.
     */
    public int $peopleLimit = 10;

    /**
     * Assets field on the PERSON entry type that receives the headshot.
     */
    public ?string $personImageFieldHandle = null;

    public string $posterSize = 'w780';

    public string $backdropSize = 'w1280';

    public string $logoSize = 'w500';

    public string $profileSize = 'w185';

    // New settings forms post only UIDs. Numeric IDs and handles above
    // remain readable for existing installations and configuration files.
    public ?string $defaultSectionUid = null;
    public ?string $defaultEntryTypeUid = null;
    public ?string $genreSectionUid = null;
    public ?string $genreEntryTypeUid = null;
    public ?string $peopleSectionUid = null;
    public ?string $peopleEntryTypeUid = null;

    /** Resolve portable settings at use time, after Project Config has loaded. */
    public function resolved(): self
    {
        $settings = clone $this;
        $entries = Craft::$app->getEntries();
        $overrides = null;
        foreach (['default', 'genre', 'people'] as $group) {
            $sectionUid = $this->{$group . 'SectionUid'};
            $typeUid = $this->{$group . 'EntryTypeUid'};
            // Craft merges the config file per key. An old override may
            // therefore coexist with a newer UID from Project Config.
            $sectionKey = $group . 'SectionId';
            $typeKey = $group . 'EntryTypeHandle';
            if (($sectionUid !== null && $this->$sectionKey !== null)
                || ($typeUid !== null && $this->$typeKey !== null)) {
                $overrides ??= Craft::$app->getConfig()->getConfigFromFile('movie-importer');
                if (array_key_exists($sectionKey, $overrides) && !array_key_exists($group . 'SectionUid', $overrides)) {
                    $sectionUid = $settings->{$group . 'SectionUid'} = null;
                }
                if (array_key_exists($typeKey, $overrides) && !array_key_exists($group . 'EntryTypeUid', $overrides)) {
                    $typeUid = $settings->{$group . 'EntryTypeUid'} = null;
                }
            }
            if ($sectionUid !== null) {
                $settings->{$group . 'SectionId'} = $entries->getSectionByUid($sectionUid)?->id;
            }
            if ($typeUid !== null) {
                $settings->$typeKey = Destination::resolve(
                    $settings->$sectionKey, null, Craft::$app->getSites()->getPrimarySite()->id, $typeUid,
                )->entryType?->handle;
            }
        }

        return $settings;
    }

    /** Only show the action for destinations that can keep the existing title. */
    public function canReviewChanges(): bool
    {
        if (!$this->selectiveRefresh || !$this->movieMap) {
            return false;
        }
        $destination = Destination::resolve(
            $this->defaultSectionId, $this->defaultEntryTypeHandle, Craft::$app->getSites()->getPrimarySite()->id,
        );
        return $destination->available() && $destination->entryType->hasTitleField
            && RefreshReview::fields($this, $destination->entryType->getFieldLayout()) !== [];
    }

    /** Version the import rules rendered on a CP page without exposing settings or credentials. */
    public function rulesVersion(): string
    {
        return hash('sha256', json_encode([
            Craft::$app->getSites()->getPrimarySite()->id,
            $this->getAttributes(null, ['apiKey', 'selectiveRefresh']),
        ], JSON_THROW_ON_ERROR));
    }

    public function getResolvedApiKey(): string
    {
        $key = App::parseEnv($this->apiKey);
        return is_string($key) && !str_starts_with(trim($key), '$') ? trim($key) : '';
    }

    public function hasApiKeyReference(): bool
    {
        return preg_match('/^\$(?:\w+|\{\w+\})$/D', $this->apiKey) === 1;
    }

    protected function defineRules(): array
    {
        return [
            [['apiKey'], 'required'],
            [['apiKey', 'defaultEntryTypeHandle'], 'string'],
            [['apiKey'], 'validateApiKeyIsEnvReference'],
            [['defaultSectionId'], 'integer'],
            [['defaultSectionUid', 'defaultEntryTypeUid', 'genreSectionUid',
                'genreEntryTypeUid', 'peopleSectionUid', 'peopleEntryTypeUid'], 'string', 'max' => 36],
            [['selectiveRefresh'], 'boolean'],
            [['movieMap'], 'safe'],
            [['posterSize', 'backdropSize', 'logoSize', 'profileSize'], 'string'],
            [['imageMap'], 'safe'],
            [['artworkPolicy'], 'in', 'range' => [self::ARTWORK_REUSE, self::ARTWORK_PRESERVE, self::ARTWORK_REFRESH], 'skipOnEmpty' => false],
            [['genreSectionId'], 'integer'],
            [['genreEntryTypeHandle', 'genreFieldHandle'], 'string'],
            [['peopleSectionId'], 'integer'],
            [['peopleEntryTypeHandle', 'personImageFieldHandle'], 'string'],
            [['peopleMap'], 'safe'],
            [['relationMap'], 'safe'],
            [['peopleLimit'], 'integer', 'min' => 1, 'max' => 100],
        ];
    }

    /**
     * A literal key typed here is persisted into project.yaml and committed to
     * git. Craft\helpers\App::parseEnv() only treats a whole value matching
     * `$VAR_NAME` or `${VAR_NAME}` as an environment-variable reference (see
     * vendor/craftcms/cms/src/helpers/App.php parseEnv()/parseNestedEnv());
     * anything else — including a raw key — is returned unchanged and would
     * be resolved (and stored) as-is. Requiring one of those two forms is
     * what actually keeps the secret out of project config.
     */
    public function validateApiKeyIsEnvReference(string $attribute): void
    {
        $value = $this->$attribute;

        if ($value === '') {
            return;
        }

        if ($this->hasApiKeyReference()) {
            return;
        }

        // Yii::t(), not Craft::t(): Craft never overrides t() — both classes
        // inherit the identical method body from BaseYii, sharing its single
        // static $app property — so this behaves identically once the app is
        // bootstrapped. Under Pest, though, the global `Craft` class isn't
        // autoloadable at all (no bootstrap ever loads it), so Craft::t()
        // would fatal here; this model's validate() must keep running
        // without one — see tests/Pest.php.
        $this->addError($attribute, \Yii::t('movie-importer', 'Use an environment variable reference such as {example}.', [
            'example' => '$TMDB_API_KEY',
        ]));
    }

    /**
     * relationMap with the legacy genreFieldHandle/peopleMap folded in when it
     * is empty.
     *
     * NOT done in init(): craft\base\Plugin::getSettings() builds this model
     * with a bare `new Settings()` and only assigns project-config values
     * afterwards via setSettings() → setAttributes(), so an init() hook would
     * see an empty model and never fire.
     *
     * NOT memoized: Plugin::$plugin->getSettings() is a singleton that tests
     * mutate directly (tests/Integration/Support/SettingsReset.php), and a
     * cached fold would go stale on exactly the mutation that class exists to
     * make safe. The fold is a few array operations over at most a dozen
     * entries.
     *
     * @return array<string, string> handle => role
     */
    private function resolveRelationMap(): array
    {
        return $this->foldLegacyKeys()['map'];
    }

    /**
     * The one place the legacy fold is decided: which handle ends up with which
     * role, and which credit role a collision discarded.
     *
     * Both halves live here because they are two readings of a single rule, and
     * they have to agree. getShimDroppedRoles() used to re-derive "genre won, so
     * this credit role was dropped" from the raw properties independently — the
     * same decision expressed twice, in two shapes, with nothing binding them.
     * A change to one that missed the other would put the screen's warning out
     * of step with the mapping it describes, silently.
     *
     * @return array{map: array<string, string>, dropped: array<string, string>}
     */
    private function foldLegacyKeys(): array
    {
        if ($this->relationMap !== []) {
            // Already on the current key: nothing to fold, so nothing can have
            // been dropped by folding. This is what makes the screen's collision
            // warning disappear after the admin's first save.
            return ['map' => $this->relationMap, 'dropped' => []];
        }

        $map = [];
        $dropped = [];

        if ($this->genreFieldHandle) {
            $map[$this->genreFieldHandle] = self::ROLE_GENRE;
        }

        foreach ($this->peopleMap as $handle => $role) {
            // An empty role is what the phase-7 "—" option posts, and
            // PeopleMap::fromArray() already filters it at import time; folding
            // it here would resurrect it as a mapping that means nothing.
            if (!is_string($role) || trim($role) === '') {
                continue;
            }

            // Genre wins a collision — it is seeded above, before this loop, so
            // the only way a handle is already present is that it is the genre
            // field. Record what that cost, so the screen can name it.
            if (isset($map[$handle])) {
                $dropped[$handle] = $role;
                continue;
            }

            $map[$handle] = $role;
        }

        return ['map' => $map, 'dropped' => $dropped];
    }

    /**
     * The resolved relationMap: whatever is saved under the current key, or a
     * legacy genreFieldHandle/peopleMap folded forward when relationMap is
     * still empty. Public so the settings screen can round-trip a legacy
     * install's mapping under the CURRENT key when no entry type resolves and
     * no row exists to post it — genreFields()/peopleRoles() only reach the
     * table's rows, which render nothing in that state, so without this
     * accessor the round-trip loop had to read the raw (and, for a legacy
     * install, empty) relationMap property and the entire mapping was deleted
     * on the very save meant to fix a renamed or deleted entry type.
     *
     * @return array<string, string> handle => role
     */
    public function relationRoles(): array
    {
        return $this->resolveRelationMap();
    }

    /**
     * Field handles that receive the movie's genres. A list rather than a
     * single handle because relationMap, unlike the scalar genreFieldHandle it
     * replaces, can carry more than one.
     *
     * @return list<string>
     */
    public function genreFields(): array
    {
        $handles = [];

        foreach ($this->resolveRelationMap() as $handle => $role) {
            if ($role === self::ROLE_GENRE) {
                $handles[] = $handle;
            }
        }

        return $handles;
    }

    /**
     * Field handle => credit role, with genre mappings excluded. Shaped for
     * PeopleMap::fromArray().
     *
     * @return array<string, string>
     */
    public function peopleRoles(): array
    {
        $roles = [];

        foreach ($this->resolveRelationMap() as $handle => $role) {
            if ($role !== self::ROLE_GENRE) {
                $roles[$handle] = $role;
            }
        }

        return $roles;
    }

    /**
     * The credit role a legacy install lost to the genre/people collision,
     * keyed by field handle, so the settings screen can name it.
     *
     * Computed rather than stored: a public property would be assignable from a
     * stray post, because Plugins::savePluginSettings() calls
     * setAttributes($settings, false) — not safe-only.
     *
     * @return array<string, string>
     */
    public function getShimDroppedRoles(): array
    {
        return $this->foldLegacyKeys()['dropped'];
    }
}
