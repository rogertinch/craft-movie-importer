<?php

use craft\fields\Assets;
use craft\fields\Entries;
use craft\fields\Matrix;
use craft\fields\PlainText;
use tinch\movieimporter\models\ImageMap;
use tinch\movieimporter\models\Settings;
use tinch\movieimporter\services\MappingOptionsBuilder;
use tinch\movieimporter\tests\Integration\Support\Seeder;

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

// --- tablesForEntryType(): the whole mapping screen as data -----------------

it('puts a locked native Title row in the first table', function () {
    $entryType = Seeder::movieEntryType();
    $tables = (new MappingOptionsBuilder())->tablesForEntryType($entryType, new Settings());

    $first = $tables[0]['rows'][0];

    expect($first['name'])->toBe('Title');
    expect($first['locked'])->toBeTrue();
    expect($first['mapKey'])->toBeNull();
    expect($first['lockedLabel'])->not->toBeNull();
});

it('emits one table per field-layout tab, after the native table', function () {
    $entryType = Seeder::movieEntryType();
    $tables = (new MappingOptionsBuilder())->tablesForEntryType($entryType, new Settings());
    $tabNames = array_map(
        static fn($tab) => $tab->name,
        $entryType->getFieldLayout()->getTabs(),
    );

    expect(count($tables))->toBe(count($tabNames) + 1);
    expect(array_column(array_slice($tables, 1), 'heading'))->toBe($tabNames);
});

it('emits a row for every custom field, including unmappable ones', function () {
    $entryType = Seeder::movieEntryType();
    $tables = (new MappingOptionsBuilder())->tablesForEntryType($entryType, new Settings());

    $handles = [];
    foreach (array_slice($tables, 1) as $table) {
        foreach ($table['rows'] as $row) {
            $handles[] = $row['handle'];
        }
    }

    $expected = array_map(
        static fn($f) => $f->handle,
        $entryType->getFieldLayout()->getCustomFields(),
    );

    expect($handles)->toBe($expected);
});

it('carries a reason and no options on an unmappable row', function () {
    $entryType = Seeder::movieEntryType();
    $tables = (new MappingOptionsBuilder())->tablesForEntryType($entryType, new Settings());

    $unmappable = null;
    foreach (array_slice($tables, 1) as $table) {
        foreach ($table['rows'] as $row) {
            if ($row['mapKey'] === null && !$row['locked']) {
                $unmappable = $row;
                break 2;
            }
        }
    }

    expect($unmappable)->not->toBeNull('the seeded movie entry type needs at least one unmappable field');
    expect($unmappable['options'])->toBe([]);
    expect($unmappable['reason'])->toContain('can’t receive TMDB values');
});

it('carries the currently saved value on a mapped row', function () {
    // The brief named a 'mitest_overview' field that does not exist in the
    // seeded schema (verified: absent from Seeder.php). mitest_tagline
    // (Seeder::TEXT_FIELD) is the real scalar-mappable field on the seeded
    // movie entry type, so it stands in here.
    $settings = new Settings();
    $settings->movieMap = [Seeder::TEXT_FIELD => 'overview'];

    $tables = (new MappingOptionsBuilder())->tablesForEntryType(Seeder::movieEntryType(), $settings);

    $value = null;
    foreach (array_slice($tables, 1) as $table) {
        foreach ($table['rows'] as $row) {
            if ($row['handle'] === Seeder::TEXT_FIELD) {
                $value = $row['value'];
            }
        }
    }

    expect($value)->toBe('overview');
});

it('reads a relation row’s value through the legacy fold', function () {
    $settings = new Settings();
    $settings->genreFieldHandle = 'mitest_genres';

    $tables = (new MappingOptionsBuilder())->tablesForEntryType(Seeder::movieEntryType(), $settings);

    $value = null;
    foreach (array_slice($tables, 1) as $table) {
        foreach ($table['rows'] as $row) {
            if ($row['handle'] === 'mitest_genres') {
                $value = $row['value'];
            }
        }
    }

    expect($value)->toBe(Settings::ROLE_GENRE);
});

// --- Row-level warnings (Task 5) --------------------------------------------

it('warns on the Title row when the entry type stores no title', function () {
    $entryType = Seeder::titlelessEntryType();
    $tables = (new MappingOptionsBuilder())->tablesForEntryType($entryType, new Settings());

    expect($tables[0]['rows'][0]['warning'])->toContain('no title');
});

it('does not warn on the Title row when the entry type stores a title', function () {
    $tables = (new MappingOptionsBuilder())->tablesForEntryType(Seeder::movieEntryType(), new Settings());

    expect($tables[0]['rows'][0]['warning'])->toBeNull();
});

it('warns on a relation row whose field cannot relate to the people section', function () {
    $settings = new Settings();
    $settings->peopleSectionId = Seeder::peopleSectionId();
    // mitest_genres is scoped to the genre section, so it cannot relate people.
    $settings->relationMap = ['mitest_genres' => 'cast'];

    $tables = (new MappingOptionsBuilder())->tablesForEntryType(Seeder::movieEntryType(), $settings);

    $warning = null;
    foreach (array_slice($tables, 1) as $table) {
        foreach ($table['rows'] as $row) {
            if ($row['handle'] === 'mitest_genres') {
                $warning = $row['warning'];
            }
        }
    }

    expect($warning)->toContain('won’t be saved');
});

it('does not warn on an unmapped relation row, whatever its sources', function () {
    // The phase-7 defect: the warning loop checked the field but never the
    // role, so a field left on "—" — which can never receive anybody —
    // produced a warning anyway.
    $settings = new Settings();
    $settings->peopleSectionId = Seeder::peopleSectionId();
    $settings->relationMap = [];

    $tables = (new MappingOptionsBuilder())->tablesForEntryType(Seeder::movieEntryType(), $settings);

    foreach (array_slice($tables, 1) as $table) {
        foreach ($table['rows'] as $row) {
            expect($row['warning'])->toBeNull();
        }
    }
});

it('warns on the row that won a genre/people collision, naming the dropped role', function () {
    $settings = new Settings();
    $settings->genreFieldHandle = 'mitest_genres';
    $settings->peopleMap = ['mitest_genres' => 'cast'];

    $tables = (new MappingOptionsBuilder())->tablesForEntryType(Seeder::movieEntryType(), $settings);

    $warning = null;
    foreach (array_slice($tables, 1) as $table) {
        foreach ($table['rows'] as $row) {
            if ($row['handle'] === 'mitest_genres') {
                $warning = $row['warning'];
            }
        }
    }

    expect($warning)->toContain('cast');
});
