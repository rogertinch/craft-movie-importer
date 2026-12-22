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
    $s->artworkPolicy = 'reuse';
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
    $this->startingFiles = FakeImages::snapshot();
    FakeTmdb::injectMovie(II_TMDB_ID, FakeTmdb::fixture('movie-550.json'));
    FakeTmdb::injectConfig();
});

afterEach(function () {
    FakeImages::removeNewFixtures($this->startingFiles);

    // Settings is a singleton whose mutations aren't rolled back with the
    // DB transaction (ii_configure()'s comment above says the same for the
    // rest of it) — reset imageMap so a later test-file run doesn't inherit
    // a mapping this file set, on top of the suite's pre-existing order
    // dependence around defaultSectionId/imageMap in other files.
    Plugin::$plugin->getSettings()->artworkPolicy = 'reuse';
    Plugin::$plugin->getSettings()->imageMap = [];
    SettingsReset::people(Plugin::$plugin->getSettings());
});

function ii_removeFixtureFolder(string $root): void
{
    $base = Seeder::uploadsPath() . '/' . $root;
    foreach (glob("$base/*/tmdb-*.png") as $file) {
        if (!is_link($file) && file_get_contents($file) === FakeImages::png()) {
            unlink($file);
        }
    }
    foreach (glob("$base/*", GLOB_ONLYDIR) as $dir) {
        @rmdir($dir);
    }
    @rmdir($base);
}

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
        'https://image.tmdb.org/t/p/w92/pB8BM7pdSp6B6Ih7QZ4DrQ3PmJK.jpg', // poster: posterPath + posterSize
        'https://image.tmdb.org/t/p/w300/hZkgoQYus5vegHoetLkCJzb17zJ.jpg', // backdrop: backdropPath + backdropSize
        'https://image.tmdb.org/t/p/w500/logo-en.png', // logo: logoPath() + logoSize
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

    expect(FakeImages::requestedUrls())->toBe([]);
    expect(glob(sys_get_temp_dir() . '/tmdb-img-*') ?: [])->toBe($before);
});

it('does not upload an asset when Craft denies the initiating user save access', function () {
    $actor = Craft::$app->getUser()->getIdentity();
    Craft::$app->getUser()->setIdentity(\craft\elements\User::find()->admin(true)->one());
    $elements = Craft::$app->getElements();
    $deny = static function (\craft\events\AuthorizationCheckEvent $event) {
        if ($event->element instanceof Asset) {
            $event->authorized = false;
        }
    };
    $elements->on(\craft\services\Elements::EVENT_AUTHORIZE_SAVE, $deny);
    try {
        Plugin::$plugin->getSettings()->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster'];
        FakeImages::inject(FakeImages::pngResponse());
        $result = (new ImportService())->import(II_TMDB_ID);
        expect($result->status)->toBe(ImportResult::STATUS_CREATED);
        expect(LinkRecord::findOne(['type' => 'poster', 'tmdbId' => II_TMDB_ID]))->toBeNull();
        expect($result->warnings)->not->toBeEmpty();
    } finally {
        $elements->off(\craft\services\Elements::EVENT_AUTHORIZE_SAVE, $deny);
        Craft::$app->getUser()->setIdentity($actor);
    }
});

it('leaves no new file or asset when the image link fails', function () {
    Plugin::$plugin->getSettings()->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster'];
    FakeImages::inject(FakeImages::pngResponse());
    $stop = static function (\yii\base\ModelEvent $event) {
        if ($event->sender->type === 'poster') {
            $event->isValid = false;
        }
    };
    \yii\base\Event::on(LinkRecord::class, LinkRecord::EVENT_BEFORE_INSERT, $stop);
    try {
        $result = (new ImportService())->import(II_TMDB_ID);
        expect($result->status)->toBe(ImportResult::STATUS_CREATED);
        expect(Asset::find()->volumeId(Seeder::uploadsVolumeId())->filename('tmdb-' . II_TMDB_ID . '-poster*')->status(null)->exists())->toBeFalse();
        expect(FakeImages::snapshot())->toBe($this->startingFiles);
    } finally {
        \yii\base\Event::off(LinkRecord::class, LinkRecord::EVENT_BEFORE_INSERT, $stop);
    }
});

