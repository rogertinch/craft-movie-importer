<?php

namespace tinch\movieimporter\records;

use craft\db\ActiveRecord;
use DateTime;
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
    public const TYPE_PROFILE = 'profile';
    public const TYPE_GENRE = 'genre';

    // The image link types are the same values ImageMap validates against;
    // alias them so the strings have a single source of truth.
    public const TYPE_POSTER = ImageMap::TYPE_POSTER;
    public const TYPE_BACKDROP = ImageMap::TYPE_BACKDROP;
    public const TYPE_LOGO = ImageMap::TYPE_LOGO;

    public static function tableName(): string
    {
        return '{{%movieimporter_links}}';
    }

    /**
     * The link for one TMDB id, if this site already has it — the single-row
     * form of the identity the batch method below resolves. Both exist so the
     * `tmdbId + type + siteId` triple is written once rather than re-encoded at
     * each call site, which is why every reader goes through here rather than
     * through a per-service wrapper of its own.
     */
    public static function forTmdbId(int $tmdbId, string $type, int $siteId): ?self
    {
        /** @var self|null */
        return static::findOne([
            'tmdbId' => $tmdbId,
            'type' => $type,
            'siteId' => $siteId,
        ]);
    }

    /**
     * Record that a TMDB id now resolves to a Craft element, creating the link
     * or updating the one passed in. The write half of the identity the two
     * readers above resolve, kept beside them so the `tmdbId + type + siteId`
     * triple is written in one place — every type goes through here, whichever
     * service owns it.
     *
     * lastImported is assigned a DateTime rather than a formatted string:
     * craft\db\ActiveRecord routes attributes through Db::prepareValueForDb(),
     * which converts a DateTimeInterface to UTC but passes a 'Y-m-d H:i:s'
     * string through raw — storing site-local time in a UTC column on any
     * non-UTC install.
     */
    public static function write(
        int $tmdbId,
        int $elementId,
        string $type,
        int $siteId,
        ?self $existing = null,
    ): bool {
        $link = $existing ?? new static();
        $link->tmdbId = $tmdbId;
        $link->elementId = $elementId;
        $link->type = $type;
        $link->siteId = $siteId;
        $link->lastImported = new DateTime();

        return $link->save();
    }

    /**
     * The elements the given TMDB ids already link to, keyed by TMDB id — the
     * batch form of the identity ImportService resolves per import, so "is this
     * already imported, and what did it become?" is answered by one indexed
     * query in one place rather than re-encoded at each call site.
     *
     * The keys alone answer "is this imported?"; the values are what lets a
     * search result link straight to the entry instead of to a section index.
     *
     * @param list<int> $tmdbIds
     * @return array<int, int> tmdbId => elementId
     */
    public static function importedElementIds(array $tmdbIds, string $type, int $siteId): array
    {
        if ($tmdbIds === []) {
            return [];
        }

        // Query::column() honours indexBy, so this is the map directly.
        return array_map('intval', static::find()
            ->select(['elementId'])
            ->where(['tmdbId' => $tmdbIds, 'type' => $type, 'siteId' => $siteId])
            ->indexBy('tmdbId')
            ->column());
    }
}
