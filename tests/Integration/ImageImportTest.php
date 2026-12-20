<?php

use craft\elements\Asset;
use craft\elements\Entry;
use tinch\movieimporter\models\ImportResult;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\services\ImportService;
use tinch\movieimporter\tests\Integration\Support\FakeImages;
use tinch\movieimporter\tests\Integration\Support\FakeTmdb;
use tinch\movieimporter\tests\Integration\Support\Seeder;
use tinch\movieimporter\tests\Integration\Support\SettingsReset;

// A DIFFERENT name and value from ImportServiceTest's IS_TMDB_ID: Pest loads
// every test file into one process, so a duplicate file-level const collides.
const II_TMDB_ID = 990551;

function ii_configure(): void
{
    // The settings model is a singleton whose mutations aren't rolled back
    // (in-memory, not DB), so every relevant key is reset per test.
    $s = Plugin::$plugin->getSettings();
    $s->apiKey = '$TMDB_API_KEY';
    $s->defaultSectionId = Seeder::moviesSectionId();
    $s->defaultEntryTypeHandle = Seeder::moviesEntryTypeHandle();
    $s->movieMap = [];
    $s->imageMap = [];
    $s->posterSize = 'w500';
    $s->backdropSize = 'w300';
    $s->logoSize = 'w500';
    SettingsReset::genres($s);
    SettingsReset::people($s);
}

beforeEach(function () {
    ii_configure();
    FakeImages::wipeUploads();
    FakeTmdb::injectMovie(II_TMDB_ID, FakeTmdb::fixture('movie-550.json'));
    FakeTmdb::injectConfig();
});

afterEach(function () {
    FakeImages::wipeUploads();

    // Settings is a singleton whose mutations aren't rolled back with the
    // DB transaction (ii_configure()'s comment above says the same for the
    // rest of it) — reset imageMap so a later test-file run doesn't inherit
    // a mapping this file set, on top of the suite's pre-existing order
    // dependence around defaultSectionId/imageMap in other files.
    Plugin::$plugin->getSettings()->imageMap = [];
});

/** The one related asset on a field, as a saved Asset element. */
function ii_relatedAsset(int $entryId, string $fieldHandle): Asset
{
    $entry = Entry::find()->id($entryId)->status(null)->one();
    $ids = $entry->getFieldValue($fieldHandle)->ids();
    expect($ids)->toHaveCount(1);

    return Asset::find()->id($ids[0])->status(null)->one();
}

it('downloads the poster into the field’s own upload folder and relates it', function () {
    Plugin::$plugin->getSettings()->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster'];
    FakeImages::inject(FakeImages::pngResponse());

    $result = (new ImportService())->import(II_TMDB_ID);

    expect($result->status)->toBe(ImportResult::STATUS_CREATED);
    expect($result->warnings)->toBe([]);

    $asset = ii_relatedAsset((int)$result->elementId, Seeder::IMG_POSTER_FIELD);
    $rootFolderId = Craft::$app->getAssets()
        ->getRootFolderByVolumeId(Seeder::uploadsVolumeId())->id;

    expect($asset->folderId)->toBe($rootFolderId);
    expect(is_file(Seeder::uploadsPath() . '/' . $asset->filename))->toBeTrue();
});

it('takes the file extension from the Content-Type, not the URL', function () {
    // movie-550.json's poster_path ends ".jpg" and the CDN here serves a PNG.
    // Asserting ".png" is what discriminates: serving image/jpeg would pass
    // whether the code read the header or the path, and prove nothing.
    Plugin::$plugin->getSettings()->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster'];
    FakeImages::inject(FakeImages::pngResponse());

    $result = (new ImportService())->import(II_TMDB_ID);

    expect(ii_relatedAsset((int)$result->elementId, Seeder::IMG_POSTER_FIELD)->filename)
        ->toBe('tmdb-' . II_TMDB_ID . '-poster.png');
});

