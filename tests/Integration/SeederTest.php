<?php

use craft\fields\Assets;
use craft\fields\Entries;
use craft\fields\PlainText;
use tinch\movieimporter\tests\Integration\Support\Seeder;

it('creates the movies and genres sections', function () {
    expect(Seeder::moviesSectionId())->toBeGreaterThan(0);
    expect(Seeder::genresSectionId())->toBeGreaterThan(0);
    expect(Seeder::moviesSectionId())->not->toBe(Seeder::genresSectionId());
});

it('creates the mapped fields with the expected types', function () {
    expect(Seeder::field(Seeder::TEXT_FIELD))->toBeInstanceOf(PlainText::class);
    expect(Seeder::field(Seeder::ASSETS_FIELD))->toBeInstanceOf(Assets::class);
    expect(Seeder::field(Seeder::GENRES_FIELD))->toBeInstanceOf(Entries::class);
    expect(Seeder::field(Seeder::GENRES_FIELD_STAR))->toBeInstanceOf(Entries::class);
    expect(Seeder::field(Seeder::GENRES_FIELD_OTHER))->toBeInstanceOf(Entries::class);
});

it('is idempotent — a second run creates nothing new', function () {
    $id = Seeder::moviesSectionId();
    Seeder::run();
    expect(Seeder::moviesSectionId())->toBe($id);
});

it('scopes the genres field sources to the genres section, and _other excludes it', function () {
    $genreUid = Craft::$app->getEntries()->getSectionById(Seeder::genresSectionId())->uid;

    // GENRES_FIELD: explicitly the genres section. getInputSources() returns the
    // configured list for a specific-sources field.
    $sources = Seeder::field(Seeder::GENRES_FIELD)->getInputSources();
    expect(in_array("section:{$genreUid}", (array)$sources, true))->toBeTrue();

    // GENRES_FIELD_STAR: configured for "all sources". The raw setting is the
    // literal '*'; craft\fields\Entries::getInputSources() expands that to the
    // full source list (which therefore includes the genres section).
    $star = Seeder::field(Seeder::GENRES_FIELD_STAR);
    expect($star->sources)->toBe('*');
    expect(in_array("section:{$genreUid}", (array)$star->getInputSources(), true))->toBeTrue();

    // GENRES_FIELD_OTHER: the movies section only, so it excludes genres.
    $other = Seeder::field(Seeder::GENRES_FIELD_OTHER)->getInputSources();
    expect(in_array("section:{$genreUid}", (array)$other, true))->toBeFalse();
});

it('attaches every mapped field to the movies entry type layout', function () {
    $type = Craft::$app->getEntries()->getEntryTypeByHandle(Seeder::MOVIES_TYPE);
    $handles = array_map(fn($f) => $f->handle, $type->getFieldLayout()->getCustomFields());

    foreach ([Seeder::TEXT_FIELD, Seeder::ASSETS_FIELD, Seeder::GENRES_FIELD, Seeder::GENRES_FIELD_STAR, Seeder::GENRES_FIELD_OTHER] as $h) {
        expect($handles)->toContain($h);
    }
});
