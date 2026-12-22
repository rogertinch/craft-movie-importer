<?php

use GuzzleHttp\Psr7\Response as GuzzleResponse;
use tinch\movieimporter\controllers\BulkController;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\tests\Integration\Support\FakeRequest;
use tinch\movieimporter\tests\Integration\Support\FakeTmdb;
use tinch\movieimporter\tests\Integration\Support\Seeder;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\MethodNotAllowedHttpException;

function bc_make(string $action, array $body, bool $acceptsJson = true, bool $isPost = true): BulkController
{
    $controller = new BulkController($action, Plugin::$plugin);
    $controller->request = new FakeRequest(bodyParams: $body, acceptsJson: $acceptsJson, isPost: $isPost);
    $controller->response = new \craft\web\Response();

    return $controller;
}

/** Expose BulkController's inherited authorization guard for direct testing. */
function bc_authorizationGuard(): callable
{
    $controller = new class ('bulk', Plugin::$plugin) extends BulkController {
        public function callGuard(): void
        {
            $this->requireImportPermission();
        }
    };

    return fn() => $controller->callGuard();
}

it('parses input without calling TMDB', function () {
    $response = bc_make('parse', ['input' => "550\nAlien (1979)"])->actionParse();

    expect($response->statusCode)->toBe(200);
    expect($response->data['rows'])->toHaveCount(2);
    expect($response->data['rows'][1])->toMatchArray([
        'kind' => 'title',
        'title' => 'Alien',
        'year' => 1979,
    ]);
});

it('rejects non-text bulk input', function () {
    $response = bc_make('parse', ['input' => ['550']])->actionParse();

    expect($response->statusCode)->toBe(400);
    expect($response->data['message'])->toBe('Pasted movies must be text.');
});

it('rejects more than fifty pasted movies', function () {
    $response = bc_make('parse', ['input' => implode("\n", range(1, 51))])->actionParse();

    expect($response->statusCode)->toBe(400);
    expect($response->data['message'])->toBe('Paste no more than 50 movies at a time.');
});

it('requires bulk parse input', function () {
    bc_make('parse', [])->actionParse();
})->throws(BadRequestHttpException::class);

it('requires POST requests for bulk parsing', function () {
    bc_make('parse', ['input' => '550'], isPost: false)->actionParse();
})->throws(MethodNotAllowedHttpException::class);

it('requires JSON responses for bulk parsing', function () {
    bc_make('parse', ['input' => '550'], acceptsJson: false)->actionParse();
})->throws(BadRequestHttpException::class);

it('returns an exact preview with imported state', function () {
    $movie = json_decode(FakeTmdb::fixture('movie-550.json'), true, flags: JSON_THROW_ON_ERROR);
    $movie['id'] = 990550;
    FakeTmdb::inject(json_encode($movie, JSON_THROW_ON_ERROR));
    FakeTmdb::injectConfig();

    $entry = Seeder::movieEntry('Imported Fixture');
    Seeder::movieLink(990550, (int)$entry->id);

    $response = bc_make('movie', ['tmdbId' => 990550])->actionMovie();

    expect($response->statusCode)->toBe(200);
    expect($response->data['movie'])->toHaveKeys([
        'tmdbId', 'title', 'year', 'poster', 'overview', 'imported', 'editUrl',
    ]);
    expect($response->data['movie']['tmdbId'])->toBe(990550);
    expect($response->data['movie']['imported'])->toBeTrue();
    expect($response->data['movie']['editUrl'])->toContain((string)$entry->id);
});

it('rejects a missing movie id', function () {
    bc_make('movie', [])->actionMovie();
})->throws(BadRequestHttpException::class);

it('rejects a non-positive movie id', function () {
    $response = bc_make('movie', ['tmdbId' => '0'])->actionMovie();

    expect($response->statusCode)->toBe(400);
    expect($response->data['message'])->toBe('A valid TMDB ID is required.');
});

