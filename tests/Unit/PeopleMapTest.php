<?php

use tinch\movieimporter\models\PeopleMap;

it('round-trips valid handle => role entries', function () {
    $input = ['movieCast' => 'cast', 'movieDirector' => 'job:Director', 'movieWriters' => 'dept:Writing'];

    expect(PeopleMap::fromArray($input)->toArray())->toBe($input);
});

it('drops an unknown role', function () {
    $map = PeopleMap::fromArray([
        'movieCast' => 'cast',
        'stale' => 'job:Best Boy',        // a real TMDB job, not on the curated list
        'stale2' => 'dept:Actors',        // not a crew department
        'stale3' => 'director',           // missing the job: prefix
    ]);

    expect($map->toArray())->toBe(['movieCast' => 'cast']);
});

it('drops entries with an empty handle or blank role', function () {
    $map = PeopleMap::fromArray(['' => 'cast', 'movieCast' => '', 'movieDirector' => 'job:Director']);

    expect($map->toArray())->toBe(['movieDirector' => 'job:Director']);
});

it('trims surrounding whitespace before validating the role', function () {
    expect(PeopleMap::fromArray(['movieCast' => ' cast '])->toArray())->toBe(['movieCast' => 'cast']);
});

it('offers cast, then every curated job, then every department', function () {
    $roles = PeopleMap::roles();

    expect($roles[0])->toBe('cast');
    expect($roles)->toContain('job:Director');
    expect($roles)->toContain('job:Screenplay');
    expect($roles)->toContain('dept:Writing');
    expect($roles)->toHaveCount(1 + count(PeopleMap::JOBS) + count(PeopleMap::DEPARTMENTS));
});

it('offers both a Writer job and a Writing department', function () {
    // Not redundant: measured 2026-08-17, `job:Writer` matches nothing on Fight
    // Club, The Godfather or Parasite, while `dept:Writing` matches on all six
    // films sampled. Removing either leaves a real configuration unreachable.
    expect(PeopleMap::roles())->toContain('job:Writer');
    expect(PeopleMap::roles())->toContain('dept:Writing');
});

it('pins the measured job and department list sizes', function () {
    // Chosen from live TMDB measurement across six films; a silent trim would
    // leave a real configuration unreachable with every other test still green.
    expect(PeopleMap::JOBS)->toHaveCount(13);
    expect(PeopleMap::DEPARTMENTS)->toHaveCount(11);
});

it('reports emptiness', function () {
    expect(PeopleMap::fromArray([])->isEmpty())->toBeTrue();
    expect(PeopleMap::fromArray(['movieCast' => 'cast'])->isEmpty())->toBeFalse();
});

it('has an English translation entry for every role label PeopleMap and the optgroups advertise', function () {
    // PeopleMap and Credit are deliberately Craft-free, so
    // MappingOptionsBuilder::creditRoleOptions() translates each role label at
    // the settings-render boundary with a DYNAMIC
    // Craft::t('movie-importer', substr($role, ...)) key built straight off
    // JOBS/DEPARTMENTS. Craft's |t (and Craft::t()) falls back to the source
    // string on a miss, so a missing entry renders perfectly on an English site
    // and is permanently untranslatable everywhere else — this plugin ships to a
    // store where third parties write those locale files. Same failure mode,
    // same reasoning, as MovieDetailTest's "has an English translation entry for
    // every label mappablePaths() advertises".
    $messages = require __DIR__ . '/../../src/translations/en/movie-importer.php';

    $labels = [...PeopleMap::JOBS, ...PeopleMap::DEPARTMENTS, 'Cast', 'By job', 'By department'];

    $missing = array_values(array_filter(
        $labels,
        static fn(string $label): bool => !array_key_exists($label, $messages),
    ));

    expect($missing)->toBe([]);
});
