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
    public const TYPE_GENRE = 'genre';

    // The image link types are the same values ImageMap validates against;
    // alias them so the strings have a single source of truth.
    public const TYPE_POSTER = ImageMap::TYPE_POSTER;
    public const TYPE_BACKDROP = ImageMap::TYPE_BACKDROP;

    public static function tableName(): string
    {
        return '{{%movieimporter_links}}';
    }

    /**
     * The subset of the given TMDB ids that already have a link of this type
     * on this site — the batch form of the identity ImportService resolves per
     * import, so "is this already imported?" is answered by one indexed query
     * in one place rather than re-encoded at each call site.
     *
     * @param list<int> $tmdbIds
     * @return list<int>
     */
    public static function importedTmdbIds(array $tmdbIds, string $type, int $siteId): array
    {
        if ($tmdbIds === []) {
            return [];
        }

        return array_map('intval', static::find()
            ->select(['tmdbId'])
            ->where(['tmdbId' => $tmdbIds, 'type' => $type, 'siteId' => $siteId])
            ->column());
    }
}
