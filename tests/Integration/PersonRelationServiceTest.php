<?php

use Craft;
use craft\elements\Entry;
use tinch\movieimporter\models\Settings;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\services\PersonRelationService;
use tinch\movieimporter\tests\Integration\Support\Seeder;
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

function pr_settings(): Settings
{
    $s = new Settings();
    $s->peopleSectionId = Seeder::peopleSectionId();
    $s->peopleEntryTypeHandle = Seeder::peopleEntryTypeHandle();
    $s->peopleLimit = 10;
    $s->personImageFieldHandle = null; // headshots covered separately
    return $s;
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
    expect(implode(' ', $res->warnings))->toContain('MI Fincher');
});

it('recreates a person after the entry is hard-deleted', function () {
    $svc = new PersonRelationService();
    $map = [Seeder::PEOPLE_DIRECTOR_FIELD => 'job:Director'];

    $first = $svc->resolve(pr_movie(), $map, pr_settings(), pr_site())
        ->idsByHandle[Seeder::PEOPLE_DIRECTOR_FIELD][0];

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
