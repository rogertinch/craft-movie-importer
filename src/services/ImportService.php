<?php

namespace tinch\movieimporter\services;

use Craft;
use craft\base\FieldInterface;
use craft\elements\Entry;
use craft\models\FieldLayout;
use craft\models\Section;
use craft\models\Site;
use Throwable;
use tinch\movieimporter\models\FieldMap;
use tinch\movieimporter\models\ImageMap;
use tinch\movieimporter\models\ImportResult;
use tinch\movieimporter\models\PeopleMap;
use tinch\movieimporter\models\Settings;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\tmdb\dto\MovieDetail;
use tinch\movieimporter\tmdb\TmdbNotFoundException;
use yii\base\Component;

final class ImportService extends Component
{
    use FlattensModelErrors;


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
        $link = LinkRecord::forTmdbId($tmdbId, LinkRecord::TYPE_MOVIE, $siteId);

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
            $this->applyImages($entry, $movie, $tmdbId, $primarySite, $settings, $policy),
        );

        $warnings = array_merge(
            $warnings,
            $this->applyGenres($entry, $movie, $siteId, $settings, $policy),
        );

        $warnings = array_merge(
            $warnings,
            $this->applyPeople($entry, $movie, $primarySite, $settings, $policy),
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

        if (!LinkRecord::write($tmdbId, (int)$entry->id, LinkRecord::TYPE_MOVIE, $siteId, $link)) {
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

    /**
     * Downloads mapped poster/backdrop/logo images and relates them to the
     * entry. Images are downloaded once: a links row (type poster/backdrop/logo)
     * records the asset, and a re-import with a still-existing asset re-relates
     * it without re-downloading. Every failure is a warning — the entry still
     * saves.
     *
     * @return list<string>
     */
    private function applyImages(
        Entry $entry,
        MovieDetail $movie,
        int $tmdbId,
        Site $primarySite,
        Settings $settings,
        ImportMappingPolicy $policy,
    ): array {
        $warnings = [];
        $siteId = $primarySite->id;
        $fieldLayout = $entry->getFieldLayout();

        $specs = [
            LinkRecord::TYPE_POSTER => ['path' => $movie->posterPath, 'size' => $settings->posterSize],
            LinkRecord::TYPE_BACKDROP => ['path' => $movie->backdropPath, 'size' => $settings->backdropSize],
            // Unlike the two above, TMDB designates no primary logo, so this one
            // is chosen — by site language, then English, then TMDB's own rank.
            // Taking the site rather than its id is what puts that language in
            // reach; the caller already holds it.
            LinkRecord::TYPE_LOGO => [
                'path' => $movie->logoPath($primarySite->language),
                'size' => $settings->logoSize,
            ],
        ];

        $assets = new AssetImportService();

        // ImageMap filters the raw settings to known types (poster/backdrop/logo),
        // so $specs[$type] below is always defined — no stale-type guard needed.
        // That invariant is why a new image type must be added to BOTH ImageMap::types()
        // and $specs above; adding it to only the former reaches this line undefined.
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

            $assetId = $assets->relate($entry, $field, $tmdbId, $type, $spec['path'], $spec['size'], $siteId, $warnings);
            if ($assetId !== null) {
                $entry->setFieldValue($handle, [$assetId]);
            }
        }

        return $warnings;
    }

    /**
     * Relates the movie's TMDB genres as find-or-create entries on every mapped
     * Entries field — more than one field can receive genres. Optional: does
     * nothing unless all three genre settings are configured. Union-merges with
     * each field's current relations so a genre an editor added by hand is
     * never removed on re-import. Every problem is a warning; genres never
     * fail the import.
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
        $genreHandles = $settings->genreFields();

        if ($genreHandles === []) {
            return []; // no field asks for genres — nothing to do
        }

        // A field DOES ask for genres but the destination is unset. This used
        // to fall into the same silent `return []` as "not configured", so
        // neither the queue log nor the settings screen said anything and the
        // field stayed empty forever. The two states are not the same: one is a
        // choice, the other is a broken mapping.
        if ($settings->genreSectionId === null || $settings->genreEntryTypeHandle === null) {
            return [Craft::t('movie-importer', 'Genres were not imported: no genre section or entry type is configured in Movie Importer’s settings.')];
        }

        $warnings = [];
        $fieldLayout = $entry->getFieldLayout();
        $eligible = [];

        // Filter to fields that exist and accept entries BEFORE resolving, so a
        // stale mapping never creates genre entries for a field that will then
        // be skipped — the same ordering applyPeople() uses.
        foreach ($genreHandles as $handle) {
            $field = $this->resolveMappableField(
                $fieldLayout,
                $handle,
                $policy->isEntriesRelation(...),
                'genre relation',
                'related entries',
                $warnings,
            );

            if ($field !== null) {
                $eligible[] = $handle;
            }
        }

        if ($eligible === []) {
            return $warnings;
        }

        // Resolved once for the whole movie, then related to each eligible
        // field: the genre entries are identical, only the relation differs.
        $resolution = (new GenreRelationService())->resolveIds($movie, $settings, $siteId);
        $warnings = array_merge($warnings, $resolution->warnings);

        if ($resolution->ids === []) {
            return $warnings;
        }

        foreach ($eligible as $handle) {
            // Union merge: keep whatever's already related, add the resolved
            // genres. status(null) is load-bearing —
            // BaseRelationField::normalizeValue() builds this query with
            // ElementQuery's enabled-only default, so without it a genre an
            // editor hand-related but disabled is invisible here and
            // setFieldValue() below silently deletes the relation.
            $existingIds = array_map('intval', $entry->getFieldValue($handle)->status(null)->ids());
            $entry->setFieldValue($handle, array_values(array_unique([...$existingIds, ...$resolution->ids])));
        }

        return $warnings;
    }

    /**
     * Relates the movie's credited people as find-or-create entries on the
     * mapped Entries fields, one role slot per field. Optional: does nothing
     * unless the section, entry type and a non-empty map are all configured.
     * Union-merges with each field's current relations so a person an editor
     * added by hand is never removed on re-import. Every problem is a warning;
     * people never fail the import.
     *
     * @return list<string>
     */
    private function applyPeople(
        Entry $entry,
        MovieDetail $movie,
        Site $site,
        Settings $settings,
        ImportMappingPolicy $policy,
    ): array {
        $map = PeopleMap::fromArray($settings->peopleRoles());

        if ($map->isEmpty()) {
            return []; // no field asks for credits — nothing to do
        }

        // See applyGenres(): a mapped role with no destination is a broken
        // mapping, not an unconfigured one, and must not fail silently.
        if ($settings->peopleSectionId === null || $settings->peopleEntryTypeHandle === null) {
            return [Craft::t('movie-importer', 'Cast and crew were not imported: no people section or entry type is configured in Movie Importer’s settings.')];
        }

        $warnings = [];
        $fieldLayout = $entry->getFieldLayout();
        $eligible = [];

        // Filter to fields that exist and accept entries BEFORE resolving, so a
        // stale mapping never creates person entries for a field that will then
        // be skipped.
        foreach ($map->toArray() as $handle => $role) {
            $field = $this->resolveMappableField(
                $fieldLayout,
                $handle,
                $policy->isEntriesRelation(...),
                'people relation',
                'related entries',
                $warnings,
            );

            if ($field !== null) {
                $eligible[$handle] = $role;
            }
        }

        if ($eligible === []) {
            return $warnings;
        }

        $resolution = (new PersonRelationService())->resolve($movie, $eligible, $settings, $site);
        $warnings = array_merge($warnings, $resolution->warnings);

        foreach ($resolution->idsByHandle as $handle => $ids) {
            if ($ids === []) {
                continue;
            }

            // Union merge, as for genres: keep whatever's already related.
            // status(null) is load-bearing here too — see the comment at the
            // genre call site.
            $existingIds = array_map('intval', $entry->getFieldValue($handle)->status(null)->ids());
            $entry->setFieldValue($handle, array_values(array_unique([...$existingIds, ...$ids])));
        }

        return $warnings;
    }
}
