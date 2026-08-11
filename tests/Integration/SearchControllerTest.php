<?php

use tinch\movieimporter\controllers\SearchController;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\tests\Integration\Support\FakeRequest;
use tinch\movieimporter\tests\Integration\Support\FakeTmdb;
use tinch\movieimporter\tests\Integration\Support\Seeder;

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
    expect($first['poster'])->toBe('https://img.test/w92/pB8BM7pdSp6B6Ih7QZ4DrQ3PmJK.jpg');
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
