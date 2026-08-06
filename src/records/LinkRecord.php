<?php

namespace tinch\movieimporter\records;

use craft\db\ActiveRecord;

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
    public const TYPE_POSTER = 'poster';
    public const TYPE_BACKDROP = 'backdrop';

    public static function tableName(): string
    {
        return '{{%movieimporter_links}}';
    }
}
