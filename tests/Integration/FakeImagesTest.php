<?php

use tinch\movieimporter\Plugin;
use tinch\movieimporter\tests\Integration\Support\FakeImages;
use tinch\movieimporter\tests\Integration\Support\FakeTmdb;
use tinch\movieimporter\tests\Integration\Support\Seeder;

it('serves canned bytes through the real ImageDownloader', function () {
    FakeImages::inject(FakeImages::pngResponse());

    $downloaded = Plugin::$plugin->getImageDownloader()->download('https://image.tmdb.org/t/p/w500/poster.jpg');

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

    expect(fn() => Plugin::$plugin->getImageDownloader()->download('https://image.tmdb.org/t/p/w500/poster.jpg'))
        ->toThrow(OutOfBoundsException::class);
});

it('serves a logo size through the faked TMDB configuration', function () {
    FakeTmdb::injectConfig();

    expect(Plugin::$plugin->getTmdbConfig()->imageUrl('/logo.png', 'w500', 'logo'))
        ->toBe('https://image.tmdb.org/t/p/w500/logo.png');
});

it('preserves existing files when cleaning up synthetic upload fixtures', function () {
    $dir = Seeder::uploadsPath();
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $existing = tempnam($dir, 'existing-');
    $fixture = $dir . '/tmdb-990551-poster-' . bin2hex(random_bytes(5)) . '.png';
    try {
        file_put_contents($existing, 'shared');
        $before = FakeImages::snapshot();
        file_put_contents($fixture, FakeImages::png());
        FakeImages::removeNewFixtures($before);
        expect(is_file($fixture))->toBeFalse();
        expect(file_get_contents($existing))->toBe('shared');
    } finally {
        foreach ([$fixture, $existing] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
});