it('records the uploader when the approved actor can upload to the volume', function () {
    $previous = Craft::$app->getUser()->getIdentity();
    $actor = \craft\elements\User::find()->admin(true)->one();
    Craft::$app->getUser()->setIdentity($actor);
    try {
        Plugin::$plugin->getSettings()->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster'];
        FakeImages::inject(FakeImages::pngResponse());
        $result = (new ImportService())->import(II_TMDB_ID);
        expect($result->warnings)->toBe([]);
        expect(ii_relatedAsset($result->elementId, Seeder::IMG_POSTER_FIELD)->uploaderId)->toBe($actor->id);
    } finally {
        Craft::$app->getUser()->setIdentity($previous);
    }
});

it('retains an upload record if the storage adapter cannot confirm removal', function (string $mode) {
    $volume = new class extends \craft\models\Volume {
        public string $mode;
        public bool $deleteCalled = false;

        public function fileExists(string $path): bool
        {
            return true;
        }

        public function getFileStream(string $uriPath)
        {
            $stream = fopen('php://memory', 'r+');
            fwrite($stream, $this->mode === 'replaced' ? 'editorial replacement' : FakeImages::png());
            rewind($stream);
            return $stream;
        }

        public function deleteFile(string $path): void
        {
            $this->deleteCalled = true;
            if ($this->mode === 'exception') {
                throw new RuntimeException('Storage rejected deletion');
            }
        }
    };
    $volume->mode = $mode;
    $volume->uid = \craft\helpers\StringHelper::UUID();
    $record = \tinch\movieimporter\records\PendingUpload::start(
        II_TMDB_ID, 'poster', Craft::$app->getSites()->getPrimarySite()->id, $volume, 'image.png',
        dirname(__DIR__) . '/fixtures/pixel.png',
    );
    if ($mode === 'exception') {
        expect(fn() => $record->compensate($volume))->toThrow(RuntimeException::class);
    } else {
        $record->compensate($volume);
    }
    expect($volume->deleteCalled)->toBe($mode !== 'replaced');
    expect($record::findOne($record->id))->not->toBeNull();
})->with(['exception', 'replaced', 'still visible']);

it('never removes an existing same-name poster when a new link fails', function () {
    Plugin::$plugin->getSettings()->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster'];
    FakeImages::inject(FakeImages::pngResponse());
    $path = Seeder::uploadsPath() . '/tmdb-' . II_TMDB_ID . '-poster.png';
    $file = fopen($path, 'xb');
    if (!$file) {
        throw new RuntimeException('This isolated fixture already exists.');
    }
    fwrite($file, 'Independent poster');
    fclose($file);
    $before = FakeImages::snapshot();
    $reject = static function (\yii\base\ModelEvent $event) {
        if ($event->sender->type === 'poster') {
            $event->isValid = false;
        }
    };
    \yii\base\Event::on(LinkRecord::class, LinkRecord::EVENT_BEFORE_INSERT, $reject);
    try {
        $result = (new ImportService())->import(II_TMDB_ID);
        expect($result->warnings)->not->toBeEmpty();
        expect(file_get_contents($path))->toBe('Independent poster');
        expect(FakeImages::snapshot())->toBe($before);
        expect(\tinch\movieimporter\records\PendingUpload::findOne(['tmdbId' => II_TMDB_ID]))->toBeNull();
    } finally {
        \yii\base\Event::off(LinkRecord::class, LinkRecord::EVENT_BEFORE_INSERT, $reject);
        if (is_file($path) && file_get_contents($path) === 'Independent poster') {
            unlink($path);
        }
    }
});

