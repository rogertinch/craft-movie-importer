<?php

use tinch\movieimporter\controllers\SearchController;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\tests\Integration\Support\FakeRequest;
use tinch\movieimporter\tests\Integration\Support\FakeTmdb;
use tinch\movieimporter\tests\Integration\Support\Seeder;
use GuzzleHttp\Psr7\Response;

function sc_make(array $body): SearchController
{
    $controller = new SearchController('search', Plugin::$plugin);
    $controller->request = new FakeRequest(bodyParams: $body);
    $controller->response = new \craft\web\Response();
    return $controller;
}

/** A TMDB search response body with caller-chosen synthetic ids. */
function sc_searchBody(array $idTitlePairs): string
{
    $results = [];
    foreach ($idTitlePairs as $id => $title) {
        $results[] = [
            'id' => $id,
            'title' => $title,
            'release_date' => '1999-10-15',
            'poster_path' => '/poster.jpg',
            'overview' => 'Overview text.',
        ];
    }
    return json_encode(['page' => 1, 'results' => $results, 'total_results' => count($results)]);
}

it('returns an empty result set for a blank query without calling TMDB', function () {
    $response = sc_make(['query' => '   '])->actionIndex();

    expect($response->data)->toBe(['results' => []]);
});

it('maps TMDB results into the CP payload shape', function () {
    FakeTmdb::inject(FakeTmdb::fixture('search-fight-club.json'));
    FakeTmdb::injectConfig();

    $response = sc_make(['query' => 'fight club'])->actionIndex();

    $first = $response->data['results'][0];
    expect($first['tmdbId'])->toBe(550);
    expect($first['title'])->toBe('Fight Club');
    expect($first['year'])->toBe('1999');
    expect($first['poster'])->toBe('https://image.tmdb.org/t/p/w92/pB8BM7pdSp6B6Ih7QZ4DrQ3PmJK.jpg');
    expect($first)->toHaveKeys(['tmdbId', 'title', 'year', 'poster', 'overview', 'imported', 'editUrl']);
});

it('flags a result as imported when a movie link exists for it', function () {
    FakeTmdb::inject(sc_searchBody([990001 => 'Imported One', 990002 => 'Not Imported']));
    FakeTmdb::injectConfig();

    // movieimporter_links.elementId is NOT NULL with an FK to elements, so the
    // link needs a real element; both roll back with the per-test transaction.
    $entry = Seeder::movieEntry('Imported Fixture');
    Seeder::movieLink(990001, (int)$entry->id);

    $results = sc_make(['query' => 'anything'])->actionIndex()->data['results'];
    $byId = array_column($results, 'imported', 'tmdbId');

    expect($byId[990001])->toBeTrue();
    expect($byId[990002])->toBeFalse();

    // An imported row must carry the entry's own edit URL — pointing it at a
    // section index is the dead end this replaced.
    $urls = array_column($results, 'editUrl', 'tmdbId');
    expect($urls[990001])->toBeString()->toContain((string)$entry->id);
    expect($urls[990002])->toBeNull();
});

it('does not flag a link whose entry has been hard-deleted', function () {
    FakeTmdb::inject(sc_searchBody([990003 => 'Deleted Entry']));
    FakeTmdb::injectConfig();

    $entry = Seeder::movieEntry('Doomed Fixture');
    Seeder::movieLink(990003, (int)$entry->id);

    // Soft-delete: the link row survives (the FK cascades only on hard delete),
    // so this exercises the entry-query miss rather than the cascade.
    Craft::$app->getElements()->deleteElement($entry);

    $results = sc_make(['query' => 'anything'])->actionIndex()->data['results'];

    expect($results[0]['imported'])->toBeFalse();
    expect($results[0]['editUrl'])->toBeNull();
});

it('returns a failure response when the TMDB search throws', function () {
    FakeTmdb::injectError();

    $response = sc_make(['query' => 'fight club'])->actionIndex();

    expect($response->statusCode)->toBe(400);
    expect($response->data['message'])->toBeString()->not->toBe('');
});

it('passes a four-digit release year to TMDB', function () {
    $history = [];
    FakeTmdb::injectResponses([new Response(200, [], sc_searchBody([550 => 'Alien']))], $history);
    FakeTmdb::injectConfig();

    sc_make(['query' => 'Alien', 'year' => '1979'])->actionIndex();

    expect((string)$history[0]['request']->getUri())->toContain('primary_release_year=1979');
});