it('rejects a non-scalar movie id', function () {
    $response = bc_make('movie', ['tmdbId' => ['550']])->actionMovie();

    expect($response->statusCode)->toBe(400);
    expect($response->data['message'])->toBe('A valid TMDB ID is required.');
});

it('returns a row-local failure when TMDB cannot find a movie', function () {
    FakeTmdb::injectResponses([new GuzzleResponse(404, [], '{}')]);

    $response = bc_make('movie', ['tmdbId' => 999999])->actionMovie();

    expect($response->statusCode)->toBe(400);
    expect($response->data['message'])->toContain('TMDB has no record');
});

it('returns retry-after when TMDB rate limits a movie preview', function () {
    FakeTmdb::injectResponses([new GuzzleResponse(429, ['Retry-After' => '7'], '{}')]);

    $response = bc_make('movie', ['tmdbId' => 550])->actionMovie();

    expect($response->statusCode)->toBe(400);
    expect($response->data['retryAfter'])->toBe(7);
});

it('requires a configured destination section', function () {
    Plugin::$plugin->getSettings()->defaultSectionId = null;

    (bc_authorizationGuard())();
})->throws(ForbiddenHttpException::class);

it('requires save permission for the configured destination', function () {
    Plugin::$plugin->getSettings()->defaultSectionId = Seeder::moviesSectionId();
    \Craft::$app->getUser()->setIdentity(null);

    (bc_authorizationGuard())();
})->throws(ForbiddenHttpException::class);

afterEach(function () {
    \Craft::$app->getUser()->setIdentity(null);
    Plugin::$plugin->getSettings()->defaultSectionId = null;
});

beforeEach(function () {
    $this->configureDestination();
    $this->oldActor = Craft::$app->getUser()->getIdentity();
    Craft::$app->getUser()->setIdentity(\craft\elements\User::find()->admin(true)->one());
});

afterEach(function () {
    Craft::$app->getUser()->setIdentity($this->oldActor);
});

it('rejects ambiguous IDs before requesting a preview', function ($id) {
    $history = [];
    FakeTmdb::injectResponses([new GuzzleResponse(200, [], '{"id":550,"title":"Test"}')], $history);
    $body = ['tmdbId' => $id];
    $preview = bc_make('movie', $body)->actionMovie();
    expect($history)->toBe([])->and($preview->statusCode)->toBe(400)
        ->and($preview->data['reason'])->toBe('invalid');
})->with('invalid movie IDs');

it('serializes preview recovery information independently of Craft HTTP 400', function ($status, $reason) {
    if ($status === 0) {
        FakeTmdb::injectError();
    } else {
        FakeTmdb::injectResponses([new GuzzleResponse($status, ['Retry-After' => '7'], '{"status_message":"PRIVATE_BODY"}')]);
    }
    $response = bc_make('movie', ['tmdbId' => 550])->actionMovie();
    (new \yii\web\JsonResponseFormatter())->format($response);
    $data = json_decode($response->content, true, flags: JSON_THROW_ON_ERROR);
    expect($response->statusCode)->toBe(400)->and($data['reason'])->toBe($reason)
        ->and($data['message'])->not->toContain('PRIVATE_BODY')
        ->and($data['retryAfter'] ?? null)->toBe($status === 429 ? 7 : null);
})->with([[0, 'unavailable'], [401, 'configuration'], [403, 'configuration'], [404, 'not-found'],
    [429, 'throttled'], [503, 'unavailable']]);

it('stops both bulk actions when a required key disappears', function () {
    Plugin::$plugin->getSettings()->apiKey = '$MI_NO_SUCH_CREDENTIAL';
    $history = [];
    FakeTmdb::injectResponses([new GuzzleResponse(200, [], '{"id":550,"title":"Test"}')], $history);
    $parse = bc_make('parse', ['input' => 'title: 1917'])->actionParse();
    $preview = bc_make('movie', ['tmdbId' => '550'])->actionMovie();
    expect($history)->toBe([])->and($parse->data['reason'])->toBe('configuration')
        ->and($preview->data['reason'])->toBe('configuration');
});
