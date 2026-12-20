<?php

namespace tinch\movieimporter\services;

use Craft;
use craft\base\FieldInterface;
use craft\elements\Entry;
use craft\elements\User;
use craft\models\FieldLayout;
use craft\models\Site;
use Throwable;
use tinch\movieimporter\models\FieldMap;
use tinch\movieimporter\models\ImageMap;
use tinch\movieimporter\models\ImportResult;
use tinch\movieimporter\models\ImportState;
use tinch\movieimporter\models\PeopleMap;
use tinch\movieimporter\models\Settings;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\ImportAttempt;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\tmdb\dto\MovieDetail;
use tinch\movieimporter\tmdb\TmdbNotFoundException;
use tinch\movieimporter\tmdb\TmdbTransientException;
use yii\base\Component;

final class ImportService extends Component
{
    /** Trusted PHP entry point. CP submissions always use executeAttempt(). */
    public function import(int $tmdbId): ImportResult
    {
        try {
            $siteId = Craft::$app->getSites()->getPrimarySite()->id;
            return LinkRecord::locked($tmdbId, LinkRecord::TYPE_MOVIE, $siteId,
                fn() => $this->run($tmdbId, null, Craft::$app->getUser()->getIdentity()));
        } catch (Throwable) {
            ImportFailure::report('import', 'failed', $tmdbId);
            return ImportResult::failed(Craft::t('movie-importer', 'The movie could not be saved. Check the import logs.'));
        }
    }

    /** The worker owns the movie mutex for the lifetime of this attempt. */
    public function executeAttempt(ImportAttempt $attempt, User $actor, ?ImportBudget $budget = null): ImportResult
    {
        return $this->run($attempt->tmdbId, $attempt, $actor, $budget ?? new ImportBudget());
    }

