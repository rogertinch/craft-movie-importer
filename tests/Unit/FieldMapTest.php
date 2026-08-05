<?php

use tinch\movieimporter\models\FieldMap;

it('round-trips through an array', function () {
    $input = ['movieTitle' => 'title', 'synopsis' => 'overview'];

    expect(FieldMap::fromArray($input)->toArray())->toBe($input);
});

it('resolves the tmdb path for a field handle', function () {
    $map = FieldMap::fromArray(['synopsis' => 'overview']);

    expect($map->pathFor('synopsis'))->toBe('overview');
    expect($map->pathFor('missing'))->toBeNull();
});

it('lists mapped field handles', function () {
    $map = FieldMap::fromArray(['movieTitle' => 'title', 'synopsis' => 'overview']);

    expect($map->handles())->toBe(['movieTitle', 'synopsis']);
});

it('drops entries with an empty path', function () {
    $map = FieldMap::fromArray(['movieTitle' => 'title', 'unused' => '']);

    expect($map->handles())->toBe(['movieTitle']);
});

it('rejects paths that are not mappable', function () {
    $map = FieldMap::fromArray(['poster' => 'poster_path']);

    expect($map->handles())->toBe([]);
});

it('reports emptiness', function () {
    expect(FieldMap::fromArray([])->isEmpty())->toBeTrue();
    expect(FieldMap::fromArray(['a' => 'title'])->isEmpty())->toBeFalse();
});
