<?php

use Craft;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\tests\Integration\Support\Seeder;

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
            'logo_sizes' => ['w154', 'w500', 'original'],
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

// ---------------------------------------------------------------------------
// genreFieldHandle round-trip
// ---------------------------------------------------------------------------
//
// The Genre field <select> renders `disabled` whenever no entry type resolves,
// and a disabled control does not post (Craft's _includes/forms/select.twig
// puts the attribute straight on the element). savePluginSettings() rebuilds
// the settings node from the keys present in the form, so without a hidden
// input the saved handle is silently dropped by any save made in that state —
// which is exactly the state an admin is in when they open this screen to fix a
// renamed or deleted entry type. movieMap and imageMap already round-trip; this
// pins the same guarantee for the one scalar that needed it.

it('round-trips a saved genreFieldHandle while no entry type resolves', function () {
    $settings = Plugin::$plugin->getSettings();
    $settings->defaultSectionId = Seeder::moviesSectionId();
    $settings->defaultEntryTypeHandle = null;       // → targetType is null
    $settings->genreFieldHandle = Seeder::GENRES_FIELD;

    $html = sr_renderSettings();

    expect($html)->toContain('name="genreFieldHandle"');
    expect($html)->toMatch(
        '/<input\s+type="hidden"\s+name="genreFieldHandle"\s+value="' . preg_quote(Seeder::GENRES_FIELD, '/') . '"/',
    );
});

it('does not round-trip genreFieldHandle once the entry type resolves', function () {
    $settings = Plugin::$plugin->getSettings();
    $settings->defaultSectionId = Seeder::moviesSectionId();
    $settings->defaultEntryTypeHandle = Seeder::MOVIES_TYPE;   // → targetType resolves
    $settings->genreFieldHandle = Seeder::GENRES_FIELD;

    $html = sr_renderSettings();

    // The select is live and posts for itself; a hidden input alongside it would
    // post the handle twice.
    expect($html)->not->toContain('<input type="hidden" name="genreFieldHandle"');
});

it('emits no genreFieldHandle round-trip when nothing is saved to preserve', function () {
    $settings = Plugin::$plugin->getSettings();
    $settings->defaultSectionId = Seeder::moviesSectionId();
    $settings->defaultEntryTypeHandle = null;
    $settings->genreFieldHandle = null;

    expect(sr_renderSettings())->not->toContain('<input type="hidden" name="genreFieldHandle"');
});

it('renders each image size select from the live TMDB configuration', function () {
    // Characterisation test for the settingsHtml() size wiring. The beforeEach
    // above primes the /configuration cache, so these are the live sizes.
    //
    // The negative assertions are the load-bearing half. Every size the primed
    // cache offers ALSO appears in TmdbConfig::FALLBACK_SIZES, so asserting
    // only on what is present cannot tell the live path from the fallback
    // path — a regression that always fell back would still pass. w342 and
    // w780 are in the fallback lists and NOT in the primed cache, so their
    // absence is what proves the live lookup actually ran.
    $html = sr_renderSettings();

    expect($html)->toContain('name="posterSize"')
        ->and($html)->toContain('name="backdropSize"')
        ->and($html)->toContain('value="w92"')       // a primed poster size
        ->and($html)->toContain('value="w1280"')     // a primed backdrop size
        ->and($html)->not->toContain('value="w342"') // poster fallback only
        ->and($html)->not->toContain('value="w780"'); // fallback only, both groups
});

it('offers Logo as an image mapping target', function () {
    // Resolve a real entry type AND clear imageMap so this exercises the
    // LIVE per-field <select>, which is what the test name claims, rather
    // than the hidden-input round-trip path
    // ('round-trips a saved logo mapping while no entry type resolves'
    // below). Found 2026-08-17 while adding Task 10's people-import tests:
    // resolving the entry type alone was not enough — the testsite's real
    // persisted project config carries imageMap => ['movieLogo' => 'logo']
    // (movieLogo is not on mitest_movie), so settings.twig:234-239 still
    // emits `value="logo"` via the hidden input even with a resolved entry
    // type. Without imageMap = [] here, the assertion passes even against a
    // mutated Plugin.php that removes Logo from imageTypeOptions() entirely
    // — MEASURED: it kept passing in isolation until this line was added.
    $settings = Plugin::$plugin->getSettings();
    $settings->defaultSectionId = Seeder::moviesSectionId();
    $settings->defaultEntryTypeHandle = Seeder::MOVIES_TYPE;
    $settings->imageMap = []; // don't let the hidden-input round-trip satisfy this

    expect(sr_renderSettings())->toContain('value="logo"');
});

it('renders the logo size select from the live TMDB configuration', function () {
    // The negative assertions are the load-bearing half, for the same reason
    // as the poster/backdrop characterisation test above: every size the
    // primed cache offers ALSO appears in TmdbConfig::FALLBACK_SIZES, so
    // asserting only on what is present cannot tell the live path from the
    // fallback path. w45 and w185 are in the logo fallback and in NO primed
    // list, so their absence is what proves the live lookup ran.
    $html = sr_renderSettings();

    expect($html)->toContain('name="logoSize"')
        ->and($html)->toContain('value="w154"')      // a primed logo size
        ->and($html)->not->toContain('value="w45"')  // logo fallback only
        ->and($html)->not->toContain('value="w185"'); // logo fallback only
});

it('falls back to TmdbConfig::fallbackSizes when the configuration has no logo sizes', function () {
    // An older cached /configuration payload, or a TMDB that never answered,
    // must still render a usable size select rather than an empty one.
    Craft::$app->getCache()->set('movie-importer:tmdb-config', [
        'images' => ['secure_base_url' => 'https://image.tmdb.org/t/p/'],
    ], 3600);

    expect(sr_renderSettings())->toContain('value="w45"');   // fallback-only size
});

it('round-trips a saved logo mapping while no entry type resolves', function () {
    // Same rule as movieMap and genreFieldHandle: preserve the mapping while
    // targetType is unknown, so a save made while fixing a renamed entry type
    // cannot silently wipe it.
    $settings = Plugin::$plugin->getSettings();
    $settings->defaultEntryTypeHandle = 'mitest_no_such_type';
    $settings->imageMap = ['movieLogo' => 'logo'];

    expect(sr_renderSettings())
        ->toContain('<input type="hidden" name="imageMap[movieLogo]" value="logo">');
});
