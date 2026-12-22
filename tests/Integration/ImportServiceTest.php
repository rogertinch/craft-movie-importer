<?php

use craft\elements\Entry;
use tinch\movieimporter\models\ImportResult;
use tinch\movieimporter\models\Settings;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\services\ImportService;
use tinch\movieimporter\tests\Integration\Support\FakeImages;
use tinch\movieimporter\tests\Integration\Support\FakeTmdb;
use tinch\movieimporter\tests\Integration\Support\Seeder;
use tinch\movieimporter\tests\Integration\Support\SettingsReset;

// Keep the requested ID and fixture identity in the reserved test range.
const IS_TMDB_ID = 990550;

function is_configure(): void
{
    // Reset every relevant setting each test — the plugin's settings model is a
    // singleton whose mutations aren't rolled back (they're in-memory, not DB).
    $s = Plugin::$plugin->getSettings();
    $s->apiKey = '$TMDB_API_KEY';
    $s->defaultSectionId = Seeder::moviesSectionId();
    $s->defaultEntryTypeHandle = Seeder::moviesEntryTypeHandle();
    $s->movieMap = [Seeder::TEXT_FIELD => 'tagline'];   // scalar mapping
    $s->imageMap = [];                                   // no images -> no CDN
    SettingsReset::genres($s);                           // genres off unless a test opts in
    SettingsReset::people($s);                           // people off unless a test opts in
}

beforeEach(function () {
    is_configure();
    FakeTmdb::injectMovie(IS_TMDB_ID, FakeTmdb::fixture('movie-550.json'));
});

it('creates a disabled entry with the mapped scalar and writes a movie link', function () {
    $result = (new ImportService())->import(IS_TMDB_ID);

    expect($result->status)->toBe(ImportResult::STATUS_CREATED);

    $entry = Entry::find()->id($result->elementId)->status(null)->one();
    expect($entry)->not->toBeNull();
    expect($entry->enabled)->toBeFalse();
    expect($entry->title)->toBe('Fight Club');
    expect((string)$entry->getFieldValue(Seeder::TEXT_FIELD))->toBe('Mischief. Mayhem. Soap.');
    expect(LinkRecord::find()->where([
        'tmdbId' => IS_TMDB_ID, 'type' => LinkRecord::TYPE_MOVIE,
    ])->exists())->toBeTrue();
});

it('updates in place on re-import via the status(null) lookup — no duplicate', function () {
    $svc = new ImportService();
    $first = $svc->import(IS_TMDB_ID);
    FakeTmdb::injectMovie(IS_TMDB_ID, FakeTmdb::fixture('movie-550.json'));   // queue a second response
    $second = $svc->import(IS_TMDB_ID);

    expect($first->status)->toBe(ImportResult::STATUS_CREATED);
    expect($second->status)->toBe(ImportResult::STATUS_UPDATED);
    expect($second->elementId)->toBe($first->elementId);
    expect(LinkRecord::find()->where([
        'tmdbId' => IS_TMDB_ID, 'type' => LinkRecord::TYPE_MOVIE,
    ])->count())->toBe(1);
});

it('skips a mapping whose field is now relational, with a warning, and still saves the entry', function () {
    // Map the scalar slot onto the Entries field (relational) — simulates a field
    // whose type changed after the map was saved. resolveMappableField must skip
    // it with a warning rather than silently dropping the value.
    Plugin::$plugin->getSettings()->movieMap = [Seeder::GENRES_FIELD => 'tagline'];
    FakeTmdb::injectMovie(IS_TMDB_ID, FakeTmdb::fixture('movie-550.json'));

    $result = (new ImportService())->import(IS_TMDB_ID);

    expect($result->isSuccess())->toBeTrue();
    expect(implode(' ', $result->warnings))->toContain(Seeder::GENRES_FIELD);
    expect(implode(' ', $result->warnings))->toContain('no longer accepts');
});

it('imports genres end-to-end into the mapped section when configured', function () {
    $s = Plugin::$plugin->getSettings();
    $s->genreSectionId = Seeder::genresSectionId();
    $s->genreEntryTypeHandle = Seeder::genresEntryTypeHandle();
    $s->genreFieldHandle = Seeder::GENRES_FIELD;
    // Synthetic genre ids so resolution creates in the seeded section rather than
    // reusing the testsite's real phase-4 genre links.
    FakeTmdb::injectMovie(IS_TMDB_ID, FakeTmdb::movieWithGenres([990101 => 'Zgenre One', 990102 => 'Zgenre Two']));

    $result = (new ImportService())->import(IS_TMDB_ID);

    expect($result->isSuccess())->toBeTrue();

    $entry = Entry::find()->id($result->elementId)->status(null)->one();
    $related = $entry->getFieldValue(Seeder::GENRES_FIELD)->status(null)->all();
    $titles = array_map(fn($e) => $e->title, $related);
    sort($titles);
    expect($titles)->toBe(['Zgenre One', 'Zgenre Two']);

    // Each related genre entry lives in the seeded genres section and has a link.
    foreach ($related as $g) {
        expect((int)$g->sectionId)->toBe(Seeder::genresSectionId());
    }
    expect(LinkRecord::find()->where([
        'tmdbId' => 990101, 'type' => LinkRecord::TYPE_GENRE,
    ])->exists())->toBeTrue();
});

