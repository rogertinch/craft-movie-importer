<?php

namespace tinch\movieimporter\services;

use Craft;
use craft\base\FieldInterface;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\fields\Assets;
use craft\models\FieldLayout;
use craft\models\Section;
use DateTime;
use Throwable;
use tinch\movieimporter\models\FieldMap;
use tinch\movieimporter\models\ImageMap;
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

        $policy = new ImportMappingPolicy();
        $warnings = $this->applyFields($entry, $movie, FieldMap::fromArray($settings->movieMap), $policy);

        $warnings = array_merge(
            $warnings,
            $this->applyImages($entry, $movie, $tmdbId, $siteId, $settings, $policy),
        );

        $warnings = array_merge(
            $warnings,
            $this->applyGenres($entry, $movie, $siteId, $settings, $policy),
        );

        // TMDB owns the title on every import, matching how mapped fields
        // already behave: a non-null TMDB value overwrites local edits.
        $entry->title = $movie->title;

        // If the entry type can't retain a title (no title field, no title
        // format), Entry::updateTitle() forces $this->title = null on save, so
        // the assignment above is silently discarded and the movie lands as a
        // permanently untitled entry. saveElement() still returns true, so this
        // would otherwise pass unnoticed — surface it as a warning instead. The
        // settings UI checks the same policy, so it warns on the same types.
        $entryType = $entry->getType();
        if (!$policy->storesTitle($entryType)) {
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
    private function applyFields(Entry $entry, MovieDetail $movie, FieldMap $map, ImportMappingPolicy $policy): array
    {
        $values = (new MappingService())->resolveScalars($movie, $map);
        $fieldLayout = $entry->getFieldLayout();
        $warnings = [];

        foreach ($values as $handle => $value) {
            $field = $this->resolveMappableField(
                $fieldLayout,
                $handle,
                $policy->isScalarMappable(...),
                'mapped field',
                'a text value',
                $warnings,
            );
            if ($field === null) {
                continue;
            }

            $entry->setFieldValue($handle, $value);
        }

        return $warnings;
    }

    /**
     * Resolves a mapped field handle to its field, or records a warning and
     * returns null. Shared by applyFields() and applyImages() so both report a
     * missing or wrongly-typed field identically, and both mirror the settings
     * UI's field-type filter: a mapping saved while the field was of a
     * compatible type can outlive a change to an incompatible one, and without
     * this guard setFieldValue() would silently drop the value while the import
     * still reported success.
     *
     * @param callable(FieldInterface):bool $isMappable
     * @param string $kind noun for the warning ("mapped field" | "image")
     * @param string $rejectReason what the field no longer accepts ("a text value" | "an image")
     * @param list<string> $warnings passed by reference
     */
    private function resolveMappableField(
        ?FieldLayout $fieldLayout,
        string $handle,
        callable $isMappable,
        string $kind,
        string $rejectReason,
        array &$warnings,
    ): ?FieldInterface {
        $field = $fieldLayout?->getFieldByHandle($handle);

        if ($field === null) {
            $warnings[] = "Skipped {$kind} “{$handle}”: no such field on this entry type.";
            return null;
        }

        if (!$isMappable($field)) {
            $warnings[] = "Skipped {$kind} “{$handle}”: its field type no longer accepts {$rejectReason}.";
            return null;
        }

        return $field;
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

    private function findLink(int $tmdbId, int $siteId, string $type = LinkRecord::TYPE_MOVIE): ?LinkRecord
    {
        return LinkRecord::findOne([
            'tmdbId' => $tmdbId,
            'type' => $type,
            'siteId' => $siteId,
        ]);
    }

    /**
     * Assigns a DateTime rather than a formatted string: craft\db\ActiveRecord
     * routes attributes through Db::prepareValueForDb(), which converts a
     * DateTimeInterface to UTC but passes a 'Y-m-d H:i:s' string through raw —
     * storing site-local time in a UTC column on any non-UTC install.
     */
    private function writeLink(
        int $tmdbId,
        int $elementId,
        int $siteId,
        ?LinkRecord $existing,
        string $type = LinkRecord::TYPE_MOVIE,
    ): bool {
        $link = $existing ?? new LinkRecord();
        $link->tmdbId = $tmdbId;
        $link->elementId = $elementId;
        $link->type = $type;
        $link->siteId = $siteId;
        $link->lastImported = new DateTime();

        return $link->save();
    }

    /**
     * Downloads mapped poster/backdrop images and relates them to the entry.
     * Images are downloaded once: a links row (type poster/backdrop) records the
     * asset, and a re-import with a still-existing asset re-relates it without
     * re-downloading. Every failure is a warning — the entry still saves.
     *
     * @return list<string>
     */
    private function applyImages(
        Entry $entry,
        MovieDetail $movie,
        int $tmdbId,
        int $siteId,
        Settings $settings,
        ImportMappingPolicy $policy,
    ): array {
        $warnings = [];
        $fieldLayout = $entry->getFieldLayout();

        $specs = [
            LinkRecord::TYPE_POSTER => ['path' => $movie->posterPath, 'size' => $settings->posterSize],
            LinkRecord::TYPE_BACKDROP => ['path' => $movie->backdropPath, 'size' => $settings->backdropSize],
        ];

        // ImageMap filters the raw settings to known types (poster/backdrop),
        // so $specs[$type] below is always defined — no stale-type guard needed.
        foreach (ImageMap::fromArray($settings->imageMap)->toArray() as $handle => $type) {
            $spec = $specs[$type];
            if ($spec['path'] === null) {
                continue; // this movie has no image of that kind
            }

            $field = $this->resolveMappableField(
                $fieldLayout,
                $handle,
                $policy->isImageMappable(...),
                'image',
                'an image',
                $warnings,
            );
            if ($field === null) {
                continue;
            }

            // Dedup: reuse an existing asset if its links row and element survive.
            $existing = $this->findLink($tmdbId, $siteId, $type);
            if ($existing !== null) {
                $asset = Asset::find()->id($existing->elementId)->siteId($siteId)->status(null)->one();
                if ($asset !== null) {
                    $entry->setFieldValue($handle, [$asset->id]);
                    continue;
                }
            }

            $assetId = $this->downloadAndCreateAsset($entry, $field, $tmdbId, $type, $spec['path'], $spec['size'], $warnings);
            if ($assetId === null) {
                continue; // a warning was already recorded
            }

            if (!$this->writeLink($tmdbId, $assetId, $siteId, $existing, $type)) {
                $warnings[] = "Saved the {$type} asset but could not record its link; re-import may duplicate it.";
            }
            $entry->setFieldValue($handle, [$assetId]);
        }

        return $warnings;
    }

    /**
     * Downloads one image and creates a Craft asset in the field's own upload
     * folder. Returns the new asset id, or null after recording a warning.
     *
     * @param list<string> $warnings passed by reference
     */
    private function downloadAndCreateAsset(
        Entry $entry,
        Assets $field,
        int $tmdbId,
        string $type,
        string $path,
        string $size,
        array &$warnings,
    ): ?int {
        try {
            $url = Plugin::$plugin->getTmdbConfig()->imageUrl($path, $size, $type);
        } catch (Throwable $e) {
            $warnings[] = "Could not resolve the {$type} image URL: {$e->getMessage()}";
            return null;
        }
        if ($url === null) {
            return null;
        }

        try {
            $downloaded = Plugin::$plugin->getImageDownloader()->download($url);
        } catch (Throwable $e) {
            $warnings[] = "Could not download the {$type} image: {$e->getMessage()}";
            return null;
        }

        // A temp file now exists on disk. On success Craft moves it into the
        // volume (and unlinks it); on any failure below it must be cleaned up,
        // so the single `finally` owns that rather than every early return.
        $assetId = null;
        try {
            try {
                $folderId = $field->resolveDynamicPathToFolderId($entry);
            } catch (Throwable $e) {
                $warnings[] = "Skipped the {$type} image: “{$field->handle}” has no resolvable upload location.";
                return null;
            }

            $asset = new Asset();
            $asset->tempFilePath = $downloaded->path;
            $asset->filename = "tmdb-{$tmdbId}-{$type}.{$downloaded->extension}";
            $asset->newFolderId = $folderId;
            $asset->avoidFilenameConflicts = true;
            $asset->setScenario(Asset::SCENARIO_CREATE);

            try {
                $saved = Craft::$app->getElements()->saveElement($asset);
            } catch (Throwable $e) {
                $warnings[] = "Could not save the {$type} asset: {$e->getMessage()}";
                return null;
            }
            if (!$saved) {
                $warnings[] = "Could not save the {$type} asset: " . implode('; ', $this->flattenErrors($asset->getErrors()));
                return null;
            }

            return $assetId = (int)$asset->id;
        } finally {
            if ($assetId === null) {
                @unlink($downloaded->path);
            }
        }
    }

    /**
     * Relates the movie's TMDB genres as find-or-create entries on the mapped
     * Entries field. Optional: does nothing unless all three genre settings are
     * configured. Union-merges with the field's current relations so a genre an
     * editor added by hand is never removed on re-import. Every problem is a
     * warning; genres never fail the import.
     *
     * @return list<string>
     */
    private function applyGenres(
        Entry $entry,
        MovieDetail $movie,
        int $siteId,
        Settings $settings,
        ImportMappingPolicy $policy,
    ): array {
        if ($settings->genreFieldHandle === null
            || $settings->genreSectionId === null
            || $settings->genreEntryTypeHandle === null) {
            return []; // genres not configured — nothing to do
        }

        $warnings = [];
        $field = $this->resolveMappableField(
            $entry->getFieldLayout(),
            $settings->genreFieldHandle,
            $policy->isGenreMappable(...),
            'genre relation',
            'related entries',
            $warnings,
        );
        if ($field === null) {
            return $warnings;
        }

        $resolution = (new GenreRelationService())->resolveIds($movie, $settings, $siteId);
        $warnings = array_merge($warnings, $resolution->warnings);

        if ($resolution->ids === []) {
            return $warnings;
        }

        // Union merge: keep whatever's already related, add the resolved genres.
        // getFieldValue() on a relational field returns an ElementQuery (empty
        // on a new entry, the persisted relations on an update); ids() is the
        // same read applyImages()'s setFieldValue([...]) pattern complements.
        $existingIds = array_map('intval', $entry->getFieldValue($settings->genreFieldHandle)->ids());
        $merged = array_values(array_unique([...$existingIds, ...$resolution->ids]));
        $entry->setFieldValue($settings->genreFieldHandle, $merged);

        return $warnings;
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