it('requests only mapped movie expansions in one detail GET', function (bool $credits, bool $logo, ?string $expected, bool $legacy) {
    $settings = Plugin::$plugin->getSettings();
    $settings->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster', Seeder::IMG_BACKDROP_FIELD => 'backdrop'];
    $settings->movieMap = [Seeder::TEXT_FIELD => 'tagline'];
    $data = ['id' => II_TMDB_ID, 'title' => 'Test', 'tagline' => 'Mapped', 'poster_path' => '/poster.jpg'];
    if ($credits) {
        $settings->peopleSectionId = Seeder::peopleSectionId();
        $settings->peopleEntryTypeHandle = Seeder::peopleEntryTypeHandle();
        $settings->{$legacy ? 'peopleMap' : 'relationMap'} = [Seeder::PEOPLE_CAST_FIELD => 'cast'];
        $data['credits'] = ['cast' => [['id' => 976321, 'name' => 'Test Person']]];
    }
    if ($logo) {
        $settings->imageMap[Seeder::IMG_LOGO_FIELD] = 'logo';
        $data['images'] = ['logos' => [['file_path' => '/logo.png', 'iso_639_1' => 'en']]];
    }
    $history = [];
    FakeTmdb::injectResponses([new GuzzleHttp\Psr7\Response(200, [], json_encode($data, JSON_THROW_ON_ERROR))], $history);
    FakeImages::inject(FakeImages::pngResponse(), FakeImages::pngResponse());
    $result = (new ImportService())->import(II_TMDB_ID);
    expect($result->warnings)->toBe([])->and($history)->toHaveCount(1);
    $request = $history[0]['request'];
    parse_str($request->getUri()->getQuery(), $params);
    expect($request->getMethod())->toBe('GET')
        ->and($params['append_to_response'] ?? null)->toBe($expected);
    $entry = Entry::find()->id($result->elementId)->status(null)->one();
    expect((string)$entry->getFieldValue(Seeder::TEXT_FIELD))->toBe('Mapped')
        ->and($entry->getFieldValue(Seeder::IMG_POSTER_FIELD)->ids())->toHaveCount(1)
        ->and($entry->getFieldValue(Seeder::PEOPLE_CAST_FIELD)->ids())->toHaveCount((int)$credits)
        ->and($entry->getFieldValue(Seeder::IMG_LOGO_FIELD)->ids())->toHaveCount((int)$logo);
})->with([
    [false, false, null, false],
    [true, false, 'credits', false],
    [false, true, 'images', false],
    [true, true, 'credits,images', false],
    [true, false, 'credits', true],
]);

it('uses final local folders and defers unresolved IDs without a download', function ($token, $expected, $loggedIn) {
    $identity = Craft::$app->getUser()->getIdentity();
    $field = Seeder::movieEntryType()->getFieldLayout()->getFieldByHandle(Seeder::IMG_POSTER_FIELD);
    $original = $field->defaultUploadLocationSubpath;
    $root = 'mitest-' . bin2hex(random_bytes(6));
    $file = null;
    try {
        Craft::$app->getUser()->setIdentity($loggedIn ? \craft\elements\User::find()->admin(true)->one() : null);
        $field->defaultUploadLocationSubpath = "$root/$token";
        Plugin::$plugin->getSettings()->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster'];
        FakeImages::inject(FakeImages::pngResponse());
        $service = new ImportService();
        $result = $service->import(II_TMDB_ID);
        expect($result->isSuccess())->toBeTrue();
        if (str_contains($token, '{id}')) {
            expect(FakeImages::requestedUrls())->toBe([])
                ->and($result->warnings)->toHaveCount(1)
                ->and($result->warnings[0])->toContain('re-import');
            $expected = str_replace('{id}', (string)$result->elementId, $token);
            FakeTmdb::injectMovie(II_TMDB_ID, FakeTmdb::fixture('movie-550.json'));
            $result = $service->import(II_TMDB_ID);
        }
        expect($result->warnings)->toBe([]);
        $asset = ii_relatedAsset($result->elementId, Seeder::IMG_POSTER_FIELD);
        $file = Seeder::uploadsPath() . '/' . $asset->getPath();
        expect($asset->getPath())->toBe("$root/$expected/$asset->filename")
            ->and($asset->volumeId)->toBe(Seeder::uploadsVolumeId())
            ->and(file_get_contents($file))->toBe(FakeImages::png())
            ->and(FakeImages::requestedUrls())->toHaveCount(1);
    } finally {
        Craft::$app->getUser()->setIdentity($identity);
        $field->defaultUploadLocationSubpath = $original;
        $base = Seeder::uploadsPath() . '/' . $root;
        if ($file && str_starts_with($file, "$base/") && is_file($file) && file_get_contents($file) === FakeImages::png()) {
            unlink($file);
            @rmdir(dirname($file));
        }
        @rmdir($base);
    }
})->with([['static', 'static'], ['{title}', 'Fight-Club'], ['{slug}', 'fight-club'], ['{id}', null], ['movie-{id}', null]])->with([false, true]);

