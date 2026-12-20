<?php

namespace tinch\movieimporter\services;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\elements\User;
use craft\fields\Assets;
use craft\helpers\Assets as AssetsHelper;
use Throwable;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\records\PendingUpload;
use tinch\movieimporter\tmdb\ImageDownloader;
use tinch\movieimporter\tmdb\TmdbClient;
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
    public ?User $actor = null;
    public ?ImportBudget $budget = null;

    public function canReuse(Asset $asset, Assets $field): bool
    {
        if ($this->actor && !Craft::$app->getElements()->canView($asset, $this->actor)) {
            return false;
        }
        if (!$field->restrictLocation) {
            return true;
        }
        $volumeUid = explode(':', $field->restrictedLocationSource ?? '', 2)[1] ?? null;
        return $asset->getVolume()->uid === $volumeUid
            && (!$this->actor || Craft::$app->getElements()->canSave($asset, $this->actor));
    }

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
        try {
            return LinkRecord::locked($tmdbId, $type, $siteId, function () use (
                $element, $field, $tmdbId, $type, $path, $size, $siteId, &$warnings,
            ) {
                $existing = LinkRecord::forTmdbId($tmdbId, $type, $siteId);
                $asset = $existing
                    ? Asset::find()->id($existing->elementId)->siteId($siteId)->status(null)->one()
                    : null;
                $source = $field->restrictLocation ? $field->restrictedLocationSource : $field->defaultUploadLocationSource;
                $volumeUid = explode(':', $source ?? '', 2)[1] ?? null;

                if ($existing && !$asset && LinkRecord::liveTargets([$existing->elementId])) {
                    $warnings[] = "Skipped the {$type} image: the linked element is unavailable.";
                    return null;
                }
                if ($asset) {
                    if (!$this->canReuse($asset, $field)) {
                        $warnings[] = "Skipped the {$type} image: the linked asset is unavailable here.";
                        return null;
                    }
                    return (int)$asset->id;
                }
                if ($this->actor && (!$volumeUid || !$this->actor->can("saveAssets:$volumeUid"))) {
                    $warnings[] = "Skipped the {$type} image: no upload permission.";
                    return null;
                }

                if (!PendingUpload::canStart($tmdbId, $type, $siteId)) {
                    $warnings[] = "Skipped the {$type} image: a previous upload needs review.";
                    return null;
                }

                return $this->downloadAndCreate($element, $field, $tmdbId, $type, $path, $size, $siteId, $existing, $warnings);
            });
        } catch (Throwable) {
            $warnings[] = "Could not import the {$type} image.";
            return null;
        }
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
        int $siteId,
        ?LinkRecord $existing,
        array &$warnings,
    ): ?int {
        // Leave time for the movie save, even on a cold configuration cache.
        // Existing assets have already been reused without a download.
        if ($this->budget && !$this->budget->allowsArtwork(TmdbClient::TIMEOUT + ImageDownloader::TIMEOUT)) {
            $warnings[] = "Skipped the {$type} download to leave time to save the movie.";
            return null;
        }

        try {
            $url = Plugin::$plugin->getTmdbConfig()->imageUrl($path, $size, $type);
        } catch (Throwable) {
            $warnings[] = "Could not resolve the {$type} image URL.";
            return null;
        }
        if ($url === null) {
            return null;
        }

        if ($this->budget && !$this->budget->allowsArtwork(ImageDownloader::TIMEOUT)) {
            $warnings[] = "Skipped the {$type} download to leave time to save the movie.";
            return null;
        }

        try {
            $downloaded = Plugin::$plugin->getImageDownloader()->download($url);
        } catch (Throwable) {
            $warnings[] = "Could not download the {$type} image.";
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
            // Choose the conflict-free name before the transaction so that a
            // terminated process leaves a durable record of the intended path.
            $asset->avoidFilenameConflicts = false;
            $asset->setScenario(Asset::SCENARIO_CREATE);

            $folder = Craft::$app->getAssets()->getFolderById($folderId);
            if (!$folder?->volumeId) {
                $warnings[] = "Skipped the {$type} image: the upload volume is unavailable.";
                return null;
            }
            if ($this->actor) {
                $asset->volumeId = $folder->volumeId;
                $asset->uploaderId = $this->actor->id;
                if (!Craft::$app->getElements()->canSave($asset, $this->actor)) {
                    $warnings[] = "Skipped the {$type} image: no upload permission.";
                    return null;
                }
            }

            $asset->filename = Craft::$app->getAssets()->getNameReplacementInFolder(
                AssetsHelper::prepareAssetName($asset->filename), $folderId,
            );
            $volume = $folder->getVolume();
            $pending = PendingUpload::start(
                $tmdbId, $type, $siteId, $volume, $folder->path . $asset->filename, $downloaded->path,
            );
            $tx = Craft::$app->getDb()->beginTransaction();
            $saved = false;
            try {
                $saved = Craft::$app->getElements()->saveElement($asset);
                if (!$saved) {
                    $tx->rollBack();
                    $warnings[] = "Could not save the {$type} asset. Validation failed.";
                    return null;
                }
                if (!LinkRecord::write($tmdbId, $asset->id, $type, $siteId, $existing)) {
                    throw new \RuntimeException('Could not record the asset link.');
                }
                $pending->clearRecord();
                $tx->commit();
                return $assetId = (int)$asset->id;
            } catch (Throwable $e) {
                if ($tx->getIsActive()) {
                    $tx->rollBack();
                    if ($saved && $pending->path === $asset->getPath()) {
                        $pending->compensate($volume);
                    }
                }
                throw $e;
            }
        } finally {
            if ($assetId === null && is_file($downloaded->path)) {
                unlink($downloaded->path);
            }
        }
    }
}
