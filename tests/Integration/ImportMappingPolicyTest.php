<?php

use tinch\movieimporter\services\ImportMappingPolicy;
use tinch\movieimporter\tests\Integration\Support\Seeder;

beforeEach(function () {
    $this->policy = new ImportMappingPolicy();
    $this->genresSection = Craft::$app->getEntries()->getSectionById(Seeder::genresSectionId());
});

it('treats a plain text field as scalar-mappable but not image/genre', function () {
    $text = Seeder::field(Seeder::TEXT_FIELD);
    expect($this->policy->isScalarMappable($text))->toBeTrue();
    expect($this->policy->isImageMappable($text))->toBeFalse();
    expect($this->policy->isGenreMappable($text))->toBeFalse();
});

it('treats an Assets field as image-mappable but not scalar/genre', function () {
    $assets = Seeder::field(Seeder::ASSETS_FIELD);
    expect($this->policy->isImageMappable($assets))->toBeTrue();
    expect($this->policy->isScalarMappable($assets))->toBeFalse();
    expect($this->policy->isGenreMappable($assets))->toBeFalse();
});

it('treats an Entries field as genre-mappable but not scalar/image', function () {
    $entries = Seeder::field(Seeder::GENRES_FIELD);
    expect($this->policy->isGenreMappable($entries))->toBeTrue();
    expect($this->policy->isScalarMappable($entries))->toBeFalse();
    expect($this->policy->isImageMappable($entries))->toBeFalse();
});

it('allows relating when the field sources include the genres section', function () {
    expect($this->policy->canRelateToSection(Seeder::field(Seeder::GENRES_FIELD), $this->genresSection))->toBeTrue();
});

it('allows relating when the field is configured for all sources', function () {
    expect($this->policy->canRelateToSection(Seeder::field(Seeder::GENRES_FIELD_STAR), $this->genresSection))->toBeTrue();
});

it('rejects relating when the field sources exclude the genres section (the review false-positive)', function () {
    // GENRES_FIELD_OTHER points only at the movies section. The pre-fix policy
    // returned true here off a single-source field; it must return false.
    expect($this->policy->canRelateToSection(Seeder::field(Seeder::GENRES_FIELD_OTHER), $this->genresSection))->toBeFalse();
});

it('rejects canRelateToSection for a non-genre field outright', function () {
    expect($this->policy->canRelateToSection(Seeder::field(Seeder::TEXT_FIELD), $this->genresSection))->toBeFalse();
});

it('accepts an Entries field as a relation target', function () {
    $field = Seeder::field(Seeder::GENRES_FIELD);

    expect((new ImportMappingPolicy())->isEntriesRelation($field))->toBeTrue();
});

it('rejects an Assets field as a relation target', function () {
    $field = Seeder::field(Seeder::IMG_POSTER_FIELD);

    expect((new ImportMappingPolicy())->isEntriesRelation($field))->toBeFalse();
});

it('keeps isGenreMappable as an alias of isEntriesRelation', function () {
    $policy = new ImportMappingPolicy();

    foreach ([Seeder::GENRES_FIELD, Seeder::IMG_POSTER_FIELD, Seeder::TEXT_FIELD] as $handle) {
        $field = Seeder::field($handle);
        expect($policy->isGenreMappable($field))->toBe($policy->isEntriesRelation($field));
    }
});