it('refreshes once per changed size without overwriting shared files and skips removals', function () {
    $s = Plugin::$plugin->getSettings();
    $s->artworkPolicy = 'refresh';
    $s->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster', Seeder::IMG_BACKDROP_FIELD => 'poster'];
    $service = new ImportService();
    $run = function ($requests, $removed = false) use ($service) {
        $movie = json_decode(FakeTmdb::fixture('movie-550.json'), true);
        if ($removed) {
            $movie['poster_path'] = null;
        }
        FakeTmdb::injectMovie(II_TMDB_ID, json_encode($movie));
        FakeImages::inject(...($requests ? [FakeImages::pngResponse()] : []));
        $result = $service->import(II_TMDB_ID);
        expect($result->warnings)->toBe([])->and(FakeImages::requestedUrls())->toHaveCount($requests);
        $asset = ii_relatedAsset($result->elementId, Seeder::IMG_POSTER_FIELD);
        expect(ii_relatedAsset($result->elementId, Seeder::IMG_BACKDROP_FIELD)->id)->toBe($asset->id);
        return $asset;
    };
    $original = $run(1);
    expect($run(0)->id)->toBe($original->id);
    $s->posterSize = 'w92';
    $replacement = $run(1);
    expect($replacement->id)->not->toBe($original->id)
        ->and($run(0, true)->id)->toBe($replacement->id)
        ->and(is_file(Seeder::uploadsPath() . '/' . $original->filename))->toBeTrue()
        ->and(array_diff(FakeImages::snapshot(), $this->startingFiles))->toHaveCount(2);
});

it('does not relocate a shared asset into another volume or restricted folder', function ($otherVolume) {
    $field = Seeder::movieEntryType()->getFieldLayout()->getFieldByHandle(Seeder::IMG_BACKDROP_FIELD);
    $original = [$field->restrictLocation, $field->restrictedLocationSource, $field->restrictedLocationSubpath];
    $path = 'mitest-' . bin2hex(random_bytes(6));
    try {
        $field->restrictLocation = true;
        $field->restrictedLocationSource = $otherVolume
            ? 'volume:' . Craft::$app->getVolumes()->getVolumeByHandle('mitest_second')->uid
            : $field->defaultUploadLocationSource;
        $field->restrictedLocationSubpath = $path;
        Plugin::$plugin->getSettings()->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster', Seeder::IMG_BACKDROP_FIELD => 'poster'];
        FakeImages::inject(FakeImages::pngResponse());
        $result = (new ImportService())->import(II_TMDB_ID);
        $asset = ii_relatedAsset($result->elementId, Seeder::IMG_POSTER_FIELD);
        expect($result->warnings)->toHaveCount(1)
            ->and($result->warnings[0])->toContain('volume', 'folder')
            ->and(FakeImages::requestedUrls())->toHaveCount(1)
            ->and($asset->volumeId)->toBe(Seeder::uploadsVolumeId())
            ->and($asset->getPath())->toBe($asset->filename)
            ->and(is_file(Seeder::uploadsPath() . '/' . $asset->filename))->toBeTrue()
            ->and(Entry::find()->id($result->elementId)->status(null)->one()->getFieldValue($field->handle)->ids())->toBe([]);
    } finally {
        [$field->restrictLocation, $field->restrictedLocationSource, $field->restrictedLocationSubpath] = $original;
        $folder = Seeder::uploadsPath() . '/' . $path;
        if (is_dir($folder)) {
            rmdir($folder);
        }
    }
})->with([true, false]);

