<?php

namespace tinch\movieimporter\services;

use Craft;
use craft\elements\Entry;
use craft\models\Section;
use DateTime;
use Throwable;
use tinch\movieimporter\models\FieldMap;
use tinch\movieimporter\models\ImportResult;
use tinch\movieimporter\models\Settings;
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
            return $this->save($movie, $tmdbId, $settings);
        } catch (Throwable $e) {
            return ImportResult::failed($e->getMessage());
        }
    }

    private function save(MovieDetail $movie, int $tmdbId, Settings $settings): ImportResult
    {
        $section = Craft::$app->getEntries()->getSectionById($settings->defaultSectionId);

        if ($section === null) {
            return ImportResult::failed('The configured destination section no longer exists.');
        }

        $primarySite = Craft::$app->getSites()->getPrimarySite();

        // saveElement() throws UnsupportedSiteException when the section isn't
        // enabled for the given site, and the broad catch around import() turns
        // that into an opaque failure. Checking explicitly lets the operator
        // see exactly what to fix instead of a generic error.
        if (!in_array($primarySite->id, $section->getSiteIds(), true)) {
            return ImportResult::failed(
                "The “{$section->name}” section is not enabled for the primary site " .
                "(“{$primarySite->name}”). Enable it in Settings → Sections before importing.",
            );
        }

        $siteId = $primarySite->id;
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
            $entry = $this->newEntry($section, $settings->defaultEntryTypeHandle, $siteId);

            if ($entry === null) {
                return ImportResult::failed('The configured entry type no longer exists.');
            }
        }

        $warnings = $this->applyFields($entry, $movie, FieldMap::fromArray($settings->movieMap));

        // TMDB owns the title on every import, matching how mapped fields
        // already behave: a non-null TMDB value overwrites local edits.
        $entry->title = $movie->title;

        // If the destination entry type has neither a title field nor a title
        // format, Entry::updateTitle() forces $this->title = null on save (see
        // vendor/craftcms/cms/src/elements/Entry.php updateTitle(), the
        // `if (!$entryType->titleFormat) { $this->title = null; }` branch), so
        // the assignment above is silently discarded and the movie lands as a
        // permanently untitled entry. saveElement() still returns true, so this
        // would otherwise pass unnoticed — surface it as a warning instead.
        $entryType = $entry->getType();
        if (!$entryType->hasTitleField && !$entryType->titleFormat) {
            $warnings[] = "The “{$entryType->name}” entry type has no title field or title format, " .
                'so the movie title was not saved. Add a Title field to the entry type ' .
                '(or set a title format) to store it.';
        }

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
     * A mapped field can be deleted, renamed, or retyped after the map is
     * saved. Skipping such a handle with a warning beats letting
     * setFieldValue() throw an UnknownPropertyException, or — for a field
     * whose type changed to relational — silently swallowing the value while
     * reporting success. The rest of the import still lands, and the editor is
     * told what was dropped.
     *
     * @return list<string>
     */
    private function applyFields(Entry $entry, MovieDetail $movie, FieldMap $map): array
    {
        $values = (new MappingService())->resolveScalars($movie, $map);
        $fieldLayout = $entry->getFieldLayout();
        $policy = new FieldMappingPolicy();
        $warnings = [];

        foreach ($values as $handle => $value) {
            $field = $fieldLayout?->getFieldByHandle($handle);

            if ($field === null) {
                $warnings[] = "Skipped mapped field “{$handle}”: no such field on this entry type.";
                continue;
            }

            // Mirrors the settings UI's field-type filter (settings.twig). A
            // mapping saved while the field accepted scalars can outlive a
            // change to a relational type; without this guard setFieldValue()
            // would silently drop the value and the import would still report
            // success.
            if (!$policy->isScalarMappable($field)) {
                $warnings[] = "Skipped mapped field “{$handle}”: its field type no longer accepts a text value.";
                continue;
            }

            $entry->setFieldValue($handle, $value);
        }

        return $warnings;
    }

    private function newEntry(Section $section, string $entryTypeHandle, int $siteId): ?Entry
    {
        foreach ($section->getEntryTypes() as $entryType) {
            if ($entryType->handle === $entryTypeHandle) {
                $entry = new Entry();
                $entry->sectionId = $section->id;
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
