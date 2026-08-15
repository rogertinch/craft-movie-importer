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
    // degrade to a bare failure, never to a 500.
    $status = stc_one(990110, '99999999');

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

beforeEach(function () {
    $this->origQueue = Craft::$app->getQueue();
});

afterEach(function () {
    // Component swaps are in-memory and outlive the DB rollback.
    Craft::$app->set('queue', $this->origQueue);
});
