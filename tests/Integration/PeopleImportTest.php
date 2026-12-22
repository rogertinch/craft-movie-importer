<?php

use craft\elements\Entry;
use tinch\movieimporter\models\ImportResult;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\services\ImportService;
use tinch\movieimporter\tests\Integration\Support\FakeTmdb;
use tinch\movieimporter\tests\Integration\Support\Seeder;
use tinch\movieimporter\tests\Integration\Support\SettingsReset;

// Synthetic ids, block 992xxx: distinct from ImportServiceTest's movie id
// (990550), the genre tests' 990001-990004/990101-990102, and
// PersonRelationServiceTest's 991xxx people ids — none of these tests' links
// rows can collide with another file's, or with the ~33 real rows the
// testsite committed during phase-4 live verification (which live outside the
// per-test transaction).
const PI_TMDB_ID = 992550;
const PI_NORTON = 992001;
const PI_PITT = 992002;
const PI_FINCHER = 992003;
const PI_UHLS = 992004;
const PI_PALAHNIUK = 992005;

function pi_configure(): void
{
    // Reset every relevant setting each test — the plugin's settings model is a
    // singleton whose mutations aren't rolled back (they're in-memory, not DB).
    // Mirrors ImportServiceTest's is_configure(), plus the people settings this
    // file cares about.
    $s = Plugin::$plugin->getSettings();
    $s->apiKey = '$TMDB_API_KEY';
    $s->defaultSectionId = Seeder::moviesSectionId();
    $s->defaultEntryTypeHandle = Seeder::moviesEntryTypeHandle();
    $s->movieMap = [];
    $s->imageMap = [];
    // Both resets clear relationMap — call them BEFORE anything below sets a
    // people setting (order between the two doesn't matter to EACH OTHER,
    // both simply zero it, but either has to run before a test's own
    // `$s->relationMap = [...]` or it would wipe what the test just set).
    // relationMap itself is deliberately left at its cleared [] default here:
    // each test sets it directly, mirroring ImportServiceTest's genre tests
    // (`$s->relationMap = [handle => role]`) rather than this file's old
    // default of a shared peopleMap — the legacy key that most installs no
    // longer write to after their first save on the current settings screen.
    SettingsReset::genres($s);
    SettingsReset::people($s);
    $s->peopleSectionId = Seeder::peopleSectionId();
    $s->peopleEntryTypeHandle = Seeder::peopleEntryTypeHandle();
    $s->peopleLimit = 10;
    $s->personImageFieldHandle = null; // headshots are PersonRelationServiceTest's concern, not this file's
}

/**
 * Deliberately disjoint person sets per role, the same discipline
 * PersonRelationServiceTest's pr_movie() documents: cast {Norton, Pitt},
 * job:Director {Fincher}, dept:Writing {Uhls, Palahniuk}. If two roles shared
 * a person, a swapped role->handle routing could produce an identical
 * observable result and a mutation probe would pass while broken — the exact
 * trap that let a whole-entry backdrop<->logo swap survive three review
 * rounds on the image work (see CLAUDE.md).
 */
function pi_movieWithCredits(): string
{
    return FakeTmdb::movieWithCredits(
        cast: [
            ['id' => PI_NORTON, 'name' => 'MI Norton', 'order' => 0],
            ['id' => PI_PITT, 'name' => 'MI Pitt', 'order' => 1],
        ],
        crew: [
            ['id' => PI_FINCHER, 'name' => 'MI Fincher', 'job' => 'Director', 'department' => 'Directing'],
            ['id' => PI_UHLS, 'name' => 'MI Uhls', 'job' => 'Screenplay', 'department' => 'Writing'],
            ['id' => PI_PALAHNIUK, 'name' => 'MI Palahniuk', 'job' => 'Novel', 'department' => 'Writing'],
        ],
    );
}

beforeEach(function () {
    pi_configure();
    $this->originalPeople = Entry::find()->sectionId(Seeder::peopleSectionId())->status(null)->ids();
});

/**
 * Reads the titles related on one Entries field, in relation order — the
 * per-handle assertion the mutation probes depend on. A union across handles
 * would be identical under every permutation of the role->handle mapping and
 * would prove nothing (see CLAUDE.md's mutation-probe rule).
 *
 * @return list<string>
 */