it('keeps a disabled hand-related genre on re-import', function () {
    // BaseRelationField::normalizeValue() (which getFieldValue() on a relational
    // field goes through) defaults to enabled-only, so a DISABLED hand-related
    // genre is invisible to a plain ids() read — the exact gap applyGenres()'s
    // status(null) call guards against. Without it, this test fails: the
    // hand-added genre is dropped on the second import.
    $s = Plugin::$plugin->getSettings();
    $s->genreSectionId = Seeder::genresSectionId();
    $s->genreEntryTypeHandle = Seeder::genresEntryTypeHandle();
    $s->genreFieldHandle = Seeder::GENRES_FIELD;
    FakeTmdb::injectMovie(IS_TMDB_ID, FakeTmdb::movieWithGenres([990101 => 'Zgenre One']));

    $first = (new ImportService())->import(IS_TMDB_ID);
    expect($first->isSuccess())->toBeTrue();

    // Hand-relate a DISABLED genre entry, bypassing ImportService entirely —
    // this is what an editor relating a genre they don't want live yet looks
    // like.
    $handAdded = new Entry();
    $handAdded->sectionId = Seeder::genresSectionId();
    $handAdded->typeId = Craft::$app->getEntries()->getEntryTypeByHandle(Seeder::genresEntryTypeHandle())->id;
    $handAdded->siteId = Craft::$app->getSites()->getPrimarySite()->id;
    $handAdded->enabled = false;
    $handAdded->title = 'IS Hand-Added Disabled Genre';
    expect(Craft::$app->getElements()->saveElement($handAdded))->toBeTrue();

    $entry = Entry::find()->id($first->elementId)->status(null)->one();
    $existingIds = $entry->getFieldValue(Seeder::GENRES_FIELD)->status(null)->ids();
    $entry->setFieldValue(Seeder::GENRES_FIELD, [...$existingIds, $handAdded->id]);
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();

    FakeTmdb::injectMovie(IS_TMDB_ID, FakeTmdb::movieWithGenres([990101 => 'Zgenre One'])); // queue a second response
    $second = (new ImportService())->import(IS_TMDB_ID);
    expect($second->isSuccess())->toBeTrue();
    expect($second->elementId)->toBe($first->elementId);

    $titles = array_map(
        fn($e) => $e->title,
        Entry::find()->id($second->elementId)->status(null)->one()
            ->getFieldValue(Seeder::GENRES_FIELD)->status(null)->all(),
    );
    sort($titles);
    expect($titles)->toBe(['IS Hand-Added Disabled Genre', 'Zgenre One']);
});

it('fails cleanly when no destination section is configured', function () {
    Plugin::$plugin->getSettings()->defaultSectionId = null;
    $result = (new ImportService())->import(IS_TMDB_ID);
    expect($result->status)->toBe(ImportResult::STATUS_FAILED);
    expect($result->error)->not->toBeNull();
});

it('records a warning but still creates the entry when a logo cannot be downloaded', function () {
    // The driving test for the logo spec: before it exists no download is
    // attempted and no warning appears. It also pins the phase-3 rule that an
    // image failure is a warning, never an import failure.
    FakeTmdb::injectMovie(IS_TMDB_ID, FakeTmdb::movieWithLogos([
        ['file_path' => '/logo-en.png', 'iso_639_1' => 'en', 'vote_average' => 6.7],
    ]));
    FakeTmdb::injectConfig();
    FakeImages::inject(new \GuzzleHttp\Psr7\Response(503));
    Plugin::$plugin->getSettings()->imageMap = [Seeder::IMG_LOGO_FIELD => 'logo'];

    $result = (new ImportService())->import(IS_TMDB_ID);

    expect($result->status)->toBe(ImportResult::STATUS_CREATED);
    expect(FakeImages::requestedUrls())->toHaveCount(1);
    expect(implode(' | ', $result->warnings))->toContain('Could not download the logo image');
    expect(LinkRecord::find()->where([
        'tmdbId' => IS_TMDB_ID, 'type' => LinkRecord::TYPE_LOGO,
    ])->exists())->toBeFalse();
});