it('rejects a release year that is not four digits', function () {
    $response = sc_make(['query' => 'Alien', 'year' => '79'])->actionIndex();

    expect($response->statusCode)->toBe(400);
    expect($response->data['message'])->toBe('A four-digit release year is required.');
});

it('returns retry-after when TMDB rate limits search', function () {
    FakeTmdb::injectResponses([new Response(429, ['Retry-After' => '7'], '{}')]);

    $response = sc_make(['query' => 'Alien'])->actionIndex();

    expect($response->statusCode)->toBe(400);
    expect($response->data['retryAfter'])->toBe(7);
});

beforeEach(function () {
    $this->configureDestination();
    $this->oldActor = Craft::$app->getUser()->getIdentity();
    Craft::$app->getUser()->setIdentity(\craft\elements\User::find()->admin(true)->one());
});

afterEach(function () {
    Craft::$app->getUser()->setIdentity($this->oldActor);
});

it('rejects invalid search parameters before sending a query', function (array $body) {
    $history = [];
    FakeTmdb::injectResponses([new Response(200, [], '{"results":[]}')], $history);
    $response = sc_make($body)->actionIndex();
    expect($response->statusCode)->toBe(400)->and($history)->toBe([]);
})->with([[['query' => ['Alien']]], [['query' => 1917]], [['query' => str_repeat('映', 151)]],
    [['query' => 'Alien', 'year' => 1979.0]], [['query' => 'Alien', 'year' => false]]]);

it('searches for a 150-character Unicode title', function () {
    FakeTmdb::inject('{"results":[]}');
    expect(sc_make(['query' => str_repeat('映', 150)])->actionIndex()->statusCode)->toBe(200);
});

it('never describes a failed search endpoint as a missing film', function ($status, $reason) {
    FakeTmdb::injectResponses([new Response($status, [], '{}')]);
    expect(sc_make(['query' => 'Alien'])->actionIndex()->data['reason'])->toBe($reason);
})->with([[404, 'unavailable'], [401, 'configuration'], [429, 'throttled'], [500, 'unavailable']]);

it('attempts image configuration once per preview batch and recovers on the next search', function (int $status, string $body) {
    $history = [];
    $search = new Response(200, [], sc_searchBody(array_fill(976100, 10, 'Still visible')));
    $valid = new Response(200, [], '{"images":{"secure_base_url":"https://image.tmdb.org/t/p/","poster_sizes":["w92"]}}');
    FakeTmdb::injectResponses([$search, new Response($status, [], $body), $search, $valid, $search], $history);
    $cache = new yii\caching\ArrayCache();
    $config = new tinch\movieimporter\tmdb\TmdbConfig(Plugin::$plugin->getTmdb(), $cache->getOrSet(...));
    Plugin::$plugin->set('tmdbConfig', $config);
    $run = fn() => sc_make(['query' => 'visible'])->actionIndex()->data['results'];
    $rows = $run();
    expect($history)->toHaveCount(2)
        ->and(array_column($rows, 'poster'))->toBe(array_fill(0, 10, null))
        ->and(array_column($rows, 'title'))->toBe(array_fill(0, 10, 'Still visible'));
    foreach ([4, 5] as $calls) {
        expect(array_column($run(), 'poster'))->toBe(array_fill(0, 10, 'https://image.tmdb.org/t/p/w92/poster.jpg'))
            ->and($history)->toHaveCount($calls);
    }
})->with([[503, ''], [429, ''], [200, '{}'], [200, '{"images":{"secure_base_url":"https://image.tmdb.org/t/p/","poster_sizes":[42]}}']]);

it('blocks a stale search without spending a TMDB request', function () {
    $history = [];
    FakeTmdb::injectResponses([new Response(200, [], '{"results":[]}')], $history);
    Plugin::$plugin->getSettings()->defaultEntryTypeHandle = 'removed_type';
    $result = sc_make(['query' => '1917'])->actionIndex();
    expect($history)->toBe([])->and($result->statusCode)->toBe(400)
        ->and($result->data['reason'])->toBe('configuration');
});
