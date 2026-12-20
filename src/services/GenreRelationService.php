<?php

namespace tinch\movieimporter\services;

use Craft;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\Db;
use craft\models\Section;
use Throwable;
use tinch\movieimporter\models\GenreResolution;
use tinch\movieimporter\models\Settings;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\tmdb\dto\Genre;
use tinch\movieimporter\tmdb\dto\MovieDetail;
use yii\base\Component;

/**
 * Finds-or-creates a Craft entry for each of a movie's TMDB genres and returns
 * their element ids for relating to the movie. Never throws: any per-genre
 * problem is a warning and that genre is skipped, so an import is never failed
 * by a genre (mirroring the image rule in ImportService).
 *
 * Identity is the plugin links table (type 'genre', keyed on the TMDB genre
 * id), consistent with movies and images. An existing entry with a matching
 * title is adopted (and linked) before a new one is created, so a curated
 * genre vocabulary is not duplicated on first import.
 */
final class GenreRelationService extends Component
{
    public ?User $actor = null;

    public function resolveIds(MovieDetail $movie, Settings $settings, int $siteId): GenreResolution
    {
        if ($movie->genres === []) {
            return new GenreResolution([], []);
        }

        try {
            $section = $settings->genreSectionId !== null
                ? Craft::$app->getEntries()->getSectionById($settings->genreSectionId)
                : null;

            if ($section === null) {
                return new GenreResolution([], ['Skipped genres: the configured genre section no longer exists.']);
            }

            if (!in_array($siteId, $section->getSiteIds(), true)) {
                return new GenreResolution([], [Craft::t('movie-importer', ImportAccess::GENRE_SITE_ERROR)]);
            }

            $entryTypeId = null;
            foreach ($section->getEntryTypes() as $type) {
                if ($type->handle === $settings->genreEntryTypeHandle) {
                    $entryTypeId = (int)$type->id;
                    break;
                }
            }

            if ($entryTypeId === null) {
                return new GenreResolution([], ['Skipped genres: the configured genre entry type no longer exists.']);
            }

            $ids = [];
            $warnings = [];

            try {
                $existing = ImportAccess::linkedRelations(
                    array_column($movie->genres, 'id'), LinkRecord::TYPE_GENRE, $section->id, $entryTypeId, $siteId, $this->actor,
                );
            } catch (Throwable) {
                $existing = []; // Fall back to the individual locked reads.
            }
            foreach ($movie->genres as $genre) {
                $id = $existing[$genre->id]->id ?? LinkRecord::locked(
                    $genre->id, LinkRecord::TYPE_GENRE, $siteId,
                    function () use ($genre, $section, $entryTypeId, $siteId, &$warnings) {
                        return $this->resolveOne($genre, $section, $entryTypeId, $siteId, $warnings);
                    },
                );
                if ($id !== null) {
                    $ids[] = $id;
                }
            }

            return new GenreResolution($ids, $warnings);
        } catch (Throwable) {
            return new GenreResolution([], ["Could not resolve genres."]);
        }
    }

    /**
     * @param list<string> $warnings passed by reference
     */
    private function resolveOne(Genre $genre, Section $section, int $entryTypeId, int $siteId, array &$warnings): ?int
    {
        try {
            // 1. Reuse: a links row for this TMDB genre id whose entry still exists.
            //    status(null) so a disabled entry still matches (see ImportService).
            $link = LinkRecord::findOne([
                'tmdbId' => $genre->id,
                'type' => LinkRecord::TYPE_GENRE,
                'siteId' => $siteId,
            ]);

            if ($link !== null) {
                $existing = Entry::find()->id($link->elementId)->siteId($siteId)->status(null)->one();
                if (!$existing && LinkRecord::liveTargets([$link->elementId])) {
                    $warnings[] = 'Skipped an unresolved genre link.';
                    return null;
                }
                if ($existing !== null) {
                    if (!ImportAccess::matches($existing, $section->id, $entryTypeId, $siteId)
                        || ($this->actor && !Craft::$app->getElements()->canView($existing, $this->actor))) {
                        $warnings[] = 'Skipped an inaccessible or moved genre entry.';
                        return null;
                    }

                    return (int)$existing->id;
                }
            }

            // 2. Adopt: an existing entry in the genre section/type with this title,
            //    so a vocabulary the site already curated isn't duplicated.
            $adopted = Entry::find()
                ->sectionId($section->id)
                ->typeId($entryTypeId)
                ->title(Db::escapeParam($genre->name))
                ->siteId($siteId)
                ->status(null)
                ->one();

            if ($adopted !== null) {
                if (($this->actor && !Craft::$app->getElements()->canView($adopted, $this->actor))
                    || !LinkRecord::write($genre->id, $adopted->id, LinkRecord::TYPE_GENRE, $siteId, $link)) {
                    $warnings[] = 'The existing genre could not be linked.';
                    return null;
                }
                return (int)$adopted->id;
            }

            // 3. Create a new, enabled genre entry.
            $entry = new Entry();
            $entry->sectionId = $section->id;
            $entry->typeId = $entryTypeId;
            $entry->siteId = $siteId;
            $entry->enabled = true;
            $entry->title = $genre->name;

            if ($this->actor) {
                if (!ImportAccess::writable($entry, $this->actor)) {
                    $warnings[] = 'You cannot create this genre entry.';
                    return null;
                }
                $entry->setAuthor($this->actor);
            }

            try {
                $saved = LinkRecord::saveEntry($entry, $genre->id, LinkRecord::TYPE_GENRE, $link);
            } catch (Throwable) {
                $warnings[] = "Could not create the \"{$genre->name}\" genre entry.";
                return null;
            }

            if (!$saved) {
                $warnings[] = "Could not create the \"{$genre->name}\" genre entry. Validation failed.";
                return null;
            }

            return (int)$entry->id;
        } catch (Throwable) {
            $warnings[] = "Could not resolve the \"{$genre->name}\" genre.";
            return null;
        }
    }
}
