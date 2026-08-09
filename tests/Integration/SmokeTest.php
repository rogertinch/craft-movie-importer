<?php

use Craft;
use craft\elements\Entry;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\LinkRecord;
use tinch\movieimporter\tests\Integration\Support\Seeder;

it('boots a real Craft app with the plugin installed', function () {
    expect(Craft::$app)->not->toBeNull();
    expect(Plugin::$plugin)->not->toBeNull();
    expect(Craft::$app->getPlugins()->getPlugin('movie-importer'))->not->toBeNull();
});

it('can query the plugin links table', function () {
    // A real query against the real schema — proves DB connectivity + the
    // ActiveRecord table resolves. Count is whatever the testsite holds.
    expect(LinkRecord::find()->count())->toBeGreaterThanOrEqual(0);
});

it('rolls back per-test writes then sees no leak', function () {
    $siteId = Craft::$app->getSites()->getPrimarySite()->id;
    $before = LinkRecord::find()->count();

    // Create a throwaway entry to satisfy the elementId FK. Self-contained rather
    // than borrowing a pre-existing entry, so the suite doesn't assume the install
    // already holds one — a fresh CI Craft install has none (the DDEV testsite
    // happens to). It rolls back with the per-test transaction like everything else.
    $entry = new Entry();
    $entry->sectionId = Seeder::moviesSectionId();
    $entry->typeId = Craft::$app->getEntries()->getEntryTypeByHandle(Seeder::moviesEntryTypeHandle())->id;
    $entry->title = 'MI Smoke Fixture';
    // Assert the save so a failure surfaces here, not as an opaque FK violation
    // on $link->save() below (elementId would be null).
    expect(Craft::$app->getElements()->saveElement($entry, false))->toBeTrue();

    $link = new LinkRecord();
    $link->tmdbId = 999999001;
    $link->elementId = (int)$entry->id;
    $link->type = LinkRecord::TYPE_MOVIE;
    $link->siteId = $siteId;
    $link->lastImported = new DateTime();
    $link->save(false);

    expect(LinkRecord::find()->count())->toBe($before + 1);
    expect(LinkRecord::find()->where(['tmdbId' => 999999001])->exists())->toBeTrue();
});

it('sees no leaked row from the previous test (rollback worked)', function () {
    expect(LinkRecord::find()->where(['tmdbId' => 999999001])->exists())->toBeFalse();
});
