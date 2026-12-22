<?php

use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Assets;
use craft\fields\Entries;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use tinch\movieimporter\models\ImageMap;
use tinch\movieimporter\models\Settings;
use tinch\movieimporter\services\MappingOptionsBuilder;
use tinch\movieimporter\tests\Integration\Support\Seeder;

/**
 * Every row a table carries, mappable and unmappable alike.
 *
 * tablesForEntryType() splits them so the template can put the unmappable set
 * behind a <details>; a test asserting "every custom field gets a row" has to
 * span both buckets or it would silently stop covering two thirds of them.
 *
 * @return list<array<string, mixed>>
 */
function mob_allRows(array $table): array
{
    return array_merge($table['rows'], $table['unmappableRows'] ?? []);
}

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
        foreach (mob_allRows($table) as $row) {
            $handles[] = $row['handle'];
        }
    }

    $expected = array_map(
        static fn($f) => $f->handle,
        $entryType->getFieldLayout()->getCustomFields(),
    );

    // tablesForEntryType() deliberately moves unmappable rows into a separate
    // disclosure bucket, so flattening both buckets cannot preserve their
    // original cross-bucket order. This assertion owns field coverage; the
    // per-tab tests below own presentation order.
    sort($handles);
    sort($expected);

    expect($handles)->toBe($expected);
});

// REQUIRED 1 of the final-review pass: CustomField::getField() is declared
// non-nullable (: FieldInterface) but is not total — it throws
// FieldNotFoundException when the layout's field UID no longer resolves to a
// real field (a field row deleted while the layout still names it, or a
// partial project-config sync). tablesForEntryType() used to do
// `$field = $element->getField(); if ($field !== null) { ... }` — dead code,
// since the null branch never happens; what actually happens is the
// exception propagating out and 500ing the settings screen. This mirrors
// FieldLayout::getCustomFields() (what the old four regions rendered from),
// which catches exactly FieldNotFoundException and skips the element.
it('skips a field-layout element whose field no longer resolves, instead of throwing', function () {
    // A FRESH EntryType + FieldLayout, deliberately NOT the shared instance
    // Seeder::movieEntryType() returns — that's memoized by Craft's own
    // Entries service (getEntryTypeByHandle() caches in-process), so mutating
    // ITS field layout here would corrupt the movie entry type for every
    // later test in the same run that fetches it afterward. Measured: doing
    // that the first time broke unrelated PeopleImportTest cases with a
    // "layoutElementUid cannot be null" SQL error, because the broken layout
    // element then leaked into a real import's changedfields tracking.
    $realFields = Seeder::movieEntryType()->getFieldLayout()->getCustomFields();

    $elements = [];
    foreach ($realFields as $f) {
        $elements[] = ['type' => CustomField::class, 'fieldUid' => $f->uid];
    }
    // A syntactically valid UID that resolves to nothing — CustomField::getField()
    // throws FieldNotFoundException for this, not InvalidConfigException (that's
    // reserved for no UID being set at all, which config-array hydration always
    // sets).
    $elements[] = ['type' => CustomField::class, 'fieldUid' => StringHelper::UUID()];

    $layout = new FieldLayout(['type' => Entry::class]);
    $layout->setTabs([['name' => 'Content', 'elements' => $elements]]);

    $entryType = new EntryType();
    $entryType->name = 'MOB Broken Layout';
    $entryType->handle = 'mobBrokenLayout';
    $entryType->setFieldLayout($layout);

    $tables = (new MappingOptionsBuilder())->tablesForEntryType($entryType, new Settings());

    $handles = [];
    foreach (array_slice($tables, 1) as $table) {
        foreach (mob_allRows($table) as $row) {
            $handles[] = $row['handle'];
        }
    }

    // Every REAL field still gets a row; the broken element contributes none —
    // not a row with a null/empty handle, not an exception.
    $expected = array_map(static fn($f) => $f->handle, $realFields);

    sort($handles);
    sort($expected);

    expect($handles)->toBe($expected);
});

