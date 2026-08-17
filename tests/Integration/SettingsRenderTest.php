<?php

use Craft;
use craft\helpers\Html;
use tinch\movieimporter\models\PeopleMap;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\tests\Integration\Support\Seeder;
use tinch\movieimporter\tests\Integration\Support\SettingsReset;

function sr_renderSettings(): string
{
    // settingsHtml() is protected; call it directly. (No setAccessible() — a
    // no-op since PHP 8.1 and itself deprecated on 8.5.)
    return (string)(new ReflectionMethod(Plugin::class, 'settingsHtml'))->invoke(Plugin::$plugin);
}

beforeEach(function () {
    // Plugin::$plugin->getSettings() is a singleton (see SettingsReset's
    // docblock): the per-test DB transaction rolls back rows, not this
    // in-memory object, so whatever the last-run test anywhere in the suite
    // left on it is what THIS test starts from. Reset every group another
    // file is known to mutate — genres and people — so this file's
    // assertions can't accidentally pass or fail on a leaked mapping from
    // ImportServiceTest/ImageImportTest/PeopleImportTest/GenreRelationServiceTest/
    // PersonRelationServiceTest depending on suite execution order. Tests below
    // that need a specific genre/people state set it themselves, after this runs.
    SettingsReset::genres(Plugin::$plugin->getSettings());
    SettingsReset::people(Plugin::$plugin->getSettings());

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
            // Deliberately NOT w45/w185 — those are profile *fallback* sizes,
            // and two tests above assert their absence to prove the live lookup
            // ran rather than the fallback. Priming the profile group with
            // h632 keeps that discriminator intact now that a fourth size
            // select renders, and makes the same live-vs-fallback distinction
            // available to the profile test itself.
            'profile_sizes' => ['h632', 'original'],
        ],
    ], 3600);
});

it('renders the settings template without error', function () {
    $html = sr_renderSettings();
    expect($html)->toBeString();
    expect(strlen($html))->toBeGreaterThan(0);
});

// ---------------------------------------------------------------------------
// Mapping-direction copy
// ---------------------------------------------------------------------------
//
// Field mapping, Image mapping and People mapping all read "your field ->
// TMDB value": each region loops the entry type's own fields and offers TMDB
// values as the dropdown. Genre mapping is the one region that runs the other
// way — a single literal "Genre field" select whose options are the
// developer's own field handles, i.e. "TMDB -> your field". Nothing on
// screen said so until this fix, and it was invisible whenever a field's
// name happened to match its mapped value. These pin the one-line direction
// statement each region now carries, matching how THAT region's rows
// actually read — see settings.twig's Field/Image/People mapping intro
// paragraphs and the Genre field select's `instructions`.

it('states the field-mapping direction: your field, choose the TMDB value', function () {
    expect(sr_renderSettings())->toContain(
        'Each row below is one of your fields — choose which TMDB value fills it.',
    );
});

it('states the image-mapping direction: your Assets field, choose the image', function () {
    expect(sr_renderSettings())->toContain(
        'Each row below is one of your Assets fields — choose which image it receives.',
    );
});

it('states the people-mapping direction: your Entries field, choose the credits', function () {
    expect(sr_renderSettings())->toContain(
        'Each row below is one of your Entries fields — choose which credits it receives.',
    );
});