it('writes a poster link row distinct from the movie link row', function () {
    Plugin::$plugin->getSettings()->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster'];
    FakeImages::inject(FakeImages::pngResponse());

    $result = (new ImportService())->import(II_TMDB_ID);
    $asset = ii_relatedAsset((int)$result->elementId, Seeder::IMG_POSTER_FIELD);

    $posterLink = LinkRecord::find()
        ->where(['tmdbId' => II_TMDB_ID, 'type' => LinkRecord::TYPE_POSTER])->one();
    $movieLink = LinkRecord::find()
        ->where(['tmdbId' => II_TMDB_ID, 'type' => LinkRecord::TYPE_MOVIE])->one();

    expect($posterLink)->not->toBeNull();
    expect((int)$posterLink->elementId)->toBe((int)$asset->id);
    expect($movieLink)->not->toBeNull();
    expect((int)$movieLink->elementId)->toBe((int)$result->elementId);
});

it('reuses the existing asset on re-import instead of downloading again', function () {
    Plugin::$plugin->getSettings()->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster'];
    FakeImages::inject(FakeImages::pngResponse());

    $first = (new ImportService())->import(II_TMDB_ID);
    $firstAssetId = (int)ii_relatedAsset((int)$first->elementId, Seeder::IMG_POSTER_FIELD)->id;

    // The TMDB queue from beforeEach is spent, so re-arm it — but leave the
    // IMAGE queue EMPTY on purpose. If dedup regressed, ImageDownloader asks
    // MockHandler for a response that isn't there and it throws — but
    // ImportService.php:356 catches Throwable and turns that into a warning
    // rather than letting it propagate, so the actual detector is
    // `expect($second->warnings)->toBe([])` below, not a thrown exception
    // reaching this test. A dedup test that leaves a response queued passes
    // whether or not dedup works.
    FakeTmdb::injectMovie(II_TMDB_ID, FakeTmdb::fixture('movie-550.json'));
    FakeTmdb::injectConfig();
    FakeImages::inject();

    $second = (new ImportService())->import(II_TMDB_ID);

    expect($second->status)->toBe(ImportResult::STATUS_UPDATED);
    expect($second->warnings)->toBe([]);
    expect((int)ii_relatedAsset((int)$second->elementId, Seeder::IMG_POSTER_FIELD)->id)
        ->toBe($firstAssetId);
    expect((int)LinkRecord::find()
        ->where(['tmdbId' => II_TMDB_ID, 'type' => LinkRecord::TYPE_POSTER])->count())
        ->toBe(1);
});

it('re-downloads after the asset is hard-deleted, via the links FK cascade', function () {
    Plugin::$plugin->getSettings()->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster'];
    FakeImages::inject(FakeImages::pngResponse());

    $first = (new ImportService())->import(II_TMDB_ID);
    $firstAssetId = (int)ii_relatedAsset((int)$first->elementId, Seeder::IMG_POSTER_FIELD)->id;

    // Hard delete, not soft: the links row's elementId FK is ON DELETE CASCADE,
    // which is what makes a deleted asset re-import rather than resurrect.
    Craft::$app->getElements()->deleteElementById($firstAssetId, Asset::class, null, true);

    expect(LinkRecord::find()
        ->where(['tmdbId' => II_TMDB_ID, 'type' => LinkRecord::TYPE_POSTER])->exists())
        ->toBeFalse();

    FakeTmdb::injectMovie(II_TMDB_ID, FakeTmdb::fixture('movie-550.json'));
    FakeTmdb::injectConfig();
    FakeImages::inject(FakeImages::pngResponse());

    $second = (new ImportService())->import(II_TMDB_ID);

    expect($second->warnings)->toBe([]);
    $secondAssetId = (int)ii_relatedAsset((int)$second->elementId, Seeder::IMG_POSTER_FIELD)->id;
    expect($secondAssetId)->not->toBe($firstAssetId);
    expect((int)LinkRecord::find()
        ->where(['tmdbId' => II_TMDB_ID, 'type' => LinkRecord::TYPE_POSTER])->one()->elementId)
        ->toBe($secondAssetId);
});

