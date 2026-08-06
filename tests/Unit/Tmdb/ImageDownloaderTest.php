<?php

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use tinch\movieimporter\tmdb\ImageDownloader;

function downloaderWith(Response ...$responses): ImageDownloader
{
    $stack = HandlerStack::create(new MockHandler($responses));
    return new ImageDownloader(new Client(['handler' => $stack]));
}

it('writes the response body to a temp file and reports the extension', function () {
    $downloader = downloaderWith(new Response(200, ['Content-Type' => 'image/jpeg'], 'FAKEBYTES'));

    $result = $downloader->download('https://image.tmdb.org/t/p/w780/abc.jpg');

    expect(file_exists($result->path))->toBeTrue()
        ->and(file_get_contents($result->path))->toBe('FAKEBYTES')
        ->and($result->extension)->toBe('jpg');

    unlink($result->path);
});

it('derives png from the content type', function () {
    $downloader = downloaderWith(new Response(200, ['Content-Type' => 'image/png'], 'x'));
    $result = $downloader->download('https://image.tmdb.org/t/p/w780/abc');
    expect($result->extension)->toBe('png');
    unlink($result->path);
});

it('throws on a non-2xx response', function () {
    $downloader = downloaderWith(new Response(404, [], 'nope'));
    $downloader->download('https://image.tmdb.org/t/p/w780/missing.jpg');
})->throws(Exception::class);
