<?php

namespace tinch\movieimporter\services;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\fields\Assets;
use Throwable;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\LinkRecord;
use yii\base\Component;

/**
 * Downloads a TMDB image once and relates it to an element's Assets field.
 *
 * Extracted from ImportService so the movie images (poster/backdrop/logo) and
 * a person's headshot share one implementation of the temp-file lifecycle
 * rather than two copies of it. The element is taken as ElementInterface
 * because that is all Assets::resolveDynamicPathToFolderId() requires, which
 * is what lets a person entry use this unchanged.
 *
 * Every failure is a warning: an image never fails an import.
 */
final class AssetImportService extends Component
{
    use FlattensModelErrors;

    /**
     * Reuses an existing asset when its links row and element both survive,
     * otherwise downloads and creates one and records the link.
     *
     * @param list<string> $warnings passed by reference
     * @return int|null the asset id to relate, or null when nothing was related
     */
    public function relate(
        ElementInterface $element,
        Assets $field,
        int $tmdbId,
        string $type,
        string $path,
        string $size,
        int $siteId,
        array &$warnings,
    ): ?int {
        // Dedup: reuse an existing asset if its links row and element survive.
        $existing = LinkRecord::forTmdbId($tmdbId, $type, $siteId);
        if ($existing !== null) {
            $asset = Asset::find()->id($existing->elementId)->siteId($siteId)->status(null)->one();
            if ($asset !== null) {
                return (int)$asset->id;
            }
        }

        $assetId = $this->downloadAndCreate($element, $field, $tmdbId, $type, $path, $size, $warnings);
        if ($assetId === null) {
            return null; // a warning was already recorded
        }

        if (!LinkRecord::write($tmdbId, $assetId, $type, $siteId, $existing)) {
            $warnings[] = "Saved the {$type} asset but could not record its link; re-import may duplicate it.";
        }

        return $assetId;
    }

    /**
     * Downloads one image and creates a Craft asset in the field's own upload
     * folder. Returns the new asset id, or null after recording a warning.
     *
     * @param list<string> $warnings passed by reference
     */
    private function downloadAndCreate(
        ElementInterface $element,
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
                $folderId = $field->resolveDynamicPathToFolderId($element);
            } catch (Throwable) {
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
                $warnings[] = "Could not save the {$type} asset: " .
                    implode('; ', $this->flattenErrors($asset->getErrors()));
                return null;
            }

            return $assetId = (int)$asset->id;
        } finally {
            if ($assetId === null) {
                @unlink($downloaded->path);
            }
        }
    }
}
