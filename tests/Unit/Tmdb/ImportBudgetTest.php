<?php

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use tinch\movieimporter\services\ImportBudget;
use tinch\movieimporter\tmdb\TmdbClient;
use tinch\movieimporter\tmdb\TmdbException;
use tinch\movieimporter\tmdb\TmdbTransientException;

function budgetClient(array $responses, array &$history): TmdbClient
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));
    return new TmdbClient(new Client(['handler' => $stack]), 'test-key');
}

it('recovers a transient detail fetch with bounded backoff and no real sleep', function (int $status) {
    $first = $status === 0
        ? new ConnectException('Timeout', new Request('GET', 'https://example.test'))
        : new Response($status, ['Retry-After' => '1']);
    $history = $delays = [];
    $client = budgetClient([$first, new Response(503), new Response(200, [], '{"id":1,"title":"Film"}')], $history);
    $time = (object)['ms' => 0];
    $budget = new ImportBudget(fn() => $time->ms, function ($ms) use (&$delays, $time) {
        $time->ms += $ms;
        $delays[] = $ms;
    });
    $movie = $budget->fetch(fn() => $client->getMovie(1));
    expect($movie->title)->toBe('Film')->and($history)->toHaveCount(3)
        ->and($delays)->toHaveCount(2)
        ->and($delays[0])->toBeBetween($status ? 1000 : 250, $status ? 1100 : 350)
        ->and($delays[1])->toBeBetween(500, 600);
    foreach ($history as $call) {
        expect($call['options']['timeout'])->toBe(10)->and($call['options']['connect_timeout'])->toBe(5);
    }
})->with([0, 429, 503]);

it('leaves missing, invalid and unauthorized responses alone', function (int $status) {
    $history = [];
    $client = budgetClient([new Response($status, [], '{}')], $history);
    $budget = new ImportBudget(fn() => 0, fn() => throw new LogicException('Unexpected backoff'));
    expect(fn() => $budget->fetch(fn() => $client->getMovie(1)))->toThrow(TmdbException::class);
    expect($history)->toHaveCount(1);
})->with([200, 400, 401, 403, 404, 501]);

it('never sleeps through a long numeric or HTTP-date cooldown', function (int $status, bool $date) {
    $history = [];
    $client = budgetClient([new Response($status, ['Retry-After' => $date ? gmdate('D, d M Y H:i:s \G\M\T', time() + 120) : '120'])], $history);
    $budget = new ImportBudget(fn() => 0, fn() => throw new LogicException('Unexpected backoff'));
    try {
        $budget->fetch(fn() => $client->getMovie(1));
        $this->fail('Expected a cooldown');
    } catch (TmdbTransientException $e) {
        expect($e->retryAfter)->toBeBetween(118, 120)->and($history)->toHaveCount(1);
    }
})->with([429, 503])->with([true, false]);

it('stops once the detail window cannot fit another request', function () {
    $time = (object)['ms' => 0];
    $history = [];
    $client = budgetClient([new Response(503)], $history);
    $budget = new ImportBudget(fn() => $time->ms, fn() => throw new LogicException('Unexpected backoff'));
    expect(fn() => $budget->fetch(function () use ($client, $time) {
        $time->ms = 26000;
        return $client->getMovie(1);
    }))->toThrow(TmdbTransientException::class);
    expect($history)->toHaveCount(1);
});

it('skips even the first read if preflight used the detail window', function () {
    $time = (object)['ms' => 0];
    $budget = new ImportBudget(fn() => $time->ms);
    $time->ms = 26000;
    expect(fn() => $budget->fetch(fn() => throw new LogicException('Late request')))->toThrow(TmdbTransientException::class);
});

it('does not retry early when a pause is interrupted', function () {
    $time = (object)['ms' => 0];
    $history = [];
    $client = budgetClient([new Response(429, ['Retry-After' => '1'])], $history);
    $budget = new ImportBudget(fn() => $time->ms, fn() => $time->ms += 10);
    expect(fn() => $budget->fetch(fn() => $client->getMovie(1)))->toThrow(TmdbTransientException::class);
    expect($history)->toHaveCount(1);
});