it('keeps a legacy asset until explicit refresh and retains it after a failed replacement', function () {
    $s = Plugin::$plugin->getSettings();
    $s->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster'];
    $service = new ImportService();
    FakeImages::inject(FakeImages::pngResponse());
    $original = $service->import(II_TMDB_ID);
    $asset = ii_relatedAsset($original->elementId, Seeder::IMG_POSTER_FIELD);
    $link = LinkRecord::findOne(['tmdbId' => II_TMDB_ID, 'type' => 'poster']);
    expect($link->artworkSource)->toHaveLength(64);
    $link->artworkSource = null;
    expect($link->save())->toBeTrue();
    foreach (['reuse', 'refresh'] as $policy) {
        $s->artworkPolicy = $policy;
        FakeTmdb::injectMovie(II_TMDB_ID, FakeTmdb::fixture('movie-550.json'));
        FakeImages::inject(new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'image/png'], 'invalid'));
        $result = $service->import(II_TMDB_ID);
        expect(FakeImages::requestedUrls())->toHaveCount($policy === 'reuse' ? 0 : 1)
            ->and($result->warnings)->toHaveCount($policy === 'reuse' ? 0 : 1)
            ->and(ii_relatedAsset($result->elementId, Seeder::IMG_POSTER_FIELD)->id)->toBe($asset->id)
            ->and(LinkRecord::findOne($link->id)->elementId)->toBe($asset->id);
    }
    FakeTmdb::injectMovie(II_TMDB_ID, FakeTmdb::fixture('movie-550.json'));
    FakeImages::inject(FakeImages::pngResponse());
    $refreshed = $service->import(II_TMDB_ID);
    expect(ii_relatedAsset($refreshed->elementId, Seeder::IMG_POSTER_FIELD)->id)->not->toBe($asset->id)
        ->and(LinkRecord::findOne($link->id)->artworkSource)->toHaveLength(64);
});

it('reuses a linked file on retry after a failed movie save', function () {
    Plugin::$plugin->getSettings()->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster'];
    FakeImages::inject(FakeImages::pngResponse());
    $reject = static function (\yii\base\ModelEvent $event) {
        if ($event->sender->sectionId === Seeder::moviesSectionId()) {
            $event->isValid = false;
        }
    };
    $service = new ImportService();
    \yii\base\Event::on(Entry::class, Entry::EVENT_BEFORE_VALIDATE, $reject);
    try {
        $failure = $service->import(II_TMDB_ID);
        expect($failure->isSuccess())->toBeFalse();
    } finally {
        \yii\base\Event::off(Entry::class, Entry::EVENT_BEFORE_VALIDATE, $reject);
    }
    $link = LinkRecord::findOne(['tmdbId' => II_TMDB_ID, 'type' => 'poster']);
    expect($link)->not->toBeNull();
    FakeTmdb::injectMovie(II_TMDB_ID, FakeTmdb::fixture('movie-550.json'));
    FakeImages::inject();
    $retry = $service->import(II_TMDB_ID);
    expect($retry->isSuccess())->toBeTrue()
        ->and(ii_relatedAsset($retry->elementId, Seeder::IMG_POSTER_FIELD)->id)->toBe($link->elementId)
        ->and(FakeImages::requestedUrls())->toBe([])
        ->and(array_diff(FakeImages::snapshot(), $this->startingFiles))->toHaveCount(1);
});

