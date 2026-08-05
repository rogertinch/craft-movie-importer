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
