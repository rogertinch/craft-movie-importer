<?php

use tinch\movieimporter\models\FieldMap;
use tinch\movieimporter\services\MappingService;
use tinch\movieimporter\tmdb\dto\MovieDetail;

function fightClub(): MovieDetail
{
    return MovieDetail::fromArray(
        json_decode(file_get_contents(__DIR__ . '/../fixtures/movie-550.json'), true),
    );
}

it('maps tmdb values onto craft field handles', function () {
    $map = FieldMap::fromArray([
        'movieTitle' => 'title',
        'synopsis' => 'overview',
        'runtimeMinutes' => 'runtime',
    ]);

    $resolved = (new MappingService())->resolveScalars(fightClub(), $map);

    expect($resolved['movieTitle'])->toBe('Fight Club');
    expect($resolved['runtimeMinutes'])->toBe(139);
    expect($resolved['synopsis'])->toStartWith('A ticking-time-bomb');
});

it('omits fields whose tmdb value is null', function () {
    $movie = MovieDetail::fromArray(['id' => 1, 'title' => 'Minimal']);
    $map = FieldMap::fromArray(['movieTitle' => 'title', 'tag' => 'tagline']);

    $resolved = (new MappingService())->resolveScalars($movie, $map);

    expect($resolved)->toHaveKey('movieTitle');
    expect($resolved)->not->toHaveKey('tag');
});

it('returns an empty array for an empty map', function () {
    expect((new MappingService())->resolveScalars(fightClub(), FieldMap::fromArray([])))
        ->toBe([]);
});

it('maps one tmdb value to several fields', function () {
    $map = FieldMap::fromArray(['a' => 'title', 'b' => 'title']);

    $resolved = (new MappingService())->resolveScalars(fightClub(), $map);

    expect($resolved['a'])->toBe('Fight Club');
    expect($resolved['b'])->toBe('Fight Club');
});

it('omits a zero budget rather than writing 0 over an editor’s figure', function () {
    // The counterpart to the zero vote_average case below: 0 is TMDB's "no
    // figure", not a real budget, so MovieDetail resolves it to null and this
    // service's existing null check does the omitting.
    $map = FieldMap::fromArray(['budgetField' => 'budget']);
    $service = new MappingService();

    $known = MovieDetail::fromArray(['id' => 1, 'title' => 'Has figures', 'budget' => 63000000]);
    expect($service->resolveScalars($known, $map)['budgetField'])->toBe(63000000);

    $unknown = MovieDetail::fromArray(['id' => 2, 'title' => 'No figures', 'budget' => 0]);
    expect($service->resolveScalars($unknown, $map))->not->toHaveKey('budgetField');
});

it('maps a zero vote_average rather than treating it as empty', function () {
    // vote_average of 0.0 is a real value for an unrated film. resolveScalars()
    // uses a strict `=== null` check specifically so a regression to
    // empty()/!$value (both of which treat 0.0 as "nothing") can't silently
    // start dropping this field.
    $movie = MovieDetail::fromArray(['id' => 1, 'title' => 'Unrated', 'vote_average' => 0]);
    $map = FieldMap::fromArray(['rating' => 'vote_average']);

    $resolved = (new MappingService())->resolveScalars($movie, $map);

    expect($resolved)->toHaveKey('rating');
    expect($resolved['rating'])->toBe(0.0);
});
