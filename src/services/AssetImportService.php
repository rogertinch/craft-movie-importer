<?php

namespace tinch\movieimporter\services;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\elements\User;
use craft\events\AssetEvent;
use craft\fields\Assets;
use craft\helpers\Assets as AssetsHelper;
use craft\helpers\ElementHelper;
use Throwable;
use tinch\movieimporter\models\Settings;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\records\PendingUpload;
use tinch\movieimporter\tmdb\ImageDownloader;
use tinch\movieimporter\tmdb\TmdbClient;
use yii\base\Component;
use yii\base\Event;

/**
 * Downloads a TMDB image once and relates it to an element's Assets field.
 *
 * Extracted from ImportService so the movie images (poster/backdrop/logo) and
 * a person's headshot share one implementation of the temp-file lifecycle
 * rather than two copies of it. The element is taken as ElementInterface
 * because that is all Assets::resolveDynamicPathToFolderId() requires, which
 * is what lets a person entry use this unchanged.
 *
 * Download failures produce warnings. A restricted folder move must
 * abort the entry save before Craft can relocate a shared file.
 */
final class AssetImportService extends Component
{
    public ?ImportWarnings $notices = null;
    public ?User $actor = null;
    public ?ImportBudget $budget = null;

    public string $artworkPolicy = Settings::ARTWORK_REUSE;

    /**
     * Craft enforces restricted folders on every entry save, even for
     * unmapped or preserved fields and propagated variants. Abort before
     * the first file operation. A SQL rollback cannot move a file back.
     */
    public static function saveWithoutMovingAssets(Entry $entry): bool
    {
        $guard = static function (AssetEvent $event) {
            if (!$event->isNew && $event->asset->getScenario() === Asset::SCENARIO_MOVE) {
                throw new AssetMoveException();
            }
        };
        Event::on(Asset::class, Asset::EVENT_BEFORE_HANDLE_FILE, $guard);
        try {
            return Craft::$app->getElements()->saveElement($entry);
        } finally {
            Event::off(Asset::class, Asset::EVENT_BEFORE_HANDLE_FILE, $guard);
        }
    }

    public static function allowsReplacement(string $policy): bool
    {
        return in_array($policy, [Settings::ARTWORK_REUSE, Settings::ARTWORK_REFRESH], true);
    }

    public static function fingerprint(string $path, string $size): string
    {
        return hash('sha256', $size . "\0" . $path);
    }

    public function canReuse(Asset $asset, Assets $field, ?ElementInterface $element = null): bool
    {
        if ($this->actor && !Craft::$app->getElements()->canView($asset, $this->actor)) {
            return false;
        }
        $source = $field->restrictLocation ? $field->restrictedLocationSource : $field->defaultUploadLocationSource;
        if ($source !== 'volume:' . $asset->getVolume()->uid) {
            return false;
        }
        // Craft may move a shared asset when saving a restricted relation.
        // Decline even a seemingly harmless reuse if the upload folders differ.
        return !$field->restrictLocation || ($element
            && (!$this->actor || Craft::$app->getElements()->canSave($asset, $this->actor))
            && $asset->folderId === $field->resolveDynamicPathToFolderId($element));
    }

