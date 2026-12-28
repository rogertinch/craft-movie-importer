<?php

namespace tinch\movieimporter\jobs;

use Craft;
use craft\i18n\Translation;
use craft\queue\BaseJob;
use tinch\movieimporter\models\ImportResult;
use tinch\movieimporter\models\ImportState;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\ImportAttempt;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\services\ImportAccess;
use tinch\movieimporter\services\ImportBudget;
use tinch\movieimporter\services\ImportFailure;
use yii\queue\RetryableJobInterface;

class ImportMovieJob extends BaseJob implements RetryableJobInterface
{
    public int $tmdbId;
    public ?string $movieTitle = null;

    public ?string $attemptUid = null;

    /** @var list<string>|null Only handles travel with a selective refresh. */
    public ?array $refreshFields = null;

    public function getTtr(): int
    {
        return ImportBudget::TTR;
    }

    public function canRetry($attempt, $error): bool
    {
        // Only the read before mutation is safe to retry automatically.
        return false;
    }

    protected function createBudget(): ImportBudget
    {
        return new ImportBudget();
    }

    public function execute($queue): void
    {
        if (!$this->attemptUid) {
            throw new \RuntimeException(Craft::t('movie-importer', 'This legacy import must be reviewed and queued again.'));
        }

        $budget = $this->createBudget();
        $claimed = false;
        try {
            $attempt = ImportAttempt::find()->where(['uid' => $this->attemptUid, 'tmdbId' => $this->tmdbId])
                ->andWhere(['>=', 'dateCreated', ImportAttempt::cutoff()])->one();
            if (!$attempt || !$attempt->claim()) {
                return;
            }
            $claimed = true;
            if ($attempt->approvalExpired()) {
                $attempt->finish(ImportState::FAILED, reason: 'expired');
                return;
            }
            $siteId = Craft::$app->getSites()->getPrimarySite()->id;
            if ((int)$attempt->siteId !== $siteId) {
                $attempt->finish(ImportState::FAILED, reason: 'conflict');
                return;
            }

            LinkRecord::locked($this->tmdbId, LinkRecord::TYPE_MOVIE, $siteId, function () use ($attempt, $budget, $queue) {
                $actor = ImportAccess::workerActor((int)$attempt->actorId);
                if (!$actor) {
                    $attempt->finish(ImportState::FAILED, reason: 'permission');
                    return;
                }
                $this->setProgress($queue, 0.1, Craft::t('movie-importer', 'Importing movie from TMDB'));
                $result = Plugin::$plugin->getImport()->executeAttempt($attempt, $actor, $budget, $this->refreshFields);
                if ($result->status === ImportResult::STATUS_NOT_FOUND) {
                    $attempt->finish(ImportState::NOTHING_IMPORTED);
                } elseif ($result->status === ImportResult::STATUS_FAILED && $attempt->state === ImportAttempt::RUNNING) {
                    $attempt->finish(ImportState::FAILED, reason: $result->reason ?? 'failed', retryAfter: $result->retryAfter);
                    throw new \RuntimeException('Import could not be saved.');
                }
            });
        } catch (\Throwable) {
            // Re-read after rollback. A failed claim may belong to another worker.
            if ($claimed) {
                try {
                    if ($attempt->refresh() && $attempt->state === ImportAttempt::RUNNING) {
                        $attempt->finish(ImportState::FAILED, reason: 'failed');
                    }
                } catch (\Throwable) {
                    ImportFailure::report('outcome', 'unavailable', $this->tmdbId, $attempt->uid);
                }
            }
            $reference = ImportFailure::report($claimed ? 'worker' : 'claim', 'failed', $this->tmdbId, $attempt->uid ?? null);
            throw new \RuntimeException(Craft::t('movie-importer', 'Movie import {reference} failed. Review and resubmit.', [
                'reference' => $reference,
            ]));
        }
    }

    protected function defaultDescription(): ?string
    {
        return $this->movieTitle !== null
            ? Translation::prep('movie-importer', 'Importing “{title}” from TMDB', ['title' => $this->movieTitle])
            : Translation::prep('movie-importer', 'Importing TMDB movie {id}', ['id' => (string)$this->tmdbId]);
    }
}
