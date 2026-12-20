<?php

use craft\elements\Asset;
use craft\elements\Entry;
use craft\models\Section;
use tinch\movieimporter\models\Settings;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\services\PersonRelationService;
use tinch\movieimporter\tests\Integration\Support\FakeImages;
use tinch\movieimporter\tests\Integration\Support\FakeTmdb;
use tinch\movieimporter\tests\Integration\Support\Seeder;
use tinch\movieimporter\tmdb\dto\Credit;
use tinch\movieimporter\tmdb\dto\MovieDetail;

// Synthetic TMDB person ids. Genre tests own 990001–990004; people take 991xxx
// so neither collides with the other, nor with the ~33 real links rows the
// testsite committed during phase-4 live verification (which live outside the
// per-test transaction).
const PR_NORTON = 991001;
const PR_PITT = 991002;
const PR_FINCHER = 991003;
const PR_UHLS = 991004;
const PR_PALAHNIUK = 991005;
const PR_BROKEN = 991006;
const PR_HEADSHOT = 991007;
const PR_HEADSHOT_HEAL = 991008;

beforeEach(function () {
    $this->startingFiles = FakeImages::snapshot();
});

afterEach(function () {
    FakeImages::removeNewFixtures($this->startingFiles);
});

function pr_settings(): Settings
{
    $s = new Settings();
    $s->peopleSectionId = Seeder::peopleSectionId();
    $s->peopleEntryTypeHandle = Seeder::peopleEntryTypeHandle();
    $s->peopleLimit = 10;
    $s->personImageFieldHandle = null; // headshots covered separately
    return $s;
}

/** pr_settings() plus a mapped headshot field, for the headshot-specific tests below. */
function pr_settingsWithHeadshot(): Settings
{
    $s = pr_settings();
    $s->personImageFieldHandle = Seeder::HEADSHOT_FIELD;
    $s->profileSize = 'w185';
    return $s;
}

/**
 * Count per-person decisions on the locked fallback path.
 */
function pr_resolveOneCounting(): PersonRelationService
{
    return new class () extends PersonRelationService {
        public int $resolveOneCalls = 0;

        protected function resolveOne(
            Credit $credit,
            Section $section,
            int $entryTypeId,
            int $siteId,
            Settings $settings,
            array &$warnings,
        ): ?int {
            $this->resolveOneCalls++;

            return parent::resolveOne($credit, $section, $entryTypeId, $siteId, $settings, $warnings);
        }
    };
}

/** Same idiom as pr_resolveOneCounting(), for saveHeadshotRelation(). */
function pr_headshotSaveCounting(): PersonRelationService
{
    return new class () extends PersonRelationService {
        public int $saveHeadshotRelationCalls = 0;

        protected function saveHeadshotRelation(Entry $entry, string $fieldHandle, int $assetId): bool
        {
            $this->saveHeadshotRelationCalls++;

            return parent::saveHeadshotRelation($entry, $fieldHandle, $assetId);
        }
    };
}

/** The one related asset on a field, as a saved Asset element — mirrors ImageImportTest's ii_relatedAsset(). */
function pr_relatedAsset(int $entryId, string $fieldHandle): Asset
{
    $entry = Entry::find()->id($entryId)->status(null)->one();
    $ids = $entry->getFieldValue($fieldHandle)->ids();
    expect($ids)->toHaveCount(1);

    return Asset::find()->id($ids[0])->status(null)->one();
}

function pr_site(): craft\models\Site
{
    return Craft::$app->getSites()->getPrimarySite();
}

/**
 * Deliberately disjoint person sets per role: cast {Norton, Pitt},
 * job:Director {Fincher}, dept:Writing {Uhls, Palahniuk}. If two roles shared a
 * person, a swapped role→handle routing could produce an identical observable
 * result and a mutation probe would pass while broken — the exact trap that let
 * a whole-entry backdrop↔logo swap survive three review rounds.
 */
