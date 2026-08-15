<?php

use craft\queue\Queue;
use tinch\movieimporter\controllers\StatusController;
use tinch\movieimporter\jobs\ImportMovieJob;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\tests\Integration\Support\CapturingQueue;
use tinch\movieimporter\tests\Integration\Support\FakeRequest;
use tinch\movieimporter\tests\Integration\Support\Seeder;
use yii\web\BadRequestHttpException;

function stc_make(array $body): StatusController
{
    $controller = new StatusController('status', Plugin::$plugin);
    $controller->request = new FakeRequest(bodyParams: $body);
    $controller->response = new \craft\web\Response();
    return $controller;
}

/** One item in, that item's status out — keeps the ported single-row cases readable. */
function stc_one(int $tmdbId, ?string $jobId = null): array
{
    $response = stc_make(['items' => [['tmdbId' => (string)$tmdbId, 'jobId' => $jobId]]])->actionIndex();

    return $response->data['statuses'][$tmdbId] ?? [];
}

it('throws BadRequest when items is missing entirely', function () {
    stc_make([])->actionIndex();
})->throws(BadRequestHttpException::class);

it('rejects an items value that is not a non-empty list', function () {
    $response = stc_make(['items' => []])->actionIndex();

    expect($response->statusCode)->toBe(400);
    expect($response->data['message'])->toBe('A non-empty list of items is required.');
});

it('caps the batch at 50 items and ignores the rest rather than failing the request', function () {
    // The legitimate client never sends more than TmdbClient::search()'s
    // slice of 10; 50 is generous headroom. Excess items are dropped, not
    // rejected — a cap that failed the whole request would take the
    // legitimate rows down with the excess ones.
    $items = [];
    for ($i = 0; $i < 60; $i++) {
        $items[] = ['tmdbId' => (string)(990200 + $i), 'jobId' => null];
    }

    $response = stc_make(['items' => $items])->actionIndex();

    expect($response->statusCode)->toBe(200);
    expect($response->data['statuses'])->toHaveCount(50);
    expect($response->data['statuses'])->toHaveKey(990200);
    expect($response->data['statuses'])->toHaveKey(990249);
    expect($response->data['statuses'])->not->toHaveKey(990250);
    expect($response->data['statuses'])->not->toHaveKey(990259);
});

it('does not let malformed items ahead of real ones consume the 50-item cap', function () {
    // The cap used to apply BEFORE filtering out non-array items, so 50
    // malformed entries followed by real ones would slice the batch down to
    // nothing but junk, dropping every legitimate row behind it. Filtering
    // first means the well-formed items are what the cap counts against.
    $items = [];
    for ($i = 0; $i < 50; $i++) {
        $items[] = 'not-an-array'; // malformed: getRequiredBodyParam() cannot guarantee shape
    }
    $items[] = ['tmdbId' => '990260', 'jobId' => null];
    $items[] = ['tmdbId' => '990261', 'jobId' => null];

    $response = stc_make(['items' => $items])->actionIndex();

    expect($response->statusCode)->toBe(200);
    expect($response->data['statuses'])->toHaveKey(990260);
    expect($response->data['statuses'])->toHaveKey(990261);
});

it('reports unknown for an unusable tmdbId without failing its siblings', function () {
    $entry = Seeder::movieEntry('Status Fixture');
    Seeder::movieLink(990102, (int)$entry->id);

    $response = stc_make(['items' => [
        ['tmdbId' => '0', 'jobId' => null],
        ['tmdbId' => '990102', 'jobId' => null],
    ]])->actionIndex();

    expect($response->statusCode)->toBe(200);
    expect($response->data['statuses'][0]['state'])->toBe('unknown');
    expect($response->data['statuses'][990102]['state'])->toBe('imported');
});

it('resolves several rows independently in one request', function () {
    $entry = Seeder::movieEntry('Status Batch');
    Seeder::movieLink(990103, (int)$entry->id);

    $response = stc_make(['items' => [
        ['tmdbId' => '990103', 'jobId' => null],
        ['tmdbId' => '990104', 'jobId' => null],
    ]])->actionIndex();

    expect($response->data['statuses'][990103]['state'])->toBe('imported');
    expect($response->data['statuses'][990104]['state'])->toBe('unknown');
});

