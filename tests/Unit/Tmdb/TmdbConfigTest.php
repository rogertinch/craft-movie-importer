<?php

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use tinch\movieimporter\tmdb\TmdbClient;
use tinch\movieimporter\tmdb\TmdbConfig;

const CONFIG_BODY = '{"images":{"secure_base_url":"https://image.tmdb.org/t/p/","poster_sizes":["w92","w500","original"]}}';

function configWithResponses(array $responses): TmdbConfig
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $client = new TmdbClient(new Client(['handler' => $stack]), 'test-key');

    return new TmdbConfig($client);
}

function makeConfigWith(array $fakeConfig): TmdbConfig
{
    // Create a client with a handler that will never be called (cache intercepts)
    $stack = HandlerStack::create(new MockHandler([]));
    $client = new TmdbClient(new Client(['handler' => $stack]), 'test-key');

    $cache = fn(string $key, callable $generate) => $fakeConfig;

    return new TmdbConfig($client, $cache);
}

it('builds an absolute image url', function () {
    $config = configWithResponses([new Response(200, [], CONFIG_BODY)]);

    expect($config->imageUrl('/abc.jpg', 'w500'))
        ->toBe('https://image.tmdb.org/t/p/w500/abc.jpg');
});

it('returns null for a null path', function () {
    $config = configWithResponses([new Response(200, [], CONFIG_BODY)]);

    expect($config->imageUrl(null))->toBeNull();
});

it('falls back to original for an unsupported size', function () {
    $config = configWithResponses([new Response(200, [], CONFIG_BODY)]);

    expect($config->imageUrl('/abc.jpg', 'w9999'))
        ->toBe('https://image.tmdb.org/t/p/original/abc.jpg');
});

it('fetches configuration only once', function () {
    // A single queued response: a second HTTP call would throw.
    $config = configWithResponses([new Response(200, [], CONFIG_BODY)]);

    $config->imageUrl('/a.jpg');
    $config->imageUrl('/b.jpg');

    expect($config->imageUrl('/c.jpg'))->toBe('https://image.tmdb.org/t/p/w500/c.jpg');
});

it('validates a backdrop size against backdrop_sizes, not poster_sizes', function () {
    $config = makeConfigWith([
        'images' => [
            'secure_base_url' => 'https://img/t/p/',
            'poster_sizes' => ['w780', 'original'],
            'backdrop_sizes' => ['w1280', 'original'],
        ],
    ]);
    expect($config->imageUrl('/b.jpg', 'w1280', 'backdrop'))->toBe('https://img/t/p/w1280/b.jpg');
});

it('falls back to original when the size is not offered for that group', function () {
    $config = makeConfigWith([
        'images' => [
            'secure_base_url' => 'https://img/t/p/',
            'poster_sizes' => ['w780', 'original'],
            'backdrop_sizes' => ['w1280', 'original'],
        ],
    ]);
    // w1280 is a backdrop size, not a poster size → falls back to original
    expect($config->imageUrl('/p.jpg', 'w1280', 'poster'))->toBe('https://img/t/p/original/p.jpg');
});

it('exposes the size list for a group', function () {
    $config = makeConfigWith([
        'images' => ['backdrop_sizes' => ['w300', 'w1280', 'original']],
    ]);
    expect($config->sizes('backdrop'))->toBe(['w300', 'w1280', 'original']);
});

it('offers the TMDB logo sizes as a fallback', function () {
    // Measured against the live /configuration endpoint on 2026-08-16.
    expect(TmdbConfig::fallbackSizes('logo'))
        ->toBe(['w45', 'w92', 'w154', 'w185', 'w300', 'w500', 'original']);
});

it('validates a logo size against logo_sizes', function () {
    $config = makeConfigWith([
        'images' => [
            'secure_base_url' => 'https://img/t/p/',
            'poster_sizes' => ['w780', 'original'],
            'logo_sizes' => ['w300', 'w500', 'original'],
        ],
    ]);

    expect($config->imageUrl('/l.png', 'w500', 'logo'))->toBe('https://img/t/p/w500/l.png');
    // w780 is a poster size, not a logo size → falls back to original.
    expect($config->imageUrl('/l.png', 'w780', 'logo'))->toBe('https://img/t/p/original/l.png');
});

it('knows TMDB profile sizes as a fallback', function () {
    // Verified against live /configuration on 2026-08-17. Profiles offer a much
    // narrower set than posters — no w92, no w342, no w500.
    expect(TmdbConfig::fallbackSizes('profile'))
        ->toBe(['w45', 'w185', 'h632', 'original']);
});