function pr_movie(): MovieDetail
{
    return MovieDetail::fromArray([
        'id' => 991900,
        'title' => 'Fight Club',
        'credits' => [
            'cast' => [
                ['id' => PR_NORTON, 'name' => 'MI Norton', 'order' => 0],
                ['id' => PR_PITT, 'name' => 'MI Pitt', 'order' => 1],
            ],
            'crew' => [
                ['id' => PR_FINCHER, 'name' => 'MI Fincher', 'job' => 'Director', 'department' => 'Directing'],
                ['id' => PR_UHLS, 'name' => 'MI Uhls', 'job' => 'Screenplay', 'department' => 'Writing'],
                ['id' => PR_PALAHNIUK, 'name' => 'MI Palahniuk', 'job' => 'Novel', 'department' => 'Writing'],
            ],
        ],
    ]);
}

/**
 * pr_movie() with a profile_path on every credit, for the headshot-download
 * tests below. A movie id of its own (991906) — the other pr_movie*() ids in
 * this file (991900-991905) are all already spoken for, and while a movie id
 * collision wouldn't corrupt anything here (people are deduped by PERSON id,
 * not movie id), a fresh one keeps this fixture legible on its own.
 */
function pr_movie_with_profiles(): MovieDetail
{
    return MovieDetail::fromArray([
        'id' => 991906,
        'title' => 'Fight Club',
        'credits' => [
            'cast' => [
                ['id' => PR_NORTON, 'name' => 'MI Norton', 'order' => 0, 'profile_path' => '/norton.png'],
                ['id' => PR_PITT, 'name' => 'MI Pitt', 'order' => 1, 'profile_path' => '/pitt.png'],
            ],
            'crew' => [
                ['id' => PR_FINCHER, 'name' => 'MI Fincher', 'job' => 'Director',
                 'department' => 'Directing', 'profile_path' => '/fincher.png'],
            ],
        ],
    ]);
}

function pr_personCount(string $title): int
{
    return Entry::find()
        ->sectionId(Seeder::peopleSectionId())
        ->title($title)
        ->siteId(pr_site()->id)
        ->status(null)
        ->count();
}

it('creates enabled person entries and links them by TMDB person id', function () {
    $res = (new PersonRelationService())->resolve(
        pr_movie(),
        [Seeder::PEOPLE_DIRECTOR_FIELD => 'job:Director'],
        pr_settings(),
        pr_site(),
    );

    expect($res->warnings)->toBe([]);
    expect($res->idsByHandle[Seeder::PEOPLE_DIRECTOR_FIELD])->toHaveCount(1);

    $entry = Entry::find()->id($res->idsByHandle[Seeder::PEOPLE_DIRECTOR_FIELD][0])->status(null)->one();
    expect($entry->title)->toBe('MI Fincher');
    expect($entry->enabled)->toBeTrue();

    $link = LinkRecord::forTmdbId(PR_FINCHER, LinkRecord::TYPE_PERSON, pr_site()->id);
    expect($link)->not->toBeNull();
    expect((int)$link->elementId)->toBe((int)$entry->id);
});

it('routes each role to its own handle', function () {
    $res = (new PersonRelationService())->resolve(
        pr_movie(),
        [
            Seeder::PEOPLE_CAST_FIELD => 'cast',
            Seeder::PEOPLE_DIRECTOR_FIELD => 'job:Director',
            Seeder::PEOPLE_WRITERS_FIELD => 'dept:Writing',
        ],
        pr_settings(),
        pr_site(),
    );

    $titles = fn(string $handle) => array_map(
        fn(int $id) => Entry::find()->id($id)->status(null)->one()->title,
        $res->idsByHandle[$handle],
    );

    expect($titles(Seeder::PEOPLE_CAST_FIELD))->toBe(['MI Norton', 'MI Pitt']);
    expect($titles(Seeder::PEOPLE_DIRECTOR_FIELD))->toBe(['MI Fincher']);
    expect($titles(Seeder::PEOPLE_WRITERS_FIELD))->toBe(['MI Uhls', 'MI Palahniuk']);
});