function pi_titlesOn(int $entryId, string $fieldHandle): array
{
    $entry = Entry::find()->id($entryId)->status(null)->one();
    $related = $entry->getFieldValue($fieldHandle)->status(null)->all();

    return array_map(fn(Entry $e) => $e->title, $related);
}

it('relates each role slot to its own mapped field', function () {
    Plugin::$plugin->getSettings()->relationMap = [
        Seeder::PEOPLE_CAST_FIELD => 'cast',
        Seeder::PEOPLE_DIRECTOR_FIELD => 'job:Director',
        Seeder::PEOPLE_WRITERS_FIELD => 'dept:Writing',
    ];
    FakeTmdb::injectMovie(PI_TMDB_ID, pi_movieWithCredits());

    $result = (new ImportService())->import(PI_TMDB_ID);

    expect($result->isSuccess())->toBeTrue();

    $cast = pi_titlesOn($result->elementId, Seeder::PEOPLE_CAST_FIELD);
    $director = pi_titlesOn($result->elementId, Seeder::PEOPLE_DIRECTOR_FIELD);
    $writers = pi_titlesOn($result->elementId, Seeder::PEOPLE_WRITERS_FIELD);

    expect($cast)->toBe(['MI Norton', 'MI Pitt']);
    expect($director)->toBe(['MI Fincher']);
    expect($writers)->toBe(['MI Uhls', 'MI Palahniuk']);
});

it('relates the same role to every field mapped to it', function () {
    // PeopleMap's docblock: "Two fields may share a role; that is harmless
    // and deliberately not guarded against." Kept in its own test, separate
    // from the three-disjoint-roles routing test above, so that test's
    // pairwise-swap mutation probes stay untouched by a shared-role fixture.
    Plugin::$plugin->getSettings()->relationMap = [
        Seeder::PEOPLE_CAST_FIELD => 'cast',
        Seeder::PEOPLE_WRITERS_FIELD => 'cast',
    ];
    FakeTmdb::injectMovie(PI_TMDB_ID, pi_movieWithCredits());

    $result = (new ImportService())->import(PI_TMDB_ID);

    expect($result->isSuccess())->toBeTrue();

    $cast = pi_titlesOn($result->elementId, Seeder::PEOPLE_CAST_FIELD);
    $writers = pi_titlesOn($result->elementId, Seeder::PEOPLE_WRITERS_FIELD);

    expect($cast)->toBe(['MI Norton', 'MI Pitt']);
    expect($writers)->toBe(['MI Norton', 'MI Pitt']);
});

it('does nothing when people are not configured', function () {
    // relationMap stays empty (pi_configure()'s default) even though
    // peopleSectionId/peopleEntryTypeHandle are set — applyPeople() is a
    // no-op unless all three are configured together.
    FakeTmdb::injectMovie(PI_TMDB_ID, pi_movieWithCredits());

    $result = (new ImportService())->import(PI_TMDB_ID);

    expect($result->isSuccess())->toBeTrue();
    expect($result->warnings)->toBe([]);
    expect(Entry::find()->sectionId(Seeder::peopleSectionId())->status(null)->ids())->toBe($this->originalPeople);
});

it('warns when a mapped people field is not an entries field', function () {
    // Map a role onto Seeder::TEXT_FIELD (a PlainText field) — simulates a
    // field whose type changed after the map was saved. resolveMappableField
    // must skip it with a warning rather than letting setFieldValue() throw,
    // and the field must be filtered out BEFORE resolving, so no person entry
    // gets created for a field that is then skipped.
    Plugin::$plugin->getSettings()->relationMap = [Seeder::TEXT_FIELD => 'job:Director'];
    FakeTmdb::injectMovie(PI_TMDB_ID, pi_movieWithCredits());

    $result = (new ImportService())->import(PI_TMDB_ID);

    expect($result->isSuccess())->toBeTrue();
    expect(implode(' ', $result->warnings))->toContain(Seeder::TEXT_FIELD);
    expect(implode(' ', $result->warnings))->toContain('no longer accepts');
    expect(Entry::find()->sectionId(Seeder::peopleSectionId())->status(null)->ids())->toBe($this->originalPeople);
});

