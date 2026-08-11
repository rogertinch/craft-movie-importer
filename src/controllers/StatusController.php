<?php

namespace tinch\movieimporter\controllers;

use Craft;
use craft\elements\Entry;
use craft\queue\Queue;
use Throwable;
use tinch\movieimporter\records\LinkRecord;
use yii\web\Response;

/**
 * Resolves what actually happened to a queued import, so the CP row can move
 * past "queued" to a terminal state instead of leaving the editor guessing.
 *
 * Two sources are consulted, in this order, because neither is sufficient alone:
 *
 * 1. The links table is the definitive record of success — it is written by the
 *    import itself, survives a page refresh, and yields the entry to link to.
 * 2. The queue is only consulted when there is no link yet, to tell a failure
 *    from a job that simply has not run. Craft's Queue::status() returns
 *    STATUS_DONE for an id it can no longer find (Queue.php:899-913), so "done
 *    with no link" is not success — for this plugin it means the job ran and
 *    created nothing, which ImportService reports as NOT_FOUND.
 */
class StatusController extends BaseController
{
    public function actionIndex(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $tmdbId = (int)$this->request->getRequiredBodyParam('tmdbId');

        if ($tmdbId <= 0) {
            return $this->asFailure('A valid TMDB ID is required.');
        }

        $jobId = $this->request->getBodyParam('jobId');
        $jobId = is_scalar($jobId) && (string)$jobId !== '' ? (string)$jobId : null;

        $link = $this->findLink($tmdbId);

        if ($link !== null) {
            $entry = Craft::$app->getElements()->getElementById(
                $link->elementId,
                Entry::class,
                $link->siteId,
            );

            return $this->asJson([
                'state' => 'imported',
                // A link whose element is gone (hard-deleted rather than
                // cascaded) still proves the import ran; only the link is lost.
                'editUrl' => $entry?->getCpEditUrl(),
                'title' => $entry?->title,
            ]);
        }

        return $this->asJson(['state' => $this->jobState($jobId)]);
    }

    /**
     * The import's own identity, read back: same type and site ImportService
     * writes, so "did it land?" is answered by the row the import creates.
     */
    protected function findLink(int $tmdbId): ?LinkRecord
    {
        try {
            /** @var LinkRecord|null $link */
            $link = LinkRecord::find()
                ->where([
                    'tmdbId' => $tmdbId,
                    'type' => LinkRecord::TYPE_MOVIE,
                    'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                ])
                ->one();

            return $link;
        } catch (Throwable $e) {
            Craft::error("Movie Importer status lookup failed: {$e->getMessage()}", __METHOD__);

            return null;
        }
    }

    /**
     * With no link written, the queue decides between "still coming" and
     * "over, and it produced nothing".
     */
    protected function jobState(?string $jobId): string
    {
        if ($jobId === null) {
            return 'unknown';
        }

        $queue = Craft::$app->getQueue();

        // Only Craft's own DB-backed queue exposes per-job status; a site running
        // a swapped-in driver (Redis, SQS) has no id to interrogate here. Degrade
        // to "pending" rather than reporting a failure that never happened.
        if (!$queue instanceof Queue) {
            return 'pending';
        }

        try {
            $status = $queue->status($jobId);
        } catch (Throwable) {
            return 'unknown';
        }

        return match ($status) {
            Queue::STATUS_FAILED => 'failed',
            Queue::STATUS_DONE => 'nothing-imported',
            default => 'pending',
        };
    }
}
