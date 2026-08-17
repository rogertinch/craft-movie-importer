<?php

use tinch\movieimporter\tmdb\dto\MovieDetail;

/**
 * @param list<array> $cast
 * @param list<array> $crew
 */
function mdc_movie(array $cast, array $crew = []): MovieDetail
{
    return MovieDetail::fromArray([
        'id' => 550,
        'title' => 'Fight Club',
        'credits' => ['cast' => $cast, 'crew' => $crew],
    ]);
}

it('parses cast and crew into credits', function () {
    $m = mdc_movie(
        [['id' => 819, 'name' => 'Edward Norton', 'order' => 0]],
        [['id' => 7467, 'name' => 'David Fincher', 'job' => 'Director', 'department' => 'Directing']],
    );

    expect($m->credits)->toHaveCount(2);
    expect($m->credits[0]->isCast)->toBeTrue();
    expect($m->credits[1]->isCast)->toBeFalse();
});

it('has no credits when the payload omits them', function () {
    expect(MovieDetail::fromArray(['id' => 1, 'title' => 'X'])->credits)->toBe([]);
});

it('drops credits with no person id or no name', function () {
    $m = mdc_movie([
        ['id' => 0, 'name' => 'Nobody', 'order' => 0],
        ['id' => 5, 'name' => '', 'order' => 1],
        ['id' => 6, 'name' => 'Real Person', 'order' => 2],
    ]);

    expect($m->creditsForRole('cast', 10))->toHaveCount(1);
    expect($m->creditsForRole('cast', 10)[0]->personId)->toBe(6);
});

it('walks cast in payload order without re-sorting', function () {
    // Measured 2026-08-17: Fight Club's 76 cast carry order 0,1,2,… ascending
    // in payload sequence, so payload order IS billing order. Same finding as
    // logos in phase 6 — do not add a sort.
    $m = mdc_movie([
        ['id' => 819, 'name' => 'Edward Norton', 'order' => 0],
        ['id' => 287, 'name' => 'Brad Pitt', 'order' => 1],
        ['id' => 1283, 'name' => 'Helena Bonham Carter', 'order' => 2],
    ]);

    expect(array_map(fn($c) => $c->personId, $m->creditsForRole('cast', 10)))
        ->toBe([819, 287, 1283]);
});

it('applies the limit per role slot', function () {
    $m = mdc_movie([
        ['id' => 1, 'name' => 'A', 'order' => 0],
        ['id' => 2, 'name' => 'B', 'order' => 1],
        ['id' => 3, 'name' => 'C', 'order' => 2],
    ]);

    expect($m->creditsForRole('cast', 2))->toHaveCount(2);
    expect($m->creditsForRole('cast', 0))->toBe([]);
    expect($m->creditsForRole('cast', -1))->toBe([]);
});

it('deduplicates by person id BEFORE applying the limit', function () {
    // Measured 2026-08-17: the same person id appears up to twice within one
    // department (a Novel credit and a Screenplay credit for the same writer),
    // and 1–8 times across a film's whole crew. Deduping after the limit would
    // let a limit of 2 yield a single distinct person.
    $m = mdc_movie([], [
        ['id' => 7469, 'name' => 'Chuck Palahniuk', 'job' => 'Novel', 'department' => 'Writing'],
        ['id' => 7469, 'name' => 'Chuck Palahniuk', 'job' => 'Screenplay', 'department' => 'Writing'],
        ['id' => 7468, 'name' => 'Jim Uhls', 'job' => 'Screenplay', 'department' => 'Writing'],
    ]);

    $ids = array_map(fn($c) => $c->personId, $m->creditsForRole('dept:Writing', 2));

    expect($ids)->toBe([7469, 7468]);
});

it('does not deduplicate across role slots', function () {
    // A person who directed and acted legitimately relates to both fields.
    // Measured: 2–8 people per film appear in both cast and crew.
    $m = mdc_movie(
        [['id' => 1032, 'name' => 'Quentin Tarantino', 'order' => 3]],
        [['id' => 1032, 'name' => 'Quentin Tarantino', 'job' => 'Director', 'department' => 'Directing']],
    );

    expect($m->creditsForRole('cast', 10))->toHaveCount(1);
    expect($m->creditsForRole('job:Director', 10))->toHaveCount(1);
});

it('returns nothing for a role no credit matches', function () {
    $m = mdc_movie([], [
        ['id' => 1, 'name' => 'A', 'job' => 'Novel', 'department' => 'Writing'],
    ]);

    expect($m->creditsForRole('job:Writer', 10))->toBe([]);
    expect($m->creditsForRole('dept:Sound', 10))->toBe([]);
});
