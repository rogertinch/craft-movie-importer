<?php

namespace tinch\movieimporter\controllers;

use Craft;
use craft\queue\Queue;
use Throwable;
use tinch\movieimporter\models\ImportState;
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
    /**
     * The legitimate client never sends more than TmdbClient::search()'s
     * slice of 10 in-flight rows at once — this is generous headroom, not
     * the expected size. Each id with no link costs one Queue::status()
     * call, so an unbounded list is an unbounded read per request. Excess
     * items are ignored, not rejected: a cap that fails the request would be
     * worse for the client than the unbounded read it replaces, since the
     * legitimate rows it was riding along with would fail too. The cap is
     * applied to well-formed items only (see the array_filter() before it in
     * actionIndex()) — capping first would let malformed entries use up the
     * quota and silently drop real rows behind them.
     */
    private const MAX_BATCH_SIZE = 50;

    public function actionIndex(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $items = $this->request->getRequiredBodyParam('items');

        if (!is_array($items) || $items === []) {
            return $this->asFailure('A non-empty list of items is required.');
        }

        // Filter to well-formed items BEFORE capping, not after: array_slice()
        // used to run first, so 50 malformed entries ahead of real ones in the
        // same request would cap the batch down to nothing usable, dropping
        // every legitimate row along with the junk that preceded it.
        $items = array_filter($items, 'is_array');

        if (count($items) > self::MAX_BATCH_SIZE) {
            $items = array_slice($items, 0, self::MAX_BATCH_SIZE);
        }

        $requests = [];
        $statuses = [];

        foreach ($items as $item) {
            $tmdbId = isset($item['tmdbId']) && is_scalar($item['tmdbId']) ? (int)$item['tmdbId'] : 0;

            $jobId = $item['jobId'] ?? null;
            $jobId = is_scalar($jobId) && (string)$jobId !== '' ? (string)$jobId : null;

            // One unusable entry must not blank out its siblings, so it resolves
            // to the state the client already treats as "keep waiting".
            if ($tmdbId <= 0) {
                $statuses[$tmdbId] = ['state' => ImportState::UNKNOWN];
                continue;
            }

            $requests[$tmdbId] = $jobId;
        }

        return $this->asJson(['statuses' => $statuses + $this->resolveBatch($requests)]);
    }

    /**
     * What became of each of these TMDB ids, keyed by id — the batch form of the
     * per-row verdict this controller used to compute one row at a time.
     *
     * Two sources in the same order as before: the links table is definitive
     * success, and the queue is consulted only for ids with no link, to tell a
     * failure from a job that has not run.
     *
     * @param array<int, string|null> $requests tmdbId => jobId
     * @return array<int, array{state: string, error?: string, editUrl?: string|null}>
     */
    protected function resolveBatch(array $requests): array
    {
        $statuses = [];

        // One indexed link query plus one entry query, whatever the batch size.
        $mainLookupFailed = false;
        $linked = $this->safeLinkedEntries(array_keys($requests), $mainLookupFailed);

        $pending = [];

        if ($mainLookupFailed) {
            // The lookup THREW, so [] here does not mean "no links exist" — it
            // means we do not know. Consulting the queue for these ids would
            // let a stale-but-confident verdict stand in place of that
            // uncertainty: a DONE job for a movie that actually did import
            // reads as ImportState::NOTHING_IMPORTED, a dead end with no
            // retry and no link. Report the honest "cannot conclude" state
            // instead, which the client already treats as "keep waiting".
            //
            // Routed through $pending rather than written straight into
            // $statuses so the tail loop below stays the single place that
            // decides what a non-imported verdict looks like on the wire. A
            // failed lookup leaves $linked empty, so the imported loop is a
            // no-op here and every row arrives through $pending.
            foreach (array_keys($requests) as $tmdbId) {
                $pending[$tmdbId] = ImportState::UNKNOWN;
            }
        } else {
            // Only ids with no link need the queue, and only those can be stale.
            foreach ($requests as $tmdbId => $jobId) {
                if (!array_key_exists($tmdbId, $linked)) {
                    $pending[$tmdbId] = $this->jobState($jobId);
                }
            }

            // Same stale-read guard as before, batched: the link and queue reads
            // are separate queries in no transaction, so a job that committed
            // between them would be reported as nothing-imported — the one
            // terminal state offering no way back — for a movie that imported
            // fine. One extra query for the whole batch rather than one per row.
            $recheck = array_keys(array_filter(
                $pending,
                static fn(string $state): bool => in_array(
                    $state,
                    [ImportState::NOTHING_IMPORTED, ImportState::FAILED],
                    true,
                ),
            ));

            if ($recheck !== []) {
                $recheckFailed = false;
                $rechecked = $this->safeLinkedEntries($recheck, $recheckFailed);

                if ($recheckFailed) {
                    // Same reasoning as the main lookup: the recheck exists to
                    // catch a link that landed between the two reads, so if it
                    // cannot answer either, the terminal verdict it was meant
                    // to double-check is not trustworthy — report "cannot
                    // conclude" rather than letting a possibly-stale
                    // failed/nothing-imported stand.
                    foreach ($recheck as $tmdbId) {
                        $pending[$tmdbId] = ImportState::UNKNOWN;
                    }
                } else {
                    foreach ($rechecked as $tmdbId => $entry) {
                        $linked[$tmdbId] = $entry;
                        unset($pending[$tmdbId]);
                    }
                }
            }
        }

        foreach ($linked as $tmdbId => $entry) {
            $statuses[$tmdbId] = [
                'state' => ImportState::IMPORTED,
                // A link whose element is gone (hard-deleted rather than
                // cascaded) still proves the import ran; only the destination
                // is lost.
                'editUrl' => $entry?->getCpEditUrl(),
            ];
        }

        foreach ($pending as $tmdbId => $state) {
            $statuses[$tmdbId] = array_filter([
                'state' => $state,
                // A failure the editor can't diagnose is a failure they can
                // only retry blindly. Craft already truncates this for
                // display (Queue::_truncateErrorMessage), and the caller has
                // saveEntries on the destination section, so it is not a
                // disclosure they couldn't get from the Queue Manager.
                'error' => $state === ImportState::FAILED ? $this->jobError($requests[$tmdbId]) : null,
            ], static fn($value): bool => $value !== null);
        }

        return $statuses;
    }

    /**
     * linkedEntries(), degraded: a transient failure (a DB hiccup) must not
     * 500 the whole batch when the queue path can still answer for every row
     * in it. Mirrors the per-row link lookup this endpoint replaced, which caught
     * Throwable, logged via Craft::error(), and fell through to the queue the
     * same way, and matches SearchController::actionIndex()'s try/catch
     * around the same lookup.
     *
     * Called from both linkedEntries() sites in resolveBatch() — the main
     * lookup and the batched recheck. An empty array alone cannot distinguish
     * "the lookup ran and found nothing" from "the lookup threw", and those
     * two cases must not be treated the same: falling through to the queue
     * for a row this call actually has no answer for risks reporting
     * ImportState::NOTHING_IMPORTED for a movie that did import. $failed is
     * the caller's signal to keep those ids at ImportState::UNKNOWN instead
     * of consulting the queue for them at all.
     *
     * @param list<int> $tmdbIds
     * @param bool $failed Set to true when the lookup threw, left false
     *   (its default) when it completed normally. Passed by reference so
     *   the caller does not have to thread a return-value tuple through.
     * @return array<int, \craft\elements\Entry|null>
     */
    protected function safeLinkedEntries(array $tmdbIds, bool &$failed = false): array
    {
        try {
            return $this->linkedEntries($tmdbIds);
        } catch (Throwable $e) {
            // Include the exception itself, not just its message: this is the
            // only place a masked bug here (a persistent failure, not a
            // one-off hiccup) becomes diagnosable, and __toString() carries
            // the class, message and stack trace in one call.
            Craft::error("Movie Importer link lookup failed: {$e}", __METHOD__);

            $failed = true;

            return [];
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