it('blocks an implicit move of attached artwork when the title changes', function (bool $mapped) {
    $field = Seeder::movieEntryType()->getFieldLayout()->getFieldByHandle(Seeder::IMG_POSTER_FIELD);
    $original = [$field->restrictLocation, $field->restrictedLocationSource, $field->restrictedLocationSubpath];
    $root = 'mitest-' . bin2hex(random_bytes(6));
    $settings = Plugin::$plugin->getSettings();
    $service = new ImportService();
    $elements = Craft::$app->getElements();
    $deny = static function (craft\events\AuthorizationCheckEvent $event) {
        if ($event->element instanceof Asset) {
            $event->authorized = false;
        }
    };
    $identity = Craft::$app->getUser()->getIdentity();
    try {
        $field->restrictLocation = true;
        $field->restrictedLocationSource = $field->defaultUploadLocationSource;
        $field->restrictedLocationSubpath = "$root/{title}";
        $settings->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster', Seeder::IMG_BACKDROP_FIELD => 'poster'];
        FakeImages::inject(FakeImages::pngResponse());
        $first = $service->import(II_TMDB_ID);
        $asset = ii_relatedAsset($first->elementId, $field->handle);
        $path = $asset->getPath();
        expect($path)->toStartWith("$root/Fight-Club/")
            ->and(ii_relatedAsset($first->elementId, Seeder::IMG_BACKDROP_FIELD)->id)->toBe($asset->id);
        $settings->artworkPolicy = 'preserve';
        if (!$mapped) {
            $settings->imageMap = [];
        }
        Craft::$app->getUser()->setIdentity(craft\elements\User::find()->admin(true)->one());
        $elements->on(craft\services\Elements::EVENT_AUTHORIZE_SAVE, $deny);
        FakeTmdb::injectMovie(II_TMDB_ID, '{"title":"Renamed","poster_path":"/poster.jpg"}');
        $second = $service->import(II_TMDB_ID);
        expect(ii_relatedAsset($first->elementId, $field->handle)->getPath())->toBe($path)
            ->and(is_file(Seeder::uploadsPath() . '/' . $path))->toBeTrue()
            ->and($second->status)->toBe(ImportResult::STATUS_FAILED)
            ->and(Entry::find()->id($first->elementId)->status(null)->one()->title)->toBe('Fight Club');
    } finally {
        $elements->off(craft\services\Elements::EVENT_AUTHORIZE_SAVE, $deny);
        Craft::$app->getUser()->setIdentity($identity);
        [$field->restrictLocation, $field->restrictedLocationSource, $field->restrictedLocationSubpath] = $original;
        ii_removeFixtureFolder($root);
    }
})->with([true, false]);

it('uses the final slug folder when another movie owns the requested URI', function (bool $restricted) {
    $siteId = Craft::$app->getSites()->getPrimarySite()->id;
    $site = Craft::$app->getEntries()->getSectionById(Seeder::moviesSectionId())->getSiteSettings()[$siteId];
    $field = Seeder::movieEntryType()->getFieldLayout()->getFieldByHandle(Seeder::IMG_POSTER_FIELD);
    $original = [
        $site->hasUrls, $site->uriFormat, $field->restrictLocation, $field->restrictedLocationSource,
        $field->restrictedLocationSubpath, $field->defaultUploadLocationSubpath,
    ];
    $root = 'mitest-' . bin2hex(random_bytes(6));
    try {
        $site->hasUrls = true;
        $site->uriFormat = "$root/{slug}";
        $existing = Seeder::movieEntry('Fight Club');
        $existing->slug = 'fight-club';
        expect(Craft::$app->getElements()->saveElement($existing))->toBeTrue()
            ->and($existing->uri)->toBe("$root/fight-club");

        $field->restrictLocation = $restricted;
        $field->restrictedLocationSource = $field->defaultUploadLocationSource;
        $field->restrictedLocationSubpath = $field->defaultUploadLocationSubpath = "$root/{slug}";
        Plugin::$plugin->getSettings()->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster'];
        FakeImages::inject(FakeImages::pngResponse());
        $result = (new ImportService())->import(II_TMDB_ID);
        expect($result->status)->toBe(ImportResult::STATUS_CREATED)
            ->and($result->warnings)->toBe([]);
        $entry = Entry::find()->id($result->elementId)->status(null)->one();
        $asset = ii_relatedAsset($result->elementId, $field->handle);
        expect($entry->slug)->toBe('fight-club-2')
            ->and($asset->getPath())->toBe("$entry->uri/$asset->filename")
            ->and(FakeImages::requestedUrls())->toHaveCount(1);
    } finally {
        [
            $site->hasUrls, $site->uriFormat, $field->restrictLocation, $field->restrictedLocationSource,
            $field->restrictedLocationSubpath, $field->defaultUploadLocationSubpath,
        ] = $original;
        ii_removeFixtureFolder($root);
    }
})->with([false, true]);