it('union-merges rather than replacing, so a hand-added person survives', function () {
    Plugin::$plugin->getSettings()->relationMap = [Seeder::PEOPLE_CAST_FIELD => 'cast'];
    FakeTmdb::injectMovie(PI_TMDB_ID, pi_movieWithCredits());

    $first = (new ImportService())->import(PI_TMDB_ID);
    expect($first->isSuccess())->toBeTrue();
    expect(pi_titlesOn($first->elementId, Seeder::PEOPLE_CAST_FIELD))->toBe(['MI Norton', 'MI Pitt']);

    // Hand-add an unrelated person entry to the cast field, bypassing
    // ImportService entirely — this is what an editor adding a cameo by hand
    // looks like.
    $handAdded = new Entry();
    $handAdded->sectionId = Seeder::peopleSectionId();
    $handAdded->typeId = Craft::$app->getEntries()->getSectionById(Seeder::peopleSectionId())
        ->getEntryTypes()[0]->id;
    $handAdded->siteId = Craft::$app->getSites()->getPrimarySite()->id;
    $handAdded->title = 'MI Hand-Added Cameo';
    expect(Craft::$app->getElements()->saveElement($handAdded))->toBeTrue();

    $entry = Entry::find()->id($first->elementId)->status(null)->one();
    $existingIds = $entry->getFieldValue(Seeder::PEOPLE_CAST_FIELD)->ids();
    $entry->setFieldValue(Seeder::PEOPLE_CAST_FIELD, [...$existingIds, $handAdded->id]);
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();

    FakeTmdb::injectMovie(PI_TMDB_ID, pi_movieWithCredits()); // queue a second response
    $second = (new ImportService())->import(PI_TMDB_ID);

    expect($second->isSuccess())->toBeTrue();
    expect($second->elementId)->toBe($first->elementId);

    $titles = pi_titlesOn($second->elementId, Seeder::PEOPLE_CAST_FIELD);
    sort($titles);
    expect($titles)->toBe(['MI Hand-Added Cameo', 'MI Norton', 'MI Pitt']);
});

it('keeps a disabled hand-related person on re-import', function () {
    // BaseRelationField::normalizeValue() (which getFieldValue() on a relational
    // field goes through) defaults to enabled-only, so a DISABLED hand-related
    // person is invisible to a plain ids() read — the exact gap applyPeople()'s
    // status(null) call guards against. Without it, this test fails: the
    // hand-added cameo is dropped on the second import.
    Plugin::$plugin->getSettings()->relationMap = [Seeder::PEOPLE_CAST_FIELD => 'cast'];
    FakeTmdb::injectMovie(PI_TMDB_ID, pi_movieWithCredits());

    $first = (new ImportService())->import(PI_TMDB_ID);
    expect($first->isSuccess())->toBeTrue();
    expect(pi_titlesOn($first->elementId, Seeder::PEOPLE_CAST_FIELD))->toBe(['MI Norton', 'MI Pitt']);

    // Hand-add a DISABLED person entry to the cast field, bypassing
    // ImportService entirely — this is what an editor relating a cameo they
    // don't want live yet looks like.
    $handAdded = new Entry();
    $handAdded->sectionId = Seeder::peopleSectionId();
    $handAdded->typeId = Craft::$app->getEntries()->getSectionById(Seeder::peopleSectionId())
        ->getEntryTypes()[0]->id;
    $handAdded->siteId = Craft::$app->getSites()->getPrimarySite()->id;
    $handAdded->enabled = false;
    $handAdded->title = 'MI Hand-Added Disabled Cameo';
    expect(Craft::$app->getElements()->saveElement($handAdded))->toBeTrue();

    $entry = Entry::find()->id($first->elementId)->status(null)->one();
    $existingIds = $entry->getFieldValue(Seeder::PEOPLE_CAST_FIELD)->status(null)->ids();
    $entry->setFieldValue(Seeder::PEOPLE_CAST_FIELD, [...$existingIds, $handAdded->id]);
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();

    FakeTmdb::injectMovie(PI_TMDB_ID, pi_movieWithCredits()); // queue a second response
    $second = (new ImportService())->import(PI_TMDB_ID);
    expect($second->isSuccess())->toBeTrue();
    expect($second->elementId)->toBe($first->elementId);

    $titles = pi_titlesOn($second->elementId, Seeder::PEOPLE_CAST_FIELD);
    sort($titles);
    expect($titles)->toBe(['MI Hand-Added Disabled Cameo', 'MI Norton', 'MI Pitt']);
});