    private function run(int $tmdbId, ?ImportAttempt $attempt, ?User $actor, ?ImportBudget $budget = null): ImportResult
    {
        Plugin::$plugin->beginImageOperation();
        $settings = Plugin::$plugin->getSettings()->resolved();
        if (!$settings->defaultSectionId || !$settings->defaultEntryTypeHandle) {
            return $this->conflict($attempt, 'No destination section or entry type is configured.');
        }

        $primarySite = Craft::$app->getSites()->getPrimarySite();
        $siteId = $primarySite->id;
        $link = LinkRecord::forTmdbId($tmdbId, LinkRecord::TYPE_MOVIE, $siteId);
        $existing = $link
            ? Entry::find()->id($link->elementId)->siteId($siteId)->status(null)->one()
            : null;
        if ($link && !$existing && LinkRecord::liveTargets([$link->elementId])) {
            return $this->conflict($attempt, 'The existing movie link needs review.');
        }
        $entry = ImportAccess::target($settings, $existing);
        if (!$entry || ($actor && !ImportAccess::writable($entry, $actor))) {
            return $this->conflict($attempt, 'The destination is unavailable or access has changed.');
        }
        if ($attempt && ($attempt->expectedId !== $existing?->id
            || !hash_equals($attempt->fingerprint, ImportAccess::fingerprint($settings, $entry)))) {
            return $this->conflict($attempt, 'The entry or mapping has changed since review.');
        }

        $people = PeopleMap::fromArray($settings->peopleRoles());
        $images = ImageMap::fromArray($settings->imageMap);
        try {
            $read = static fn() => Plugin::$plugin->getTmdb()->getMovie(
                $tmdbId,
                credits: !$people->isEmpty() && $settings->peopleSectionId !== null && $settings->peopleEntryTypeHandle !== null,
                images: in_array(ImageMap::TYPE_LOGO, $images->toArray(), true),
            );
            $movie = $budget ? $budget->fetch(
                $read,
                static fn($error, $number, $delay) => ImportFailure::report(
                    'movie-retry', ImportFailure::reason($error), $tmdbId, $attempt?->uid, $number, $delay,
                ),
            ) : $read();
        } catch (TmdbNotFoundException) {
            return ImportResult::notFound($tmdbId);
        } catch (Throwable $e) {
            $reason = ImportFailure::detailReason($e);
            ImportFailure::report('movie', $reason, $tmdbId, $attempt?->uid);
            return ImportResult::failed(
                ImportFailure::message($reason), $reason, $e instanceof TmdbTransientException ? $e->retryAfter : null,
            );
        }

        $isNew = $existing === null;
        if ($isNew && $actor) {
            $entry->setAuthor($actor);
        }
        $entry->title = $movie->title;
        $policy = new ImportMappingPolicy();
        $groups = [
            'fields' => $this->applyFields($entry, $movie, FieldMap::fromArray($settings->movieMap), $policy),
            'images' => $this->applyImages($entry, $movie, $tmdbId, $primarySite, $settings, $images, $policy, $actor, $budget),
            'genres' => $this->applyGenres($entry, $movie, $siteId, $settings, $policy, $actor),
            'people' => $this->applyPeople($entry, $movie, $primarySite, $settings, $people, $policy, $actor, $budget),
        ];

        // If the entry type can't retain a title (no title field, no title
        // format), Entry::updateTitle() forces $this->title = null on save, so
        // the assignment above is silently discarded and the movie lands as a
        // permanently untitled entry. saveElement() still returns true, so this
        // would otherwise pass unnoticed — surface it as a warning instead. The
        // settings UI checks the same policy, so it warns on the same types.
        $entryType = $entry->getType();
        if (!$policy->storesTitle($entryType)) {
            $groups['title'][] = "The “{$entryType->name}” entry type has no title field or title format, " .
                'so the movie title was not saved. Add a Title field to the entry type ' .
                '(or set a title format) to store it.';
        }

        $warnings = [];
        foreach ($groups as $stage => $messages) {
            if ($messages && $attempt) {
                ImportFailure::report($stage, 'warnings', $tmdbId, $attempt->uid);
            }
            array_push($warnings, ...$messages);
        }

        // A manual edit can arrive during TMDB and image requests. Re-read
        // the canonical entry before committing, without holding a DB transaction over HTTP.
        if ($attempt) {
            $currentLink = LinkRecord::forTmdbId($tmdbId, LinkRecord::TYPE_MOVIE, $siteId);
            $current = $currentLink
                ? Entry::find()->id($currentLink->elementId)->siteId($siteId)->status(null)->one()
                : null;
            $currentActor = ImportAccess::workerActor((int)$attempt->actorId);
            if (!$currentActor || !ImportAccess::writable($entry, $currentActor)) {
                $attempt->finish(ImportState::FAILED, reason: 'permission');
                return ImportResult::failed('The editor can no longer save this movie.');
            }
            if ($attempt->interrupted() || $current?->id !== $attempt->expectedId
                || $currentLink?->elementId !== $link?->elementId
                || ($current && !hash_equals($attempt->fingerprint, ImportAccess::fingerprint($settings, $current)))
            ) {
                return $this->conflict($attempt, 'The target changed while importing.');
            }
        }

        if (!LinkRecord::saveEntry($entry, $tmdbId, LinkRecord::TYPE_MOVIE, $link, $attempt, $warnings !== [])) {
            ImportFailure::report('movie', 'validation', $tmdbId, $attempt?->uid);
            return ImportResult::failed(Craft::t('movie-importer', 'Entry validation failed. Check the field mappings.'));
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

    private function conflict(?ImportAttempt $attempt, string $message): ImportResult
    {
        $attempt?->finish(ImportState::FAILED, reason: 'conflict');
        return ImportResult::failed($message);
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
        ImageMap $map,
        ImportMappingPolicy $policy,
        ?User $actor,
        ?ImportBudget $budget,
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

        $assets = new AssetImportService(['actor' => $actor, 'budget' => $budget]);

        // ImageMap filters the raw settings to known types (poster/backdrop/logo),
        // so $specs[$type] below is always defined — no stale-type guard needed.
        // That invariant is why a new image type must be added to BOTH ImageMap::types()
        // and $specs above; adding it to only the former reaches this line undefined.
        foreach ($map->toArray() as $handle => $type) {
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
        ?User $actor,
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
        $resolution = (new GenreRelationService(['actor' => $actor]))->resolveIds($movie, $settings, $siteId);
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
        PeopleMap $map,
        ImportMappingPolicy $policy,
        ?User $actor,
        ?ImportBudget $budget,
    ): array {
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

        $resolution = (new PersonRelationService(['actor' => $actor, 'budget' => $budget]))->resolve($movie, $eligible, $settings, $site);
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