it('reports imported with the entry edit URL once the link exists', function () {
    $entry = Seeder::movieEntry('Status Fixture');
    Seeder::movieLink(990101, (int)$entry->id);

    $status = stc_one(990101, '123');

    expect($status['state'])->toBe('imported');
    expect($status['editUrl'])->toBeString()->toContain((string)$entry->id);
});

it('reports imported without an edit URL when the linked element is gone', function () {
    $entry = Seeder::movieEntry('Vanishing Fixture');
    Seeder::movieLink(990102, (int)$entry->id);
    Craft::$app->getElements()->deleteElement($entry);

    $status = stc_one(990102, '123');

    // The link still proves the import ran; only the destination is lost.
    expect($status['state'])->toBe('imported');
    expect($status['editUrl'])->toBeNull();
});

it('reports unknown when there is no link and no job id to consult', function () {
    $status = stc_one(990103);

    expect($status['state'])->toBe('unknown');
});

it('degrades to pending when the queue driver exposes no per-job status', function () {
    // A site running Redis/SQS has no id this endpoint can interrogate; the
    // contract is that it waits rather than inventing a failure.
    Craft::$app->set('queue', new CapturingQueue());

    $status = stc_one(990104, 'abc');

    expect($status['state'])->toBe('pending');
});

it('reports pending for a job still waiting in the queue', function () {
    $queue = Craft::$app->getQueue();
    expect($queue)->toBeInstanceOf(Queue::class);

    $jobId = $queue->push(new ImportMovieJob(['tmdbId' => 990105, 'movieTitle' => 'Waiting']));

    $status = stc_one(990105, $jobId);

    expect($status['state'])->toBe('pending');
});

it('reports failed for a job the queue has marked failed', function () {
    $queue = Craft::$app->getQueue();
    $jobId = $queue->push(new ImportMovieJob(['tmdbId' => 990106, 'movieTitle' => 'Doomed']));

    // Mark it failed the way the queue itself would, so status() reads a real row.
    // createCommand() takes raw column values — unlike ActiveRecord it does no
    // DateTime conversion, so the date has to be prepared for the DB here.
    Craft::$app->getDb()->createCommand()
        ->update('{{%queue}}', [
            'fail' => true,
            'dateFailed' => \craft\helpers\Db::prepareDateForDb(new DateTime()),
        ], ['id' => $jobId])
        ->execute();

    $status = stc_one(990106, $jobId);

    expect($status['state'])->toBe('failed');
});

it('returns the failure reason so the row can say more than "Import failed"', function () {
    // Retrying is the only move a bare failure leaves, and it is useless against
    // a bad API key. The queue already knows why; surface it.
    $queue = Craft::$app->getQueue();
    $jobId = $queue->push(new ImportMovieJob(['tmdbId' => 990109, 'movieTitle' => 'Explained']));

    Craft::$app->getDb()->createCommand()
        ->update('{{%queue}}', [
            'fail' => true,
            'error' => 'TMDB rejected the API key (401).',
            'dateFailed' => \craft\helpers\Db::prepareDateForDb(new DateTime()),
        ], ['id' => $jobId])
        ->execute();

    $status = stc_one(990109, $jobId);

    expect($status['state'])->toBe('failed');
    expect($status['error'])->toBe('TMDB rejected the API key (401).');
});

it('omits the error key when the queue has no reason to give', function () {
    // getJobDetails() throws for an id it no longer holds; a missing reason must
    // degrade to a bare failure, never to a 500. Assert `state` alongside —
    // stc_one() returns [] when the tmdbId key is absent from the response, so
    // `not->toHaveKey('error')` alone would pass vacuously if the whole entry
    // vanished instead of merely lacking a reason.
    $status = stc_one(990110, '99999999');

    expect($status['state'])->toBe('nothing-imported');
    expect($status)->not->toHaveKey('error');
});

it('prefers a written link over a job id the queue has already forgotten', function () {
    // The success path and the "job is over" path can both be true at once: a
    // finished job deletes its own queue row, so its id reads as DONE. Pin the
    // ordering — the link is the definitive record and must win, or a successful
    // import gets reported as nothing-imported, the one state with no way back.
    $entry = Seeder::movieEntry('Race Fixture');
    Seeder::movieLink(990108, (int)$entry->id);

    $status = stc_one(990108, '99999999');

    expect($status['state'])->toBe('imported');
    expect($status['editUrl'])->toBeString()->toContain((string)$entry->id);
});

