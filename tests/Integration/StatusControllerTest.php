<?php

use craft\queue\Queue;
use tinch\movieimporter\controllers\StatusController;
use tinch\movieimporter\jobs\ImportMovieJob;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\LinkRecord;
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

/** A saved throwaway entry; rolls back with the per-test transaction. */
function stc_entry(string $title): \craft\elements\Entry
{
    $entry = new \craft\elements\Entry();
    $entry->sectionId = Seeder::moviesSectionId();
    $entry->typeId = Craft::$app->getEntries()->getEntryTypeByHandle(Seeder::moviesEntryTypeHandle())->id;
    $entry->title = $title;
    expect(Craft::$app->getElements()->saveElement($entry, false))->toBeTrue();
    return $entry;
}

function stc_link(int $tmdbId, int $elementId): void
{
    $link = new LinkRecord();
    $link->tmdbId = $tmdbId;
    $link->elementId = $elementId;
    $link->type = LinkRecord::TYPE_MOVIE;
    $link->siteId = Craft::$app->getSites()->getPrimarySite()->id;
    $link->lastImported = new DateTime();
    $link->save(false);
}

it('rejects a non-positive tmdbId', function () {
    $response = stc_make(['tmdbId' => '0'])->actionIndex();

    expect($response->statusCode)->toBe(400);
    expect($response->data['message'])->toBe('A valid TMDB ID is required.');
});

it('throws BadRequest when tmdbId is missing entirely', function () {
    stc_make([])->actionIndex();
})->throws(BadRequestHttpException::class);

it('reports imported with the entry edit URL once the link exists', function () {
    $entry = stc_entry('Status Fixture');
    stc_link(990101, (int)$entry->id);

    $response = stc_make(['tmdbId' => '990101', 'jobId' => '123'])->actionIndex();

    expect($response->data['state'])->toBe('imported');
    expect($response->data['editUrl'])->toBeString()->toContain((string)$entry->id);
    expect($response->data['title'])->toBe('Status Fixture');
});

it('reports imported without an edit URL when the linked element is gone', function () {
    $entry = stc_entry('Vanishing Fixture');
    stc_link(990102, (int)$entry->id);
    Craft::$app->getElements()->deleteElement($entry);

    $response = stc_make(['tmdbId' => '990102', 'jobId' => '123'])->actionIndex();

    // The link still proves the import ran; only the destination is lost.
    expect($response->data['state'])->toBe('imported');
    expect($response->data['editUrl'])->toBeNull();
});

it('reports unknown when there is no link and no job id to consult', function () {
    $response = stc_make(['tmdbId' => '990103'])->actionIndex();

    expect($response->data['state'])->toBe('unknown');
});

it('degrades to pending when the queue driver exposes no per-job status', function () {
    // A site running Redis/SQS has no id this endpoint can interrogate; the
    // contract is that it waits rather than inventing a failure.
    Craft::$app->set('queue', new CapturingQueue());

    $response = stc_make(['tmdbId' => '990104', 'jobId' => 'abc'])->actionIndex();

    expect($response->data['state'])->toBe('pending');
});

it('reports pending for a job still waiting in the queue', function () {
    $queue = Craft::$app->getQueue();
    expect($queue)->toBeInstanceOf(Queue::class);

    $jobId = $queue->push(new ImportMovieJob(['tmdbId' => 990105, 'movieTitle' => 'Waiting']));

    $response = stc_make(['tmdbId' => '990105', 'jobId' => $jobId])->actionIndex();

    expect($response->data['state'])->toBe('pending');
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

    $response = stc_make(['tmdbId' => '990106', 'jobId' => $jobId])->actionIndex();

    expect($response->data['state'])->toBe('failed');
});

it('prefers a written link over a job id the queue has already forgotten', function () {
    // The success path and the "job is over" path can both be true at once: a
    // finished job deletes its own queue row, so its id reads as DONE. Pin the
    // ordering — the link is the definitive record and must win, or a successful
    // import gets reported as nothing-imported, the one state with no way back.
    $entry = stc_entry('Race Fixture');
    stc_link(990108, (int)$entry->id);

    $response = stc_make(['tmdbId' => '990108', 'jobId' => '99999999'])->actionIndex();

    expect($response->data['state'])->toBe('imported');
    expect($response->data['editUrl'])->toBeString()->toContain((string)$entry->id);
});

it('reports nothing-imported when the job finished but wrote no link', function () {
    // Craft's Queue::status() returns STATUS_DONE for an id it can no longer
    // find, which for this plugin means the job ran and created nothing —
    // ImportService's NOT_FOUND path. Never conflate that with success.
    $response = stc_make(['tmdbId' => '990107', 'jobId' => '99999999'])->actionIndex();

    expect($response->data['state'])->toBe('nothing-imported');
});

beforeEach(function () {
    $this->origQueue = Craft::$app->getQueue();
});

afterEach(function () {
    // Component swaps are in-memory and outlive the DB rollback.
    Craft::$app->set('queue', $this->origQueue);
});
