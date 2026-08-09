<?php

use Craft;
use craft\elements\Entry;
use tinch\movieimporter\models\ImportResult;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\services\ImportService;
use tinch\movieimporter\tests\Integration\Support\FakeTmdb;
use tinch\movieimporter\tests\Integration\Support\Seeder;

// The movie-550.json fixture holds Fight Club's data (tagline "Mischief. Mayhem.
// Soap."), but we import under a SYNTHETIC id: the links table is keyed on the
// import() argument, not the fixture, and the testsite's real phase-4 rows
// (which include the canonical id 550) live outside the per-test transaction.
// A synthetic id keeps create-vs-update deterministic. The MockHandler ignores
// the request URL, so getMovie() still returns the 550 fixture body.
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
    $s->genreSectionId = null;                           // genres off unless a test opts in
    $s->genreEntryTypeHandle = null;
    $s->genreFieldHandle = null;
}

beforeEach(function () {
    is_configure();
    FakeTmdb::inject(FakeTmdb::fixture('movie-550.json'));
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
    FakeTmdb::inject(FakeTmdb::fixture('movie-550.json'));   // queue a second response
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
    FakeTmdb::inject(FakeTmdb::fixture('movie-550.json'));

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
    FakeTmdb::inject(FakeTmdb::movieWithGenres([990101 => 'Zgenre One', 990102 => 'Zgenre Two']));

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

it('fails cleanly when no destination section is configured', function () {
    Plugin::$plugin->getSettings()->defaultSectionId = null;
    $result = (new ImportService())->import(IS_TMDB_ID);
    expect($result->status)->toBe(ImportResult::STATUS_FAILED);
    expect($result->error)->not->toBeNull();
});