it('re-downloads after the asset is soft-deleted, reusing (not duplicating) the links row', function () {
    // Craft soft-deletes by default: the elements row survives (so the links
    // row's elementId FK does NOT cascade), but Asset::find()->status(null)
    // excludes trashed elements — so $existing !== null while $asset === null
    // in AssetImportService::relate(), and the re-download must UPDATE the
    // surviving links row rather than INSERT a second one. The hard-delete
    // test above exercises the cascade path instead, so this path was
    // previously untouched by either suite.
    Plugin::$plugin->getSettings()->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster'];
    FakeImages::inject(FakeImages::pngResponse());

    $first = (new ImportService())->import(II_TMDB_ID);
    $firstAssetId = (int)ii_relatedAsset((int)$first->elementId, Seeder::IMG_POSTER_FIELD)->id;
    $firstLink = LinkRecord::find()
        ->where(['tmdbId' => II_TMDB_ID, 'type' => LinkRecord::TYPE_POSTER])->one();
    expect($firstLink)->not->toBeNull();
    $firstLinkId = (int)$firstLink->id;

    // Soft delete, not hard: $hardDelete defaults to false.
    Craft::$app->getElements()->deleteElement(
        Asset::find()->id($firstAssetId)->status(null)->one()
    );

    // Premise: the links row must survive the soft delete (no FK cascade)
    // for this to be the scenario under test at all.
    $survivingLink = LinkRecord::find()
        ->where(['tmdbId' => II_TMDB_ID, 'type' => LinkRecord::TYPE_POSTER])->one();
    expect($survivingLink)->not->toBeNull();
    expect((int)$survivingLink->id)->toBe($firstLinkId);

    FakeTmdb::injectMovie(II_TMDB_ID, FakeTmdb::fixture('movie-550.json'));
    FakeTmdb::injectConfig();
    FakeImages::inject(FakeImages::pngResponse());

    $second = (new ImportService())->import(II_TMDB_ID);

    expect($second->warnings)->toBe([]);
    $secondAssetId = (int)ii_relatedAsset((int)$second->elementId, Seeder::IMG_POSTER_FIELD)->id;
    expect($secondAssetId)->not->toBe($firstAssetId);

    $posterLinks = LinkRecord::find()
        ->where(['tmdbId' => II_TMDB_ID, 'type' => LinkRecord::TYPE_POSTER])->all();
    expect($posterLinks)->toHaveCount(1);
    expect((int)$posterLinks[0]->elementId)->toBe($secondAssetId);
});

