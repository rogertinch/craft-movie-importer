<?php

use tinch\movieimporter\tmdb\dto\Genre;

it('builds from a TMDB genre array', function () {
    $genre = Genre::fromArray(['id' => 28, 'name' => 'Action']);
    expect($genre->id)->toBe(28)->and($genre->name)->toBe('Action');
});

it('coerces types and tolerates a missing name', function () {
    $genre = Genre::fromArray(['id' => '35']);
    expect($genre->id)->toBe(35)->and($genre->name)->toBe('');
});
