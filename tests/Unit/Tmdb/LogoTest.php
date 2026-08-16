<?php

use tinch\movieimporter\tmdb\dto\Logo;

it('builds from a TMDB logo array', function () {
    $logo = Logo::fromArray([
        'file_path' => '/7Uqhv24pGJs4Ns31NoOPWFJGWNG.png',
        'iso_639_1' => 'en',
        'vote_average' => 6.722,
    ]);

    expect($logo->filePath)->toBe('/7Uqhv24pGJs4Ns31NoOPWFJGWNG.png')
        ->and($logo->language)->toBe('en')
        ->and($logo->voteAverage)->toBe(6.722);
});

it('nullifies a blank language, which TMDB uses for language-neutral logos', function () {
    // Measured 2026-08-16: "Eddie Izzard: Glorious" has exactly two logos and
    // both carry an empty iso_639_1. They have to survive as candidates, so a
    // blank must become null rather than an empty string that matches nothing.
    expect(Logo::fromArray(['file_path' => '/a.png', 'iso_639_1' => ''])->language)->toBeNull();
    expect(Logo::fromArray(['file_path' => '/a.png'])->language)->toBeNull();
});

it('coerces types and tolerates a missing vote average', function () {
    $logo = Logo::fromArray(['file_path' => '/a.png', 'vote_average' => '5']);

    expect($logo->voteAverage)->toBe(5.0);
    expect(Logo::fromArray(['file_path' => '/a.png'])->voteAverage)->toBe(0.0);
});
