<?php

namespace tinch\movieimporter\models;

use craft\base\Model;
use craft\helpers\App;

class Settings extends Model
{
    /**
     * TMDB API key. Accepts an env placeholder such as $TMDB_API_KEY.
     */
    public string $apiKey = '';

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

    public string $posterSize = 'w780';

    public string $backdropSize = 'w1280';

    public string $logoSize = 'w500';

    public function getResolvedApiKey(): string
    {
        return App::parseEnv($this->apiKey) ?: '';
    }

    protected function defineRules(): array
    {
        return [
            [['apiKey'], 'required'],
            [['apiKey', 'defaultEntryTypeHandle'], 'string'],
            [['apiKey'], 'validateApiKeyIsEnvReference'],
            [['defaultSectionId'], 'integer'],
            [['movieMap'], 'safe'],
            [['posterSize', 'backdropSize', 'logoSize'], 'string'],
            [['imageMap'], 'safe'],
            [['genreSectionId'], 'integer'],
            [['genreEntryTypeHandle', 'genreFieldHandle'], 'string'],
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

        if (preg_match('/^\$\w+$/', $value) === 1 || preg_match('/^\$\{\w+}$/', $value) === 1) {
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
}
