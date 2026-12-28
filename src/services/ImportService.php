<?php

namespace tinch\movieimporter\services;

use Craft;
use craft\base\FieldInterface;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\ElementHelper;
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
    public function executeAttempt(
        ImportAttempt $attempt,
        User $actor,
        ?ImportBudget $budget = null,
        ?array $refreshFields = null,
    ): ImportResult {
        return $this->run($attempt->tmdbId, $attempt, $actor, $budget ?? new ImportBudget(), $refreshFields);
    }

    private function run(
        int $tmdbId,
        ?ImportAttempt $attempt,
        ?User $actor,
        ?ImportBudget $budget = null,
        ?array $refreshFields = null,
    ): ImportResult {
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
        $fingerprint = ImportAccess::fingerprint($settings, $entry);
        $selective = $refreshFields !== null;
        if ($selective && (!$settings->selectiveRefresh || !$attempt || !$actor || !$existing || !$link || !RefreshReview::canKeepTitle($entry))) {
            return $this->conflict($attempt, 'Selective refresh requires an existing, editable movie.');
        }
        // A selective approval binds the source and selection too. Verify the
        // complete digest below, after the fresh read and before any write.
        if ($attempt && ($attempt->expectedId !== $existing?->id || (!$selective && !hash_equals($attempt->fingerprint, $fingerprint)))) {
            return $this->conflict($attempt, 'The entry or mapping has changed since review.');
        }

        $people = PeopleMap::fromArray($settings->peopleRoles());
        $images = ImageMap::fromArray($settings->imageMap);
        try {
            $read = static fn() => Plugin::$plugin->getTmdb()->getMovie(
                $tmdbId,
                credits: !$selective && !$people->isEmpty() && $settings->peopleSectionId !== null && $settings->peopleEntryTypeHandle !== null,
                images: !$selective && in_array(ImageMap::TYPE_LOGO, $images->toArray(), true),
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

        // Confirm the same target after a slow detail request, before creating
        // independently committed related records. Repeat under lock at save.
        $review = fn() => $this->reviewedTarget($tmdbId, $entry, $link, $settings, $fingerprint, $actor, $attempt);
        if ($selective) {
            // Never enter title, artwork or relation processing for a partial update.
            return $this->persist($entry, $attempt, fn() => $this->saveSelection(
                $review, $movie, $attempt, $link, $refreshFields,
            ));
        }

        $checked = $review();
        if ($checked instanceof ImportResult) {
            return $checked;
        }
        $isNew = $existing === null;
        if ($isNew && $actor) {
            $entry->setAuthor($actor);
        }
        $entry->title = $movie->title;
        // Match Craft's automatic slug for title-backed entries before resolving
        // upload paths. Do not replace existing slugs or guess a generated title.
        if ($isNew && !$images->isEmpty() && $entry->getType()->hasTitleField && !$entry->slug) {
            $entry->slug = ElementHelper::generateSlug($entry->title, null, $primarySite->language);
        }
        $policy = new ImportMappingPolicy();
        $notices = new ImportWarnings();
        $groups = [
            'fields' => $this->applyFields($entry, $movie, FieldMap::fromArray($settings->movieMap), $policy, $notices),
            'images' => $this->applyImages($entry, $movie, $tmdbId, $primarySite, $settings, $images, $policy, $actor, $budget, $notices),
        ];
        // A poster or backdrop request can outlive ownership of the movie.
        // Do not publish supporting entries on the strength of that old grant.
        if (!$images->isEmpty() && (!$people->isEmpty() || $settings->genreFields())) {
            $checked = $review();
            if ($checked instanceof ImportResult) {
                return $checked;
            }
        }
        $groups['genres'] = $this->applyGenres($entry, $movie, $siteId, $settings, $policy, $actor, $notices);
        $groups['people'] = $this->applyPeople($entry, $movie, $primarySite, $settings, $people, $policy, $actor, $budget, $notices);

        // If the entry type can't retain a title (no title field, no title
        // format), Entry::updateTitle() forces $this->title = null on save, so
        // the assignment above is silently discarded and the movie lands as a
        // permanently untitled entry. saveElement() still returns true, so this
        // would otherwise pass unnoticed — surface it as a warning instead. The
        // settings UI checks the same policy, so it warns on the same types.
        $entryType = $entry->getType();
        if (!$policy->storesTitle($entryType)) {
            $notices->add('title');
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

        return $this->persist($entry, $attempt, fn() => $this->saveMovie(
            $entry, $tmdbId, $link, $attempt, $review, $warnings, $notices,
        ));
    }

    /** @param callable(): ImportResult $save */
    private function persist(Entry $entry, ?ImportAttempt $attempt, callable $save): ImportResult
    {
        try {
            return $entry->id ? LinkRecord::withLockedTarget($entry->id, $save) : $save();
        } catch (AssetMoveException) {
            $attempt?->finish(ImportState::FAILED, reason: 'asset-move');
            return ImportResult::failed(ImportFailure::message('asset-move'), 'asset-move');
        }
    }

    /**
     * The row lock and transaction cover both the save and its outcome.
     * Leave the link's last full import date unchanged.
     *
     * @param callable(): (Entry|ImportResult) $review
     * @param list<string> $fields
     */
    private function saveSelection(
        callable $review,
        MovieDetail $movie,
        ImportAttempt $attempt,
        LinkRecord $link,
        array $fields,
    ): ImportResult {
        $current = $review();
        if ($current instanceof ImportResult) {
            return $current;
        }
        $settings = Plugin::$plugin->getSettings()->resolved();
        if (!$settings->selectiveRefresh || !RefreshReview::canKeepTitle($current) || !RefreshReview::configIsCurrent()) {
            return $this->conflict($attempt, 'The title or project configuration changed.');
        }
        $scope = RefreshReview::scope($attempt->actorId, $link, ImportAccess::fingerprint($settings, $current));
        $values = (new RefreshReview($settings, $current, $movie))->selected($scope, $fields, $attempt->fingerprint);
        if ($values === null) {
            return $this->conflict($attempt, 'The reviewed values or selection changed.');
        }
        foreach ($values as $handle => $value) {
            // These are reviewed display values. Database normalization would decode shortcodes again.
            $current->setFieldValueFromRequest($handle, $value);
        }
        if (!AssetImportService::saveWithoutMovingAssets($current)) {
            ImportFailure::report('refresh', 'validation', $attempt->tmdbId, $attempt->uid);
            return ImportResult::failed(Craft::t('movie-importer', 'Entry validation failed. Check the field mappings.'));
        }
        $attempt->finish(ImportState::IMPORTED, $current->id, 'selective');
        return ImportResult::updated($current->id);
    }

    private function reviewedTarget(
        int $tmdbId,
        Entry $expected,
        ?LinkRecord $link,
        Settings $settings,
        string $fingerprint,
        ?User $actor,
        ?ImportAttempt $attempt,
    ): Entry|ImportResult {
        $currentLink = LinkRecord::forTmdbId($tmdbId, LinkRecord::TYPE_MOVIE, $expected->siteId);
        $current = $currentLink
            ? Entry::find()->id($currentLink->elementId)->siteId($expected->siteId)->status(null)->one()
            : null;
        if ($attempt?->interrupted() || $current?->id !== $expected->id
            || $currentLink?->uid !== $link?->uid || $currentLink?->elementId !== $link?->elementId
            || ($current && !hash_equals($fingerprint, ImportAccess::fingerprint($settings, $current)))
        ) {
            return $this->conflict($attempt, 'The target changed while importing.');
        }
        if ($actor) {
            $editor = ImportAccess::workerActor((int)$actor->id);
            if (!$editor || !ImportAccess::writable($current ?? $expected, $editor)) {
                $attempt?->finish(ImportState::FAILED, reason: 'permission');
                return ImportResult::failed('The editor can no longer save this movie.');
            }
        }
        return $current ?? $expected;
    }

    /** @param callable(): (Entry|ImportResult) $review */
    private function saveMovie(
        Entry $entry,
        int $tmdbId,
        ?LinkRecord $link,
        ?ImportAttempt $attempt,
        callable $review,
        array $warnings,
        ImportWarnings $notices,
    ): ImportResult {
        $isNew = !$entry->id;
        $current = $review();
        if ($current instanceof ImportResult) {
            return $current;
        }
        if (!$isNew) {
            // Keep current native attributes and unrelated editorial changes.
            $current->title = $entry->title;
            foreach ($entry->getDirtyFields() as $handle) {
                $current->setFieldValue($handle, $entry->getFieldValue($handle));
            }
            $entry = $current;
        }

        if (!LinkRecord::saveEntry($entry, $tmdbId, LinkRecord::TYPE_MOVIE, $link, $attempt, $warnings !== [], $notices)) {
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
    private function applyFields(
        Entry $entry,
        MovieDetail $movie,
        FieldMap $map,
        ImportMappingPolicy $policy,
        ImportWarnings $notices,
    ): array {
        $values = (new MappingService())->resolveScalars($movie, $map);
        $fieldLayout = $entry->getFieldLayout();
        $warnings = [];

        foreach ($values as $handle => $value) {
            $field = $this->resolveMappableField(
                $fieldLayout,
                $handle,
                $policy->isScalarMappable(...),
                'mapped field',
                'a scalar value',
                $warnings,
                $notices,
            );
            if ($field === null) {
                continue;
            }

            $value = $policy->scalarValue($field, $map->pathFor($handle), $value, $entry);
            if ($value === null) {
                $notices->add('fields', $field);
                $warnings[] = "Skipped mapped field “{$handle}”. The value does not fit this field.";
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
        ImportWarnings $notices,
    ): ?FieldInterface {
        $field = $fieldLayout?->getFieldByHandle($handle);

        if ($field === null) {
            $notices->add('fields');
            $warnings[] = "Skipped {$kind} “{$handle}”: no such field on this entry type.";
            return null;
        }

        if (!$isMappable($field)) {
            $notices->add('fields', $field);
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
     * Delegate reuse and refresh to the same policy as headshots. Missing
     * remote artwork leaves the relation intact. Image failures are warnings.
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
        ImportWarnings $notices,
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

        $assets = new AssetImportService([
            'notices' => $notices,
            'artworkPolicy' => $settings->artworkPolicy,
            'actor' => $actor,
            'budget' => $budget,
        ]);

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
                $notices,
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
        ImportWarnings $notices,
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
            $notices->skippedRelations('genres', $entry, $genreHandles);
            return [Craft::t('movie-importer', 'Genres were not imported: no genre section or entry type is configured in Movie Importer’s settings.')];
        }

        $destination = Destination::resolve($settings->genreSectionId, $settings->genreEntryTypeHandle, $siteId);
        if ($destination->section && !$destination->supportsSite()) {
            $notices->skippedRelations('genres', $entry, $genreHandles);
            return [Craft::t('movie-importer', ImportAccess::GENRE_SITE_ERROR)];
        }
        $warnings = [];
        $roles = array_fill_keys($genreHandles, Settings::ROLE_GENRE);
        $capacity = $this->relationCapacity($entry, $roles, $destination, $policy, 'genre', $warnings, $notices);
        if (!$capacity) {
            return $warnings;
        }

        $resolution = (new GenreRelationService(['actor' => $actor]))
            ->resolveIds($movie, $settings, $siteId, $destination, $capacity);
        foreach ($capacity as $target) {
            $target->apply($entry, $warnings, $notices);
        }
        if ($resolution->warnings) {
            $notices->skippedRelations('genres', $entry, array_keys($capacity));
        }
        return array_merge($warnings, $resolution->warnings);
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
        ImportWarnings $notices,
    ): array {
        if ($map->isEmpty()) {
            return []; // no field asks for credits — nothing to do
        }

        // See applyGenres(): a mapped role with no destination is a broken
        // mapping, not an unconfigured one, and must not fail silently.
        if ($settings->peopleSectionId === null || $settings->peopleEntryTypeHandle === null) {
            $notices->skippedRelations('people', $entry, array_keys($map->toArray()));
            return [Craft::t('movie-importer', 'Cast and crew were not imported: no people section or entry type is configured in Movie Importer’s settings.')];
        }

        $destination = Destination::resolve($settings->peopleSectionId, $settings->peopleEntryTypeHandle, $site->id);
        if ($destination->section && !$destination->supportsSite()) {
            $notices->skippedRelations('people', $entry, array_keys($map->toArray()));
            return [Craft::t('movie-importer', ImportAccess::PEOPLE_SITE_ERROR)];
        }
        $warnings = [];
        $roles = $map->toArray();
        $capacity = $this->relationCapacity($entry, $roles, $destination, $policy, 'people', $warnings, $notices);
        if (!$capacity) {
            return $warnings;
        }

        $resolution = (new PersonRelationService(['notices' => $notices, 'actor' => $actor, 'budget' => $budget]))
            ->resolve($movie, array_intersect_key($roles, $capacity), $settings, $site, $destination, $capacity);
        foreach ($capacity as $target) {
            $target->apply($entry, $warnings, $notices);
        }
        return array_merge($warnings, $resolution->warnings);
    }

    /** @return array<string, RelationCapacity> */
    private function relationCapacity(
        Entry $entry,
        array $roles,
        Destination $destination,
        ImportMappingPolicy $policy,
        string $kind,
        array &$warnings,
        ImportWarnings $notices,
    ): array {
        $capacity = [];
        foreach (array_keys($roles) as $handle) {
            $field = $this->resolveMappableField(
                $entry->getFieldLayout(), $handle, $policy->isEntriesRelation(...),
                "$kind relation", 'related entries', $warnings, $notices,
            );
            if (!$field) {
                continue;
            }
            if (!$policy->canRelate($field, $destination)) {
                $notices->add('fields', $field);
                $warnings[] = "Skipped $kind relation “{$handle}”. Check its sources, site, section and entry type.";
                continue;
            }
            $capacity[$handle] = new RelationCapacity($entry, $field);
        }
        return $capacity;
    }
}
