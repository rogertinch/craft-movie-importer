<?php

use GuzzleHttp\Psr7\Response;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\tests\Integration\Support\FakeImages;
use tinch\movieimporter\tests\Integration\Support\FakeTmdb;
use tinch\movieimporter\tests\Integration\Support\Seeder;

it('serves canned bytes through the real ImageDownloader', function () {
    FakeImages::inject(new Response(200, ['Content-Type' => 'image/png'], FakeImages::png()));

    $downloaded = Plugin::$plugin->getImageDownloader()->download('https://img.test/w500/poster.jpg');

    // The extension comes from the header, not the ".jpg" URL. This is the
    // property ImageImportTest's filename assertion rests on, so it is pinned
    // here at the transport layer too.
    expect($downloaded->extension)->toBe('png');
    expect(file_get_contents($downloaded->path))->toBe(FakeImages::png());

    @unlink($downloaded->path);
});

it('throws when the response queue is exhausted', function () {
    // Load-bearing for the dedup test: an empty queue must FAIL loudly rather
    // than quietly returning something, or "it didn't download" is unprovable.
    FakeImages::inject();

    expect(fn() => Plugin::$plugin->getImageDownloader()->download('https://img.test/w500/poster.jpg'))
        ->toThrow(OutOfBoundsException::class);
});

it('serves a logo size through the faked TMDB configuration', function () {
    FakeTmdb::injectConfig();

    expect(Plugin::$plugin->getTmdbConfig()->imageUrl('/logo.png', 'w500', 'logo'))
        ->toBe('https://img.test/w500/logo.png');
});

it('wipes the uploads directory', function () {
    $stray = Seeder::uploadsPath() . '/stray.png';
    // Seeder's upload directory persists across runs (it lives outside the
    // per-test DB transaction, same as any asset file), so a bare @mkdir()
    // here reliably fires a "File exists" warning after the first run: PHP's
    // @ operator does not stop PHPUnit's error handler from bucketing a
    // suppressed E_WARNING as a test warning. Guard with is_dir() instead.
    if (!is_dir(dirname($stray))) {
        mkdir(dirname($stray), 0775, true);
    }
    file_put_contents($stray, 'x');

    FakeImages::wipeUploads();

    expect(is_file($stray))->toBeFalse();
});
