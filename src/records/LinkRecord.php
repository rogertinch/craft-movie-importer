<?php

namespace tinch\movieimporter\records;

use craft\db\ActiveRecord;
use tinch\movieimporter\models\ImageMap;

/**
 * @property int $id
 * @property int $tmdbId
 * @property int $elementId
 * @property string $type
 * @property int $siteId
 * @property string|null $lastImported
 */
class LinkRecord extends ActiveRecord
{
    public const TYPE_MOVIE = 'movie';
    public const TYPE_PERSON = 'person';

    // The image link types are the same values ImageMap validates against;
    // alias them so the strings have a single source of truth.
    public const TYPE_POSTER = ImageMap::TYPE_POSTER;
    public const TYPE_BACKDROP = ImageMap::TYPE_BACKDROP;

    public static function tableName(): string
    {
        return '{{%movieimporter_links}}';
    }
}
