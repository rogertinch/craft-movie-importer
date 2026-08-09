<?php

use Craft;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\records\LinkRecord;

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

    // Use an existing element id so the FK is satisfied; the row rolls back anyway.
    $elementId = (int)(\craft\elements\Entry::find()->status(null)->ids()[0] ?? 0);

    $link = new LinkRecord();
    $link->tmdbId = 999999001;
    $link->elementId = $elementId;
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