    /**
     * Apply the field policy under the image identity lock. Refresh creates
     * a new file and only switches the link after the new asset validates.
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
        $before = count($warnings);
        $code = 'images';
        try {
            // Craft detects empty path segments, but "movie-{id}" could
            // otherwise resolve to a literal "movie-" folder before save.
            $subpath = $field->restrictLocation
                ? $field->restrictedLocationSubpath . '/' . ($field->allowSubfolders ? $field->restrictedDefaultUploadSubpath : '')
                : $field->defaultUploadLocationSubpath;
            if (!$element->id && preg_match('/\{\{?\s*(?:(?:object|entry)\.)?id\b/', (string)$subpath)) {
                $code = 'folder';
                $warnings[] = "Skipped the {$type} image. The folder needs an entry ID. Save and re-import to add it.";
                return null;
            }
            // Craft may suffix a new movie's slug to avoid an existing URI.
            // Preview that decision for the folder without changing the entry being saved.
            if ($element instanceof Entry && !$element->id && $element->slug
                && preg_match('/\{\{?\s*(?:(?:object|entry)\.)?slug\b/', (string)$subpath)
                && ElementHelper::doesUriFormatHaveSlugTag($element->getUriFormat() ?? '')) {
                $element = clone $element;
                ElementHelper::setUniqueUri($element);
            }
            // Unknown override values must never authorize replacement.
            if (!self::allowsReplacement($this->artworkPolicy)
                && $element->id && (clone $element->getFieldValue($field->handle))->status(null)->limit(null)->exists()) {
                return null;
            }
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
                    if (!$this->canReuse($asset, $field, $element)) {
                        $warnings[] = "Skipped the {$type} image: the linked asset is unavailable here. Check its volume, folder and permissions.";
                        return null;
                    }
                    if ($this->artworkPolicy !== Settings::ARTWORK_REFRESH
                        || $existing->artworkSource === self::fingerprint($path, $size)) {
                        return (int)$asset->id;
                    }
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
        } finally {
            if (count($warnings) > $before) {
                $this->notices?->add($code, $field);
            }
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
        try {
            $folderId = $field->resolveDynamicPathToFolderId($element);
            $folder = Craft::$app->getAssets()->getFolderById($folderId);
        } catch (Throwable) {
            $warnings[] = "Skipped the {$type} image: “{$field->handle}” has no resolvable upload location.";
            return null;
        }
        if (!$folder?->volumeId) {
            $warnings[] = "Skipped the {$type} image. Check the upload path for “{$field->handle}” and re-import after saving.";
            return null;
        }

        $asset = new Asset();
        $asset->newFolderId = $folderId;
        $asset->avoidFilenameConflicts = false;
        $asset->setScenario(Asset::SCENARIO_CREATE);
        if ($this->actor) {
            $asset->volumeId = $folder->volumeId;
            $asset->uploaderId = $this->actor->id;
            if (!Craft::$app->getElements()->canSave($asset, $this->actor)) {
                $warnings[] = "Skipped the {$type} image: no upload permission.";
                return null;
            }
        }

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
            $downloaded = Plugin::$plugin->getImageDownloader()->download($url, $type === LinkRecord::TYPE_LOGO);
        } catch (Throwable) {
            $warnings[] = "Could not download the {$type} image.";
            return null;
        }

        // A temp file now exists on disk. On success Craft moves it into the
        // volume (and unlinks it); on any failure below it must be cleaned up,
        // so the single `finally` owns that rather than every early return.
        $assetId = null;
        try {
            $owner = $element;
            if ($element instanceof Entry && $element->id) {
                $owner = Entry::find()->id($element->id)->siteId($siteId)->status(null)->one();
                if (!$owner || !ImportAccess::matches($owner, $element->sectionId, $element->typeId, $siteId)) {
                    $warnings[] = "Skipped the {$type} image: the entry changed during download.";
                    return null;
                }
                if (!self::allowsReplacement($this->artworkPolicy)
                    && (clone $owner->getFieldValue($field->handle))->status(null)->limit(null)->exists()) {
                    return null;
                }
            }
            if ($this->actor) {
                $uploader = ImportAccess::workerActor((int)$this->actor->id);
                if (!$uploader || ($owner instanceof Entry && !ImportAccess::writable($owner, $uploader))
                    || !$uploader->can("saveAssets:{$folder->getVolume()->uid}")
                    || !Craft::$app->getElements()->canSave($asset, $uploader)) {
                    $warnings[] = "Skipped the {$type} image: upload access changed.";
                    return null;
                }
            }
            $asset->tempFilePath = $downloaded->path;
            $asset->filename = "tmdb-{$tmdbId}-{$type}.{$downloaded->extension}";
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
                if (!LinkRecord::write($tmdbId, $asset->id, $type, $siteId, $existing, self::fingerprint($path, $size))) {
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
