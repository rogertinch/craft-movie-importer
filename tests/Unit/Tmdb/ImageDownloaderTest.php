<?php

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Response;
use tinch\movieimporter\tmdb\ImageDownloader;

const IMAGE_URL = 'https://image.tmdb.org/t/p/w780/abc.jpg';
const IMAGE_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

function downloaderWith(Response ...$responses): ImageDownloader
{
    $stack = HandlerStack::create(new MockHandler($responses));
    return new ImageDownloader(new Client(['handler' => $stack]));
}

it('saves verified raster bytes unchanged even when the URL suggests a different format', function ($mime, $extension) {
    $pixel = imagecreatetruecolor(2, 1);
    ob_start();
    $encode = 'image' . $mime;
    $encode($pixel);
    $bytes = ob_get_clean();
    $response = new Response(200, ['Content-Type' => "image/$mime", 'Content-Length' => (string)strlen($bytes)], $bytes);
    $result = downloaderWith($response)->download(IMAGE_URL);
    try {
        expect(file_get_contents($result->path))->toBe($bytes)
            ->and($result->extension)->toBe($extension)
            ->and(getimagesize($result->path)['mime'])->toBe("image/$mime");
    } finally {
        unlink($result->path);
    }
})->with([['jpeg', 'jpg'], ['png', 'png'], ['webp', 'webp'], ['gif', 'gif']]);

it('rejects unexpected origins and paths before making a request', function ($url) {
    $handler = new MockHandler([new Response(200, ['Content-Type' => 'image/png'], base64_decode(IMAGE_PNG))]);
    $downloader = new ImageDownloader(new Client(['handler' => $handler]));
    expect(fn() => $downloader->download($url))->toThrow(RuntimeException::class)
        ->and($handler->count())->toBe(1);
})->with(['https://example.org/t/p/w500/a.jpg', 'http://image.tmdb.org/t/p/w500/a.jpg', IMAGE_URL . '/more', IMAGE_URL . '?q=1']);

it('rejects a failed or invalid stream without retaining temporary files', function ($status, $type, $body, $length) {
    $before = glob(sys_get_temp_dir() . '/tmdb-img-*');
    $headers = ['Content-Type' => $type];
    if ($length !== null) {
        $headers['Content-Length'] = $length;
    }
    $response = new Response($status, $headers, $body);
    expect(fn() => downloaderWith($response)->download(IMAGE_URL, true))->toThrow(RuntimeException::class);
    expect(glob(sys_get_temp_dir() . '/tmdb-img-*'))->toBe($before);
})->with([
    [404, 'image/png', '', null],
    [206, 'image/png', base64_decode(IMAGE_PNG), null],
    [200, 'text/html', 'error', null],
    [200, 'image/jpeg', base64_decode(IMAGE_PNG), null],
    [200, 'image/png', substr(base64_decode(IMAGE_PNG), 0, -5), null],
    [200, 'image/png', base64_decode(IMAGE_PNG), '999'],
    [200, 'image/png', '', '50000000'],
    [200, 'image/svg+xml', '<svg xmlns="http://www.w3.org/2000/svg"><script/></svg>', null],
    [200, 'image/svg+xml', '<svg xmlns="http://www.w3.org/2000/svg" onload="noop()"/>', null],
    [200, 'image/svg+xml', '<svg xmlns="http://www.w3.org/2000/svg"><image href="external"/></svg>', null],
]);

it('does not follow a redirect even from the configured origin', function () {
    $handler = new MockHandler([new Response(302, ['Location' => IMAGE_URL]), new Response(404)]);
    $downloader = new ImageDownloader(new Client(['handler' => HandlerStack::create($handler)]));
    expect(fn() => $downloader->download(IMAGE_URL))->toThrow(RuntimeException::class)
        ->and($handler->count())->toBe(1);
});

it('stops an unknown-length transfer at the byte limit', function () {
    $total = 0;
    $body = new PumpStream(function ($size) use (&$total) {
        $total += $size;
        return $total > 25000000 ? false : str_repeat('a', $size);
    });
    $before = glob(sys_get_temp_dir() . '/tmdb-img-*');
    $response = new Response(200, ['Content-Type' => 'image/png'], $body);
    expect(fn() => downloaderWith($response)->download(IMAGE_URL))->toThrow(RuntimeException::class)
        ->and($total)->toBeLessThanOrEqual(ImageDownloader::MAX_BYTES + 65536)
        ->and(glob(sys_get_temp_dir() . '/tmdb-img-*'))->toBe($before);
});

it('permits only static SVG logos', function () {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><path d="M0 0L1 1" fill="#fff"/></svg>';
    $response = fn() => new Response(200, ['Content-Type' => 'image/svg+xml'], $svg);
    expect(fn() => downloaderWith($response())->download(IMAGE_URL))->toThrow(RuntimeException::class);
    $file = downloaderWith($response())->download(IMAGE_URL, true);
    try {
        expect($file->extension)->toBe('svg')->and(file_get_contents($file->path))->toBe($svg);
    } finally {
        unlink($file->path);
    }
});

it('aborts buffered handlers before the complete oversized response arrives', function (bool $declared, string $mime, int $limit) {
    $received = 0;
    $handler = static function ($request, array $options) use (&$received, $declared, $mime, $limit) {
        $headers = ['Content-Type' => $mime];
        if ($declared) {
            $headers['Content-Length'] = (string)($limit * 2);
        }
        $response = new Response(200, $headers);
        if (isset($options['on_headers'])) {
            $options['on_headers']($response);
        }
        while ($received < $limit * 2) {
            $received += 16384;
            if (isset($options['progress'])) {
                $options['progress'](0, $received, 0, 0);
            }
        }
        return GuzzleHttp\Promise\Create::promiseFor($response);
    };
    $downloader = new ImageDownloader(new Client(['handler' => $handler]));
    expect(fn() => $downloader->download(IMAGE_URL, true))->toThrow(RuntimeException::class);
    expect($received)->toBe($declared ? 0 : $limit + 16384);
})->with([true, false])->with([['image/svg+xml', 1048576], ['image/png', ImageDownloader::MAX_BYTES]]);
