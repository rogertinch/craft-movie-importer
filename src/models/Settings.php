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
     * TMDB path => Craft field handle.
     */
    public array $movieMap = [];

    public function getResolvedApiKey(): string
    {
        return App::parseEnv($this->apiKey) ?: '';
    }

    protected function defineRules(): array
    {
        return [
            [['apiKey'], 'required'],
            [['apiKey', 'defaultEntryTypeHandle'], 'string'],
            [['defaultSectionId'], 'integer'],
            [['movieMap'], 'safe'],
        ];
    }
}
