<?php

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use tinch\movieimporter\tmdb\TmdbAuthException;
use tinch\movieimporter\tmdb\TmdbClient;
use tinch\movieimporter\tmdb\TmdbException;
use tinch\movieimporter\tmdb\TmdbNotFoundException;
use tinch\movieimporter\tmdb\TmdbRateLimitException;

function clientReturning(array $responses, ?array &$history = null): TmdbClient
{
    $stack = HandlerStack::create(new MockHandler($responses));

    if ($history !== null) {
        $stack->push(GuzzleHttp\Middleware::history($history));
    }

    return new TmdbClient(new Client(['handler' => $stack]), 'test-key');
}

it('returns search results as DTOs', function () {
    $body = file_get_contents(__DIR__ . '/../../fixtures/search-fight-club.json');
    $client = clientReturning([new Response(200, [], $body)]);

    $results = $client->search('fight club');

    expect($results)->toHaveCount(2);
    expect($results[0]->tmdbId)->toBe(550);
    expect($results[0]->title)->toBe('Fight Club');
});

it('caps search results at the requested limit', function () {
    $body = file_get_contents(__DIR__ . '/../../fixtures/search-fight-club.json');
    $client = clientReturning([new Response(200, [], $body)]);

    expect($client->search('fight club', 1))->toHaveCount(1);
});

it('sends the api key as a query parameter', function () {
    $history = [];
    $body = file_get_contents(__DIR__ . '/../../fixtures/search-fight-club.json');
    $client = clientReturning([new Response(200, [], $body)], $history);

    $client->search('fight club');

    $uri = (string)$history[0]['request']->getUri();
    expect($uri)->toContain('api_key=test-key');
    expect($uri)->toContain('query=fight%20club');
    expect($uri)->not()->toContain('primary_release_year');
});

it('adds primary_release_year only when supplied', function () {
    $history = [];
    $client = clientReturning([new Response(200, [], '{"results":[]}')], $history);

    $client->search('Alien', 10, 1979);

    expect((string)$history[0]['request']->getUri())
        ->toContain('primary_release_year=1979');
});

it('fetches an exact preview without import-only appended payloads', function () {
    $history = [];
    $body = file_get_contents(__DIR__ . '/../../fixtures/movie-550.json');
    $client = clientReturning([new Response(200, [], $body)], $history);

    expect($client->getMoviePreview(550)->title)->toBe('Fight Club');
    expect((string)$history[0]['request']->getUri())->not()->toContain('append_to_response');
});

it('returns a movie detail DTO', function () {
    $body = file_get_contents(__DIR__ . '/../../fixtures/movie-550.json');
    $client = clientReturning([new Response(200, [], $body)]);

    expect($client->getMovie(550)->title)->toBe('Fight Club');
});

it('requests credits and images in one call', function () {
    $history = [];
    $body = file_get_contents(__DIR__ . '/../../fixtures/movie-550.json');
    $client = clientReturning([new Response(200, [], $body)], $history);

    $client->getMovie(550);

    expect((string)$history[0]['request']->getUri())
        ->toContain('append_to_response=credits%2Cimages');
});

it('throws an auth exception on 401', function () {
    $client = clientReturning([new Response(401, [], '{"status_message":"Invalid API key"}')]);

    $client->getMovie(550);
})->throws(TmdbAuthException::class);

it('throws a not-found exception on 404', function () {
    $client = clientReturning([new Response(404, [], '{"status_message":"Not found"}')]);

    $client->getMovie(999999999);
})->throws(TmdbNotFoundException::class);

it('exposes retry-after on 429', function () {
    $client = clientReturning([new Response(429, ['Retry-After' => '7'], '{}')]);

    try {
        $client->getMovie(550);
        $this->fail('Expected TmdbRateLimitException');
    } catch (TmdbRateLimitException $e) {
        expect($e->retryAfter)->toBe(7);
    }
});

it('redacts api key from connection errors and keeps them in hierarchy', function () {
    $connectException = new ConnectException(
        'cURL error 7: Failed to connect to api.themoviedb.org port 443 (Connection refused) for https://api.themoviedb.org/3/movie/550?api_key=test-key&append_to_response=credits%2Cimages',
        new Request('GET', 'https://api.themoviedb.org/3/movie/550?api_key=test-key&append_to_response=credits%2Cimages'),
    );

    $stack = HandlerStack::create(new MockHandler([$connectException]));
    $client = new TmdbClient(new Client(['handler' => $stack]), 'test-key');

    try {
        $client->getMovie(550);
        $this->fail('Expected TmdbException');
    } catch (TmdbException $e) {
        expect($e->getMessage())->not()->toContain('test-key');
        expect($e->getMessage())->not->toContain('api_key', 'append_to_response', 'https://');
    }
});

it('rejects unusable movie details before mapping', function (string $body) {
    $client = clientReturning([new Response(200, [], $body)]);
    $client->getMovie(550);
})->with(['{"id":43,"title":"Other"}', '{"id":550,"title":"  "}', '{"id":550,"title":[]}', '{"id":550,"title":"Test","runtime":"oops"}'])
    ->throws(TmdbException::class);

it('refuses to preview a different resource', function () {
    clientReturning([new Response(200, [], '{"id":2,"title":"Other"}')])->getMoviePreview(1);
})->throws(TmdbException::class);

it('distinguishes invalid search data from empty results', function () {
    clientReturning([new Response(200, [], '{}')])->search('Alien');
})->throws(TmdbException::class);

it('drops broken nested metadata without losing valid movie fields', function () {
    $body = '{"id":1,"title":"Film","release_date":"2020-02-31","genres":[{},null,{"id":5,"name":"Drama"}],"credits":{"cast":[{"id":-5,"name":"Bad"}]}}';
    $movie = clientReturning([new Response(200, [], $body)])->getMovie(1);
    expect($movie->releaseDate)->toBeNull()->and($movie->genres)->toHaveCount(1)->and($movie->credits)->toBe([]);
});

it('keeps diagnostic text and payloads out of translated transport exceptions', function ($status) {
    $sentinel = 'PRIVATE_SENTINEL /private/path SQL SELECT Bearer token';
    $response = $status === 0
        ? new ConnectException($sentinel, new Request('GET', 'https://example.test/'))
        : new Response($status, [], json_encode(['status_message' => $sentinel]));
    try {
        clientReturning([$response])->getMovie(550);
        $this->fail('Expected the client to reject the response');
    } catch (TmdbException $e) {
        expect($e->getMessage())->not->toContain('PRIVATE_SENTINEL')
            ->and($e->getPrevious())->toBeNull();
    }
})->with([0, 401, 404, 429, 500]);

it('rejects empty credentials without contacting the remote service', function ($key) {
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"results":[]}')]));
    $stack->push(GuzzleHttp\Middleware::history($history));
    $client = new TmdbClient(new Client(['handler' => $stack]), $key);
    expect(fn() => $client->search('Alien'))->toThrow(TmdbAuthException::class);
    expect($history)->toHaveCount(0);
})->with(['', '  ', '$MISSING_KEY', '${MISSING_KEY}']);
