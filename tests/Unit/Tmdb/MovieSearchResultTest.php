<?php

use tinch\movieimporter\tmdb\dto\MovieSearchResult;

function searchFixture(): array
{
    return json_decode(file_get_contents(__DIR__ . '/../../fixtures/search-fight-club.json'), true);
}

it('maps a populated search result', function () {
    $result = MovieSearchResult::fromArray(searchFixture()['results'][0]);

    expect($result->tmdbId)->toBe(550);
    expect($result->title)->toBe('Fight Club');
    expect($result->releaseDate)->toBe('1999-10-15');
    expect($result->posterPath)->toBe('/pB8BM7pdSp6B6Ih7QZ4DrQ3PmJK.jpg');
});

it('normalises empty strings and nulls to null', function () {
    $result = MovieSearchResult::fromArray(searchFixture()['results'][1]);

    expect($result->releaseDate)->toBeNull();
    expect($result->posterPath)->toBeNull();
    expect($result->overview)->toBeNull();
});