it('reports nothing-imported when the job finished but wrote no link', function () {
    // Craft's Queue::status() returns STATUS_DONE for an id it can no longer
    // find, which for this plugin means the job ran and created nothing —
    // ImportService's NOT_FOUND path. Never conflate that with success.
    $status = stc_one(990107, '99999999');

    expect($status['state'])->toBe('nothing-imported');
});

// A raw-SQL-statement-count test ("does not scale its queries with the size
// of the batch") was attempted here per the task brief and deliberately
// dropped — see task-3-report.md for the full trail. Summary: the brief's
// EVENT_AFTER_EXECUTE/'afterQuery' approach is not a version difference to
// work around, it is a fatal error. yii\db\Command in this install
// (vendor/yiisoft/yii2/db/Command.php) defines no EVENT_* constant and calls
// no trigger() at all, so referencing the constant throws "Undefined
// constant" before the test body can even run (confirmed by running it). The
// fallback tried next -- counting Yii::getLogger() messages tagged
// 'yii\db\Command::*' -- traced one level deeper: Craft overrides
// Command::logQuery() to call Craft::debug() instead of Yii::info(), and
// Craft::debug() (vendor/yiisoft/yii2/BaseYii.php:409) is unconditionally
// gated on the process-wide YII_DEBUG constant, which this suite's bootstrap
// (vendor/craftcms/cms/bootstrap/bootstrap.php:159-170) fixes once from
// CRAFT_DEV_MODE before any test runs. Toggling $db->enableLogging at
// runtime does not help -- proven by instrumenting the toggle directly and
// observing zero logger messages either way -- because YII_DEBUG is a
// define() evaluated once at process bootstrap, not a runtime-checkable
// setting, and this suite does not run with CRAFT_DEV_MODE set. There is no
// query log, event, or counter this suite can read without changing how the
// whole integration process boots for every test, not just this one.
//
// The test below asserts the same property a different, reachable way: it
// counts calls to BaseController::linkedEntries() itself, which is the one
// call actionIndex() makes per lookup regardless of how the entry query it
// issues is shaped underneath. An anonymous StatusController subclass
// overrides the protected method to increment a public counter and delegate
// to the parent, so behaviour is unchanged and only the call count is
// observed. Every id used is pre-linked (Seeder::movieLink), so $pending is
// empty and the stale-read recheck's second linkedEntries() call never
// fires — the expected count is exactly 1, not "1 or 2".
function stc_counting(array $body): StatusController
{
    $controller = new class ('status', Plugin::$plugin) extends StatusController {
        public int $linkedEntriesCalls = 0;

        protected function linkedEntries(array $tmdbIds): array
        {
            $this->linkedEntriesCalls++;

            return parent::linkedEntries($tmdbIds);
        }
    };
    $controller->request = new FakeRequest(bodyParams: $body);
    $controller->response = new \craft\web\Response();

    return $controller;
}

it('takes exactly one linkedEntries() call whether the batch has one linked id or five', function () {
    $one = Seeder::movieEntry('Batch Count Single');
    Seeder::movieLink(990130, (int)$one->id);

    $singleController = stc_counting(['items' => [
        ['tmdbId' => '990130', 'jobId' => null],
    ]]);
    $singleController->actionIndex();

    $fiveIds = [990131, 990132, 990133, 990134, 990135];
    $items = [];
    foreach ($fiveIds as $tmdbId) {
        $entry = Seeder::movieEntry('Batch Count ' . $tmdbId);
        Seeder::movieLink($tmdbId, (int)$entry->id);
        $items[] = ['tmdbId' => (string)$tmdbId, 'jobId' => null];
    }

    $fiveController = stc_counting(['items' => $items]);
    $fiveController->actionIndex();

    // Same call count either way — the property this whole task exists to
    // guarantee. Asserting equality alone (1 vs 1) would also pass if both
    // sides were secretly 5; pin the absolute value on both.
    expect($singleController->linkedEntriesCalls)->toBe(1);
    expect($fiveController->linkedEntriesCalls)->toBe(1);
});