it('carries a reason and no options on an unmappable row', function () {
    $entryType = Seeder::movieEntryType();
    $tables = (new MappingOptionsBuilder())->tablesForEntryType($entryType, new Settings());

    $unmappable = null;
    foreach (array_slice($tables, 1) as $table) {
        foreach (mob_allRows($table) as $row) {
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
        foreach (mob_allRows($table) as $row) {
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
        foreach (mob_allRows($table) as $row) {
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
    $settings->peopleEntryTypeHandle = Seeder::peopleEntryTypeHandle();
    // mitest_genres is scoped to the genre section, so it cannot relate people.
    $settings->relationMap = ['mitest_genres' => 'cast'];

    $tables = (new MappingOptionsBuilder())->tablesForEntryType(Seeder::movieEntryType(), $settings);

    $warning = null;
    foreach (array_slice($tables, 1) as $table) {
        foreach (mob_allRows($table) as $row) {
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
        foreach (mob_allRows($table) as $row) {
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
        foreach (mob_allRows($table) as $row) {
            if ($row['handle'] === 'mitest_genres') {
                $warning = $row['warning'];
            }
        }
    }

    expect($warning)->toContain('cast');
});

// ---------------------------------------------------------------------------
// Multi-tab coverage
// ---------------------------------------------------------------------------
//
// Every other seeded entry type has exactly one field-layout tab, so "one
// table per tab" was only ever exercised in its one-tab form — including by
// the tab test above, which loops over whatever tabs the seeded type happens
// to have and therefore passed on a single tab without asserting anything
// about the multi-table case. Seeder::TWO_TAB_TYPE exists to close that.

it('emits one table per tab, in layout order, for a two-tab entry type', function () {
    $tables = (new MappingOptionsBuilder())->tablesForEntryType(Seeder::twoTabEntryType(), new Settings());

    // Native attribute table first, then one per tab.
    expect($tables)->toHaveCount(3);
    expect($tables[0]['heading'])->toBeNull();
    expect($tables[1]['heading'])->toBe('Details');
    expect($tables[2]['heading'])->toBe('Media');
});

it('keeps each tab’s fields in its own table', function () {
    $tables = (new MappingOptionsBuilder())->tablesForEntryType(Seeder::twoTabEntryType(), new Settings());

    $handlesIn = static fn(array $t): array => array_map(
        static fn(array $r): string => $r['handle'],
        mob_allRows($t),
    );

    expect($handlesIn($tables[1]))->toBe([Seeder::TEXT_FIELD]);
    expect($handlesIn($tables[2]))->toEqualCanonicalizing([Seeder::IMG_POSTER_FIELD, Seeder::UNMAPPABLE_FIELD]);
});

it('splits unmappable rows per tab, not globally', function () {
    // The unmappable field sits on the SECOND tab, so tab one must carry none
    // and tab two exactly one. A global split would put it in the wrong table.
    $tables = (new MappingOptionsBuilder())->tablesForEntryType(Seeder::twoTabEntryType(), new Settings());

    expect($tables[1]['unmappableRows'])->toBe([]);
    expect($tables[2]['unmappableRows'])->toHaveCount(1);
    expect($tables[2]['unmappableRows'][0]['handle'])->toBe(Seeder::UNMAPPABLE_FIELD);
});

it('keeps scalar choices separate by field capability in the same builder', function () {
    $builder = new MappingOptionsBuilder();
    $options = fn($field) => mob_values($builder->optionsForField($field));
    expect($options(new PlainText()))->toContain('title', 'id', 'release_date', 'vote_average')
        ->and($options(new craft\fields\Number()))->toContain('runtime', 'vote_average', 'id')->not->toContain('title')
        ->and($options(new craft\fields\Date()))->toBe(['', 'release_date'])
        ->and($options(new craft\fields\Date(['showDate' => false, 'showTime' => true])))->toBe([]);
    foreach ([new class extends PlainText {}, new craft\fields\Table(), new craft\fields\Lightswitch(), new craft\fields\Dropdown()] as $field) {
        expect($options($field))->toBe([]);
    }
});

it('uses each layout alias for repeated Plain Text fields', function () {
    $layout = new FieldLayout(['type' => Entry::class]);
    $layout->setTabs([['name' => 'Content', 'elements' => array_map(fn($alias) => [
        'type' => CustomField::class, 'fieldUid' => Seeder::field(Seeder::TEXT_FIELD)->uid, 'handle' => $alias,
    ], ['firstLine', 'secondLine'])]]);
    $type = new EntryType();
    $type->setFieldLayout($layout);
    $tables = (new MappingOptionsBuilder())->tablesForEntryType($type, new Settings());
    expect(array_column($tables[1]['rows'], 'handle'))->toBe(['firstLine', 'secondLine']);
});
