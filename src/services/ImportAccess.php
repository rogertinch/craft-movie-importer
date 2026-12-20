<?php

namespace tinch\movieimporter\services;

use Craft;
use craft\elements\Entry;
use craft\elements\User;
use craft\models\Section;
use craft\services\UserPermissions;
use tinch\movieimporter\models\Settings;
use tinch\movieimporter\records\LinkRecord;

/** Permission and destination checks shared by previews, submission and workers. */
final class ImportAccess
{
    public const GENRE_SITE_ERROR = 'Genres will be skipped. Choose a genre section available on the primary site.';
    public const PEOPLE_SITE_ERROR = 'Credits will be skipped. Choose a people section available on the primary site.';

    /** @return list<string> Only warn for destinations the map actually uses. */
    public static function siteWarnings(Settings $settings): array
    {
        $primary = Craft::$app->getSites()->getPrimarySite()->id;
        $destinations = [
            self::GENRE_SITE_ERROR => $settings->genreFields() ? $settings->genreSectionId : null,
            self::PEOPLE_SITE_ERROR => $settings->peopleRoles() ? $settings->peopleSectionId : null,
        ];
        $warnings = [];
        foreach ($destinations as $message => $id) {
            $section = $id ? Craft::$app->getEntries()->getSectionById($id) : null;
            if ($section && !in_array($primary, $section->getSiteIds(), true)) {
                $warnings[] = Craft::t('movie-importer', $message);
            }
        }
        return $warnings;
    }

    /** Long-running workers may have cached the previous job's grants. */
    public static function workerActor(int $id): ?User
    {
        $actor = User::find()->id($id)->status(User::STATUS_ACTIVE)->one();
        $permissions = Craft::$app->getUserPermissions();
        if (method_exists($permissions, 'reset')) {
            $permissions->reset();
        } elseif ($actor && !$actor->admin) {
            // Before Craft 5.8.13 there is no public permission-cache reset.
            // Never use a cached grant that a fresh service cannot confirm.
            $known = $permissions->getPermissionsByUserId($id);
            $current = (new UserPermissions())->getPermissionsByUserId($id);
            if (array_diff($known, $current)) {
                return null;
            }
        }
        return $actor;
    }

    public static function allowed(?User $actor, ?Section $section): bool
    {
        $site = Craft::$app->getSites()->getPrimarySite();

        return $actor !== null && $actor->getStatus() === User::STATUS_ACTIVE
            && $section !== null && in_array($site->id, $section->getSiteIds(), true)
            && $actor->can('accessCp') && $actor->can('accessPlugin-movie-importer')
            && $actor->can("saveEntries:$section->uid")
            && (!Craft::$app->getIsMultiSite() || $actor->can("editSite:$site->uid"));
    }

    /**
     * Read-only candidates. Any miss goes through the original locked path,
     * including wrong-site, moved, deleted and inaccessible targets.
     *
     * @param list<int> $ids
     * @return array<int, Entry> keyed by TMDB ID
     */
    public static function linkedRelations(
        array $ids,
        string $kind,
        int $sectionId,
        int $typeId,
        int $siteId,
        ?User $actor,
    ): array {
        $entries = [];
        foreach (array_chunk(array_unique($ids), 100) as $chunk) {
            $links = LinkRecord::importedElementIds($chunk, $kind, $siteId);
            if (!$links) {
                continue;
            }
            $batch = Entry::find()->id(array_values($links))->siteId($siteId)->status(null)->indexBy('id')->all();
            foreach ($links as $tmdbId => $elementId) {
                $entry = $batch[$elementId] ?? null;
                if ($entry && self::matches($entry, $sectionId, $typeId, $siteId)
                    && (!$actor || Craft::$app->getElements()->canView($entry, $actor))) {
                    $entries[$tmdbId] = $entry;
                }
            }
        }
        return $entries;
    }

    public static function matches(Entry $entry, int $sectionId, int $typeId, int $siteId): bool
    {
        return $entry->getIsCanonical() && (int)$entry->sectionId === $sectionId
            && (int)$entry->typeId === $typeId && (int)$entry->siteId === $siteId;
    }

    public static function writable(Entry $entry, User $actor): bool
    {
        $section = $entry->getSection();
        $elements = Craft::$app->getElements();

        return self::allowed($actor, $section)
            && ($entry->id ? $elements->canView($entry, $actor) : $actor->can("createEntries:$section->uid"))
            && $elements->canSave($entry, $actor);
    }

    public static function target(Settings $settings, ?Entry $existing): ?Entry
    {
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $section = $settings->defaultSectionId
            ? Craft::$app->getEntries()->getSectionById($settings->defaultSectionId)
            : null;

        if (!$section || !in_array($siteId, $section->getSiteIds(), true)) {
            return null;
        }

        foreach ($section->getEntryTypes() as $type) {
            if ($type->handle !== $settings->defaultEntryTypeHandle) {
                continue;
            }
            if ($existing) {
                return self::matches($existing, $section->id, $type->id, $siteId) ? $existing : null;
            }
            if ($section->type === Section::TYPE_SINGLE) {
                return null;
            }

            $entry = new Entry();
            $entry->sectionId = $section->id;
            $entry->typeId = $type->id;
            $entry->siteId = $siteId;
            $entry->enabled = false;
            return $entry;
        }

        return null;
    }

    /** Compare the approved mapping and writable values, even for edits in the same second. */
    public static function fingerprint(Settings $settings, Entry $target): string
    {
        $config = $settings->getAttributes(null, ['apiKey']);
        $mapped = array_keys($settings->movieMap + $settings->imageMap + $settings->relationRoles());
        $values = $target->id ? $target->getSerializedFieldValues($mapped) : [];

        return hash('sha256', json_encode([
            $config, $target->sectionId, $target->typeId, $target->siteId,
            $target->id, $target->id ? $target->uid : null, $target->title, $target->enabled,
            $target->dateUpdated?->getTimestamp(), $values,
        ], JSON_THROW_ON_ERROR));
    }
}