it('re-reads links once for the whole batch when a verdict says nothing was imported', function () {
    // Neither id has a link yet, and both jobs are marked failed in the queue —
    // FAILED is one of the two verdicts ([NOTHING_IMPORTED, FAILED]) that makes
    // $recheck non-empty, so this is what actually exercises the recheck branch
    // (the test this replaces sent one id with jobId => null, which resolves to
    // UNKNOWN — not in that filter — so $recheck stayed [] and the branch never
    // ran). With two qualifying rows, the recheck must still cost exactly one
    // additional linkedEntries() call for the whole batch, not one per row.
    $queue = Craft::$app->getQueue();
    $jobIdA = $queue->push(new ImportMovieJob(['tmdbId' => 990120, 'movieTitle' => 'Recheck A']));
    $jobIdB = $queue->push(new ImportMovieJob(['tmdbId' => 990121, 'movieTitle' => 'Recheck B']));

    foreach ([$jobIdA, $jobIdB] as $jobId) {
        Craft::$app->getDb()->createCommand()
            ->update('{{%queue}}', [
                'fail' => true,
                'dateFailed' => \craft\helpers\Db::prepareDateForDb(new DateTime()),
            ], ['id' => $jobId])
            ->execute();
    }

    $controller = stc_counting(['items' => [
        ['tmdbId' => '990120', 'jobId' => $jobIdA],
        ['tmdbId' => '990121', 'jobId' => $jobIdB],
    ]]);
    $response = $controller->actionIndex();

    expect($response->data['statuses'][990120]['state'])->toBe('failed');
    expect($response->data['statuses'][990121]['state'])->toBe('failed');
    // The main lookup plus one batched re-read, regardless of how many rows
    // produced a recheck-eligible verdict — never one re-read per row, which is
    // the whole point of batching the recheck in the first place.
    expect($controller->linkedEntriesCalls)->toBe(2);
});

/**
 * A StatusController whose linkedEntries() returns [] on its FIRST call —
 * as if that read ran before any link existed — and defers to the real
 * lookup (parent::linkedEntries(), a genuine query) on every call after.
 * Used to simulate a link landing in the window BETWEEN the main lookup and
 * the recheck: the link is written to the database up front and stays there
 * throughout, but only the second call is allowed to actually see it.
 */
function stc_racing(array $body): StatusController
{
    $controller = new class ('status', Plugin::$plugin) extends StatusController {
        private int $calls = 0;

        protected function linkedEntries(array $tmdbIds): array
        {
            $this->calls++;

            if ($this->calls === 1) {
                return [];
            }

            return parent::linkedEntries($tmdbIds);
        }
    };
    $controller->request = new FakeRequest(bodyParams: $body);
    $controller->response = new \craft\web\Response();

    return $controller;
}

it('flips a row to imported when a link lands between the main lookup and the recheck', function () {
    // The recheck exists for exactly one behaviour: a link that lands between
    // the main lookup and the recheck must flip a row from a terminal
    // failure/nothing-imported verdict to 'imported', not leave it stuck.
    // The other recheck tests above only prove the branch RUNS and costs one
    // extra call — both of their rows stay 'failed' throughout, so deleting
    // the loop that merges $rechecked into $linked/$pending would still pass
    // them. This test would not: stc_racing() forces the main lookup (call 1)
    // to miss a link that genuinely exists, so only the recheck (call 2, a
    // real query) can find it — the row can only resolve 'imported' if that
    // merge actually runs.
    $entry = Seeder::movieEntry('Race Window Fixture');
    Seeder::movieLink(990142, (int)$entry->id);

    // '99999999' is a job id the queue does not hold, so jobState() reads it
    // as STATUS_DONE -> NOTHING_IMPORTED — one of the two verdicts that makes
    // $recheck non-empty, which is what puts this row in front of the second
    // safeLinkedEntries() call at all.
    $response = stc_racing(['items' => [
        ['tmdbId' => '990142', 'jobId' => '99999999'],
    ]])->actionIndex();

    expect($response->statusCode)->toBe(200);
    expect($response->data['statuses'][990142]['state'])->toBe('imported');
    expect($response->data['statuses'][990142]['editUrl'])->toBeString()->toContain((string)$entry->id);
});

