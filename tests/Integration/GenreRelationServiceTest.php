<?php

use craft\elements\Entry;
use tinch\movieimporter\models\Settings;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\services\GenreRelationService;
use tinch\movieimporter\tests\Integration\Support\Seeder;
use tinch\movieimporter\tmdb\dto\MovieDetail;

// Synthetic TMDB genre ids well above any real id. The testsite's links table
// carries 33 rows committed during phase-4 live verification (real ids like
// 18=Drama, 28=Action); those pre-existing rows are outside our per-test
// transaction, so the reuse-by-link path would otherwise find them and return
// real genre entries instead of our fixtures. High ids can't collide.
const GR_ACTION = 990001;
const GR_DRAMA = 990002;
const GR_HORROR = 990003;
const GR_SCIFI = 990004;

function gr_settings(): Settings
{
    $s = new Settings();
    $s->genreSectionId = Seeder::genresSectionId();
    $s->genreEntryTypeHandle = Seeder::genresEntryTypeHandle();
    $s->genreFieldHandle = Seeder::GENRES_FIELD;
    return $s;
}

/** @param array<int,string> $pairs tmdbGenreId => name */
function gr_movie(array $pairs): MovieDetail
{
    $genres = [];
    foreach ($pairs as $id => $name) {
        $genres[] = ['id' => $id, 'name' => $name];
    }
    return MovieDetail::fromArray(['id' => 1, 'title' => 'Test Movie', 'genres' => $genres]);
}

function gr_siteId(): int
{
    return Craft::$app->getSites()->getPrimarySite()->id;
}

function gr_genreCount(string $title): int
{
    return Entry::find()
        ->sectionId(Seeder::genresSectionId())
        ->title($title)
        ->siteId(gr_siteId())
        ->status(null)
        ->count();
}

it('creates a new, enabled genre entry and links it', function () {
    $res = (new GenreRelationService())->resolveIds(gr_movie([GR_ACTION => 'Action']), gr_settings(), gr_siteId());

    expect($res->warnings)->toBe([]);
    expect($res->ids)->toHaveCount(1);

    $entry = Entry::find()->id($res->ids[0])->status(null)->one();
    expect($entry->title)->toBe('Action');
    expect($entry->enabled)->toBeTrue();
    expect(LinkRecord::find()->where([
        'tmdbId' => GR_ACTION, 'type' => LinkRecord::TYPE_GENRE, 'siteId' => gr_siteId(),
    ])->exists())->toBeTrue();
});

it('reuses the linked entry on a second call — no duplicate', function () {
    $svc = new GenreRelationService();
    $first = $svc->resolveIds(gr_movie([GR_ACTION => 'Action']), gr_settings(), gr_siteId());
    $second = $svc->resolveIds(gr_movie([GR_ACTION => 'Action']), gr_settings(), gr_siteId());

    expect($second->ids)->toBe($first->ids);
    expect(gr_genreCount('Action'))->toBe(1);
});

it('adopts an existing hand-made entry by title instead of duplicating', function () {
    // Pre-create a genre entry by hand (no link row), then resolve the same name.
    $manual = new Entry();
    $manual->sectionId = Seeder::genresSectionId();
    $manual->typeId = Craft::$app->getEntries()->getEntryTypeByHandle(Seeder::genresEntryTypeHandle())->id;
    $manual->siteId = gr_siteId();
    $manual->enabled = true;
    $manual->title = 'Drama';
    Craft::$app->getElements()->saveElement($manual);

    $res = (new GenreRelationService())->resolveIds(gr_movie([GR_DRAMA => 'Drama']), gr_settings(), gr_siteId());

    expect($res->ids)->toBe([(int)$manual->id]);   // adopted, not recreated
    expect(gr_genreCount('Drama'))->toBe(1);
    expect(LinkRecord::find()->where(['tmdbId' => GR_DRAMA, 'type' => LinkRecord::TYPE_GENRE])->exists())->toBeTrue();
});

it('never throws — a DB-level failure during resolution becomes a warning', function () {
    // The never-throws contract the queue job relies on. A pure concurrent
    // UNIQUE collision on the links table isn't single-thread reproducible
    // (the FK requires a real elementId, and the service only ever UPDATEs an
    // existing link), so we force a genuine thrown failure another way: resolve
    // against a non-existent site id, which makes the per-genre entry save throw
    // at the DB/site layer. The service must catch it and return a warning.
    $badSiteId = 999999;

    $call = fn() => (new GenreRelationService())->resolveIds(gr_movie([GR_HORROR => 'Horror']), gr_settings(), $badSiteId);

    expect($call)->not->toThrow(Throwable::class);
    $res = $call();
    expect($res->ids)->toBe([]);
    expect($res->warnings)->not->toBe([]);
});

it('unions across calls — the first genre stays resolved when a second is added, no duplicate', function () {
    $svc = new GenreRelationService();
    $a = $svc->resolveIds(gr_movie([GR_ACTION => 'Action']), gr_settings(), gr_siteId());
    $b = $svc->resolveIds(gr_movie([GR_ACTION => 'Action', GR_SCIFI => 'Sci-Fi']), gr_settings(), gr_siteId());

    expect($b->ids)->toContain($a->ids[0]);   // Action id stable across calls
    expect($b->ids)->toHaveCount(2);          // Sci-Fi added
    expect(gr_genreCount('Action'))->toBe(1); // no duplicate Action entry
});

it('returns nothing (no warnings) when the movie has no genres', function () {
    $res = (new GenreRelationService())->resolveIds(gr_movie([]), gr_settings(), gr_siteId());
    expect($res->ids)->toBe([]);
    expect($res->warnings)->toBe([]);
});

it('warns instead of creating when the configured genre section no longer exists', function () {
    $s = gr_settings();
    $s->genreSectionId = 999999;   // non-existent section
    $res = (new GenreRelationService())->resolveIds(gr_movie([GR_ACTION => 'Action']), $s, gr_siteId());
    expect($res->ids)->toBe([]);
    expect($res->warnings)->not->toBe([]);
});

it('batches warm genre lookups and retains the requested order', function () {
    $resolve = fn(array $genres) => (new GenreRelationService())->resolveIds(gr_movie($genres), gr_settings(), gr_siteId());
    $genres = [GR_ACTION => 'First', GR_SCIFI => 'Second', GR_DRAMA => 'Third'];
    $cold = $resolve($genres);
    $profile = new tinch\movieimporter\tests\Integration\Support\QueryProfile();
    $warm = $profile->measure(fn() => $resolve(array_reverse($genres, true)));
    expect($warm->warnings)->toBe([])->and($warm->ids)->toHaveCount(3)->toBe(array_reverse($cold->ids))
        ->and($profile->links)->toBe(1)->and($profile->reads)->toBeLessThanOrEqual(4)
        ->and($profile->writes)->toBe(0);
});
