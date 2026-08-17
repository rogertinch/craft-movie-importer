<?php

use craft\elements\Asset;
use craft\elements\Entry;
use GuzzleHttp\Psr7\Response;
use tinch\movieimporter\models\ImportResult;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\services\ImportService;
use tinch\movieimporter\tests\Integration\Support\FakeImages;
use tinch\movieimporter\tests\Integration\Support\FakeTmdb;
use tinch\movieimporter\tests\Integration\Support\Seeder;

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
    $s->genreSectionId = null;
    $s->genreEntryTypeHandle = null;
    $s->genreFieldHandle = null;
}

beforeEach(function () {
    ii_configure();
    FakeImages::wipeUploads();
    FakeTmdb::inject(FakeTmdb::fixture('movie-550.json'));
    FakeTmdb::injectConfig();
});

afterEach(function () {
    FakeImages::wipeUploads();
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
    FakeImages::inject(new Response(200, ['Content-Type' => 'image/png'], FakeImages::png()));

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
    FakeImages::inject(new Response(200, ['Content-Type' => 'image/png'], FakeImages::png()));

    $result = (new ImportService())->import(II_TMDB_ID);

    expect(ii_relatedAsset((int)$result->elementId, Seeder::IMG_POSTER_FIELD)->filename)
        ->toBe('tmdb-' . II_TMDB_ID . '-poster.png');
});

it('writes a poster link row distinct from the movie link row', function () {
    Plugin::$plugin->getSettings()->imageMap = [Seeder::IMG_POSTER_FIELD => 'poster'];
    FakeImages::inject(new Response(200, ['Content-Type' => 'image/png'], FakeImages::png()));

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
