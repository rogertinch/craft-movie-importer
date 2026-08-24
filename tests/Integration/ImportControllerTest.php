<?php

use Craft;
use tinch\movieimporter\controllers\ImportController;
use tinch\movieimporter\jobs\ImportMovieJob;
use tinch\movieimporter\tests\Integration\Support\Seeder;
use tinch\movieimporter\tests\Integration\Support\CapturingQueue;
use tinch\movieimporter\tests\Integration\Support\FakeRequest;
use yii\web\BadRequestHttpException;

/**
 * Build an ImportController with a fake request + a capturing queue swapped in,
 * call actionIndex() directly (beforeAction gating is covered in BaseControllerTest).
 */
function ic_make(array $body): array
{
    $queue = new CapturingQueue();
    Craft::$app->set('queue', $queue);

    $controller = new ImportController('import', \tinch\movieimporter\Plugin::$plugin);
    $controller->request = new FakeRequest(bodyParams: $body);
    $controller->response = new \craft\web\Response();

    return [$controller, $queue];
}

it('rejects a non-positive tmdbId with a failure and queues nothing', function () {
    [$controller, $queue] = ic_make(['tmdbId' => '0']);

    $response = $controller->actionIndex();

    expect($response->statusCode)->toBe(400);
    expect($response->data['message'])->toBe('A valid TMDB ID is required.');
    expect($queue->pushed)->toBe([]);
});

it('rejects a non-numeric tmdbId with a failure and queues nothing', function () {
    [$controller, $queue] = ic_make(['tmdbId' => 'not-a-number']);

    $response = $controller->actionIndex();

    expect($response->statusCode)->toBe(400);
    expect($response->data['message'])->toBe('A valid TMDB ID is required.');
    expect($queue->pushed)->toBe([]);
});

it('throws BadRequest when tmdbId is missing entirely', function () {
    [$controller] = ic_make([]);

    $controller->actionIndex();
})->throws(BadRequestHttpException::class);

it('queues an ImportMovieJob and reports success for a valid tmdbId', function () {
    [$controller, $queue] = ic_make(['tmdbId' => '990550', 'title' => 'Fight Club']);

    $response = $controller->actionIndex();

    expect($response->statusCode)->toBe(200);
    expect($response->data['message'])->toBe('Import queued.');
    expect($queue->pushed)->toHaveCount(1);
    expect($queue->pushed[0])->toBeInstanceOf(ImportMovieJob::class);
    expect($queue->pushed[0]->tmdbId)->toBe(990550);
    expect($queue->pushed[0]->movieTitle)->toBe('Fight Club');
});

it('refuses to overwrite an existing movie without explicit re-import consent', function () {
    $entry = Seeder::movieEntry('Existing Fixture');
    Seeder::movieLink(990550, (int)$entry->id);
    [$controller, $queue] = ic_make(['tmdbId' => '990550', 'title' => 'Fight Club']);

    $response = $controller->actionIndex();

    expect($response->statusCode)->toBe(400);
    expect($response->data['message'])->toBe('This movie is already imported. Select re-import to overwrite it.');
    expect($queue->pushed)->toBe([]);
});

it('queues an existing movie when explicit re-import consent is present', function () {
    $entry = Seeder::movieEntry('Existing Fixture');
    Seeder::movieLink(990550, (int)$entry->id);
    [$controller, $queue] = ic_make([
        'tmdbId' => '990550',
        'title' => 'Fight Club',
        'reimport' => true,
    ]);

    $response = $controller->actionIndex();

    expect($response->statusCode)->toBe(200);
    expect($queue->pushed)->toHaveCount(1);
});

it('returns the queue job id so the row can resolve past "queued"', function () {
    [$controller] = ic_make(['tmdbId' => '990550', 'title' => 'Fight Club']);

    $response = $controller->actionIndex();

    // CapturingQueue::push() returns '0'; the contract under test is that
    // whatever the queue hands back reaches the client rather than being dropped.
    expect($response->data)->toHaveKey('jobId');
    expect($response->data['jobId'])->toBe('0');
});

beforeEach(function () {
    // Craft::$app->set('queue', null) doesn't just clear the cached instance —
    // yii\di\ServiceLocator::set() with a null definition removes the component
    // definition entirely, so later tests that trigger queue use (e.g. Craft's
    // search-index job on saveElement()) fail with the component gone. Capture
    // the real definition/instance up front and restore it instead.
    $this->origQueue = Craft::$app->getQueue();
});

afterEach(function () {
    // Component swaps are in-memory and outlive the DB rollback; restore the
    // original so later tests get Craft's real queue back.
    Craft::$app->set('queue', $this->origQueue);
});
