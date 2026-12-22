<?php

namespace tinch\movieimporter\services;

use Craft;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\elements\User;
use craft\fields\Assets;
use craft\helpers\Db;
use craft\models\Section;
use craft\models\Site;
use Throwable;
use tinch\movieimporter\models\PeopleResolution;
use tinch\movieimporter\models\Settings;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\tmdb\dto\Credit;
use tinch\movieimporter\tmdb\dto\MovieDetail;
use yii\base\Component;

/**
 * Finds-or-creates a Craft entry for each credited person and returns their
 * element ids grouped by the movie-side field each role slot writes to. Never
 * throws: any per-person problem is a warning and that person is skipped, so an
 * import is never failed by a credit (mirroring genres and images).
 *
 * Identity is the plugin links table (type 'person', keyed on the TMDB PERSON
 * id). Unlike genres, there is deliberately NO adopt-by-title step: "Drama" is
 * always the same genre, but TMDB carries at least two Chris Evans (16828 the
 * actor, 1054157 the broadcaster). Adopting by title would bind the wrong
 * person into the links table permanently and relate them to every later film,
 * silently. A duplicate entry is visible, lands where an editor can see it, and
 * is fixable; a wrong binding is none of those.
 *
 */
class PersonRelationService extends Component
{
    public ?ImportWarnings $notices = null;
    public ?User $actor = null;
    public ?ImportBudget $budget = null;

    /**
     * @param array<string, string> $roleByHandle field handle => role, already
     *        filtered by the caller to fields that exist and accept entries
     * @param array<string, RelationCapacity> $capacity
     */
    public function resolve(
        MovieDetail $movie,
        array $roleByHandle,
        Settings $settings,
        Site $site,
        ?Destination $destination = null,
        array $capacity = [],
    ): PeopleResolution {
        if ($roleByHandle === []) {
            return new PeopleResolution([], []);
        }

        $siteId = $site->id;

        try {
            $destination ??= Destination::resolve($settings->peopleSectionId, $settings->peopleEntryTypeHandle, $siteId);
            $section = $destination->section;
            if ($section === null) {
                $this->notices?->add('people');
                return new PeopleResolution([], ['Skipped people: the configured people section no longer exists.']);
            }

            if ($destination->siteId !== $siteId || !$destination->supportsSite()) {
                $this->notices?->add('people');
                return new PeopleResolution([], [Craft::t('movie-importer', ImportAccess::PEOPLE_SITE_ERROR)]);
            }

            $entryTypeId = $destination->entryType?->id;
            if (!$destination->available()) {
                $this->notices?->add('people');
                return new PeopleResolution([], ['Skipped people: the configured people entry type no longer exists.']);
            }

            $idsByHandle = [];
            $warnings = [];

            // Cap each role before collecting IDs. The first occurrence supplies
            // the headshot, even where cast and crew provide different paths.
            $slots = [];
            $people = [];
            foreach ($roleByHandle as $handle => $role) {
                $slots[$handle] = $movie->creditsForRole($role, $settings->peopleLimit);
                foreach ($slots[$handle] as $credit) {
                    $people[$credit->personId] ??= $credit;
                }
            }
            $linked = [];
            try {
                $linked = ImportAccess::linkedRelations(
                    array_keys($people), LinkRecord::TYPE_PERSON, $section->id, $entryTypeId, $siteId, $this->actor,
                );
                $memo = $this->unchangedPeople($people, $linked, $siteId, $settings);
            } catch (Throwable) {
                // A failed eager load must not drop an entire cast.
                $memo = [];
            }

            foreach ($slots as $handle => $credits) {
                $ids = [];
                foreach ($credits as $credit) {
                    if (isset($capacity[$handle]) && !$capacity[$handle]->accepts($memo[$credit->personId] ?? $linked[$credit->personId]->id ?? null)) {
                        continue;
                    }
                    // Memoize failures too, so every role sees the same outcome.
                    if (!array_key_exists($credit->personId, $memo)) {
                        $memo[$credit->personId] = LinkRecord::locked(
                            $credit->personId, LinkRecord::TYPE_PERSON, $siteId,
                            function () use ($credit, $section, $entryTypeId, $siteId, $settings, &$warnings) {
                                return $this->resolveOne($credit, $section, $entryTypeId, $siteId, $settings, $warnings);
                            },
                        );
                    }

                    $id = $memo[$credit->personId];

                    if ($id !== null) {
                        $ids[] = $id;
                        if (isset($capacity[$handle])) {
                            $capacity[$handle]->add($id);
                        }
                    }
                }

                $idsByHandle[$handle] = $ids;
            }

            // Dedup: some warnings (e.g. a misconfigured Assets field) fire
            // identically for every person that hits them, and a film can have
            // up to peopleLimit (max 100) credits — without this a single
            // misconfiguration produces up to 100 identical lines in the queue
            // log.
            return new PeopleResolution($idsByHandle, array_values(array_unique($warnings)));
        } catch (Throwable) {
            $this->notices?->add('people');
            return new PeopleResolution([], ["Could not resolve people."]);
        }
    }