it('warns, and imports nobody, when a mapped role has no people section', function () {
    // A field ASKS for credits but there is nowhere to create them. This used
    // to fall into the same silent no-op as "people were never configured",
    // so neither the queue log nor the settings screen said anything and the
    // field stayed empty forever. The two states are different: one is a
    // choice, the other is a broken mapping. The genuinely-unconfigured case
    // is covered by the empty-relationMap test above, which stays silent.
    Plugin::$plugin->getSettings()->peopleSectionId = null;
    Plugin::$plugin->getSettings()->relationMap = [Seeder::PEOPLE_CAST_FIELD => 'cast'];
    FakeTmdb::injectMovie(PI_TMDB_ID, pi_movieWithCredits());

    $result = (new ImportService())->import(PI_TMDB_ID);

    expect($result->isSuccess())->toBeTrue();
    expect($result->warnings)->toHaveCount(1);
    expect($result->warnings[0])->toContain('no people section or entry type is configured');
    expect(Entry::find()->sectionId(Seeder::peopleSectionId())->status(null)->ids())->toBe($this->originalPeople);
});

it('warns, and imports nobody, when a mapped role has no person entry type', function () {
    // Same shape, the other leg: a section is set but no entry type. Both legs
    // are required by applyPeople(), so both must report rather than no-op.
    Plugin::$plugin->getSettings()->peopleEntryTypeHandle = null;
    Plugin::$plugin->getSettings()->relationMap = [Seeder::PEOPLE_CAST_FIELD => 'cast'];
    FakeTmdb::injectMovie(PI_TMDB_ID, pi_movieWithCredits());

    $result = (new ImportService())->import(PI_TMDB_ID);

    expect($result->isSuccess())->toBeTrue();
    expect($result->warnings)->toHaveCount(1);
    expect($result->warnings[0])->toContain('no people section or entry type is configured');
    expect(Entry::find()->sectionId(Seeder::peopleSectionId())->status(null)->ids())->toBe($this->originalPeople);
});

it('never fails the import when people cannot resolve', function () {
    Plugin::$plugin->getSettings()->peopleSectionId = 999999; // no such section
    Plugin::$plugin->getSettings()->relationMap = [Seeder::PEOPLE_DIRECTOR_FIELD => 'job:Director'];
    FakeTmdb::injectMovie(PI_TMDB_ID, pi_movieWithCredits());

    $result = (new ImportService())->import(PI_TMDB_ID);

    expect($result->isSuccess())->toBeTrue();
    expect($result->status)->not->toBe(ImportResult::STATUS_FAILED);
    expect($result->warnings)->not->toBe([]);
});

// REQUIRED 6 of the final-review pass: every test above now drives
// applyPeople() through relationMap — the key live for every new install and
// every install that has saved once through the current settings screen. This
// is the one test standing in for every install that HASN'T yet: relationMap
// stays at pi_configure()'s cleared [] default, and peopleMap alone drives the
// import, through Settings::resolveRelationMap()'s fold. Mirrors
// ImportServiceTest's "still relates genres for an install that only has the
// legacy key".
it('still relates people for an install that only has the legacy peopleMap key', function () {
    Plugin::$plugin->getSettings()->peopleMap = [
        Seeder::PEOPLE_CAST_FIELD => 'cast',
        Seeder::PEOPLE_DIRECTOR_FIELD => 'job:Director',
    ];
    FakeTmdb::injectMovie(PI_TMDB_ID, pi_movieWithCredits());

    $result = (new ImportService())->import(PI_TMDB_ID);

    expect($result->isSuccess())->toBeTrue();
    expect(pi_titlesOn($result->elementId, Seeder::PEOPLE_CAST_FIELD))->toBe(['MI Norton', 'MI Pitt']);
    expect(pi_titlesOn($result->elementId, Seeder::PEOPLE_DIRECTOR_FIELD))->toBe(['MI Fincher']);
});

it('prevents excess person creation on a limited field', function () {
    $s = Plugin::$plugin->getSettings();
    $s->defaultEntryTypeHandle = 'mitest_typed';
    $s->relationMap = ['mitest_one' => 'cast'];
    FakeTmdb::injectMovie(PI_TMDB_ID, pi_movieWithCredits());
    $result = (new ImportService())->import(PI_TMDB_ID);
    expect($result->isSuccess())->toBeTrue()
        ->and(implode(' ', $result->warnings))->toContain('mitest_one', 'full')
        ->and(pi_titlesOn($result->elementId, 'mitest_one'))->toBe(['MI Norton'])
        ->and(Entry::find()->sectionId($s->peopleSectionId)->status(null)->title('MI Pitt')->exists())->toBeFalse();
});
