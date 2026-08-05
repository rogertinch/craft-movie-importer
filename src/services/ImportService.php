<?php

namespace tinch\movieimporter\services;

use Craft;
use craft\elements\Entry;
use craft\helpers\ElementHelper;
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

        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $link = $this->findLink($tmdbId, $siteId);
        $entry = $link !== null ? Entry::find()->id($link->elementId)->siteId($siteId)->one() : null;
        $isNew = $entry === null;

        if ($isNew) {
            $entry = $this->newEntry($settings->defaultSectionId, $settings->defaultEntryTypeHandle, $siteId);

            if ($entry === null) {
                return ImportResult::failed('The configured entry type no longer exists.');
            }
        }

        $this->applyFields($entry, $movie, FieldMap::fromArray($settings->movieMap));

        if ($entry->title === null || $entry->title === '') {
            $entry->title = $movie->title;
        }

        if (!Craft::$app->getElements()->saveElement($entry)) {
            return ImportResult::failed(
                'Entry validation failed: ' . implode('; ', $this->flattenErrors($entry->getErrors())),
            );
        }

        $this->writeLink($tmdbId, (int)$entry->id, $siteId, $link);

        return $isNew
            ? ImportResult::created((int)$entry->id)
            : ImportResult::updated((int)$entry->id);
    }

    private function applyFields(Entry $entry, MovieDetail $movie, FieldMap $map): void
    {
        $values = (new MappingService())->resolveScalars($movie, $map);

        foreach ($values as $handle => $value) {
            if ($handle === 'title') {
                $entry->title = (string)$value;
                continue;
            }

            $entry->setFieldValue($handle, $value);
        }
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

    private function writeLink(int $tmdbId, int $elementId, int $siteId, ?LinkRecord $existing): void
    {
        $link = $existing ?? new LinkRecord();
        $link->tmdbId = $tmdbId;
        $link->elementId = $elementId;
        $link->type = LinkRecord::TYPE_MOVIE;
        $link->siteId = $siteId;
        $link->lastImported = (new DateTime())->format('Y-m-d H:i:s');
        $link->save();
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