it('reuses a linked person on a second resolve', function () {
    $svc = new PersonRelationService();
    $map = [Seeder::PEOPLE_DIRECTOR_FIELD => 'job:Director'];

    $first = $svc->resolve(pr_movie(), $map, pr_settings(), pr_site());
    $second = $svc->resolve(pr_movie(), $map, pr_settings(), pr_site());

    expect($second->idsByHandle[Seeder::PEOPLE_DIRECTOR_FIELD])
        ->toBe($first->idsByHandle[Seeder::PEOPLE_DIRECTOR_FIELD]);
    expect(pr_personCount('MI Fincher'))->toBe(1);
});

it('creates one entry for a person filling two roles', function () {
    $movie = MovieDetail::fromArray([
        'id' => 991901,
        'title' => 'Multi',
        'credits' => [
            'cast' => [['id' => PR_FINCHER, 'name' => 'MI Fincher', 'order' => 0]],
            'crew' => [['id' => PR_FINCHER, 'name' => 'MI Fincher', 'job' => 'Director', 'department' => 'Directing']],
        ],
    ]);

    $res = (new PersonRelationService())->resolve(
        $movie,
        [Seeder::PEOPLE_CAST_FIELD => 'cast', Seeder::PEOPLE_DIRECTOR_FIELD => 'job:Director'],
        pr_settings(),
        pr_site(),
    );

    expect($res->idsByHandle[Seeder::PEOPLE_CAST_FIELD])
        ->toBe($res->idsByHandle[Seeder::PEOPLE_DIRECTOR_FIELD]);
    expect(pr_personCount('MI Fincher'))->toBe(1);
});

it('does NOT adopt a same-titled entry, and warns about the collision', function () {
    // Identity is the TMDB person id alone. TMDB carries at least two Chris
    // Evans (16828 the actor, 1054157 the broadcaster); adopting by title would
    // bind the wrong one permanently and silently relate them to every later
    // film. A duplicate is visible and fixable; a wrong binding is neither.
    $existing = new Entry();
    $existing->sectionId = Seeder::peopleSectionId();
    $existing->typeId = Craft::$app->getEntries()->getSectionById(Seeder::peopleSectionId())
        ->getEntryTypes()[0]->id;
    $existing->siteId = pr_site()->id;
    $existing->title = 'MI Fincher';
    Craft::$app->getElements()->saveElement($existing);

    $res = (new PersonRelationService())->resolve(
        pr_movie(),
        [Seeder::PEOPLE_DIRECTOR_FIELD => 'job:Director'],
        pr_settings(),
        pr_site(),
    );

    $created = $res->idsByHandle[Seeder::PEOPLE_DIRECTOR_FIELD][0];

    expect($created)->not->toBe((int)$existing->id);
    expect(pr_personCount('MI Fincher'))->toBe(2);
    // A fragment unique to the collision sentence, not just the person's name:
    // 'MI Fincher' also appears in the create-failure warning text, so that
    // alone would pass even if the collision branch never ran.
    expect(implode(' ', $res->warnings))->toContain('Created a second');
});

it('recreates a person after the entry is hard-deleted', function () {
    $svc = new PersonRelationService();
    $map = [Seeder::PEOPLE_DIRECTOR_FIELD => 'job:Director'];

    $first = $svc->resolve(pr_movie(), $map, pr_settings(), pr_site())
        ->idsByHandle[Seeder::PEOPLE_DIRECTOR_FIELD][0];

    Seeder::prepareHardDelete($first);
    Craft::$app->getElements()->deleteElementById($first, hardDelete: true);

    $second = $svc->resolve(pr_movie(), $map, pr_settings(), pr_site())
        ->idsByHandle[Seeder::PEOPLE_DIRECTOR_FIELD][0];

    expect($second)->not->toBe($first);
});

