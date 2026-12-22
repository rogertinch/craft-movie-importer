<?php

use tinch\movieimporter\services\ImportMappingPolicy;
use tinch\movieimporter\tests\Integration\Support\Seeder;

beforeEach(function () {
    $this->policy = new ImportMappingPolicy();
    $this->genresSection = Craft::$app->getEntries()->getSectionById(Seeder::genresSectionId());
});

// The three axes are asserted together per field type, so each test pins both
// what its field IS eligible for and what it is not — which is what makes a
// policy method quietly widening to accept the wrong field type a failure.
it('treats a plain text field as scalar-mappable but not image/entries', function () {
    $text = Seeder::field(Seeder::TEXT_FIELD);
    expect($this->policy->isScalarMappable($text))->toBeTrue();
    expect($this->policy->isImageMappable($text))->toBeFalse();
    expect($this->policy->isEntriesRelation($text))->toBeFalse();
});

it('treats an Assets field as image-mappable but not scalar/entries', function () {
    $assets = Seeder::field(Seeder::ASSETS_FIELD);
    expect($this->policy->isImageMappable($assets))->toBeTrue();
    expect($this->policy->isScalarMappable($assets))->toBeFalse();
    expect($this->policy->isEntriesRelation($assets))->toBeFalse();
});

it('treats an Entries field as an entries relation but not scalar/image', function () {
    $entries = Seeder::field(Seeder::GENRES_FIELD);
    expect($this->policy->isEntriesRelation($entries))->toBeTrue();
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

it('excludes an Assets field restricted to other file kinds', function () {
    $field = clone Seeder::field(Seeder::ASSETS_FIELD);
    $field->restrictFiles = true;
    $field->allowedKinds = ['pdf'];
    expect($this->policy->isImageMappable($field))->toBeFalse();
    $field->allowedKinds[] = 'image';
    expect($this->policy->isImageMappable($field))->toBeTrue();
});
