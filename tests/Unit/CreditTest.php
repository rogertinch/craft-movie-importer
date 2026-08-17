<?php

use tinch\movieimporter\tmdb\dto\Credit;

it('parses a cast credit', function () {
    $c = Credit::cast([
        'id' => 819,
        'name' => 'Edward Norton',
        'profile_path' => '/5XBzD5WuTyVQZeS4VI25z2moMeY.jpg',
        'order' => 0,
        'character' => 'The Narrator',
    ]);

    expect($c->personId)->toBe(819);
    expect($c->name)->toBe('Edward Norton');
    expect($c->profilePath)->toBe('/5XBzD5WuTyVQZeS4VI25z2moMeY.jpg');
    expect($c->order)->toBe(0);
    expect($c->isCast)->toBeTrue();
    expect($c->job)->toBeNull();
    expect($c->department)->toBeNull();
});

it('parses a crew credit', function () {
    $c = Credit::crew([
        'id' => 7467,
        'name' => 'David Fincher',
        'profile_path' => '/tpEczFclQZeKAiCeKZZ0adRvtfz.jpg',
        'job' => 'Director',
        'department' => 'Directing',
    ]);

    expect($c->personId)->toBe(7467);
    expect($c->job)->toBe('Director');
    expect($c->department)->toBe('Directing');
    expect($c->isCast)->toBeFalse();
    expect($c->order)->toBeNull();
});

it('nullifies a blank profile path', function () {
    expect(Credit::cast(['id' => 1, 'name' => 'A', 'profile_path' => ''])->profilePath)->toBeNull();
    expect(Credit::crew(['id' => 1, 'name' => 'A'])->profilePath)->toBeNull();
});

it('matches the cast role only for cast credits', function () {
    expect(Credit::cast(['id' => 1, 'name' => 'A'])->matchesRole('cast'))->toBeTrue();
    expect(Credit::crew(['id' => 1, 'name' => 'A', 'job' => 'Director', 'department' => 'Directing'])
        ->matchesRole('cast'))->toBeFalse();
});

it('matches a job role exactly', function () {
    $c = Credit::crew(['id' => 1, 'name' => 'A', 'job' => 'Director', 'department' => 'Directing']);

    expect($c->matchesRole('job:Director'))->toBeTrue();
    expect($c->matchesRole('job:First Assistant Director'))->toBeFalse();
    expect($c->matchesRole('job:director'))->toBeFalse();
});

it('matches a department role', function () {
    $c = Credit::crew(['id' => 1, 'name' => 'A', 'job' => 'Novel', 'department' => 'Writing']);

    // Measured 2026-08-17: Fight Club's Writing department is {Novel, Screenplay}
    // and contains no 'Writer' job at all, so a job-only mapping finds nothing
    // while the department mapping finds both writers.
    expect($c->matchesRole('dept:Writing'))->toBeTrue();
    expect($c->matchesRole('job:Writer'))->toBeFalse();
    expect($c->matchesRole('dept:Directing'))->toBeFalse();
});

it('never matches a cast credit against a job or department role', function () {
    $c = Credit::cast(['id' => 1, 'name' => 'A', 'order' => 0]);

    expect($c->matchesRole('job:Director'))->toBeFalse();
    expect($c->matchesRole('dept:Directing'))->toBeFalse();
});

it('rejects an unknown or malformed role', function () {
    $c = Credit::crew(['id' => 1, 'name' => 'A', 'job' => 'Director', 'department' => 'Directing']);

    expect($c->matchesRole('Director'))->toBeFalse();
    expect($c->matchesRole('job:'))->toBeFalse();
    expect($c->matchesRole(''))->toBeFalse();
});