it('relates genres through relationMap rather than genreFieldHandle', function () {
    $s = Plugin::$plugin->getSettings();
    $s->genreSectionId = Seeder::genresSectionId();
    $s->genreEntryTypeHandle = Seeder::genresEntryTypeHandle();
    // No genreFieldHandle at all — the new key must stand on its own.
    $s->relationMap = [Seeder::GENRES_FIELD => Settings::ROLE_GENRE];
    FakeTmdb::injectMovie(IS_TMDB_ID, FakeTmdb::movieWithGenres([990101 => 'Zgenre One']));

    $result = (new ImportService())->import(IS_TMDB_ID);

    expect($result->status)->toBe(ImportResult::STATUS_CREATED);
    expect($result->warnings)->toBe([]);

    $entry = Entry::find()->id($result->elementId)->status(null)->one();
    expect($entry->getFieldValue(Seeder::GENRES_FIELD)->status(null)->count())
        ->toBeGreaterThan(0);
});

it('relates genres to every field mapped to the genre role', function () {
    // relationMap, unlike the scalar genreFieldHandle it replaces, can carry
    // more than one genre field. Honouring only the first would be silent.
    $s = Plugin::$plugin->getSettings();
    $s->genreSectionId = Seeder::genresSectionId();
    $s->genreEntryTypeHandle = Seeder::genresEntryTypeHandle();
    $s->relationMap = [
        Seeder::GENRES_FIELD => Settings::ROLE_GENRE,
        Seeder::GENRES_FIELD_ALT => Settings::ROLE_GENRE,
    ];
    FakeTmdb::injectMovie(IS_TMDB_ID, FakeTmdb::movieWithGenres([990101 => 'Zgenre One', 990102 => 'Zgenre Two']));

    $result = (new ImportService())->import(IS_TMDB_ID);
    $entry = Entry::find()->id($result->elementId)->status(null)->one();

    $primary = $entry->getFieldValue(Seeder::GENRES_FIELD)->status(null)->ids();
    $secondary = $entry->getFieldValue(Seeder::GENRES_FIELD_ALT)->status(null)->ids();

    expect($primary)->not->toBeEmpty();
    // Same resolved genre entries in both fields — resolved once, related twice.
    expect(array_values($secondary))->toEqualCanonicalizing(array_values($primary));
});

it('still relates genres for an install that only has the legacy key', function () {
    $s = Plugin::$plugin->getSettings();
    $s->genreSectionId = Seeder::genresSectionId();
    $s->genreEntryTypeHandle = Seeder::genresEntryTypeHandle();
    $s->relationMap = [];
    $s->genreFieldHandle = Seeder::GENRES_FIELD;
    FakeTmdb::injectMovie(IS_TMDB_ID, FakeTmdb::movieWithGenres([990101 => 'Zgenre One']));

    $result = (new ImportService())->import(IS_TMDB_ID);
    $entry = Entry::find()->id($result->elementId)->status(null)->one();

    expect($entry->getFieldValue(Seeder::GENRES_FIELD)->status(null)->count())
        ->toBeGreaterThan(0);
});

it('leaves the logo field empty and warns nothing when the film has no logos', function () {
    // Regression guard, not a red-green driver — see the note in this task.
    // movie-550.json carries no images key, so logoPath() resolves null and
    // applyImages() skips before any download, the same silent path a film with
    // no backdrop_path already takes. Measured 2026-08-16: 5 of 13 sampled films
    // had no logos, every one a low-popularity title, so this is the ordinary
    // case for obscure imports rather than an edge case.
    Plugin::$plugin->getSettings()->imageMap = [Seeder::ASSETS_FIELD => 'logo'];

    $result = (new ImportService())->import(IS_TMDB_ID);

    expect($result->status)->toBe(ImportResult::STATUS_CREATED);
    expect($result->warnings)->toBe([]);

    $entry = Entry::find()->id($result->elementId)->status(null)->one();
    expect($entry->getFieldValue(Seeder::ASSETS_FIELD)->ids())->toBe([]);
    expect(LinkRecord::find()->where([
        'tmdbId' => IS_TMDB_ID, 'type' => LinkRecord::TYPE_LOGO,
    ])->exists())->toBeFalse();
});

