<?php

use tinch\movieimporter\models\ImageMap;

it('round-trips valid handle => type entries', function () {
    $input = ['moviePoster' => 'poster', 'movieBackdrop' => 'backdrop'];

    expect(ImageMap::fromArray($input)->toArray())->toBe($input);
});

it('drops entries with an unknown image type', function () {
    // 'still' is a real TMDB image group but not one this plugin maps, so it
    // stays a genuine unknown. ('logo' used to sit here, before it became a
    // supported type.)
    $map = ImageMap::fromArray(['moviePoster' => 'poster', 'stale' => 'still']);

    expect($map->toArray())->toBe(['moviePoster' => 'poster']);
});

it('drops entries with an empty handle or blank type', function () {
    $map = ImageMap::fromArray(['' => 'poster', 'movieBackdrop' => '', 'moviePoster' => 'poster']);

    expect($map->toArray())->toBe(['moviePoster' => 'poster']);
});

it('trims surrounding whitespace before validating the type', function () {
    $map = ImageMap::fromArray(['moviePoster' => ' poster ']);

    expect($map->toArray())->toBe(['moviePoster' => 'poster']);
});

it('exposes the valid image types', function () {
    expect(ImageMap::types())->toBe(['poster', 'backdrop', 'logo']);
});

it('round-trips a logo mapping', function () {
    $input = ['movieLogo' => 'logo'];

    expect(ImageMap::fromArray($input)->toArray())->toBe($input);
});

it('reports emptiness', function () {
    expect(ImageMap::fromArray([])->isEmpty())->toBeTrue();
    expect(ImageMap::fromArray(['moviePoster' => 'poster'])->isEmpty())->toBeFalse();
});