it('honours the per-role limit', function () {
    $s = pr_settings();
    $s->peopleLimit = 1;

    $res = (new PersonRelationService())->resolve(
        pr_movie(),
        [Seeder::PEOPLE_CAST_FIELD => 'cast', Seeder::PEOPLE_WRITERS_FIELD => 'dept:Writing'],
        $s,
        pr_site(),
    );

    expect($res->idsByHandle[Seeder::PEOPLE_CAST_FIELD])->toHaveCount(1);
    expect($res->idsByHandle[Seeder::PEOPLE_WRITERS_FIELD])->toHaveCount(1);
});

it('warns instead of throwing when the people section is gone', function () {
    $s = pr_settings();
    $s->peopleSectionId = 999999;

    $res = (new PersonRelationService())->resolve(
        pr_movie(),
        [Seeder::PEOPLE_DIRECTOR_FIELD => 'job:Director'],
        $s,
        pr_site(),
    );

    expect($res->idsByHandle)->toBe([]);
    expect($res->warnings)->not->toBe([]);
});

it('returns nothing for a role no credit matches', function () {
    $res = (new PersonRelationService())->resolve(
        pr_movie(),
        [Seeder::PEOPLE_WRITERS_FIELD => 'job:Casting'],
        pr_settings(),
        pr_site(),
    );

    expect($res->warnings)->toBe([]);
    expect($res->idsByHandle[Seeder::PEOPLE_WRITERS_FIELD] ?? [])->toBe([]);
});

it('calls resolveOne exactly once for a person filling two role slots, via the memo', function () {
    // The memo's only real contribution is the round trip (resolveOne()'s own
    // link-reuse lookup already guarantees one entry either way) — this pins
    // that contribution directly, the thing the memo actually exists for.
    $movie = MovieDetail::fromArray([
        'id' => 991902,
        'title' => 'Multi Counted',
        'credits' => [
            'cast' => [['id' => PR_FINCHER, 'name' => 'MI Fincher', 'order' => 0]],
            'crew' => [['id' => PR_FINCHER, 'name' => 'MI Fincher', 'job' => 'Director', 'department' => 'Directing']],
        ],
    ]);

    $svc = pr_resolveOneCounting();

    $res = $svc->resolve(
        $movie,
        [Seeder::PEOPLE_CAST_FIELD => 'cast', Seeder::PEOPLE_DIRECTOR_FIELD => 'job:Director'],
        pr_settings(),
        pr_site(),
    );

    expect($res->idsByHandle[Seeder::PEOPLE_CAST_FIELD])
        ->toBe($res->idsByHandle[Seeder::PEOPLE_DIRECTOR_FIELD]);
    expect($svc->resolveOneCalls)->toBe(1);
});

it('memoises a failed resolve, attempting an unsaveable person in three role slots only once', function () {
    // ??= treats a memoised null as unset and retries on every later slot —
    // measured (per the review): an unsaveable person across three slots
    // produced 3 identical warnings and 3 save attempts. array_key_exists()
    // fixes that. The failure is forced deterministically via Craft's own
    // base title rule (StringValidator max 255, vendor/craftcms/cms/src/base/
    // Element.php) rather than anything person-specific, so it doesn't depend
    // on how the seeded person entry type is configured.
    //
    // Asserted via the resolveOneCalls counter, NOT via warnings count: every
    // failed attempt produces byte-identical warning text (same credit name
    // every time), and Minor 8's array_unique() on the returned warnings
    // collapses 3 identical strings down to 1 regardless of whether resolveOne
    // ran once or three times — so a warnings-count assertion here would not
    // actually discriminate the ??= bug (confirmed by reverting the fix: the
    // warnings-based version of this assertion kept passing). The call
    // counter is unaffected by that dedup and is the one signal that does.
    $badName = str_repeat('A', 256);

    $movie = MovieDetail::fromArray([
        'id' => 991903,
        'title' => 'Broken Person',
        'credits' => [
            'cast' => [['id' => PR_BROKEN, 'name' => $badName, 'order' => 0]],
            'crew' => [
                ['id' => PR_BROKEN, 'name' => $badName, 'job' => 'Director', 'department' => 'Directing'],
                ['id' => PR_BROKEN, 'name' => $badName, 'job' => 'Screenplay', 'department' => 'Writing'],
            ],
        ],
    ]);

    $svc = pr_resolveOneCounting();

    $res = $svc->resolve(
        $movie,
        [
            Seeder::PEOPLE_CAST_FIELD => 'cast',
            Seeder::PEOPLE_DIRECTOR_FIELD => 'job:Director',
            Seeder::PEOPLE_WRITERS_FIELD => 'dept:Writing',
        ],
        pr_settings(),
        pr_site(),
    );

    expect($res->idsByHandle[Seeder::PEOPLE_CAST_FIELD])->toBe([]);
    expect($res->idsByHandle[Seeder::PEOPLE_DIRECTOR_FIELD])->toBe([]);
    expect($res->idsByHandle[Seeder::PEOPLE_WRITERS_FIELD])->toBe([]);
    expect($res->warnings)->toHaveCount(1); // still true, and still worth asserting — just not discriminating on its own
    expect($svc->resolveOneCalls)->toBe(1);
});