it('labels the inverted Genre field select with which of your fields holds the relation', function () {
    // Genre mapping is a single scalar setting (genreFieldHandle), not a
    // per-field map, so its region can't be flipped to match the other
    // three — it stays "Genre field" -> your field handles. This asserts the
    // `instructions` slot that now names the direction explicitly instead.
    expect(sr_renderSettings())->toContain(
        'Which of your Entries fields holds the relation',
    );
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

// ---------------------------------------------------------------------------
// The People region
// ---------------------------------------------------------------------------
//
// Structurally the Genres region's sibling, with one novelty: the headshot
// field <select> is populated from the PEOPLE entry type's field layout, not
// the movie's. Every other region on this screen renders from the saved MOVIE
// entry type, so these are the first assertions that can tell the two layouts
// apart — which is exactly what the second and last tests below do.

/**
 * The fully-configured state: a resolvable movie entry type (so the per-field
 * role selects render) AND a resolvable people entry type (so the headshot
 * select renders live rather than through its hidden-input fallback).
 *
 * peopleMap is cleared for the same reason 'offers Logo as an image mapping
 * target' clears imageMap: the testsite's persisted project config can carry a
 * saved mapping whose handle isn't on mitest_movie, and the hidden-input
 * round-trip would then satisfy an assertion the live <select> is supposed to.
 */
function sr_configurePeople(): void
{
    $settings = Plugin::$plugin->getSettings();
    $settings->defaultSectionId = Seeder::moviesSectionId();
    $settings->defaultEntryTypeHandle = Seeder::MOVIES_TYPE;
    $settings->peopleSectionId = Seeder::peopleSectionId();
    $settings->peopleEntryTypeHandle = Seeder::PEOPLE_TYPE;
    $settings->peopleMap = [];
    $settings->personImageFieldHandle = Seeder::HEADSHOT_FIELD;
}

it('renders a role select for every entries field on the movie type', function () {
    sr_configurePeople();
    $html = sr_renderSettings();

    // One <select> per Entries field on the MOVIE entry type…
    expect($html)->toContain('name="peopleMap[' . Seeder::PEOPLE_CAST_FIELD . ']"')
        ->and($html)->toContain('name="peopleMap[' . Seeder::PEOPLE_DIRECTOR_FIELD . ']"')
        ->and($html)->toContain('name="peopleMap[' . Seeder::PEOPLE_WRITERS_FIELD . ']"')
        // …and none for a field that can't hold an entry relation. Both of
        // these are on mitest_movie, so their absence is the policy filter
        // working rather than the field simply not existing.
        ->and($html)->not->toContain('name="peopleMap[' . Seeder::TEXT_FIELD . ']"')
        ->and($html)->not->toContain('name="peopleMap[' . Seeder::IMG_POSTER_FIELD . ']"');

    // Three optgroups, in the order PeopleMap::roles() lists them.
    expect($html)->toContain('<optgroup label="Cast">')
        ->and($html)->toContain('<optgroup label="By job">')
        ->and($html)->toContain('<optgroup label="By department">');

    // Every role PeopleMap::fromArray() validates against must actually be
    // offerable — a role the UI can't express is a role no import can use, and
    // a role the UI offers that fromArray() rejects is silently dropped on
    // save. Asserting the whole list rather than a sample is what keeps the
    // two sides from drifting.
    foreach (PeopleMap::roles() as $role) {
        expect($html)->toContain('value="' . Html::encode($role) . '"');
    }
});

it('offers the headshot field from the PEOPLE entry type, not the movie type', function () {
    sr_configurePeople();
    $html = sr_renderSettings();

    // mitest_headshot is on mitest_person only; mitest_img_poster is an Assets
    // field on mitest_movie only. Rendering the select from the movie layout
    // would invert both assertions, which is the whole point of the pair.
    expect($html)->toContain('name="personImageFieldHandle"')
        ->and($html)->toContain('value="' . Seeder::HEADSHOT_FIELD . '"')
        ->and($html)->not->toContain('value="' . Seeder::IMG_POSTER_FIELD . '"');
});

it('preserves personImageFieldHandle through a hidden input when the people entry type is unresolved', function () {
    // Same rule as genreFieldHandle, movieMap and imageMap: the select renders
    // `disabled` while nothing resolves, a disabled control does not post, and
    // savePluginSettings() rebuilds the settings node from the posted keys — so
    // without this, the save that FIXES a renamed people entry type is the save
    // that wipes the headshot mapping.
    $settings = Plugin::$plugin->getSettings();
    $settings->defaultSectionId = Seeder::moviesSectionId();
    $settings->defaultEntryTypeHandle = Seeder::MOVIES_TYPE;
    $settings->peopleSectionId = Seeder::peopleSectionId();
    $settings->peopleEntryTypeHandle = 'mitest_no_such_person_type';
    $settings->personImageFieldHandle = Seeder::HEADSHOT_FIELD;

    expect(sr_renderSettings())->toMatch(
        '/<input\s+type="hidden"\s+name="personImageFieldHandle"\s+value="' .
        preg_quote(Seeder::HEADSHOT_FIELD, '/') . '"/',
    );
});

it('does not round-trip personImageFieldHandle once the people entry type resolves', function () {
    // The select is live and posts for itself; a hidden input alongside it
    // would post the handle twice, and the stale one is last in the markup.
    sr_configurePeople();

    expect(sr_renderSettings())->not->toContain('<input type="hidden" name="personImageFieldHandle"');
});

it('round-trips a saved people role mapping while no movie entry type resolves', function () {
    $settings = Plugin::$plugin->getSettings();
    $settings->defaultSectionId = Seeder::moviesSectionId();
    $settings->defaultEntryTypeHandle = 'mitest_no_such_type';   // → targetType is null
    $settings->peopleMap = [Seeder::PEOPLE_CAST_FIELD => 'cast'];

    expect(sr_renderSettings())
        ->toContain('<input type="hidden" name="peopleMap[' . Seeder::PEOPLE_CAST_FIELD . ']" value="cast">');
});

it('emits an Assets-field map keyed by entry type handle so the headshot select can cascade', function () {
    // The screen renders every other region from the SAVED movie entry type,
    // server-side. The headshot select is driven by a SECOND layout — the
    // people entry type's — which the editor can change without saving, so the
    // cascade needs that layout client-side. This pins the map the extended
    // cascade reads; nothing in either suite executes the script itself.
    sr_configurePeople();
    sr_renderSettings();

    $body = Craft::$app->getView()->getBodyHtml();

    expect(preg_match('/assetFieldsByType\s*=\s*(\{.*?\});/s', $body, $mm))->toBe(1);
    $map = json_decode($mm[1], true);
    expect($map)->toBeArray();

    // Keyed per entry type and NOT merged: the people type offers its own
    // headshot field and none of the movie type's Assets fields, which is the
    // same two-layout distinction the server-rendered select is asserted on.
    expect($map)->toHaveKey('t' . Seeder::PEOPLE_TYPE)
        ->and($map)->toHaveKey('t' . Seeder::MOVIES_TYPE);

    $peopleHandles = array_column($map['t' . Seeder::PEOPLE_TYPE], 'value');
    $movieHandles = array_column($map['t' . Seeder::MOVIES_TYPE], 'value');

    expect($peopleHandles)->toContain(Seeder::HEADSHOT_FIELD)
        ->and($peopleHandles)->not->toContain(Seeder::IMG_POSTER_FIELD)
        ->and($movieHandles)->toContain(Seeder::IMG_POSTER_FIELD)
        ->and($movieHandles)->not->toContain(Seeder::HEADSHOT_FIELD);
});

it('renders the profile size select from the live TMDB configuration', function () {
    // Same load-bearing negative as the poster/backdrop/logo characterisations:
    // h632 is primed, w45 is in TmdbConfig::fallbackSizes('profile') and in no
    // primed list, so its absence is what proves the live lookup ran.
    $html = sr_renderSettings();

    expect($html)->toContain('name="profileSize"')
        ->and($html)->toContain('value="h632"')
        ->and($html)->not->toContain('value="w45"');
});

it('warns when a mapped people field can’t relate entries from the people section', function () {
    // Mirrors the genre region's canRelateToSection warning: an Entries field
    // whose sources exclude the configured section silently fails to save its
    // relation on import. mitest_genres is on mitest_movie (so it's offered as
    // a people-role field too) but its sources are scoped to the GENRES section
    // only (Seeder::run()), so mapping it to a role while peopleSectionId points
    // at the PEOPLE section reproduces the mismatch without a dedicated field.
    sr_configurePeople();
    $settings = Plugin::$plugin->getSettings();
    $settings->peopleMap = [Seeder::GENRES_FIELD => 'cast'];

    $html = sr_renderSettings();

    $genresFieldName = Seeder::field(Seeder::GENRES_FIELD)->name;
    $peopleSectionName = Craft::$app->getEntries()->getSectionByHandle(Seeder::PEOPLE_SECTION)->name;

    expect($html)->toContain('can’t relate entries from the')
        ->and($html)->toContain($genresFieldName)
        ->and($html)->toContain($peopleSectionName);
});

it('does not warn when every mapped people field can relate to the people section', function () {
    // Control for the test above: PEOPLE_CAST_FIELD is scoped to the people
    // section itself (Seeder::run()), so mapping it produces no warning.
    sr_configurePeople();
    $settings = Plugin::$plugin->getSettings();
    $settings->peopleMap = [Seeder::PEOPLE_CAST_FIELD => 'cast'];

    // The genre region's canRelateToSection warning shares the exact same
    // "can’t relate entries from the …" wording (settings.twig lines 367 and
    // 490), so under a shuffled run order this control could pass or fail on a
    // warning the GENRE region emitted, which proves nothing about the people
    // region this test names. This file's beforeEach now resets genre settings
    // for every test (closing the same leak this comment used to describe), so
    // an explicit reset here would be a no-op — nothing between beforeEach and
    // this line sets a genre setting. Kept as a scoped assertion instead:

    // Scope the assertion to the people section's own name, so a genre-region
    // warning (which would name the genre section instead) can never satisfy
    // or defeat this check.
    $peopleSectionName = Craft::$app->getEntries()->getSectionByHandle(Seeder::PEOPLE_SECTION)->name;
    expect(sr_renderSettings())->not->toContain('can’t relate entries from the “' . $peopleSectionName . '”');
});

it('does not warn about a people field whose role was left blank, even if mis-scoped', function () {
    // Same reproduction as the warning test above — mitest_genres is a valid
    // Entries-relation field on the movie type but its sources are scoped to
    // the GENRES section only, so mapping it to a role while peopleSectionId
    // points at the PEOPLE section is a genuine mis-scope. The difference is
    // the role: '' is exactly what the role <select>'s blank option ('—')
    // posts for a field the developer chose not to map. settings.twig's
    // warning loop read settings.peopleMap raw and only checked the FIELD,
    // never the role, so an intentionally-unmapped field rendered the same
    // "can't relate" warning as a genuinely mapped, mis-scoped one — five
    // warnings for two real mappings, measured live in the CP.
    sr_configurePeople();
    $settings = Plugin::$plugin->getSettings();
    $settings->peopleMap = [Seeder::GENRES_FIELD => ''];

    $html = sr_renderSettings();

    $peopleSectionName = Craft::$app->getEntries()->getSectionByHandle(Seeder::PEOPLE_SECTION)->name;
    expect($html)->not->toContain('can’t relate entries from the “' . $peopleSectionName . '”');
});

it('renders every people label with a straight-quoted translation category', function () {
    // Region-specific smoke check. TemplateTranslationCategoryTest covers this
    // repo-wide and is the real guard; this one fails inside the People
    // region's own test file, where someone editing the region will see it.
    //
    // A smart quote here is NOT a syntax error: U+2018 legally starts a Twig
    // identifier, so the argument lexes as an expression, the category resolves
    // to 0, and Craft::t() falls back to the source string — the page renders
    // perfectly in English and the sentence is untranslatable everywhere else.
    $source = file_get_contents(dirname(__DIR__, 2) . '/src/templates/settings.twig');

    $start = strpos($source, '"People mapping"');
    expect($start)->not->toBeFalse();

    $region = substr($source, $start);

    $count = preg_match_all('/\|\s*(?:t|translate)\s*\(/u', $region, $calls, PREG_OFFSET_CAPTURE);
    expect($count)->toBeGreaterThan(5);

    $offenders = [];
    foreach ($calls[0] as [$call, $offset]) {
        $tail = substr($region, $offset + strlen($call));
        if (preg_match('/^\s*([\'"])movie-importer\1/u', $tail) !== 1) {
            $offenders[] = trim(substr($tail, 0, 40));
        }
    }

    expect($offenders)->toBe([]);
});
