<?php

namespace tinch\movieimporter\services;

use Craft;
use craft\elements\Entry;
use DateTime;
use Throwable;
use tinch\movieimporter\models\FieldMap;
use tinch\movieimporter\models\ImportResult;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\tmdb\dto\MovieDetail;
use tinch\movieimporter\tmdb\TmdbNotFoundException;
use yii\base\Component;

final class ImportService extends Component
{
    public function import(int $tmdbId): ImportResult
    {
        $settings = Plugin::$plugin->getSettings();

        if ($settings->defaultSectionId === null || $settings->defaultEntryTypeHandle === null) {
            return ImportResult::failed('No destination section or entry type is configured.');
        }

        try {
            $movie = Plugin::$plugin->getTmdb()->getMovie($tmdbId);
        } catch (TmdbNotFoundException) {
            return ImportResult::notFound($tmdbId);
        } catch (Throwable $e) {
            return ImportResult::failed($e->getMessage());
        }

        // Everything below touches the database. Wrapping it keeps the
        // import(): ImportResult contract that ImportMovieJob relies on —
        // a thrown exception there would crash the job instead of being
        // recorded as a failure.
        try {
            return $this->save($movie, $tmdbId);
        } catch (Throwable $e) {
            return ImportResult::failed($e->getMessage());
        }
    }

    private function save(MovieDetail $movie, int $tmdbId): ImportResult
    {
        $settings = Plugin::$plugin->getSettings();
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $link = $this->findLink($tmdbId, $siteId);

        // status(null) is load-bearing: new entries are created disabled, and
        // ElementQuery defaults to enabled-only. Without it the update path
        // never finds a previously imported entry and every re-import creates
        // a duplicate, orphaning the last one.
        $entry = $link !== null
            ? Entry::find()->id($link->elementId)->siteId($siteId)->status(null)->one()
            : null;
        $isNew = $entry === null;

        if ($isNew) {
            $entry = $this->newEntry($settings->defaultSectionId, $settings->defaultEntryTypeHandle, $siteId);

            if ($entry === null) {
                return ImportResult::failed('The configured entry type no longer exists.');
            }
        }

        $warnings = $this->applyFields($entry, $movie, FieldMap::fromArray($settings->movieMap));

        // TMDB owns the title on every import, matching how mapped fields
        // already behave: a non-null TMDB value overwrites local edits.
        $entry->title = $movie->title;

        if (!Craft::$app->getElements()->saveElement($entry)) {
            return ImportResult::failed(
                'Entry validation failed: ' . implode('; ', $this->flattenErrors($entry->getErrors())),
            );
        }

        if (!$this->writeLink($tmdbId, (int)$entry->id, $siteId, $link)) {
            return ImportResult::failed(
                "Saved entry {$entry->id} but could not record its TMDB link. " .
                'Re-importing this movie would create a duplicate.',
            );
        }

        return $isNew
            ? ImportResult::created((int)$entry->id, $warnings)
            : ImportResult::updated((int)$entry->id, $warnings);
    }

    /**
     * A mapped field can be deleted or renamed after the map is saved.
     * Skipping an unknown handle with a warning beats letting
     * setFieldValue() throw an UnknownPropertyException — the rest of the
     * import still lands, and the editor is told what was dropped.
     *
     * @return list<string>
     */
    private function applyFields(Entry $entry, MovieDetail $movie, FieldMap $map): array
    {
        $values = (new MappingService())->resolveScalars($movie, $map);
        $fieldLayout = $entry->getFieldLayout();
        $warnings = [];

        foreach ($values as $handle => $value) {
            if ($fieldLayout === null || $fieldLayout->getFieldByHandle($handle) === null) {
                $warnings[] = "Skipped mapped field “{$handle}”: no such field on this entry type.";
                continue;
            }

            $entry->setFieldValue($handle, $value);
        }

        return $warnings;
    }

    private function newEntry(int $sectionId, string $entryTypeHandle, int $siteId): ?Entry
    {
        $section = Craft::$app->getEntries()->getSectionById($sectionId);

        if ($section === null) {
            return null;
        }

        foreach ($section->getEntryTypes() as $entryType) {
            if ($entryType->handle === $entryTypeHandle) {
                $entry = new Entry();
                $entry->sectionId = $sectionId;
                $entry->typeId = $entryType->id;
                $entry->siteId = $siteId;
                $entry->enabled = false;

                return $entry;
            }
        }

        return null;
    }

    private function findLink(int $tmdbId, int $siteId): ?LinkRecord
    {
        return LinkRecord::findOne([
            'tmdbId' => $tmdbId,
            'type' => LinkRecord::TYPE_MOVIE,
            'siteId' => $siteId,
        ]);
    }

    /**
     * Assigns a DateTime rather than a formatted string: craft\db\ActiveRecord
     * routes attributes through Db::prepareValueForDb(), which converts a
     * DateTimeInterface to UTC but passes a 'Y-m-d H:i:s' string through raw —
     * storing site-local time in a UTC column on any non-UTC install.
     */
    private function writeLink(int $tmdbId, int $elementId, int $siteId, ?LinkRecord $existing): bool
    {
        $link = $existing ?? new LinkRecord();
        $link->tmdbId = $tmdbId;
        $link->elementId = $elementId;
        $link->type = LinkRecord::TYPE_MOVIE;
        $link->siteId = $siteId;
        $link->lastImported = new DateTime();

        return $link->save();
    }

    /**
     * @return list<string>
     */
    private function flattenErrors(array $errors): array
    {
        $flat = [];

        foreach ($errors as $attribute => $messages) {
            foreach ((array)$messages as $message) {
                $flat[] = "{$attribute}: {$message}";
            }
        }

        return $flat;
    }
}
