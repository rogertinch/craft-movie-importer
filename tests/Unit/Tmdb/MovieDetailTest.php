<?php

use tinch\movieimporter\tmdb\dto\MovieDetail;

function detailFixture(): array
{
    return json_decode(file_get_contents(__DIR__ . '/../../fixtures/movie-550.json'), true);
}

it('maps a full movie detail response', function () {
    $movie = MovieDetail::fromArray(detailFixture());

    expect($movie->tmdbId)->toBe(550);
    expect($movie->title)->toBe('Fight Club');
    expect($movie->runtime)->toBe(139);
    expect($movie->imdbId)->toBe('tt0137523');
    expect($movie->voteAverage)->toBe(8.438);
    expect($movie->genres)->toBe(['Drama', 'Thriller']);
});

it('resolves scalar values by dot path', function () {
    $movie = MovieDetail::fromArray(detailFixture());

    expect($movie->get('title'))->toBe('Fight Club');
    expect($movie->get('release_date'))->toBe('1999-10-15');
    expect($movie->get('runtime'))->toBe(139);
    expect($movie->get('vote_average'))->toBe(8.438);
});

it('returns null for an unknown path', function () {
    expect(MovieDetail::fromArray(detailFixture())->get('nope'))->toBeNull();
});

it('tolerates a response missing every optional key', function () {
    $movie = MovieDetail::fromArray(['id' => 1, 'title' => 'Minimal']);

    expect($movie->runtime)->toBeNull();
    expect($movie->genres)->toBe([]);
    expect($movie->get('tagline'))->toBeNull();
});

it('resolves every path mappablePaths() advertises, on a fully populated movie', function () {
    // mappablePaths() (the UI's offered list) and get()'s match arms (the
    // resolver) are two independently hardcoded lists. If a path is added to
    // one and not the other, the mapping UI silently writes null for it on
    // every import. This test is what keeps them honest.
    $movie = MovieDetail::fromArray(detailFixture());

    foreach (array_keys(MovieDetail::mappablePaths()) as $path) {
        expect($movie->get($path))->not->toBeNull();
    }
});
