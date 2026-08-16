<?php

use tinch\movieimporter\tmdb\dto\MovieDetail;
use tinch\movieimporter\tmdb\dto\Genre;
use tinch\movieimporter\tmdb\dto\Logo;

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
    expect($movie->genres)->toHaveCount(2)
        ->and($movie->genres[0])->toBeInstanceOf(Genre::class)
        ->and($movie->genres[0]->id)->toBe(18)
        ->and($movie->genres[0]->name)->toBe('Drama')
        ->and($movie->genres[1]->id)->toBe(53)
        ->and($movie->genres[1]->name)->toBe('Thriller');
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

it('maps the extended scalar fields', function () {
    $movie = MovieDetail::fromArray(detailFixture());

    expect($movie->budget)->toBe(63000000);
    expect($movie->revenue)->toBe(100853753);
    expect($movie->voteCount)->toBe(30084);
    expect($movie->status)->toBe('Released');
    expect($movie->homepage)->toBe('http://www.foxmovies.com/movies/fight-club');
    expect($movie->originalLanguage)->toBe('en');
});

it('treats a zero budget or revenue as absent', function () {
    // TMDB returns 0, not null, when it holds no figure — which is common.
    // Resolving to null lets MappingService omit the field, so an import can't
    // write a literal "0" over a figure an editor entered by hand.
    $movie = MovieDetail::fromArray([
        'id' => 1,
        'title' => 'No figures',
        'budget' => 0,
        'revenue' => 0,
    ]);

    expect($movie->budget)->toBeNull();
    expect($movie->revenue)->toBeNull();
    expect($movie->get('budget'))->toBeNull();
    expect($movie->get('revenue'))->toBeNull();
});

it('keeps a zero vote_count, which is a truthful value', function () {
    // Unlike budget/revenue, "0 votes" is a fact rather than a missing figure,
    // so it is mapped. Same reasoning as the zero vote_average case in
    // MappingServiceTest.
    $movie = MovieDetail::fromArray(['id' => 1, 'title' => 'Unvoted', 'vote_count' => 0]);

    expect($movie->voteCount)->toBe(0);
    expect($movie->get('vote_count'))->toBe(0);
});

