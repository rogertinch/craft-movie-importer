<?php

namespace tinch\movieimporter\records;

use Craft;
use craft\db\ActiveRecord;
use craft\models\Volume;
use RuntimeException;

/**
 * A short-lived record of a file that may outlive a DB rollback. Held under
 * the same source lock as the asset link. Never delete a previous job's file.
 *
 * @property int $id
 * @property int $siteId
 * @property int $tmdbId
 * @property string $type
 * @property string $volumeUid
 * @property string $path
 * @property string $digest
 */
final class PendingUpload extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%movieimporter_uploads}}';
    }

    public static function canStart(int $tmdbId, string $type, int $siteId): bool
    {
        $pending = self::findOne(compact('tmdbId', 'type', 'siteId'));
        if (!$pending) {
            return true;
        }

        $volume = Craft::$app->getVolumes()->getVolumeByUid($pending->volumeUid);
        if (!$volume || $volume->fileExists($pending->path)) {
            Craft::warning("Review pending Movie Importer upload #{$pending->id} before retrying.", __METHOD__);
            return false;
        }

        // Nothing was written, or the operator has moved the file aside.
        $pending->clearRecord();
        return true;
    }

    public static function start(int $tmdbId, string $type, int $siteId, Volume $volume, string $path, string $file): self
    {
        $record = new self();
        $record->setAttributes(compact('tmdbId', 'type', 'siteId', 'path'), false);
        $record->volumeUid = $volume->uid;
        $digest = hash_file('sha256', $file);
        if (!$digest) {
            throw new RuntimeException('Could not verify the temporary image.');
        }
        $record->digest = $digest;
        if (!$record->save(false)) {
            throw new RuntimeException('Could not track the image upload.');
        }
        return $record;
    }

    public function clearRecord(): void
    {
        if (self::deleteAll(['id' => $this->id]) !== 1) {
            throw new RuntimeException('Could not finish the image upload.');
        }
    }

    /** Only compensate an upload confirmed by this process, at its original path. */
    public function compensate(Volume $volume): void
    {
        if ($volume->uid !== $this->volumeUid) {
            return;
        }
        if ($volume->fileExists($this->path)) {
            $stream = $volume->getFileStream($this->path);
            try {
                $hash = hash_init('sha256');
                hash_update_stream($hash, $stream);
                if (!hash_equals($this->digest, hash_final($hash))) {
                    return;
                }
            } finally {
                fclose($stream);
            }
            $volume->deleteFile($this->path);
            if ($volume->fileExists($this->path)) {
                return;
            }
        }
        $this->clearRecord();
    }
}
