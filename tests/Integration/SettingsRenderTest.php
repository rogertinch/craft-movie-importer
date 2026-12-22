<?php

use craft\helpers\Html;
use tinch\movieimporter\models\PeopleMap;
use tinch\movieimporter\models\Settings;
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
    $this->oldSettingsKey = Plugin::$plugin->getSettings()->apiKey;
    $_SERVER['MI_FIXTURE_SETTINGS_KEY'] = 'synthetic';
    Plugin::$plugin->getSettings()->apiKey = '$MI_FIXTURE_SETTINGS_KEY';
    SettingsReset::genres(Plugin::$plugin->getSettings());
    SettingsReset::people(Plugin::$plugin->getSettings());

    // Prime the TMDB /configuration cache so settingsHtml()'s sizes() lookup is
    // offline and deterministic (key + shape per TmdbConfig::config()). Even if
    // this drifted, settingsHtml() catches a failure and falls back — the render
    // must not throw either way.
    Craft::$app->getCache()->set(\tinch\movieimporter\tmdb\TmdbConfig::CACHE_KEY, [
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

afterEach(function () {
    Plugin::$plugin->getSettings()->apiKey = $this->oldSettingsKey;
    unset($_SERVER['MI_FIXTURE_SETTINGS_KEY']);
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
// Task 4 unified Field/Image/Genre/People mapping into one table, one row per
// field, so the direction ambiguity this section used to guard against —
// three regions reading "your field -> TMDB value" while Genre mapping alone
// ran "TMDB -> your field" — no longer exists: every row in the table now
// reads the same direction. Only the still-true field-mapping statement
// survives; the image/people direction statements and the inverted Genre
// field select's `instructions` described markup this rewrite removed.

it('states the field-mapping direction: your field, choose the TMDB value', function () {
    expect(sr_renderSettings())->toContain(
        'Choose a TMDB value for each field you want to update.',
    );
});

// The final-review pass found the paragraph ALSO made a claim that is false
// for a third of the table's rows: relation rows (genre and credit) union-merge
// rather than overwrite, and a blanket "overwriting what is there" told an
// admin mapping a Cast field that doing so wipes hand-added relations — the
// opposite of what GenreRelationService/PersonRelationService actually do.
it('scopes the overwrite claim to scalar/image rows and states the relation rows union-merge instead', function () {
    $html = sr_renderSettings();

    expect($html)->toContain(
        'Existing linked files are reused.',
        'Missing values are skipped.',
    );
    expect($html)->toContain(
        'Genres and credits are added without removing manual relations.',
    );
});

function sr_cascadeData(): array
{
    $html = sr_renderSettings();
    expect(preg_match('/data-mi-settings="([^"]+)"/', $html, $matches))->toBe(1);
    return json_decode(html_entity_decode($matches[1], ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
}

it('registers a typesBySection map keyed by the same section UIDs as the selects', function () {
    $map = sr_cascadeData()['typesBySection'];
    expect($map)->not->toBe([]);

    $sectionUids = array_column(Craft::$app->getEntries()->getAllSections(), 'uid');
    foreach (array_keys($map) as $key) {
        expect($key)->toStartWith('s');
        expect($sectionUids)->toContain(substr($key, 1));
    }

    $movies = Craft::$app->getEntries()->getSectionById(Seeder::moviesSectionId());
    expect(array_column($map['s' . $movies->uid], 'value'))->toContain(Seeder::movieEntryType()->uid);
});

// The genreFieldHandle <select> and its dedicated round-trip are gone: Task 4
// folded genre mapping into the same relationMap[handle] rows every other
// relation field posts to, and the legacy key is deliberately NOT
// round-tripped (see settings.twig's comment on the rowHandles loop) —
// re-posting it would write the same mapping twice under two vocabularies.
// The equivalent guarantee for the CURRENT vocabulary is pinned below by
// 'round-trips a saved mapping whose field is no longer on the entry type'
// and the new relationMap round-trip test in the Task 4 section at the
// bottom of this file.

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
    Craft::$app->getCache()->set(\tinch\movieimporter\tmdb\TmdbConfig::CACHE_KEY, [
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

/**
 * The movie entry type alone, resolvable — the state every Task-4 mapping-
 * table test below needs so `mappingTables` actually renders rows.
 *
 * Without this, those tests only passed because an EARLIER test in file
 * order — sr_configurePeople(), which also points defaultSectionId /
 * defaultEntryTypeHandle at the seeded movie type — left them on the shared
 * Plugin::$plugin->getSettings() singleton. The beforeEach above resets the
 * genre/people GROUPS but never the movie destination, so any of the tests
 * below run alone (`--filter`), or under a reordered/randomised suite where
 * no people test happens to run first, saw `mappingTables === []`: no rows,
 * no table markup, and the round-trip test's negative assertion inverted
 * (with no rows, EVERY handle round-trips, including one that should now
 * have a live control instead).
 */
function sr_configureMovie(): void
{
    $settings = Plugin::$plugin->getSettings();
    $settings->defaultSectionId = Seeder::moviesSectionId();
    $settings->defaultEntryTypeHandle = Seeder::MOVIES_TYPE;
}

it('renders a relation select for every entries field on the movie type', function () {
    // Task 4 folded the per-field People selects into the same relationMap
    // rows every relation field posts to — peopleMap[...] no longer exists on
    // this screen at all, so this is relationMap[...] now.
    sr_configurePeople();
    $html = sr_renderSettings();

    // One <select> per Entries field on the MOVIE entry type…
    expect($html)->toContain('name="relationMap[' . Seeder::PEOPLE_CAST_FIELD . ']"')
        ->and($html)->toContain('name="relationMap[' . Seeder::PEOPLE_DIRECTOR_FIELD . ']"')
        ->and($html)->toContain('name="relationMap[' . Seeder::PEOPLE_WRITERS_FIELD . ']"')
        // …and none for a field that can't hold an entry relation. Both of
        // these are on mitest_movie, so their absence is the policy filter
        // working rather than the field simply not existing.
        ->and($html)->not->toContain('name="relationMap[' . Seeder::TEXT_FIELD . ']"')
        ->and($html)->not->toContain('name="relationMap[' . Seeder::IMG_POSTER_FIELD . ']"');

    // Four optgroups, in the order relationOptions() lists them — Genres is
    // new here: the same Entries-relation row now offers both vocabularies.
    expect($html)->toContain('<optgroup label="Genres">')
        ->and($html)->toContain('<optgroup label="Cast">')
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

    // And the genre role itself, from the same vocabulary.
    expect($html)->toContain('value="' . Settings::ROLE_GENRE . '"');
});

it('warns that a mapped headshot may replace a manual selection', function () {
    expect(sr_renderSettings())->toContain('replace a manually selected headshot');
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

it('round-trips a saved relationMap mapping while no movie entry type resolves', function () {
    // Same rule as movieMap/imageMap above, for the CURRENT vocabulary. The
    // legacy peopleMap this test used to name is no longer round-tripped at
    // all (see the comment above the deleted genreFieldHandle section).
    $settings = Plugin::$plugin->getSettings();
    $settings->defaultSectionId = Seeder::moviesSectionId();
    $settings->defaultEntryTypeHandle = 'mitest_no_such_type';   // → mappingTables is empty
    $settings->relationMap = [Seeder::PEOPLE_CAST_FIELD => 'cast'];

    expect(sr_renderSettings())
        ->toContain('<input type="hidden" name="relationMap[' . Seeder::PEOPLE_CAST_FIELD . ']" value="cast">');
});

it('scopes headshot choices to the selected entry type UID', function () {
    sr_configurePeople();
    $map = sr_cascadeData()['assetFieldsByType'];

    // Keyed per entry type and NOT merged: the people type offers its own
    // headshot field and none of the movie type's Assets fields, which is the
    // same two-layout distinction the server-rendered select is asserted on.
    expect($map)->toHaveKey('t' . Craft::$app->getEntries()->getEntryTypeByHandle(Seeder::PEOPLE_TYPE)->uid)
        ->and($map)->toHaveKey('t' . Seeder::movieEntryType()->uid);

    $peopleHandles = array_column($map['t' . Craft::$app->getEntries()->getEntryTypeByHandle(Seeder::PEOPLE_TYPE)->uid], 'value');
    $movieHandles = array_column($map['t' . Seeder::movieEntryType()->uid], 'value');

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

// The three canRelateToSection warning tests that used to live here (genre
// and people fields whose sources exclude the configured section) are gone:
// Task 4's rewritten mapping region carried no warning logic at all — every
// row's 'warning' key was hard-null (MappingOptionsBuilder::fieldRow()).
// Task 5 wires per-row warnings through it; the replacement coverage is
// below, against the row-level warning rendering in _map-row.twig, rather
// than against the old per-region <blockquote> markup these tests pinned.

it('renders a row warning inside the table, not above the page', function () {
    sr_configureMovie();
    $settings = Plugin::$plugin->getSettings();
    $settings->peopleSectionId = Seeder::peopleSectionId();
    $settings->peopleEntryTypeHandle = Seeder::peopleEntryTypeHandle();
    $settings->relationMap = ['mitest_genres' => 'cast'];

    $html = sr_renderSettings();

    expect($html)->toContain('mi-map-warning');
    expect($html)->toContain('won’t be saved');
});

it('wraps a row warning in .readable so Craft’s note styling applies', function () {
    sr_configureMovie();
    $settings = Plugin::$plugin->getSettings();
    $settings->peopleSectionId = Seeder::peopleSectionId();
    $settings->peopleEntryTypeHandle = Seeder::peopleEntryTypeHandle();
    $settings->relationMap = ['mitest_genres' => 'cast'];

    // Craft scopes its note styling to `.readable blockquote.note`; unwrapped,
    // this computes to border:0/padding:0 and renders as ordinary body copy.
    // Attribute-tolerant on the blockquote: it also carries an id, referenced
    // by the warned select's aria-describedby. The assertion is about the
    // .readable wrapper being the blockquote's parent, not about the exact tag.
    expect(sr_renderSettings())->toMatch('/<div class="readable">\s*<blockquote class="note warning"[^>]*>/');
});

it('renders the no-title warning on the native Title row for a titleless entry type', function () {
    // Task 4 removed this warning's old home above the page entirely, and
    // nothing replaced it there — it rendered NOWHERE until MappingOptionsBuilder
    // started attaching it to the Title row (titleRow()) and _map-row.twig
    // rendered it like any other row warning. This is the end-to-end proof:
    // the whole settingsHtml() pipeline, not just the builder in isolation.
    $settings = Plugin::$plugin->getSettings();
    $settings->defaultSectionId = Seeder::moviesSectionId();
    $settings->defaultEntryTypeHandle = Seeder::TITLELESS_TYPE;

    $html = sr_renderSettings();

    expect($html)->toContain('mi-map-warning');
    expect($html)->toContain('no title');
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
    //
    // Anchor updated for Task 4: "People mapping" no longer exists as its own
    // heading — genre and people destination controls now share one "Related
    // entry destinations" heading, so the scanned region covers both.
    $source = file_get_contents(dirname(__DIR__, 2) . '/src/templates/settings.twig');

    $start = strpos($source, '"Related entry destinations"');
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

// ---------------------------------------------------------------------------
// The unified mapping table (Task 4)
// ---------------------------------------------------------------------------
//
// settings.twig now renders one table per field-layout tab, preceded by a
// native-attributes table, built by MappingOptionsBuilder::tablesForEntryType().
// These render tests cover the template-level contract on top of the
// builder's own coverage in MappingOptionsBuilderTest.

it('renders the mapping as a collapsible data table', function () {
    sr_configureMovie();

    expect(sr_renderSettings())->toContain('class="mi-mapping data fullwidth collapsible"');
});

it('gives every mapping cell a data-title so the collapsed table keeps its labels', function () {
    // table.collapsed hides <thead>; without data-title the narrow layout has
    // no column labels at all. A render test is the only thing that can catch
    // a cell that quietly loses it.
    sr_configureMovie();
    $html = sr_renderSettings();

    preg_match_all('/<td\b([^>]*)>/', $html, $matches);

    expect($matches[1])->not->toBeEmpty();
    foreach ($matches[1] as $attrs) {
        expect($attrs)->toContain('data-title=');
    }
});

it('renders a locked native Title row', function () {
    sr_configureMovie();

    expect(sr_renderSettings())->toContain('Movie title (always)');
});

it('renders a row for a field that can receive nothing, with the reason', function () {
    sr_configureMovie();

    expect(sr_renderSettings())->toContain('can’t receive TMDB values');
});

it('posts a relation row to relationMap, not to the legacy keys', function () {
    sr_configureMovie();
    $html = sr_renderSettings();

    expect($html)->toContain('relationMap[');
    expect($html)->not->toContain('name="peopleMap[');
    expect($html)->not->toContain('genreFieldHandle');
});

it('round-trips a saved mapping whose field is no longer on the entry type', function () {
    // savePluginSettings() rebuilds the settings node from posted keys only, so
    // a mapping with no control in the form is deleted by the next save. A
    // field removed from the layout must survive that, or removing and
    // re-adding a field silently loses its mapping.
    sr_configureMovie();
    $settings = Plugin::$plugin->getSettings();
    $settings->movieMap = ['mitest_deleted_field' => 'overview'];

    expect(sr_renderSettings())->toContain(
        '<input type="hidden" name="movieMap[mitest_deleted_field]" value="overview">',
    );
});

it('does NOT round-trip a stale mapping onto a field that still has a row', function () {
    // The opposite half of the same rule: a field whose type changed so it can
    // no longer receive its mapped value still HAS a row, so its mapping must
    // drop rather than being kept alive with no control able to clear it.
    //
    // The brief this test came from assumed mitest_tagline (Seeder::TEXT_FIELD)
    // was an Entries field on the testsite — verified FALSE (see
    // tests/Integration/Support/Seeder.php: it's PlainText, and genuinely
    // scalar-mappable). Mapping movieMap onto it is therefore a VALID mapping,
    // not a stale one, so it would round-trip through its own live <select>
    // and this assertion would pass for the wrong reason (or fail, depending
    // on markup). mitest_poster (Seeder::ASSETS_FIELD) is used instead: it's
    // an Assets field, so it HAS a row but that row posts to imageMap[...],
    // making a movieMap entry on it genuinely stale.
    //
    // This is the test that most needed sr_configureMovie(): without a
    // resolved entry type, mitest_poster has NO row at all, rowHandles is
    // empty, and the stale movieMap entry round-trips through the hidden-input
    // fallback instead of dropping — inverting this assertion.
    sr_configureMovie();
    $settings = Plugin::$plugin->getSettings();
    $settings->movieMap = [Seeder::ASSETS_FIELD => 'tagline'];

    expect(sr_renderSettings())->not->toContain('name="movieMap[' . Seeder::ASSETS_FIELD . ']"');
});

it('round-trips a legacy install\'s genreFieldHandle/peopleMap under the CURRENT relationMap key when no entry type resolves', function () {
    // The critical case this test exists for: genreFieldHandle and peopleMap
    // are the PRE-Task-4 vocabulary. Settings::resolveRelationMap() folds them
    // forward, but genreFields()/peopleRoles() — the only things that used to
    // consume that fold — are read exclusively by the table's ROWS. With no
    // entry type resolved there are no rows at all, so before this fix the
    // round-trip loop below read the raw (and, for a legacy install, EMPTY)
    // relationMap property: nothing posted for either legacy setting, and
    // Plugins::savePluginSettings() rebuilds project config from posted keys
    // only — so the very save meant to fix a renamed/deleted entry type
    // deleted the admin's entire genre + people mapping.
    //
    // Deliberately sets genreFieldHandle/peopleMap directly, NOT relationMap —
    // relationMap is the one vocabulary that cannot detect this break, because
    // resolveRelationMap() short-circuits to it unchanged the moment it is
    // non-empty.
    $settings = Plugin::$plugin->getSettings();
    $settings->defaultSectionId = Seeder::moviesSectionId();
    $settings->defaultEntryTypeHandle = 'mitest_no_such_type'; // → mappingTables is empty
    $settings->relationMap = [];
    $settings->genreFieldHandle = Seeder::GENRES_FIELD;
    $settings->peopleMap = [Seeder::PEOPLE_CAST_FIELD => 'cast'];

    $html = sr_renderSettings();

    expect($html)->toContain(
        '<input type="hidden" name="relationMap[' . Seeder::GENRES_FIELD . ']" value="' . Settings::ROLE_GENRE . '">',
    );
    expect($html)->toContain(
        '<input type="hidden" name="relationMap[' . Seeder::PEOPLE_CAST_FIELD . ']" value="cast">',
    );
});

// ---------------------------------------------------------------------------
// Accessible names on the mapping selects
// ---------------------------------------------------------------------------
//
// The old regions used forms.selectField({ label: field.name, ... }), which
// emits a real <label for>. _map-row.twig uses bare forms.select inside a
// <td>, with the field name in a SIBLING <td> — nothing associates the two
// without an explicit aria-label, so a screen-reader user would otherwise
// hear an unlabelled combobox on every row of a screen whose entire purpose
// is these controls.

it('gives a mapped select an aria-label naming its field', function () {
    sr_configureMovie();
    $html = sr_renderSettings();

    expect(preg_match(
        '/<select\b[^>]*name="movieMap\[' . preg_quote(Seeder::TEXT_FIELD, '/') . '\]"[^>]*>/',
        $html,
        $matches,
    ))->toBe(1);

    // Seeder::TEXT_FIELD's own name, per Seeder::run(): self::ensureField(
    // PlainText::class, self::TEXT_FIELD, 'Mitest Tagline').
    expect($matches[0])->toContain('aria-label="Mitest Tagline"');
});

it('gives the locked native Title select an aria-label too', function () {
    sr_configureMovie();
    $html = sr_renderSettings();

    // The Title row's <select> carries no name attribute (it never posts), so
    // it can't be found by name like the mapped-field case above. It is the
    // only row on the whole screen offering the "Movie title (always)" option,
    // so locate the select that owns that option instead.
    $optionPos = strpos($html, 'Movie title (always)');
    expect($optionPos)->not->toBeFalse();

    $selectStart = strrpos(substr($html, 0, $optionPos), '<select');
    expect($selectStart)->not->toBeFalse();

    $selectOpeningTag = substr($html, $selectStart, $optionPos - $selectStart);
    expect($selectOpeningTag)->toContain('aria-label="Title"');
});

// ---------------------------------------------------------------------------
// One stale region
// ---------------------------------------------------------------------------
//
// Tasks 4-5 collapsed Field/Image/Genre/People mapping into one table, so
// there should now be exactly one [data-mi-entry-type-region] wrapper — and
// the genre/people section+entry-type selects and the headshot select must
// stay outside it, because ALL such regions go inert together on a movie
// entry-type change, and freezing those controls would disable exactly what
// an admin opens this screen to fix.

it('wraps exactly one region in the staleness signal', function () {
    // All [data-mi-entry-type-region] blocks go inert together, so the people
    // and genre section/entry-type selects must stay OUTSIDE — freezing them
    // would disable the controls an admin opens this screen to fix.
    $html = sr_renderSettings();

    expect(substr_count($html, 'data-mi-entry-type-region'))->toBe(1);
});

it('keeps the related-entry destination selects outside the stale region', function () {
    // A plain strpos() ordering check (region marker < peopleSectionId, and
    // 'mi-mapping' < peopleSectionId) does NOT genuinely discriminate here:
    // the mapping table itself renders INSIDE the region (it's the region's
    // only content), so any select appearing later in the document — whether
    // still inside the region's closing </div> or genuinely outside it —
    // would satisfy both checks. A naive unmatched-</div> scan isn't reliable
    // either, because the region also contains its own nested <div
    // class="readable"> (row warnings) and Craft's own <div class="select">
    // wrappers. Parse the DOM and walk parentNode to prove actual containment
    // instead of mere document order.
    $html = sr_renderSettings();

    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8"?><div id="mi-test-root">' . $html . '</div>');
    libxml_clear_errors();

    $xpath = new DOMXPath($dom);

    $region = $xpath->query('//*[@data-mi-entry-type-region]')->item(0);
    expect($region)->not->toBeNull();

    $peopleSelect = $xpath->query('//select[@id="peopleSectionId"]')->item(0);
    expect($peopleSelect)->not->toBeNull();

    $node = $peopleSelect->parentNode;
    $insideRegion = false;
    while ($node !== null) {
        if ($node === $region) {
            $insideRegion = true;
            break;
        }
        $node = $node->parentNode;
    }

    expect($insideRegion)->toBeFalse();
});

// ---------------------------------------------------------------------------
// Accessibility wiring added by the 2026-08-18 polish pass
// ---------------------------------------------------------------------------

it('describes a warned relation select by the warning it concerns', function () {
    // A warned row renders an ENABLED select (relationWarning() only fires when
    // the row is mapped), so it is in the tab order while its warning lives in
    // a separate <tr>. Without aria-describedby a screen-reader user in forms
    // mode hears the field name and never learns the relation won't save.
    sr_configureMovie();
    $settings = Plugin::$plugin->getSettings();
    $settings->peopleSectionId = Seeder::peopleSectionId();
    $settings->peopleEntryTypeHandle = Seeder::peopleEntryTypeHandle();
    $settings->relationMap = [Seeder::GENRES_FIELD => 'cast'];

    $html = sr_renderSettings();

    // The blockquote carries an id, and some select points at exactly that id.
    expect($html)->toMatch('/<blockquote class="note warning" id="([^"]+)"/');
    preg_match('/<blockquote class="note warning" id="([^"]+)"/', $html, $m);
    expect($html)->toContain('aria-describedby="' . $m[1] . '"');
});

it('describes an unmappable select by the reason it shows', function () {
    sr_configureMovie();

    $html = sr_renderSettings();

    expect($html)->toMatch('/<span class="light mi-map-reason" id="([^"]+)"/');
    preg_match('/<span class="light mi-map-reason" id="([^"]+)"/', $html, $m);
    expect($html)->toContain('aria-describedby="' . $m[1] . '"');
});

it('nests per-tab table headings under the section heading', function () {
    // The tables sit inside the "Import mapping" <h2>; emitting <h2> for each
    // tab made them siblings of the section that contains them.
    sr_configureMovie();

    $html = sr_renderSettings();

    expect($html)->toMatch('/<h3 id="mi-map-\d+-heading">/');
});

it('gives every mapping table an accessible name', function () {
    // Several tables on one screen with no accessible name read as
    // "table, table, table" in a screen reader's table list.
    sr_configureMovie();

    $html = sr_renderSettings();

    preg_match_all('/<table class="mi-mapping[^"]*"([^>]*)>/', $html, $tables);

    expect($tables[1])->not->toBeEmpty();
    foreach ($tables[1] as $attrs) {
        expect($attrs)->toMatch('/aria-(labelledby|label)=/');
    }
});

// ---------------------------------------------------------------------------
// Bidi hardening (2026-08-18)
// ---------------------------------------------------------------------------

it('isolates an admin-authored name interpolated into a warning', function () {
    // U+2068 FSI / U+2069 PDI around the substituted field and section names.
    // Measured: without these, a MIXED-direction field name (e.g. "Poster
    // תמונה") relocates the whole sentence tail on an RTL control panel. The
    // characters are invisible, so only a byte-level assertion can catch their
    // removal — a render test on an English site cannot.
    sr_configureMovie();
    $settings = Plugin::$plugin->getSettings();
    $settings->peopleSectionId = Seeder::peopleSectionId();
    $settings->peopleEntryTypeHandle = Seeder::peopleEntryTypeHandle();
    $settings->relationMap = [Seeder::GENRES_FIELD => 'cast'];

    $html = sr_renderSettings();

    expect($html)->toContain("\u{2068}");
    expect($html)->toContain("\u{2069}");

    // And specifically wrapping the field name, not merely present somewhere.
    $field = Seeder::field(Seeder::GENRES_FIELD);
    expect($html)->toContain("\u{2068}" . $field->name . "\u{2069}");
});

it('wraps a field name in <bdi> so an RTL name cannot drag its neighbours', function () {
    // Field names are admin-authored and may be RTL. Handles deliberately are
    // NOT wrapped: Craft's HandleValidator pins them to [a-zA-Z][a-zA-Z0-9_]*,
    // so there is never a direction to isolate.
    sr_configureMovie();

    $html = sr_renderSettings();

    expect($html)->toMatch('/<span class="mi-map-name"><bdi>/');
    expect($html)->not->toMatch('/<code class="mi-map-handle"><bdi>/');
});

// ---------------------------------------------------------------------------
// Critique fixes, 2026-08-18
// ---------------------------------------------------------------------------

it('warns on a relation row whose destination section is not set', function () {
    // The P0: this state used to be silent at BOTH ends — no warning here, and
    // an empty warnings array from ImportService, so the queue log said nothing
    // either. The row looked healthy and the field stayed empty forever.
    sr_configureMovie();
    $settings = Plugin::$plugin->getSettings();
    $settings->peopleSectionId = null;
    $settings->peopleEntryTypeHandle = null;
    $settings->relationMap = [Seeder::GENRES_FIELD => 'cast'];

    expect(sr_renderSettings())->toContain('no People section is set');
});

it('warns on a relation row whose destination entry type is not set', function () {
    // The other leg: applyPeople() requires both, so both must be reported.
    sr_configureMovie();
    $settings = Plugin::$plugin->getSettings();
    $settings->peopleSectionId = Seeder::peopleSectionId();
    $settings->peopleEntryTypeHandle = null;
    $settings->relationMap = [Seeder::GENRES_FIELD => 'cast'];

    expect(sr_renderSettings())->toContain('no Person entry type is set');
});

it('puts unmappable fields behind a details disclosure', function () {
    // They stay in the DOM and stay reachable — this is disclosure, not
    // removal, because "why isn't my field here?" must never be a question.
    sr_configureMovie();

    $html = sr_renderSettings();

    expect($html)->toContain('<details class="mi-map-unmappable">');
    expect($html)->toMatch('/<summary>\d+ fields? that can’t receive TMDB values<\/summary>/');
    // …and the row itself is still rendered inside it.
    expect($html)->toContain('can’t receive TMDB values.');
});

it('groups the scalar vocabulary so a field-type mismatch is visible', function () {
    sr_configureMovie();

    $html = sr_renderSettings();

    foreach (['Text', 'Numbers', 'Dates', 'Links and IDs'] as $group) {
        expect($html)->toContain('<optgroup label="' . $group . '">');
    }
});

it('gives each mapping table a unique id even across tabs', function () {
    // tableId is built from the loop index; without it every table got
    // id="mi-map-0-heading" and every aria-labelledby pointed at the first tab.
    // Invisible on a one-tab entry type, which is all the fixtures have.
    sr_configureMovie();

    $html = sr_renderSettings();
    preg_match_all('/id="(mi-map-\d+)-heading"/', $html, $m);

    expect($m[1])->toBe(array_unique($m[1]));
});

// ---------------------------------------------------------------------------
// Polish pass, 2026-08-18 (live-verified in the CP)
// ---------------------------------------------------------------------------

it('pluralises the unmappable-fields summary', function () {
    // The seeded movie entry type has exactly one unmappable field, which is
    // how "1 fields that can’t receive TMDB values" reached a real screen.
    // ICU, not string concatenation, so translators get their own plural rules.
    sr_configureMovie();

    $html = sr_renderSettings();

    expect($html)->toContain('1 field that can’t receive TMDB values');
    expect($html)->not->toContain('1 fields that can’t');
});

it('names the native attribute table so it is not an orphan', function () {
    sr_configureMovie();

    $html = sr_renderSettings();

    // Every mapping table points at a real heading element, including the
    // native one, which previously had only an aria-label.
    preg_match_all('/<table class="mi-mapping[^"]*" aria-labelledby="([^"]+)"/', $html, $m);
    expect($m[1])->not->toBeEmpty();
    foreach ($m[1] as $id) {
        expect($html)->toMatch('/<h3 id="' . preg_quote($id, '/') . '">/');
    }
});

it('collapses the relation destinations when no field is mapped to a relation', function () {
    // Nine controls and a 62-word note used to render unconditionally, on
    // installs whose only mapping is text. <details>, not a conditional: the
    // controls stay in the DOM and keep posting, so nothing becomes
    // unreachable and configuring relations never costs an extra save.
    sr_configureMovie();
    $settings = Plugin::$plugin->getSettings();
    $settings->relationMap = [];

    $html = sr_renderSettings();

    expect($html)->toContain('<details class="mi-map-destinations">');
    expect($html)->not->toContain('<details class="mi-map-destinations" open>');
    // …and the controls are still there, so they still post.
    expect($html)->toContain('genreSectionId');
    expect($html)->toContain('peopleSectionId');
});

it('opens the relation destinations when a field is mapped to a relation', function () {
    sr_configureMovie();
    $settings = Plugin::$plugin->getSettings();
    $settings->relationMap = [Seeder::GENRES_FIELD => 'genre'];

    expect(sr_renderSettings())->toContain('<details class="mi-map-destinations" open>');
});

// ---------------------------------------------------------------------------
// Multi-tab render coverage (Seeder::TWO_TAB_TYPE)
// ---------------------------------------------------------------------------

/** Points the destination at the two-tab fixture instead of the one-tab movie type. */
function sr_configureTwoTab(): void
{
    $s = Plugin::$plugin->getSettings();
    $s->defaultSectionId = Seeder::moviesSectionId();
    $s->defaultEntryTypeHandle = Seeder::TWO_TAB_TYPE;
}

it('renders one table per tab, each with its own heading, on a two-tab entry type', function () {
    sr_configureTwoTab();

    $html = sr_renderSettings();

    expect($html)->toContain('>Details<');
    expect($html)->toContain('>Media<');
    // Native table + two tabs.
    expect(substr_count($html, 'class="mi-mapping data fullwidth collapsible"'))->toBe(3);
});

it('gives every table on a two-tab entry type a DISTINCT heading id', function () {
    // The defect this fixture exists for: _map-table.twig builds its ids from
    // an `index` settings.twig has to pass. Without it every table rendered
    // id="mi-map-0-heading" — duplicate ids, with every table's
    // aria-labelledby pointing at the first tab's heading. A one-tab entry
    // type cannot show this, and every other fixture has one tab.
    sr_configureTwoTab();

    $html = sr_renderSettings();
    preg_match_all('/<h3 id="([^"]+)">/', $html, $m);

    expect(count($m[1]))->toBeGreaterThanOrEqual(3);
    expect($m[1])->toBe(array_unique($m[1]));
});

it('points each table at its OWN heading, not the first one', function () {
    sr_configureTwoTab();

    $html = sr_renderSettings();
    preg_match_all('/aria-labelledby="([^"]+)"/', $html, $labels);
    $tableLabels = array_values(array_filter($labels[1], static fn(string $id): bool => str_contains($id, 'mi-map-')));

    expect(count($tableLabels))->toBe(3);
    expect($tableLabels)->toBe(array_unique($tableLabels));
    // And each referenced id is a heading that actually exists.
    foreach ($tableLabels as $id) {
        expect($html)->toMatch('/<h3 id="' . preg_quote($id, '/') . '">/');
    }
});

it('scopes the unmappable disclosure to the tab that owns the field', function () {
    // The unmappable field is on the Media tab; the disclosure must appear
    // there and not under Details.
    sr_configureTwoTab();

    $html = sr_renderSettings();

    expect(substr_count($html, '<details class="mi-map-unmappable">'))->toBe(1);
    // It follows the Media heading, not the Details one.
    $details = strpos($html, '<details class="mi-map-unmappable">');
    expect(strpos($html, '>Media<'))->toBeLessThan($details);
});

it('submits portable destination UIDs for legacy settings instead of environment IDs', function () {
    sr_configurePeople();
    $settings = Plugin::$plugin->getSettings();
    $settings->genreSectionId = Seeder::genresSectionId();
    $settings->genreEntryTypeHandle = Seeder::genresEntryTypeHandle();
    $doc = new DOMDocument();
    @$doc->loadHTML(sr_renderSettings());
    $xpath = new DOMXPath($doc);
    foreach (['default', 'people', 'genre'] as $prefix) {
        $section = Craft::$app->getEntries()->getSectionById($settings->{$prefix . 'SectionId'});
        $type = Craft::$app->getEntries()->getEntryTypeByHandle($settings->{$prefix . 'EntryTypeHandle'});
        foreach (['SectionUid' => $section->uid, 'EntryTypeUid' => $type->uid] as $suffix => $expected) {
            $selected = $xpath->query("//select[@name='$prefix$suffix']/option[@selected]")->item(0);
            expect($selected?->getAttribute('value'))->toBe($expected);
        }
    }
});

it('renders the TMDB mark with a credits notice and no remote image request', function () {
    expect(sr_renderSettings())->toContain('alt="TMDB"')->toContain('data:image/svg+xml;base64,');
});

it('shows a safe settings warning for an offline image configuration endpoint', function () {
    $settings = Plugin::$plugin->getSettings();
    $old = $settings->apiKey;
    $settings->apiKey = '$MI_TEST_SETTINGS_KEY';
    $_SERVER['MI_TEST_SETTINGS_KEY'] = 'PRIVATE_KEY_SENTINEL';
    try {
        \tinch\movieimporter\tests\Integration\Support\FakeTmdb::injectResponses([
            new \GuzzleHttp\Psr7\Response(503, [], '{"status_message":"PRIVATE_RESPONSE_SENTINEL"}'),
        ]);
        Plugin::$plugin->set('tmdbConfig', new \tinch\movieimporter\tmdb\TmdbConfig(Plugin::$plugin->getTmdb()));
        $html = sr_renderSettings();
        expect($html)->not->toContain('PRIVATE_RESPONSE_SENTINEL', 'PRIVATE_KEY_SENTINEL')
            ->and($html)->toContain('TMDB is unavailable');
    } finally {
        $settings->apiKey = $old;
        unset($_SERVER['MI_TEST_SETTINGS_KEY']);
    }
});

it('diagnoses an unresolved key without remote configuration even on a cache hit', function (bool $warm) {
    Plugin::$plugin->getSettings()->apiKey = '$MI_TEST_ABSENT_KEY';
    $history = [];
    \tinch\movieimporter\tests\Integration\Support\FakeTmdb::injectResponses([
        new \GuzzleHttp\Psr7\Response(200, [], '{"images":{}}'),
    ], $history);
    if (!$warm) {
        Plugin::$plugin->set('tmdbConfig', new \tinch\movieimporter\tmdb\TmdbConfig(Plugin::$plugin->getTmdb()));
    }
    $html = sr_renderSettings();
    expect($history)->toHaveCount(0);
    expect(str_contains($html, 'The TMDB API key is missing in this environment.'))->toBeTrue();
    expect(Plugin::$plugin->getSettings()->validate(['apiKey']))->toBeTrue();
})->with([true, false]);

it('separates cached sizes from active credentials after rotation', function () {
    $plugin = Plugin::$plugin;
    $history = [];
    $transport = new \GuzzleHttp\Client();
    $plugin->set('tmdbHttp', $transport);
    $client = $plugin->getTmdb();
    $stack = $transport->getConfig('handler');
    $stack->setHandler(new \GuzzleHttp\Handler\MockHandler([
        new \GuzzleHttp\Psr7\Response(200, [], '{"results":[]}'),
        new \GuzzleHttp\Psr7\Response(200, [], '{"results":[]}'),
    ]));
    $stack->push(\GuzzleHttp\Middleware::history($history));
    $client->search('First');
    $_SERVER['MI_FIXTURE_SETTINGS_KEY'] = 'synthetic-rotated';
    $html = sr_renderSettings();
    $client->search('Second');
    expect($history)->toHaveCount(2);
    expect((string)$history[1]['request']->getUri())->toContain('api_key=synthetic-rotated');
    expect(str_contains($html, 'Image sizes do not verify your API key.'))->toBeTrue();
    expect($html)->not->toContain('synthetic-rotated');
    unset($_SERVER['MI_FIXTURE_SETTINGS_KEY']);
    expect(fn() => $client->search('Third'))->toThrow(\tinch\movieimporter\tmdb\TmdbAuthException::class);
    expect($history)->toHaveCount(2);
});

it('identifies settings controlled by a config file without displaying the key', function () {
    $config = Craft::$app->getConfig();
    Craft::$app->set('config', new class extends \craft\services\Config {
        public function getConfigFromFile(string $filename): array
        {
            return $filename === 'movie-importer'
                ? ['apiKey' => 'PRIVATE_PINNED', 'peopleLimit' => 9] : parent::getConfigFromFile($filename);
        }
    });
    Plugin::$plugin->getSettings()->apiKey = 'PRIVATE_PINNED';
    try {
        $html = sr_renderSettings();
        expect(str_contains($html, 'PRIVATE_PINNED'))->toBeFalse();
        expect($html)->toContain('config/movie-importer.php', 'apiKey, peopleLimit');
    } finally {
        Craft::$app->set('config', $config);
    }
});

it('warns before dropping visible unsupported mappings and only preserves absent handles', function () {
    sr_configureMovie();
    $settings = Plugin::$plugin->getSettings();
    $settings->movieMap = [Seeder::UNMAPPABLE_FIELD => 'title', 'missingText' => 'overview', Seeder::IMG_POSTER_FIELD => 'title'];
    $settings->imageMap = [Seeder::UNMAPPABLE_FIELD => 'logo'];
    $settings->peopleMap = [Seeder::UNMAPPABLE_FIELD => 'cast', 'missingRole' => 'job:Director'];
    $html = sr_renderSettings();
    expect($html)->not->toContain('name="movieMap[mitest_unmappable]"', 'name="imageMap[mitest_unmappable]"',
        'name="relationMap[mitest_unmappable]"', 'name="movieMap[' . Seeder::IMG_POSTER_FIELD . ']"')
        ->and($html)->toContain('name="movieMap[missingText]"', 'name="relationMap[missingRole]"', 'Saving removes');
    $dom = new DOMDocument();
    @$dom->loadHTML($html);
    $pairs = [];
    foreach ((new DOMXPath($dom))->query('//input[@name and not(@disabled)] | //select[@name and not(@disabled)]') as $control) {
        $name = $control->getAttribute('name');
        if (!preg_match('/^(movieMap|imageMap|relationMap)\[/', $name)) {
            continue;
        }
        $value = $control->getAttribute('value');
        foreach ($control->getElementsByTagName('option') as $option) {
            if ($option->hasAttribute('selected')) {
                $value = $option->getAttribute('value');
            }
        }
        $pairs[] = urlencode($name) . '=' . urlencode($value);
    }
    parse_str(implode('&', $pairs), $posted);

    // Match Plugins::savePluginSettings(), which persists posted keys only.
    $settings->setAttributes($posted, false);
    $packed = \craft\helpers\ProjectConfig::packAssociativeArrays($settings->toArray(array_keys($posted)));
    $restored = new Settings(\craft\helpers\ProjectConfig::unpackAssociativeArrays($packed));
    expect(array_filter($restored->movieMap))->toBe(['missingText' => 'overview'])
        ->and(array_filter($restored->imageMap))->toBe([])
        ->and(array_filter($restored->peopleRoles()))->toBe(['missingRole' => 'job:Director']);
});

it('keeps a saved single recoverable only on its own select', function () {
    sr_configureMovie();
    $section = Craft::$app->getEntries()->getSectionById(Seeder::moviesSectionId());
    $original = $section->type;
    try {
        $section->type = craft\models\Section::TYPE_SINGLE;
        $html = sr_renderSettings();
        expect(substr_count($html, 'value="' . $section->uid . '"'))->toBe(1)
            ->and($html)->toContain('Channel or Structure');
    } finally {
        $section->type = $original;
    }
});

it('keeps section-local type handles selected when submitting settings', function (bool $legacy) {
    $settings = Plugin::$plugin->getSettings();
    $original = [];
    try {
        foreach (['default' => Seeder::moviesSectionId(), 'genre' => Seeder::genresSectionId(), 'people' => Seeder::peopleSectionId()] as $prefix => $id) {
            $section = Craft::$app->getEntries()->getSectionById($id);
            $types = $section->getEntryTypes();
            $original[$prefix] = [$section, $types];
            $alias = 'local_' . $prefix;
            $section->setEntryTypes([['uid' => $types[0]->uid, 'handle' => $alias]]);
            $settings->{$prefix . 'SectionId'} = $id;
            $settings->{$prefix . 'EntryTypeHandle'} = $legacy ? $alias : null;
            $settings->{$prefix . 'EntryTypeUid'} = $legacy ? null : $types[0]->uid;
        }
        $doc = new DOMDocument();
        @$doc->loadHTML(sr_renderSettings());
        $xpath = new DOMXPath($doc);
        foreach ($original as $prefix => [$section, $types]) {
            $name = $prefix . 'EntryTypeUid';
            $selected = $xpath->query("//select[@name='$name']/option[@selected]")->item(0);
            expect($selected?->getAttribute('value'))->toBe($types[0]->uid);
            $settings->$name = $selected->getAttribute('value');
            expect($settings->resolved()->{$prefix . 'EntryTypeHandle'})->toBe('local_' . $prefix);
        }
    } finally {
        foreach ($original as [$section, $types]) {
            $section->setEntryTypes($types);
        }
    }
})->with([true, false]);
