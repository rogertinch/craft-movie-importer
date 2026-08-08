<?php

use Craft;
use tinch\movieimporter\Plugin;

function sr_renderSettings(): string
{
    // settingsHtml() is protected; call it directly. (No setAccessible() — a
    // no-op since PHP 8.1 and itself deprecated on 8.5.)
    return (string)(new ReflectionMethod(Plugin::class, 'settingsHtml'))->invoke(Plugin::$plugin);
}

beforeEach(function () {
    // Prime the TMDB /configuration cache so settingsHtml()'s sizes() lookup is
    // offline and deterministic (key + shape per TmdbConfig::config()). Even if
    // this drifted, settingsHtml() catches a failure and falls back — the render
    // must not throw either way.
    Craft::$app->getCache()->set('movie-importer:tmdb-config', [
        'images' => [
            'secure_base_url' => 'https://image.tmdb.org/t/p/',
            'poster_sizes' => ['w92', 'w500', 'original'],
            'backdrop_sizes' => ['w300', 'w1280', 'original'],
        ],
    ], 3600);
});

it('renders the settings template without error', function () {
    $html = sr_renderSettings();
    expect($html)->toBeString();
    expect(strlen($html))->toBeGreaterThan(0);
});

it('registers a typesBySection map keyed by real section ids, not array_merge-reindexed integers', function () {
    sr_renderSettings();

    // The cascade's {% js %} registers into the View, not the returned HTML
    // string. getBodyHtml() renders the registered scripts.
    $body = Craft::$app->getView()->getBodyHtml();

    expect($body)->toContain('typesBySection');

    // Extract the object literal: var typesBySection = {...};
    expect(preg_match('/typesBySection\s*=\s*(\{.*?\});/s', $body, $mm))->toBe(1);
    $map = json_decode($mm[1], true);
    expect($map)->toBeArray();
    expect($map)->not->toBe([]);

    $sectionIds = array_map(fn($s) => (int)$s->id, Craft::$app->getEntries()->getAllSections());

    // Every key must be "s<realSectionId>". The array_merge bug produced bare
    // 0,1,2 (JSON-encoded "0","1",...), which match no real id — this assertion
    // would have caught it.
    foreach (array_keys($map) as $key) {
        expect($key)->toStartWith('s');
        expect($sectionIds)->toContain((int)substr((string)$key, 1));
    }

    // Control: the seeded movies section id appears as a key.
    $moviesId = Craft::$app->getEntries()->getSectionByHandle('mitest_movies')->id;
    expect($map)->toHaveKey('s' . $moviesId);
});
