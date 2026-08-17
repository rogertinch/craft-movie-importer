<?php

namespace tinch\movieimporter\services;

use Craft;
use craft\elements\Entry;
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
 */
final class PersonRelationService extends Component
{
    use FlattensModelErrors;

    /**
     * @param array<string, string> $roleByHandle field handle => role, already
     *        filtered by the caller to fields that exist and accept entries
     */
    public function resolve(
        MovieDetail $movie,
        array $roleByHandle,
        Settings $settings,
        Site $site,
    ): PeopleResolution {
        if ($roleByHandle === []) {
            return new PeopleResolution([], []);
        }

        try {
            $section = $settings->peopleSectionId !== null
                ? Craft::$app->getEntries()->getSectionById($settings->peopleSectionId)
                : null;

            if ($section === null) {
                return new PeopleResolution([], ['Skipped people: the configured people section no longer exists.']);
            }

            $entryTypeId = null;
            foreach ($section->getEntryTypes() as $type) {
                if ($type->handle === $settings->peopleEntryTypeHandle) {
                    $entryTypeId = (int)$type->id;
                    break;
                }
            }

            if ($entryTypeId === null) {
                return new PeopleResolution([], ['Skipped people: the configured people entry type no longer exists.']);
            }

            $idsByHandle = [];
            $warnings = [];
            // One person can fill two role slots (measured: 2–8 people per film
            // appear in both cast and crew). Memoise so they resolve to one
            // entry and one round trip rather than being looked up per slot.
            $memo = [];

            foreach ($roleByHandle as $handle => $role) {
                $ids = [];

                foreach ($movie->creditsForRole($role, $settings->peopleLimit) as $credit) {
                    $id = $memo[$credit->personId]
                        ??= $this->resolveOne($credit, $section, $entryTypeId, $site, $settings, $warnings);

                    if ($id !== null) {
                        $ids[] = $id;
                    }
                }

                $idsByHandle[$handle] = $ids;
            }

            return new PeopleResolution($idsByHandle, $warnings);
        } catch (Throwable $e) {
            return new PeopleResolution([], ["Could not resolve people: {$e->getMessage()}"]);
        }
    }

    /**
     * @param list<string> $warnings passed by reference
     */
    private function resolveOne(
        Credit $credit,
        Section $section,
        int $entryTypeId,
        Site $site,
        Settings $settings,
        array &$warnings,
    ): ?int {
        $siteId = $site->id;

        try {
            // Reuse: a links row for this TMDB person id whose entry still
            // exists. status(null) so a disabled entry still matches.
            $link = LinkRecord::forTmdbId($credit->personId, LinkRecord::TYPE_PERSON, $siteId);

            if ($link !== null) {
                $existing = Entry::find()->id($link->elementId)->siteId($siteId)->status(null)->one();
                if ($existing !== null) {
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

            try {
                $saved = Craft::$app->getElements()->saveElement($entry);
            } catch (Throwable $e) {
                $warnings[] = "Could not create the “{$credit->name}” person entry: {$e->getMessage()}";
                return null;
            }

            if (!$saved) {
                $warnings[] = "Could not create the “{$credit->name}” person entry: " .
                    implode('; ', $this->flattenErrors($entry->getErrors()));
                return null;
            }

            if ($collision) {
                $warnings[] = "Created a second “{$credit->name}” entry: an entry with that title already " .
                    'existed but was not linked to this TMDB person, and two different people can share a name. ' .
                    'Check which one the site should use.';
            }

            if (!LinkRecord::write($credit->personId, (int)$entry->id, LinkRecord::TYPE_PERSON, $siteId, $link)) {
                $warnings[] = "Created the “{$credit->name}” person entry but could not record its link; " .
                    're-import may duplicate it.';
            }

            $this->applyHeadshot($entry, $credit, $settings, $siteId, $warnings);

            return (int)$entry->id;
        } catch (Throwable $e) {
            $warnings[] = "Could not resolve the “{$credit->name}” credit: {$e->getMessage()}";
            return null;
        }
    }

    /**
     * Downloads the person's TMDB headshot into the mapped Assets field on the
     * person entry type. A null profile_path is skipped SILENTLY — measured
     * 2026-08-17, 20 of Fight Club's 76 cast have none, so a warning here would
     * be routine noise with no reader, exactly as decided for missing logos.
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

        if (!$field instanceof Assets) {
            $warnings[] = "Skipped the headshot for “{$credit->name}”: " .
                "“{$settings->personImageFieldHandle}” is not an Assets field on the person entry type.";
            return;
        }

        $assetId = (new AssetImportService())->relate(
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

        $entry->setFieldValue($settings->personImageFieldHandle, [$assetId]);

        if (!Craft::$app->getElements()->saveElement($entry)) {
            $warnings[] = "Saved the headshot for “{$credit->name}” but could not relate it: " .
                implode('; ', $this->flattenErrors($entry->getErrors()));
        }
    }
}