it('imports poster, backdrop and logo in one pass with independent link rows', function () {
    // movie-550.json carries NO images key, so logoPath() returns null and the
    // logo would be silently skipped — the body has to be built with a logo.
    FakeTmdb::injectMovie(II_TMDB_ID, FakeTmdb::movieWithLogos([
        ['file_path' => '/logo-en.png', 'iso_639_1' => 'en', 'vote_average' => 6.7],
    ]));
    FakeTmdb::injectConfig();

    // ii_configure()'s posterSize/logoSize share 'w500', which is fine for
    // every other test in this file but would hide a poster<->logo path
    // swap here: with equal sizes, exchanging posterPath and logoPath()
    // between $specs[TYPE_POSTER] and $specs[TYPE_LOGO] reproduces the exact
    // same two URLs, just attached to the wrong type. Pin all three sizes to
    // mutually distinct, group-valid values (each still a real size FakeTmdb's
    // injectConfig() serves for that image type).
    //
    // 'original' is deliberately AVOIDED, not merely unused: TmdbConfig::imageUrl()
    // only rewrites a requested size to 'original' when it is NOT in the target
    // group's size list, and 'original' is a member of every group in this fixture
    // (poster/backdrop/logo all list it) — so that fallback guard can never fire
    // for it, and a size of 'original' survives a swap into any of the other two
    // types unchanged. That is exactly what let a whole-entry swap of
    // TYPE_BACKDROP <-> TYPE_LOGO (each type receiving the other's path AND size)
    // produce a byte-identical URL set under the old 'w92'/'w300'/'original' choice
    // — it passed while backdrop and logo images were actually swapped. w92/w300/w500
    // have no such escape: w500 is not in backdrop_sizes (falls back to 'original'
    // if handed to backdrop) and w92 is not in logo_sizes (same fallback if handed
    // to logo), so every one of the six single-swap mutations below changes the URL set.
    $settings = Plugin::$plugin->getSettings();
    $settings->posterSize = 'w92';
    $settings->backdropSize = 'w300';
    $settings->logoSize = 'w500';

    $map = [
        Seeder::IMG_POSTER_FIELD => LinkRecord::TYPE_POSTER,
        Seeder::IMG_BACKDROP_FIELD => LinkRecord::TYPE_BACKDROP,
        Seeder::IMG_LOGO_FIELD => LinkRecord::TYPE_LOGO,
    ];
    $settings->imageMap = $map;

    FakeImages::inject(
        FakeImages::pngResponse(),
        FakeImages::pngResponse(),
        FakeImages::pngResponse(),
    );

    $result = (new ImportService())->import(II_TMDB_ID);

    expect($result->status)->toBe(ImportResult::STATUS_CREATED);
    expect($result->warnings)->toBe([]);

    $assetIds = [];
    foreach ($map as $handle => $type) {
        $asset = ii_relatedAsset((int)$result->elementId, $handle);
        expect($asset->filename)->toBe('tmdb-' . II_TMDB_ID . '-' . $type . '.png');

        $link = LinkRecord::find()
            ->where(['tmdbId' => II_TMDB_ID, 'type' => $type])->one();
        expect($link)->not->toBeNull();
        expect((int)$link->elementId)->toBe((int)$asset->id);

        $assetIds[] = (int)$asset->id;
    }

    // Three distinct assets, not one asset related three times.
    expect(array_unique($assetIds))->toHaveCount(3);

    // The asset filename and links row are both keyed by $type alone, so
    // neither can tell posterPath/posterSize apart from backdropPath/
    // backdropSize (or logoPath/logoSize) if ImportService's $specs table
    // paired the wrong path with the wrong size (or the wrong type
    // altogether) — the requested URL is the only place that assignment is
    // observable at all. Assert as a SET, not a sequence: request order
    // follows ImageMap::fromArray()->toArray()'s iteration, which is an
    // implementation detail this test does not mean to pin; set comparison
    // is the right semantics for "these three requests happened".
    //
    // Proven by mutation, not assumed: all six ways of swapping two of the three
    // $specs entries in ImportService.php — a path-only swap and a whole-entry
    // (path+size) swap, for each of the three unordered pairs — were manually
    // applied and each one changed this URL set, so each one fails this assertion.
    // That includes the case the earlier 'w92'/'w300'/'original' version of this
    // test MISSED: swapping the entire TYPE_BACKDROP and TYPE_LOGO entries (so each
    // type gets the other's path AND size) used to produce a byte-identical set,
    // because 'original' was one of the two sizes and is valid in every group —
    // see the comment above where the sizes are set. w92/w300/w500 close that gap.
    expect(FakeImages::requestedUrls())->toEqualCanonicalizing([
        'https://img.test/w92/pB8BM7pdSp6B6Ih7QZ4DrQ3PmJK.jpg', // poster: posterPath + posterSize
        'https://img.test/w300/hZkgoQYus5vegHoetLkCJzb17zJ.jpg', // backdrop: backdropPath + backdropSize
        'https://img.test/w500/logo-en.png', // logo: logoPath() + logoSize
    ]);
});

it('warns and cleans up the temp file when the field has no upload location', function () {
    // mitest_poster is seeded WITHOUT a defaultUploadLocationSource, so
    // resolveDynamicPathToFolderId() throws InvalidFsException. SeederTest pins
    // that, so this test cannot start passing because the field changed.
    Plugin::$plugin->getSettings()->imageMap = [Seeder::ASSETS_FIELD => 'poster'];
    FakeImages::inject(FakeImages::pngResponse());

    $before = glob(sys_get_temp_dir() . '/tmdb-img-*') ?: [];

    $result = (new ImportService())->import(II_TMDB_ID);

    // The phase-3 rule every later phase inherited: an image problem is a
    // warning, never an import failure.
    expect($result->status)->toBe(ImportResult::STATUS_CREATED);
    expect(implode(' | ', $result->warnings))->toContain('no resolvable upload location');
    expect(LinkRecord::find()
        ->where(['tmdbId' => II_TMDB_ID, 'type' => LinkRecord::TYPE_POSTER])->exists())
        ->toBeFalse();

    // The download SUCCEEDED before the folder lookup failed, so a temp file
    // existed. AssetImportService::downloadAndCreate()'s finally block must have unlinked it —
    // real logic that nothing else in either suite executes.
    expect(glob(sys_get_temp_dir() . '/tmdb-img-*') ?: [])->toBe($before);
});