it('reuses a linked person entry even when it has been disabled', function () {
    // CLAUDE.md names this exact omission (a reuse lookup missing
    // status(null)) as a known duplicate-creating bug class; no other fixture
    // in this file disables a person, so nothing else pins it.
    $svc = new PersonRelationService();
    $map = [Seeder::PEOPLE_DIRECTOR_FIELD => 'job:Director'];

    $first = $svc->resolve(pr_movie(), $map, pr_settings(), pr_site())
        ->idsByHandle[Seeder::PEOPLE_DIRECTOR_FIELD][0];

    $entry = Entry::find()->id($first)->status(null)->one();
    $entry->enabled = false;
    Craft::$app->getElements()->saveElement($entry);

    $second = $svc->resolve(pr_movie(), $map, pr_settings(), pr_site())
        ->idsByHandle[Seeder::PEOPLE_DIRECTOR_FIELD][0];

    expect($second)->toBe($first);
    expect(pr_personCount('MI Fincher'))->toBe(1);
});

it('does not re-save the person entry when the headshot relation is already correct', function () {
    // The cost guard: AssetImportService::relate() returns an existing asset
    // id cheaply on the second resolve (no download), but saveElement() on
    // the person entry is not cheap and there can be up to 100 people, so the
    // save itself must also be skipped once the field already relates it.
    FakeTmdb::injectConfig();
    FakeImages::inject(FakeImages::pngResponse());

    $movie = MovieDetail::fromArray([
        'id' => 991904,
        'title' => 'Headshot Steady',
        'credits' => [
            'cast' => [],
            'crew' => [[
                'id' => PR_HEADSHOT,
                'name' => 'MI Headshot',
                'job' => 'Director',
                'department' => 'Directing',
                'profile_path' => '/mi-headshot.jpg',
            ]],
        ],
    ]);
    $map = [Seeder::PEOPLE_DIRECTOR_FIELD => 'job:Director'];
    $settings = pr_settingsWithHeadshot();
    $svc = pr_headshotSaveCounting();

    $svc->resolve($movie, $map, $settings, pr_site());
    expect($svc->saveHeadshotRelationCalls)->toBe(1);

    // Second resolve: link-reuse finds the same person, and AssetImportService
    // dedups to the same asset id. The IMAGE queue is left EMPTY on purpose —
    // if dedup regressed, ImageDownloader would ask MockHandler for a response
    // that isn't there and throw, which applyHeadshot's wrapping try/catch
    // would turn into a warning rather than a test failure; the actual
    // detector is the call count below, same caveat ImageImportTest's own
    // dedup test documents.
    FakeTmdb::injectConfig();
    FakeImages::inject();

    $svc->resolve($movie, $map, $settings, pr_site());

    expect($svc->saveHeadshotRelationCalls)->toBe(1);
});

