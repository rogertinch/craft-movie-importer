<?php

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
    $body['rulesVersion'] = \tinch\movieimporter\Plugin::$plugin->getSettings()->resolved()->rulesVersion();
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
        'review' => \tinch\movieimporter\services\ImportAccess::fingerprint(
            \tinch\movieimporter\Plugin::$plugin->getSettings()->resolved(),
            \craft\elements\Entry::find()->id($entry->id)->status(null)->one(),
        ),
    ]);

    $response = $controller->actionIndex();

    expect($response->statusCode)->toBe(200);
    expect($queue->pushed)->toHaveCount(1);
});

it('returns a private import token rather than the underlying queue id', function () {
    [$controller] = ic_make(['tmdbId' => '990550', 'title' => 'Fight Club']);

    $response = $controller->actionIndex();

    expect($response->data['jobId'])->not->toBe('0')
        ->toBe(Craft::$app->getQueue()->pushed[0]->attemptUid);
});

beforeEach(function () {
    $this->configureDestination();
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

beforeEach(function () {
    $this->oldActor = Craft::$app->getUser()->getIdentity();
    Craft::$app->getUser()->setIdentity(\craft\elements\User::find()->admin(true)->one());
});

afterEach(function () {
    Craft::$app->getUser()->setIdentity($this->oldActor);
});

it('rejects compound queue labels and bounds long movie names at the largest valid id', function () {
    [$bad, $queue] = ic_make(['tmdbId' => '550', 'title' => ['wrong']]);
    expect($bad->actionIndex()->statusCode)->toBe(400)->and($queue->pushed)->toBe([]);
    [$good, $queue] = ic_make(['tmdbId' => '2147483647', 'title' => str_repeat('映', 201)]);
    expect($good->actionIndex()->statusCode)->toBe(200)
        ->and($queue->pushed[0]->movieTitle)->toBe(str_repeat('映', 200));
});

it('never submits an ambiguous id', function ($id) {
    [$controller, $queue] = ic_make(['tmdbId' => $id]);
    expect($controller->actionIndex()->statusCode)->toBe(400)->and($queue->pushed)->toBe([]);
})->with('invalid movie IDs');

it('does not send an internal lookup exception to the requester', function () {
    $controller = new class('import', \tinch\movieimporter\Plugin::$plugin) extends ImportController {
        protected function linkedEntries(array $tmdbIds): array
        {
            throw new RuntimeException('PRIVATE_LOOKUP SQL');
        }
    };
    $controller->request = new FakeRequest(bodyParams: ['tmdbId' => 550]);
    $controller->response = new \craft\web\Response();
    $result = $controller->actionIndex();
    expect($result->statusCode)->toBe(400)->and($result->data['reason'])->toBe('submission')
        ->and(json_encode($result->data))->not->toContain('PRIVATE_LOOKUP');
});

it('prevents a stale submission when a credential disappears', function () {
    \tinch\movieimporter\Plugin::$plugin->getSettings()->apiKey = '$MI_NO_SUCH_CREDENTIAL';
    [$controller, $queue] = ic_make(['tmdbId' => '990550']);
    $response = $controller->actionIndex();
    expect($response->statusCode)->toBe(400)->and($response->data['message'])->toContain('API key')
        ->and($queue->pushed)->toBe([]);
});

it('requires the rules shown on the page even for a new movie', function (bool $missing) {
    $settings = \tinch\movieimporter\Plugin::$plugin->getSettings();
    $settings->artworkPolicy = 'preserve';
    [$controller, $queue] = ic_make(['tmdbId' => 990551]);
    if ($missing) {
        $controller->request = new FakeRequest(bodyParams: ['tmdbId' => 990551]);
    } else {
        $settings->artworkPolicy = 'refresh';
    }
    $response = $controller->actionIndex();
    expect($response->statusCode)->toBe(400)
        ->and($response->data['message'])->toContain('Reload')
        ->and($queue->pushed)->toBe([]);
})->with([true, false]);
