<?php

use craft\fields\Assets;
use craft\fields\Entries;
use craft\fields\Matrix;
use craft\fields\PlainText;
use tinch\movieimporter\models\ImageMap;
use tinch\movieimporter\models\Settings;
use tinch\movieimporter\services\MappingOptionsBuilder;

/** Flattens a Craft options array to just its selectable values. */
function mob_values(array $options): array
{
    return array_values(array_map(
        static fn(array $o): string => $o['value'],
        array_filter($options, static fn(array $o): bool => !isset($o['optgroup'])),
    ));
}

/** Flattens a Craft options array to just its optgroup labels, in order. */
function mob_groups(array $options): array
{
    return array_values(array_map(
        static fn(array $o): string => $o['optgroup'],
        array_filter($options, static fn(array $o): bool => isset($o['optgroup'])),
    ));
}

it('offers TMDB scalar paths for a scalar-mappable field', function () {
    $values = mob_values((new MappingOptionsBuilder())->optionsForField(new PlainText()));

    expect($values[0])->toBe('');           // the leading blank
    expect($values)->toContain('overview');
    expect($values)->toContain('release_date');
    expect($values)->not->toContain(ImageMap::TYPE_POSTER);
    expect($values)->not->toContain(Settings::ROLE_GENRE);
});

it('offers only image types for an Assets field', function () {
    $values = mob_values((new MappingOptionsBuilder())->optionsForField(new Assets()));

    expect($values)->toBe(['', ImageMap::TYPE_POSTER, ImageMap::TYPE_BACKDROP, ImageMap::TYPE_LOGO]);
});

it('offers genres and credit roles for an Entries field', function () {
    $options = (new MappingOptionsBuilder())->optionsForField(new Entries());
    $values = mob_values($options);

    expect($values)->toContain(Settings::ROLE_GENRE);
    expect($values)->toContain('cast');
    expect($values)->toContain('job:Director');
    expect($values)->toContain('dept:Writing');
    expect($values)->not->toContain('overview');
});

it('groups the relation vocabulary as Genres, Cast, By job, By department', function () {
    $groups = mob_groups((new MappingOptionsBuilder())->optionsForField(new Entries()));

    expect($groups)->toBe(['Genres', 'Cast', 'By job', 'By department']);
});

it('offers nothing for a field type that can receive no TMDB value', function () {
    expect((new MappingOptionsBuilder())->optionsForField(new Matrix()))->toBe([]);
});

it('names the field type in the unmappable reason', function () {
    $reason = (new MappingOptionsBuilder())->unmappableReason(new Matrix());

    expect($reason)->toContain(Matrix::displayName());
});

// --- mapKeyForField: the mapping this class exists to own -------------------
//
// This is a MAPPING, so it gets one probe per pairwise swap of its columns,
// not a sample. See Step 6.

it('routes a scalar field to movieMap', function () {
    expect((new MappingOptionsBuilder())->mapKeyForField(new PlainText()))
        ->toBe(MappingOptionsBuilder::MAP_MOVIE);
});

it('routes an Assets field to imageMap', function () {
    expect((new MappingOptionsBuilder())->mapKeyForField(new Assets()))
        ->toBe(MappingOptionsBuilder::MAP_IMAGE);
});

it('routes an Entries field to relationMap', function () {
    expect((new MappingOptionsBuilder())->mapKeyForField(new Entries()))
        ->toBe(MappingOptionsBuilder::MAP_RELATION);
});

it('routes an unmappable field nowhere', function () {
    expect((new MappingOptionsBuilder())->mapKeyForField(new Matrix()))->toBeNull();
});