it('re-downloads the headshot after the asset is hard-deleted, even though the person entry survives', function () {
    // Asymmetric with a failed lookup: hard-deleting the ASSET cascades away
    // only the profile links row (elementId FK), not the person links row or
    // the person entry — so this exercises the self-heal path specifically,
    // not merely "a re-resolve still works".
    FakeTmdb::injectConfig();
    FakeImages::inject(FakeImages::pngResponse());

    $movie = MovieDetail::fromArray([
        'id' => 991905,
        'title' => 'Headshot Heal',
        'credits' => [
            'cast' => [],
            'crew' => [[
                'id' => PR_HEADSHOT_HEAL,
                'name' => 'MI Heal',
                'job' => 'Director',
                'department' => 'Directing',
                'profile_path' => '/mi-heal.jpg',
            ]],
        ],
    ]);
    $map = [Seeder::PEOPLE_DIRECTOR_FIELD => 'job:Director'];
    $settings = pr_settingsWithHeadshot();
    $svc = new PersonRelationService();

    $firstId = $svc->resolve($movie, $map, $settings, pr_site())
        ->idsByHandle[Seeder::PEOPLE_DIRECTOR_FIELD][0];
    $firstAssetId = (int)pr_relatedAsset($firstId, Seeder::HEADSHOT_FIELD)->id;

    // Hard delete, not soft: the profile links row's elementId FK is ON
    // DELETE CASCADE, which is what makes the deleted asset re-download
    // rather than resurrect.
    Craft::$app->getElements()->deleteElementById($firstAssetId, Asset::class, null, true);

    expect(LinkRecord::find()
        ->where(['tmdbId' => PR_HEADSHOT_HEAL, 'type' => LinkRecord::TYPE_PROFILE])->exists())
        ->toBeFalse();
    expect(LinkRecord::find()
        ->where(['tmdbId' => PR_HEADSHOT_HEAL, 'type' => LinkRecord::TYPE_PERSON])->exists())
        ->toBeTrue();

    FakeTmdb::injectConfig();
    FakeImages::inject(FakeImages::pngResponse());

    $secondId = $svc->resolve($movie, $map, $settings, pr_site())
        ->idsByHandle[Seeder::PEOPLE_DIRECTOR_FIELD][0];

    expect($secondId)->toBe($firstId); // same person entry, not a duplicate

    $secondAssetId = (int)pr_relatedAsset($secondId, Seeder::HEADSHOT_FIELD)->id;
    expect($secondAssetId)->not->toBe($firstAssetId);
});

it('downloads a headshot into the person entry’s own Assets field', function () {
    FakeTmdb::injectConfig();
    FakeImages::inject(FakeImages::pngResponse());

    $s = pr_settingsWithHeadshot();

    $res = (new PersonRelationService())->resolve(
        pr_movie_with_profiles(),
        [Seeder::PEOPLE_DIRECTOR_FIELD => 'job:Director'],
        $s,
        pr_site(),
    );

    expect($res->warnings)->toBe([]);

    $entry = Entry::find()->id($res->idsByHandle[Seeder::PEOPLE_DIRECTOR_FIELD][0])->status(null)->one();
    $asset = pr_relatedAsset((int)$entry->id, Seeder::HEADSHOT_FIELD);

    expect($asset->filename)->toBe('tmdb-' . PR_FINCHER . '-profile.png');

    $link = LinkRecord::forTmdbId(PR_FINCHER, LinkRecord::TYPE_PROFILE, pr_site()->id);
    expect($link)->not->toBeNull();
    expect((int)$link->elementId)->toBe((int)$asset->id);
});

it('requests the headshot at the configured profile size', function () {
    // The asset filename is built from the type ('profile') and the links row
    // from the person id — neither carries the SIZE. The requested URL is the
    // only place profileSize is observable at all; asserting the file exists
    // would pass at any size. Mirrors the lesson CLAUDE.md records for
    // poster/backdrop/logo: assert on FakeImages::requestedUrls(), not on the
    // saved asset.
    FakeTmdb::injectConfig();
    FakeImages::inject(FakeImages::pngResponse());

    $s = pr_settingsWithHeadshot();
    $s->profileSize = 'h632';

    (new PersonRelationService())->resolve(
        pr_movie_with_profiles(),
        [Seeder::PEOPLE_DIRECTOR_FIELD => 'job:Director'],
        $s,
        pr_site(),
    );

    expect(implode(' ', FakeImages::requestedUrls()))->toContain('/h632/');
});