/**
 * A StatusController whose linkedEntries() throws starting from its
 * $failFromCall'th invocation (1-indexed; the default, 1, throws on every
 * call, including the first). Proves safeLinkedEntries() degrades a
 * transient failure (a DB hiccup) to "cannot conclude" — ImportState::UNKNOWN
 * — rather than 500ing the whole batch or letting a stale queue verdict
 * stand. Mirrors stc_counting()'s shape: an anonymous subclass overriding
 * the one protected seam, so behaviour elsewhere is unchanged.
 *
 * The call-count threshold exists to isolate actionIndex()'s SECOND
 * safeLinkedEntries() call site (the batched recheck) from the first (the
 * main lookup): a test of the recheck throwing needs the main lookup to
 * succeed, or the main-lookup-failed branch short-circuits before the
 * recheck is ever reached.
 */
function stc_throwing(array $body, int $failFromCall = 1): StatusController
{
    $controller = new class ('status', Plugin::$plugin) extends StatusController {
        public int $failFromCall = 1;
        private int $calls = 0;

        protected function linkedEntries(array $tmdbIds): array
        {
            $this->calls++;

            if ($this->calls >= $this->failFromCall) {
                throw new RuntimeException('simulated DB hiccup');
            }

            return parent::linkedEntries($tmdbIds);
        }
    };
    $controller->failFromCall = $failFromCall;
    $controller->request = new FakeRequest(bodyParams: $body);
    $controller->response = new \craft\web\Response();

    return $controller;
}

it('reports unknown, not the queue verdict, when the main link lookup throws', function () {
    // This is the exact dead-end the fix exists for: a real link exists for
    // this id — the movie DID import — but the throw means the request never
    // learns that. Before the fix, [] from safeLinkedEntries() was
    // indistinguishable from "no link exists", so this id fell through to
    // jobState(), which reads '99999999' (a job the queue no longer holds) as
    // STATUS_DONE and reports ImportState::NOTHING_IMPORTED — the one
    // terminal state with no retry and no link, asserted of a film that is
    // actually sitting in the entries list. The lookup having thrown means we
    // do not know, so the queue must not be consulted for this id at all;
    // 'unknown' is the only honest answer, and it is also the state the
    // client already treats as "keep waiting".
    $entry = Seeder::movieEntry('Throwing Lookup Fixture A');
    Seeder::movieLink(990140, (int)$entry->id);

    $response = stc_throwing(['items' => [
        ['tmdbId' => '990140', 'jobId' => '99999999'],
    ]])->actionIndex();

    expect($response->statusCode)->toBe(200);
    expect($response->data['statuses'][990140]['state'])->toBe('unknown');
});

it('reports unknown, not the pre-recheck verdict, when the recheck link lookup throws', function () {
    // No link, and the queue reports the job failed — FAILED is one of the two
    // verdicts that makes $recheck non-empty, so this row drives
    // safeLinkedEntries() at its SECOND call site too. failFromCall: 2 lets
    // the MAIN lookup (call 1) succeed normally — it must, or the
    // main-lookup-failed branch would short-circuit before actionIndex() ever
    // computes $pending/$recheck, and this test would (silently) stop
    // exercising the recheck path at all. The recheck (call 2) then throws;
    // it exists only to catch a link that landed between the two reads, so if
    // it cannot answer either, the FAILED verdict it was meant to
    // double-check is not trustworthy — it must not stand. The row resolves
    // 'unknown', not 'failed', and the request must not fail outright.
    $queue = Craft::$app->getQueue();
    $jobId = $queue->push(new ImportMovieJob(['tmdbId' => 990141, 'movieTitle' => 'Throwing Lookup Fixture B']));

    Craft::$app->getDb()->createCommand()
        ->update('{{%queue}}', [
            'fail' => true,
            'dateFailed' => \craft\helpers\Db::prepareDateForDb(new DateTime()),
        ], ['id' => $jobId])
        ->execute();

    $response = stc_throwing(['items' => [
        ['tmdbId' => '990141', 'jobId' => $jobId],
    ]], failFromCall: 2)->actionIndex();

    expect($response->statusCode)->toBe(200);
    expect($response->data['statuses'][990141]['state'])->toBe('unknown');
});

beforeEach(function () {
    $this->origQueue = Craft::$app->getQueue();
});

afterEach(function () {
    // Component swaps are in-memory and outlive the DB rollback.
    Craft::$app->set('queue', $this->origQueue);
});
