<?php

use tinch\movieimporter\models\ImageMap;

it('round-trips valid handle => type entries', function () {
    $input = ['moviePoster' => 'poster', 'movieBackdrop' => 'backdrop'];

    expect(ImageMap::fromArray($input)->toArray())->toBe($input);
});

it('drops entries with an unknown image type', function () {
    $map = ImageMap::fromArray(['moviePoster' => 'poster', 'stale' => 'logo']);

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
    expect(ImageMap::types())->toBe(['poster', 'backdrop']);
});

it('reports emptiness', function () {
    expect(ImageMap::fromArray([])->isEmpty())->toBeTrue();
    expect(ImageMap::fromArray(['moviePoster' => 'poster'])->isEmpty())->toBeFalse();
});