it('round trips typed fields without replacing incompatible values', function () {
    $s = Plugin::$plugin->getSettings();
    $s->defaultEntryTypeHandle = 'mitest_typed';
    $s->movieMap = ['mitest_score' => 'vote_average', 'mitest_minutes' => 'runtime', 'mitest_date' => 'release_date',
        Seeder::TEXT_FIELD => 'id'];
    $run = function (float $rating, int $minutes) {
        FakeTmdb::injectMovie(IS_TMDB_ID, json_encode(['title' => 'Typed', 'vote_average' => $rating,
            'runtime' => $minutes, 'release_date' => '1999-10-15']));
        $result = (new ImportService())->import(IS_TMDB_ID);
        expect($result->isSuccess())->toBeTrue();
        return [Entry::find()->id($result->elementId)->status(null)->one(), $result->warnings];
    };
    try {
        [$entry, $warnings] = $run(0, 125);
        expect($warnings)->toBe([])->and($entry->mitest_score)->toEqual(0)
            ->and($entry->mitest_minutes)->toBe(125)->and($entry->mitest_date->format('Y-m-d'))->toBe('1999-10-15')
            ->and((string)$entry->getFieldValue(Seeder::TEXT_FIELD))->toBe((string)IS_TMDB_ID);
        [$entry] = $run(8.438, 140);
        expect($entry->mitest_score)->toEqual(8.4);
        $s->movieMap['mitest_score'] = 'title';
        $s->movieMap['mitest_date'] = 'runtime';
        $s->movieMap['mitest_toggle'] = 'title';
        [$entry, $warnings] = $run(5, 999);
        expect($entry->mitest_score)->toEqual(8.4)->and($entry->mitest_minutes)->toBe(140)
            ->and($entry->mitest_date->format('Y-m-d'))->toBe('1999-10-15')
            ->and($entry->mitest_toggle)->toBeFalse()
            ->and(implode(' ', $warnings))->toContain('mitest_score', 'mitest_minutes', 'mitest_date', 'mitest_toggle');
    } finally {
        is_configure();
    }
});

it('prevents genre creation when the section is excluded', function () {
    $s = Plugin::$plugin->getSettings();
    $s->genreSectionId = Seeder::genresSectionId();
    $s->genreEntryTypeHandle = Seeder::genresEntryTypeHandle();
    $s->relationMap = [Seeder::GENRES_FIELD_OTHER => 'genre'];
    FakeTmdb::injectMovie(IS_TMDB_ID, FakeTmdb::movieWithGenres([990105 => 'Excluded genre']));
    $result = (new ImportService())->import(IS_TMDB_ID);
    expect($result->isSuccess())->toBeTrue()
        ->and(implode(' ', $result->warnings))->toContain(Seeder::GENRES_FIELD_OTHER)
        ->and(Entry::find()->sectionId($s->genreSectionId)->status(null)->title('Excluded genre')->exists())->toBeFalse();
});

it('limits genre creation and retains a disabled manual relation at capacity', function () {
    $s = Plugin::$plugin->getSettings();
    $s->defaultEntryTypeHandle = 'mitest_typed';
    $s->genreSectionId = Seeder::genresSectionId();
    $s->genreEntryTypeHandle = Seeder::genresEntryTypeHandle();
    $s->relationMap = ['mitest_one' => 'genre'];
    $import = new ImportService();
    FakeTmdb::injectMovie(IS_TMDB_ID, FakeTmdb::movieWithGenres([990105 => 'Allowed genre', 990106 => 'Overflow genre']));
    $result = $import->import(IS_TMDB_ID);
    expect(implode(' ', $result->warnings))->toContain('mitest_one', 'full')
        ->and(Entry::find()->sectionId($s->genreSectionId)->status(null)->title('Overflow genre')->exists())->toBeFalse();
    $entry = Entry::find()->id($result->elementId)->status(null)->one();
    $manual = new Entry(['sectionId' => $s->genreSectionId, 'typeId' => Craft::$app->getEntries()->getEntryTypeByHandle($s->genreEntryTypeHandle)->id,
        'title' => 'Disabled hand pick', 'enabled' => false]);
    expect(Craft::$app->getElements()->saveElement($manual))->toBeTrue();
    $entry->setFieldValue('mitest_one', [$manual->id]);
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();
    FakeTmdb::injectMovie(IS_TMDB_ID, FakeTmdb::movieWithGenres([990107 => 'Another genre']));
    $result = $import->import(IS_TMDB_ID);
    expect($result->isSuccess())->toBeTrue()
        ->and(Entry::find()->id($result->elementId)->status(null)->one()->getFieldValue('mitest_one')->status(null)->ids())->toEqual([$manual->id])
        ->and(Entry::find()->sectionId($s->genreSectionId)->status(null)->title('Another genre')->exists())->toBeFalse();
});
