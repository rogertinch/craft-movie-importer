<?php

namespace tinch\movieimporter\records;

use Craft;
use craft\db\ActiveRecord;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTimeImmutable;
use RuntimeException;
use tinch\movieimporter\models\ImportState;
use tinch\movieimporter\services\ImportWarnings;
use tinch\movieimporter\services\ImportFailure;

/**
 * One approval and its outcome. Never store the credential or a response body.
 *
 * @property string $uid
 * @property int $tmdbId
 * @property int $siteId
 * @property int $actorId
 * @property int|null $expectedId
 * @property int|null $elementId
 * @property string $fingerprint
 * @property string $state
 * @property string|null $reason
 * @property string|null $warningDetails
 */
final class ImportAttempt extends ActiveRecord
{
    // Internal only. The CP reports queued and in-flight work as pending.
    public const RUNNING = 'running';

    public static function tableName(): string
    {
        return '{{%movieimporter_attempts}}';
    }

    public static function cutoff(): string
    {
        return Db::prepareDateForDb(new DateTimeImmutable('-7 days'));
    }

    /** Delivery must start within 24 hours. Keep the outcome visible for seven days. */
    public function approvalExpired(): bool
    {
        $created = DateTimeHelper::toDateTime($this->dateCreated);
        return !$created || $created->getTimestamp() <= time() - 86400;
    }

    public function interrupted(): bool
    {
        $started = DateTimeHelper::toDateTime($this->dateUpdated);
        return $this->state === self::RUNNING && (!$started || $started->getTimestamp() <= time() - 86400);
    }

    /** Claim exactly once, even when two workers receive the same payload. */
    public function claim(): bool
    {
        $now = Db::prepareDateForDb(new DateTimeImmutable());
        $rows = self::updateAll(['state' => self::RUNNING, 'dateUpdated' => $now],
            ['uid' => $this->uid, 'state' => ImportState::PENDING]);
        if ($rows !== 1) {
            return false;
        }
        $this->state = self::RUNNING;
        $this->dateUpdated = $now;
        return true;
    }

    /** The same visibility scope applies to live polling and page reloads. */
    public static function visibleTo(int $actorId): \yii\db\ActiveQuery
    {
        return self::find()->where([
            'actorId' => $actorId,
            'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
        ])->andWhere(['>=', 'dateCreated', self::cutoff()]);
    }

    /** The caller must still confirm the linked entry before showing success. */
    public function outcome(): array
    {
        $state = $this->state;
        $reason = $this->reason;
        if ($state === self::RUNNING) {
            if (!$this->interrupted()) {
                return ['state' => ImportState::PENDING];
            }
            $state = ImportState::FAILED;
            $reason = 'interrupted';
        } elseif ($state === ImportState::PENDING && $this->approvalExpired()) {
            $state = ImportState::FAILED;
            $reason = 'expired';
        }
        $outcome = ['state' => $state];
        if ($state === ImportState::FAILED && preg_match('/^(configuration|invalid-response|throttled|unavailable|asset-move)(?::([0-9]{1,10}))?$/D', $reason ?? '', $parts)) {
            $outcome['reason'] = $parts[1];
            $outcome['error'] = ImportFailure::message($parts[1]);
            if (isset($parts[2])) {
                $updated = DateTimeHelper::toDateTime($this->dateUpdated);
                $remaining = (int)$parts[2] - max(0, time() - ($updated ? $updated->getTimestamp() : time()));
                if ($remaining > 0) {
                    $outcome['retryAfter'] = $remaining;
                    $outcome['error'] = Craft::t('movie-importer', 'TMDB is busy. Wait {seconds} seconds, then search again.', [
                        'seconds' => $remaining,
                    ]);
                }
            }
            return $outcome;
        }
        if ($state === ImportState::IMPORTED && $reason === 'selective') {
            $outcome['reason'] = $reason;
        }
        if ($state === ImportState::IMPORTED && $reason === 'warnings') {
            $outcome += ImportWarnings::outcome($this->warningDetails);
        }
        if (in_array($reason, ['conflict', 'permission', 'expired', 'interrupted', 'warnings', 'submission', 'failed'], true)) {
            $outcome['reason'] = $reason;
            $message = match ($reason) {
                'interrupted' => 'The worker stopped reporting. Check the entry before submitting a new import.',
                'expired' => 'Import approval expired. Review the movie again.',
                'conflict', 'permission' => 'The entry, settings or permissions changed. Review the movie again.',
                default => null,
            };
            if ($message !== null) {
                $outcome['error'] = Craft::t('movie-importer', $message);
            }
        }
        return $outcome;
    }

    public static function begin(int $movie, int $actor, int $site, ?int $expected, string $fingerprint): self
    {
        self::deleteAll(['<', 'dateCreated', self::cutoff()]);
        $attempt = new self();
        $attempt->uid = StringHelper::UUID();
        $attempt->tmdbId = $movie;
        $attempt->actorId = $actor;
        $attempt->siteId = $site;
        $attempt->expectedId = $expected;
        $attempt->fingerprint = $fingerprint;
        $attempt->state = ImportState::PENDING;
        if (!$attempt->save(false)) {
            throw new RuntimeException('Could not record the import request.');
        }
        return $attempt;
    }

    public function finish(
        string $state,
        ?int $elementId = null,
        ?string $reason = null,
        ?int $retryAfter = null,
        ?ImportWarnings $notices = null,
    ): void {
        if (!in_array($this->state, [ImportState::PENDING, self::RUNNING], true)) {
            throw new RuntimeException('This import has already finished.');
        }
        // Store a bounded delay alongside its safe code in the 24-character
        // reason column. dateUpdated anchors the countdown across CP reloads.
        if ($retryAfter && in_array($reason, ['throttled', 'unavailable'], true)) {
            $reason .= ':' . min(2147483647, $retryAfter);
        }
        $now = Db::prepareDateForDb(new DateTimeImmutable());
        $details = $reason === 'warnings' ? $notices?->encode() : null;
        $affected = self::updateAll([
            'state' => $state,
            'elementId' => $elementId,
            'reason' => $reason,
            'warningDetails' => $details,
            'dateUpdated' => $now,
        ], ['uid' => $this->uid, 'state' => $this->state]);
        if ($affected !== 1) {
            throw new RuntimeException('The import request is no longer pending.');
        }
        $this->state = $state;
        $this->reason = $reason;
        $this->warningDetails = $details;
        $this->dateUpdated = $now;
        $this->elementId = $elementId;
    }
}
