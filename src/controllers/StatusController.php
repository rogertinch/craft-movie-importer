<?php

namespace tinch\movieimporter\controllers;

use Craft;
use craft\elements\Entry;
use craft\queue\Queue;
use Throwable;
use tinch\movieimporter\models\ImportState;
use tinch\movieimporter\records\LinkRecord;
use yii\web\Response;

/**
 * Resolves what actually happened to a batch of queued imports, so the CP rows
 * can move past "queued" to a terminal state instead of leaving the editor
 * guessing.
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

        $items = $this->request->getRequiredBodyParam('items');

        if (!is_array($items) || $items === []) {
            return $this->asFailure('A non-empty list of items is required.');
        }

        $statuses = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $tmdbId = isset($item['tmdbId']) && is_scalar($item['tmdbId']) ? (int)$item['tmdbId'] : 0;

            $jobId = $item['jobId'] ?? null;
            $jobId = is_scalar($jobId) && (string)$jobId !== '' ? (string)$jobId : null;

            // One unusable entry must not blank out its siblings, so it resolves
            // to the state the client already treats as "keep waiting" rather
            // than failing the request.
            $statuses[$tmdbId] = $tmdbId > 0
                ? $this->resolveOne($tmdbId, $jobId)
                : ['state' => ImportState::UNKNOWN];
        }

        return $this->asJson(['statuses' => $statuses]);
    }

    /**
     * One row's verdict, using the same two sources and the same order as before:
     * the links table first, the queue only when there is no link.
     *
     * @return array{state: string, error?: string, editUrl?: string|null}
     */
    protected function resolveOne(int $tmdbId, ?string $jobId): array
    {
        $link = $this->findLink($tmdbId);

        if ($link === null) {
            $state = $this->jobState($jobId);

            // The two lookups are separate queries and are not in one
            // transaction, so a job that committed its link between them would
            // be reported from a stale read — as nothing-imported, the one
            // terminal state offering no way back, for a movie that imported
            // fine. Re-read once for any verdict that says the job is over and
            // left no link, rather than scoping this to a single state and
            // leaning on ImportService's internal write ordering to stay true.
            if (in_array($state, [ImportState::NOTHING_IMPORTED, ImportState::FAILED], true)) {
                $link = $this->findLink($tmdbId);
            }

            if ($link === null) {
                return array_filter([
                    'state' => $state,
                    // A failure the editor can't diagnose is a failure they can
                    // only retry blindly. Craft already truncates this for
                    // display (Queue::_truncateErrorMessage), and the caller has
                    // saveEntries on the destination section, so it is not a
                    // disclosure they couldn't get from the Queue Manager.
                    'error' => $state === ImportState::FAILED ? $this->jobError($jobId) : null,
                ], static fn($value): bool => $value !== null);
            }
        }

        // Nothing in the response needs custom fields — getCpEditUrl() reads
        // sectionId/canonicalId/slug — so skip the field-layout and
        // custom-field-param work a fully populated element would pay for.
        $entry = Craft::$app->getElements()->getElementById(
            $link->elementId,
            Entry::class,
            $link->siteId,
            ['withCustomFields' => false],
        );

        return [
            'state' => ImportState::IMPORTED,
            // A link whose element is gone (hard-deleted rather than cascaded)
            // still proves the import ran; only the destination is lost.
            'editUrl' => $entry?->getCpEditUrl(),
        ];
    }

    /**
     * The import's own identity, read back: same type and site ImportService
     * writes, so "did it land?" is answered by the row the import creates.
     */
    protected function findLink(int $tmdbId): ?LinkRecord
    {
        try {
            return LinkRecord::forTmdbId(
                $tmdbId,
                LinkRecord::TYPE_MOVIE,
                Craft::$app->getSites()->getPrimarySite()->id,
            );
        } catch (Throwable $e) {
            Craft::error("Movie Importer status lookup failed: {$e->getMessage()}", __METHOD__);

            return null;
        }
    }

    /**
     * Why the job failed, when the queue still has the row to say so. Best
     * effort by design: getJobDetails() throws for an id it no longer holds,
     * and a missing reason must degrade to a bare "Import failed" rather than
     * turning a diagnosable failure into a 500.
     */
    protected function jobError(?string $jobId): ?string
    {
        $queue = Craft::$app->getQueue();

        if ($jobId === null || !$queue instanceof Queue) {
            return null;
        }

        try {
            $error = $queue->getJobDetails($jobId)['error'] ?? '';
        } catch (Throwable) {
            return null;
        }

        return is_string($error) && $error !== '' ? $error : null;
    }

    /**
     * With no link written, the queue decides between "still coming" and
     * "over, and it produced nothing".
     */
    protected function jobState(?string $jobId): string
    {
        if ($jobId === null) {
            return ImportState::UNKNOWN;
        }

        $queue = Craft::$app->getQueue();

        // Every yii2-queue driver implements status(), but the reading below is
        // Craft's: DONE means the row is gone, because Craft's queue deletes on
        // release. A swapped-in driver (Redis, SQS) does not share that
        // semantic — and some throw NotSupportedException outright — so rather
        // than misreport, degrade to "pending" and let the links table (which is
        // driver-independent) carry success detection. The cost is losing
        // failure detection on those setups.
        if (!$queue instanceof Queue) {
            return ImportState::PENDING;
        }

        try {
            $status = $queue->status($jobId);
        } catch (Throwable) {
            return ImportState::UNKNOWN;
        }

        return match ($status) {
            Queue::STATUS_FAILED => ImportState::FAILED,
            Queue::STATUS_DONE => ImportState::NOTHING_IMPORTED,
            default => ImportState::PENDING,
        };
    }
}