    /**
     * Reuse only people requiring no writes. A missing or different profile
     * still needs the locked re-read and self-heal in resolveOne().
     *
     * @param array<int, Credit> $people
     * @param array<int, Entry> $entries
     * @return array<int, int>
     */
    private function unchangedPeople(
        array $people,
        array $entries,
        int $siteId,
        Settings $settings,
    ): array {
        $headshot = $settings->personImageFieldHandle;
        $ready = [];
        $profiles = [];
        foreach ($entries as $id => $entry) {
            if ($headshot === null || $people[$id]->profilePath === null) {
                $ready[$id] = (int)$entry->id;
            } elseif ($entry->getFieldLayout()?->getFieldByHandle($headshot) instanceof Assets) {
                $profiles[$id] = $entry;
            }
        }

        if (!$profiles) {
            return $ready;
        }

        $assets = new AssetImportService(['actor' => $this->actor]);
        foreach (array_chunk($profiles, 100, true) as $batch) {
            $links = LinkRecord::find()->select(['tmdbId', 'elementId', 'artworkSource'])
                ->where(['tmdbId' => array_keys($batch), 'type' => LinkRecord::TYPE_PROFILE, 'siteId' => $siteId])
                ->asArray()->all();
            if (!$links) {
                continue;
            }
            Craft::$app->getElements()->eagerLoadElements(Entry::class, array_values($batch), [$headshot]);
            foreach ($links as $link) {
                $id = (int)$link['tmdbId'];
                $assetId = (int)$link['elementId'];
                if ($settings->artworkPolicy === Settings::ARTWORK_REFRESH
                    && $link['artworkSource'] !== AssetImportService::fingerprint($people[$id]->profilePath, $settings->profileSize)) {
                    continue;
                }
                $entry = $batch[$id];
                $related = $entry->getEagerLoadedElements($headshot);
                $asset = $related?->first();
                if ($asset instanceof Asset && $related->count() === 1 && (int)$asset->id === $assetId
                    && (int)$asset->siteId === $siteId && (!$this->actor || ImportAccess::writable($entry, $this->actor))
                    && $assets->canReuse($asset, $entry->getFieldLayout()->getFieldByHandle($headshot), $entry)) {
                    $ready[$id] = (int)$entry->id;
                }
            }
        }
        return $ready;
    }