it('skips a null profile path SILENTLY', function () {
    // Measured against the live API 2026-08-17: 20 of Fight Club's 76 cast
    // have no profile_path. A warning here would be routine noise with no
    // reader, exactly as decided for a missing logo (see CLAUDE.md).
    // pr_movie() (unlike pr_movie_with_profiles()) carries no profile_path on
    // any credit, so this exercises applyHeadshot()'s early return, not merely
    // "the field is unmapped".
    FakeTmdb::injectConfig();
    FakeImages::inject(); // empty queue: a download attempt would throw

    $s = pr_settingsWithHeadshot();

    $res = (new PersonRelationService())->resolve(
        pr_movie(),
        [Seeder::PEOPLE_DIRECTOR_FIELD => 'job:Director'],
        $s,
        pr_site(),
    );

    expect($res->warnings)->toBe([]);
    expect($res->idsByHandle[Seeder::PEOPLE_DIRECTOR_FIELD])->toHaveCount(1);

    $entry = Entry::find()->id($res->idsByHandle[Seeder::PEOPLE_DIRECTOR_FIELD][0])->status(null)->one();
    expect($entry->getFieldValue(Seeder::HEADSHOT_FIELD)->ids())->toBe([]);
});

it('warns when the mapped headshot field is not an Assets field', function () {
    $s = pr_settingsWithHeadshot();
    $s->personImageFieldHandle = 'mitest_not_a_field';

    $res = (new PersonRelationService())->resolve(
        pr_movie_with_profiles(),
        [Seeder::PEOPLE_DIRECTOR_FIELD => 'job:Director'],
        $s,
        pr_site(),
    );

    expect(implode(' ', $res->warnings))->toContain('mitest_not_a_field');
    expect($res->idsByHandle[Seeder::PEOPLE_DIRECTOR_FIELD])->toHaveCount(1);
});

it('batches warm people in credit order across roles with and without mapped profiles', function (bool $profiles) {
    $settings = $profiles ? pr_settingsWithHeadshot() : pr_settings();
    $rows = [];
    for ($i = 0; $i < 11; $i++) {
        $rows[] = ['id' => 973001 + $i, 'name' => "Test $i", 'profile_path' => "/$i.jpg", 'job' => 'Director'];
    }
    FakeTmdb::injectConfig();
    FakeImages::inject(...array_map(fn() => FakeImages::pngResponse(), $rows));
    $roles = ['actors' => 'cast', 'directors' => 'job:Director'];
    $movie = MovieDetail::fromArray(['id' => 973101, 'title' => 'Test', 'credits' => [
        'cast' => $rows, 'crew' => array_reverse(array_slice($rows, 0, 10)),
    ]]);
    $resolve = fn() => (new PersonRelationService(['actor' => craft\elements\User::find()->admin(true)->one()]))
        ->resolve($movie, $roles, $settings, pr_site());
    $cold = $resolve();
    expect($cold->warnings)->toBe([])->and($cold->idsByHandle['actors'])->toHaveCount(10);
    FakeImages::inject();
    $profile = new tinch\movieimporter\tests\Integration\Support\QueryProfile();
    $warm = $profile->measure($resolve);
    expect($warm->warnings)->toBe([])
        ->and($warm->idsByHandle)->toBe($cold->idsByHandle)
        ->and($warm->idsByHandle['directors'])->toBe(array_reverse($warm->idsByHandle['actors']))
        ->and($profile->links)->toBe($profiles ? 2 : 1)
        ->and($profile->reads)->toBeLessThanOrEqual($profiles ? 12 : 6)
        ->and($profile->writes)->toBe(0);
})->with([false, true]);
