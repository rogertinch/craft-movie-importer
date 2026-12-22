<?php

use craft\db\Query;
use craft\fields\Assets;
use craft\fields\Entries;
use craft\fields\PlainText;
use tinch\movieimporter\services\ImportMappingPolicy;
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

it('creates the uploads volume with a root folder', function () {
    $volumeId = Seeder::uploadsVolumeId();
    expect($volumeId)->toBeGreaterThan(0);

    $root = Craft::$app->getAssets()->getRootFolderByVolumeId($volumeId);
    expect($root)->not->toBeNull();
    // Not toBe('') — craft\helpers\Typecast normalizes '' to null for any
    // nullable-string Model property at hydration time, so a root folder's
    // path is always read back as null, never the literal empty string
    // (verified against the testsite's pre-existing volumes too).
    expect($root->path)->toBeEmpty();
});

it('persists the filesystem to the projectconfig table, not just in-memory state', function () {
    // getFilesystemByHandle() above would pass even if ensureUploadsVolume()
    // regressed to guarding on the volume alone (Seeder.php's own comment
    // documents that trap): craft\services\Fs reads getAllFilesystems() off
    // the in-memory project-config tree, and that tree is populated the
    // moment saveFilesystem() runs, independent of whether it was ever
    // written to the `projectconfig` DB table. The DB table is only reachable
    // in this console-bootstrap harness because Seeder calls
    // saveModifiedConfigData() explicitly — EVENT_AFTER_REQUEST never fires
    // here. Only a query against that table, not the service, can catch a
    // regression of the original cross-process bug: the filesystem existing
    // for the rest of this one process while being silently gone on the
    // next boot.
    expect((new Query())
        ->from(\craft\db\Table::PROJECTCONFIG)
        ->where(['path' => 'fs.mitest_uploads.type'])
        ->exists())->toBeTrue();
});

it('resolves the uploads path to an absolute directory', function () {
    $path = Seeder::uploadsPath();
    expect($path)->toStartWith('/');
    expect($path)->not->toEndWith('/');
});

it('points the three image fields at the uploads volume', function () {
    $rootFolderId = Craft::$app->getAssets()
        ->getRootFolderByVolumeId(Seeder::uploadsVolumeId())->id;

    foreach ([Seeder::IMG_POSTER_FIELD, Seeder::IMG_BACKDROP_FIELD, Seeder::IMG_LOGO_FIELD] as $handle) {
        $field = Seeder::field($handle);
        expect($field)->toBeInstanceOf(Assets::class);
        // The import calls exactly this to decide where the asset lands.
        expect($field->resolveDynamicPathToFolderId(null))->toBe($rootFolderId);
    }
});

it('leaves the legacy poster field without an upload location', function () {
    // Load-bearing for the warning test in ImageImportTest: this field is the
    // fixture for "no resolvable upload location". If it ever gains one, that
    // test starts passing for the wrong reason.
    expect(Seeder::field(Seeder::ASSETS_FIELD)->defaultUploadLocationSource)->toBeEmpty();
});

it('seeds a people section and entry type', function () {
    expect(Seeder::peopleSectionId())->toBeGreaterThan(0);
    expect(Seeder::peopleEntryTypeHandle())->toBe(Seeder::PEOPLE_TYPE);
});

it('seeds three entries fields on the movie type and a headshot field on the person type', function () {
    foreach ([Seeder::PEOPLE_CAST_FIELD, Seeder::PEOPLE_DIRECTOR_FIELD, Seeder::PEOPLE_WRITERS_FIELD] as $handle) {
        expect((new ImportMappingPolicy())->isEntriesRelation(Seeder::field($handle)))->toBeTrue();
    }

    expect((new ImportMappingPolicy())->isImageMappable(Seeder::field(Seeder::HEADSHOT_FIELD)))->toBeTrue();
});

it('scopes the three people fields\' sources to the people section, not genres', function () {
    // isEntriesRelation() only proves a field is AN Entries-relation field; it
    // says nothing about which section it can actually relate to. These three
    // were seeded by mirroring GENRES_FIELD's source block, so pointing them
    // back at the genres section by copy-paste would leave that test green
    // while Import{Cast,Director,Writers} relations silently fail to save.
    // canRelateToSection() is the policy the settings UI and ImportService
    // both consult for exactly this.
    $policy = new ImportMappingPolicy();
    $peopleSection = Craft::$app->getEntries()->getSectionById(Seeder::peopleSectionId());
    $genresSection = Craft::$app->getEntries()->getSectionById(Seeder::genresSectionId());

    foreach ([Seeder::PEOPLE_CAST_FIELD, Seeder::PEOPLE_DIRECTOR_FIELD, Seeder::PEOPLE_WRITERS_FIELD] as $handle) {
        $field = Seeder::field($handle);
        expect($policy->canRelateToSection($field, $peopleSection))->toBeTrue();
    }

    // The discriminating half: at least one of the three must NOT be able to
    // relate to the genres section. If a future edit re-pointed these fields
    // at '*' this assertion would be impossible to fail (canRelateToSection()
    // returns true for every section on a '*' field) — but Seeder.php seeds
    // them with an explicit ["section:{$peopleUid}"] list, so this is a real
    // negative check, not a tautology.
    expect(Seeder::field(Seeder::PEOPLE_CAST_FIELD)->sources)->not->toBe('*');
    expect($policy->canRelateToSection(Seeder::field(Seeder::PEOPLE_CAST_FIELD), $genresSection))->toBeFalse();
});