    /**
     * @param list<string> $warnings passed by reference
     */
    protected function resolveOne(
        Credit $credit,
        Section $section,
        int $entryTypeId,
        int $siteId,
        Settings $settings,
        array &$warnings,
    ): ?int {
        try {
            // Reuse: a links row for this TMDB person id whose entry still
            // exists. status(null) so a disabled entry still matches — without
            // it a disabled person is treated as gone and a second, duplicate
            // entry gets created for the same TMDB id (the same bug class
            // ImportService's movie lookup guards against).
            $link = LinkRecord::forTmdbId($credit->personId, LinkRecord::TYPE_PERSON, $siteId);

            if ($link !== null) {
                $existing = Entry::find()->id($link->elementId)->siteId($siteId)->status(null)->one();
                if (!$existing && LinkRecord::liveTargets([$link->elementId])) {
                    $this->notices?->add('people');
                    $warnings[] = 'Skipped an unresolved person link.';
                    return null;
                }
                if ($existing !== null) {
                    if (!ImportAccess::matches($existing, $section->id, $entryTypeId, $siteId)
                        || ($this->actor && !Craft::$app->getElements()->canView($existing, $this->actor))) {
                        $this->notices?->add('people');
                        $warnings[] = 'Skipped an inaccessible or moved person entry.';
                        return null;
                    }

                    // Self-heal on every resolve, not just at create time —
                    // mirrors ImportService::import() running applyImages() on
                    // both the create and update paths, which is what makes
                    // "delete a poster, re-import, it comes back" true for
                    // movie images. Without this: a failed create-time headshot
                    // save is permanent; mapping personImageFieldHandle after
                    // people already exist backfills nothing; and hard-deleting
                    // a headshot ASSET (which cascades away only the profile
                    // links row — the person row survives) never re-downloads.
                    try {
                        $this->applyHeadshot($existing, $credit, $settings, $siteId, $warnings);
                    } catch (Throwable) {
                        $this->notices?->add('people');
                        $warnings[] = "Could not update the headshot for “{$credit->name}”.";
                    }

                    return (int)$existing->id;
                }
            }

            // No adopt-by-title — see the class docblock. Surface the collision
            // so the duplicate is discoverable rather than merely present.
            $collision = Entry::find()
                ->sectionId($section->id)
                ->typeId($entryTypeId)
                ->title(Db::escapeParam($credit->name))
                ->siteId($siteId)
                ->status(null)
                ->exists();

            $entry = new Entry();
            $entry->sectionId = $section->id;
            $entry->typeId = $entryTypeId;
            $entry->siteId = $siteId;
            $entry->enabled = true;
            $entry->title = $credit->name;

            if ($this->actor) {
                $creator = ImportAccess::workerActor((int)$this->actor->id);
                if (!$creator || !ImportAccess::writable($entry, $creator)) {
                    $this->notices?->add('people');
                    $warnings[] = 'You cannot create this person entry.';
                    return null;
                }
                $entry->setAuthor($creator);
            }

            try {
                $saved = LinkRecord::saveEntry($entry, $credit->personId, LinkRecord::TYPE_PERSON, $link);
            } catch (Throwable) {
                $this->notices?->add('people');
                $warnings[] = "Could not create the “{$credit->name}” person entry.";
                return null;
            }

            if (!$saved) {
                $this->notices?->add('people');
                $warnings[] = "Could not create the “{$credit->name}” person entry. Validation failed.";
                return null;
            }

            if ($collision) {
                $this->notices?->add('collision');
                ImportFailure::report('person', 'name-collision', $credit->personId);
                $warnings[] = "Created a second “{$credit->name}” entry: an entry with that title already " .
                    'existed but was not linked to this TMDB person, and two different people can share a name. ' .
                    'Check which one the site should use.';
            }

            // Wrapped separately from the create/save above: without this, a
            // throw from applyHeadshot() (e.g. the headshot's own saveElement()
            // call) would propagate to this method's outer catch below and
            // return null — vanishing a person who was, by this point, already
            // created AND linked, from the slot that credited them while they
            // still existed in the CP.
            try {
                $this->applyHeadshot($entry, $credit, $settings, $siteId, $warnings);
            } catch (Throwable) {
                $this->notices?->add('people');
                $warnings[] = "Could not set the headshot for “{$credit->name}”.";
            }

            return (int)$entry->id;
        } catch (Throwable) {
            $this->notices?->add('people');
            $warnings[] = "Could not resolve the “{$credit->name}” credit.";
            return null;
        }
    }