it('has an English translation entry for every label mappablePaths() advertises', function () {
    // MovieDetail is deliberately Craft-free, so its labels can't call Craft::t()
    // themselves — settings.twig translates them at the template boundary. Craft's
    // |t falls back to the source string, so a missing entry is invisible on an
    // English site and untranslatable everywhere else. Same failure mode, and same
    // reasoning, as the SearchAsset::translations() guard.
    $messages = require __DIR__ . '/../../../src/translations/en/movie-importer.php';

    $missing = array_values(array_filter(
        MovieDetail::mappablePaths(),
        static fn(string $label): bool => !array_key_exists($label, $messages),
    ));

    expect($missing)->toBe([]);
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

it('parses images.logos, dropping entries with no usable file path', function () {
    $movie = MovieDetail::fromArray([
        'id' => 1,
        'title' => 'Logos',
        'images' => ['logos' => [
            ['file_path' => '/a.png', 'iso_639_1' => 'en', 'vote_average' => 6.7],
            ['file_path' => '', 'iso_639_1' => 'fr'],
            ['iso_639_1' => 'de'],
            'not-an-array',
        ]],
    ]);

    expect($movie->logos)->toHaveCount(1)
        ->and($movie->logos[0])->toBeInstanceOf(Logo::class)
        ->and($movie->logos[0]->filePath)->toBe('/a.png')
        ->and($movie->logos[0]->language)->toBe('en');
});

it('preserves TMDB payload order, which is already sorted by rating', function () {
    $movie = MovieDetail::fromArray([
        'id' => 1,
        'title' => 'Ordered',
        'images' => ['logos' => [
            ['file_path' => '/first.png', 'vote_average' => 6.7],
            ['file_path' => '/second.png', 'vote_average' => 9.9],
        ]],
    ]);

    expect(array_map(fn(Logo $l): string => $l->filePath, $movie->logos))
        ->toBe(['/first.png', '/second.png']);
});

it('has no logos when the response carries no images or logos key', function () {
    expect(MovieDetail::fromArray(['id' => 1, 'title' => 'Minimal'])->logos)->toBe([]);
    expect(MovieDetail::fromArray(['id' => 1, 'title' => 'M', 'images' => []])->logos)->toBe([]);
});

function logoMovie(array $logos): MovieDetail
{
    return MovieDetail::fromArray([
        'id' => 1,
        'title' => 'Logos',
        'images' => ['logos' => $logos],
    ]);
}

it('prefers a logo in the site language over a higher-rated English one', function () {
    $movie = logoMovie([
        ['file_path' => '/en.png', 'iso_639_1' => 'en', 'vote_average' => 9.0],
        ['file_path' => '/de.png', 'iso_639_1' => 'de', 'vote_average' => 1.0],
    ]);

    expect($movie->logoPath('de'))->toBe('/de.png');
});

it('matches a regional site language against a bare TMDB code', function () {
    // Craft site languages are locales ('de-DE'); TMDB emits bare codes ('de').
    $movie = logoMovie([
        ['file_path' => '/en.png', 'iso_639_1' => 'en'],
        ['file_path' => '/de.png', 'iso_639_1' => 'de'],
    ]);

    expect($movie->logoPath('de-DE'))->toBe('/de.png');
});

it('matches case-insensitively on both sides of the comparison', function () {
    $movie = logoMovie([
        ['file_path' => '/en.png', 'iso_639_1' => 'en'],
        ['file_path' => '/de.png', 'iso_639_1' => 'DE'],
    ]);

    expect($movie->logoPath('De-de'))->toBe('/de.png');
});

it('falls back to English when the site language has no logo', function () {
    $movie = logoMovie([
        ['file_path' => '/pt.png', 'iso_639_1' => 'pt'],
        ['file_path' => '/en.png', 'iso_639_1' => 'en'],
    ]);

    expect($movie->logoPath('ja-JP'))->toBe('/en.png');
});

it('falls back to the first logo of any language when neither is present', function () {
    $movie = logoMovie([
        ['file_path' => '/pt.png', 'iso_639_1' => 'pt'],
        ['file_path' => '/zh.png', 'iso_639_1' => 'zh'],
    ]);

    expect($movie->logoPath('ja-JP'))->toBe('/pt.png');
});

it('returns a language-neutral logo when those are the only candidates', function () {
    // Measured 2026-08-16: "Eddie Izzard: Glorious" has exactly two logos and
    // both carry an empty iso_639_1. Excluding null-language logos from the
    // final fallback would import nothing for that film.
    $movie = logoMovie([
        ['file_path' => '/neutral.png', 'iso_639_1' => ''],
        ['file_path' => '/neutral-2.png'],
    ]);

    expect($movie->logoPath('en-US'))->toBe('/neutral.png');
});

it('never matches a language-neutral logo as if it were the requested language', function () {
    $movie = logoMovie([
        ['file_path' => '/neutral.png', 'iso_639_1' => ''],
        ['file_path' => '/de.png', 'iso_639_1' => 'de'],
    ]);

    expect($movie->logoPath('de'))->toBe('/de.png');
});

it('returns the first match in payload order, not the highest rated', function () {
    // TMDB pre-sorts by vote_average descending, so payload order IS the
    // ranking. Re-sorting here would discard it; this pins that we do not.
    $movie = logoMovie([
        ['file_path' => '/first-en.png', 'iso_639_1' => 'en', 'vote_average' => 2.0],
        ['file_path' => '/second-en.png', 'iso_639_1' => 'en', 'vote_average' => 9.0],
    ]);

    expect($movie->logoPath('en'))->toBe('/first-en.png');
});

it('prefers English when the site language is null', function () {
    $movie = logoMovie([
        ['file_path' => '/pt.png', 'iso_639_1' => 'pt'],
        ['file_path' => '/en.png', 'iso_639_1' => 'en'],
    ]);

    expect($movie->logoPath(null))->toBe('/en.png');
});

it('returns null when the movie has no logos', function () {
    expect(logoMovie([])->logoPath('en-US'))->toBeNull();
    expect(MovieDetail::fromArray(['id' => 1, 'title' => 'M'])->logoPath('en-US'))->toBeNull();
});
