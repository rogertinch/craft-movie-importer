<?php

namespace tinch\movieimporter\services;

use Craft;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\models\Section;
use DateTime;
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

            foreach ($movie->genres as $genre) {
                $id = $this->resolveOne($genre, $section, $entryTypeId, $siteId, $warnings);
                if ($id !== null) {
                    $ids[] = $id;
                }
            }

            return new GenreResolution($ids, $warnings);
        } catch (Throwable $e) {
            return new GenreResolution([], ["Could not resolve genres: {$e->getMessage()}"]);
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
                if ($existing !== null) {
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
                if (!$this->writeLink($genre->id, (int)$adopted->id, $siteId, $link)) {
                    $warnings[] = "Related the \"{$genre->name}\" genre but could not record its link; re-import may duplicate it.";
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

            try {
                $saved = Craft::$app->getElements()->saveElement($entry);
            } catch (Throwable $e) {
                $warnings[] = "Could not create the \"{$genre->name}\" genre entry: {$e->getMessage()}";
                return null;
            }

            if (!$saved) {
                $warnings[] = "Could not create the \"{$genre->name}\" genre entry: " .
                    implode('; ', $this->flattenErrors($entry->getErrors()));
                return null;
            }

            if (!$this->writeLink($genre->id, (int)$entry->id, $siteId, $link)) {
                $warnings[] = "Created the \"{$genre->name}\" genre entry but could not record its link; re-import may duplicate it.";
            }

            return (int)$entry->id;
        } catch (Throwable $e) {
            $warnings[] = "Could not resolve the \"{$genre->name}\" genre: {$e->getMessage()}";
            return null;
        }
    }

    /**
     * lastImported is a DateTime, not a formatted string: craft\db\ActiveRecord
     * converts a DateTimeInterface to UTC but passes a formatted string through
     * raw (identical to ImportService::writeLink).
     */
    private function writeLink(int $tmdbId, int $elementId, int $siteId, ?LinkRecord $existing): bool
    {
        $link = $existing ?? new LinkRecord();
        $link->tmdbId = $tmdbId;
        $link->elementId = $elementId;
        $link->type = LinkRecord::TYPE_GENRE;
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