    /**
     * Downloads the person's TMDB headshot into the mapped Assets field on the
     * person entry type, and relates it if the field doesn't already relate the
     * resolved asset. Called from resolveOne() on BOTH the create path and the
     * link-reuse path, so it doubles as the self-heal step — see the comment at
     * the link-reuse call site for why that matters.
     *
     * A null profile_path is skipped SILENTLY — measured 2026-08-17, 20 of
     * Fight Club's 76 cast have none, so a warning here would be routine noise
     * with no reader, exactly as decided for missing logos.
     *
     * The save is skipped when the field already relates exactly the resolved
     * asset id: AssetImportService::relate() already returns an existing asset
     * id cheaply without re-downloading, but saveElement() on the person entry
     * is not cheap and a film can have up to peopleLimit (max 100) credited
     * people.
     *
     * The default policy can replace manually related assets on any credited
     * person. Preserve mode skips populated fields. Refresh mode downloads
     * a separate file when the requested path or size changes.
     *
     * @param list<string> $warnings passed by reference
     */
    private function applyHeadshot(
        Entry $entry,
        Credit $credit,
        Settings $settings,
        int $siteId,
        array &$warnings,
    ): void {
        if ($settings->personImageFieldHandle === null || $credit->profilePath === null) {
            return;
        }

        $field = $entry->getFieldLayout()?->getFieldByHandle($settings->personImageFieldHandle);

        if (!$field instanceof Assets || !(new ImportMappingPolicy())->isImageMappable($field)) {
            $this->notices?->add('people', $field);
            $warnings[] = "Skipped the headshot for “{$credit->name}”: " .
                "“{$settings->personImageFieldHandle}” is not an Assets field on the person entry type.";
            return;
        }

        if ($this->actor && !ImportAccess::writable($entry, $this->actor)) {
            $this->notices?->add('people', $field);
            $warnings[] = 'You cannot change this person’s headshot.';
            return;
        }

        $assetId = (new AssetImportService([
            'artworkPolicy' => $settings->artworkPolicy,
            'notices' => $this->notices,
            'actor' => $this->actor,
            'budget' => $this->budget,
        ]))->relate(
            $entry,
            $field,
            $credit->personId,
            LinkRecord::TYPE_PROFILE,
            $credit->profilePath,
            $settings->profileSize,
            $siteId,
            $warnings,
        );

        if ($assetId === null) {
            return; // a warning was already recorded
        }

        $saved = LinkRecord::withLockedTarget(
            $entry->id,
            fn() => $this->attachHeadshot($entry, $credit, $settings, $siteId, $assetId),
        );
        if (!$saved) {
            $this->notices?->add('people', $field);
            $warnings[] = "Saved the headshot for “{$credit->name}” but could not relate it. Check the entry and permissions.";
        }
    }

    /** Recheck the current owner and relation under the entry lock after downloading. */
    private function attachHeadshot(Entry $entry, Credit $credit, Settings $settings, int $siteId, int $assetId): bool
    {
        $handle = $settings->personImageFieldHandle;
        $link = LinkRecord::forTmdbId($credit->personId, LinkRecord::TYPE_PERSON, $siteId);
        $current = Entry::find()->id($entry->id)->siteId($siteId)->status(null)->one();
        if ($link?->elementId !== $entry->id || !$current
            || !ImportAccess::matches($current, $entry->sectionId, $entry->typeId, $siteId)) {
            return false;
        }
        if ($this->actor) {
            $actor = ImportAccess::workerActor((int)$this->actor->id);
            if (!$actor || !ImportAccess::writable($current, $actor)) {
                return false;
            }
        }
        $ids = (clone $current->getFieldValue($handle))->status(null)->limit(null)->ids();
        if (array_map('intval', $ids) === [$assetId]
            || ($ids && !AssetImportService::allowsReplacement($settings->artworkPolicy))) {
            return true;
        }
        return $this->saveHeadshotRelation($current, $handle, $assetId);
    }

    /**
     * Persists the headshot relation. Its own seam rather than inlined into
     * applyHeadshot(), so a test subclass can count calls to it and prove the
     * cost guard above genuinely skips a redundant save — mirrors
     * StatusControllerTest's linkedEntries() idiom.
     */
    protected function saveHeadshotRelation(Entry $entry, string $fieldHandle, int $assetId): bool
    {
        $entry->setFieldValue($fieldHandle, [$assetId]);

        return AssetImportService::saveWithoutMovingAssets($entry);
    }
}
