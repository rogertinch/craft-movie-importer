<?php

use craft\elements\Entry;
use craft\elements\User;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\tests\Integration\Support\Seeder;
use tinch\movieimporter\web\EntryIndexHook;

/**
 * The gate in front of the entries-index entry point. Registration itself is
 * not exercised here — CpAsset asks the request for the client OS and this
 * suite boots a console app — so every decision lives in destinationFor(),
 * which is fully tested, and handle() is left as the thin registering wrapper.
 */
beforeEach(function () {
    // Start from a known settings baseline; the settings model is an
    // in-memory singleton whose mutations aren't rolled back with the DB
    // transaction.
    Plugin::$plugin->getSettings()->defaultSectionId = null;

    $this->hook = new EntryIndexHook();
    $this->section = Craft::$app->getEntries()->getSectionById(Seeder::moviesSectionId());
    Plugin::$plugin->getSettings()->defaultSectionId = $this->section->id;
});

afterEach(function () {
    Craft::$app->getUser()->setIdentity(null);
    Plugin::$plugin->getSettings()->defaultSectionId = null;
});

function eih_context(array $overrides = []): array
{
    return array_merge([
        'elementType' => Entry::class,
        'context' => 'index',
    ], $overrides);
}

it('offers the entry point on the entries index when a destination is configured', function () {
    $admin = User::find()->admin(true)->status(null)->one();
    expect($admin)->not->toBeNull();
    Craft::$app->getUser()->setIdentity($admin);

    expect($this->hook->destinationFor(eih_context())?->id)->toBe($this->section->id);
});

it('stays out of every other element type’s index', function () {
    $admin = User::find()->admin(true)->status(null)->one();
    expect($admin)->not->toBeNull();
    Craft::$app->getUser()->setIdentity($admin);

    // The hook fires for assets, categories and users too — they share the
    // layout. A film importer belongs on none of them.
    expect($this->hook->destinationFor(eih_context(['elementType' => craft\elements\Asset::class])))->toBeNull();
    expect($this->hook->destinationFor(eih_context(['elementType' => User::class])))->toBeNull();
});

it('refuses a non-index context', function () {
    $admin = User::find()->admin(true)->status(null)->one();
    expect($admin)->not->toBeNull();
    Craft::$app->getUser()->setIdentity($admin);

    // This is defence-in-depth, not a proof that modals are excluded by this
    // check: element selector modals never render _layouts/elementindex at
    // all (they're assembled client-side from element-indexes/* responses),
    // so this hook never fires for one, and Craft's own handler on this same
    // hook always forces context to 'index' before ours runs anyway (see the
    // class docblock, citing View.php:380/2656). This test just pins that the
    // guard still refuses a non-'index' context if one is ever passed
    // directly, the way this test does.
    expect($this->hook->destinationFor(eih_context(['context' => 'modal'])))->toBeNull();
});

it('refuses a context with no element type at all', function () {
    $admin = User::find()->admin(true)->status(null)->one();
    expect($admin)->not->toBeNull();
    Craft::$app->getUser()->setIdentity($admin);

    // Not a state production traffic can reach: Craft's own handler on this
    // hook reads $context['elementType'] with no null-coalesce (View.php:2653)
    // and would fatal before ours ever ran. This guards destinationFor()
    // against direct calls with a malformed context, like this test's.
    expect($this->hook->destinationFor([]))->toBeNull();
});

it('offers nothing when the plugin has not been configured', function () {
    $admin = User::find()->admin(true)->status(null)->one();
    expect($admin)->not->toBeNull();
    Craft::$app->getUser()->setIdentity($admin);
    Plugin::$plugin->getSettings()->defaultSectionId = null;

    expect($this->hook->destinationFor(eih_context()))->toBeNull();
});

it('offers nothing when the configured section has since been deleted', function () {
    $admin = User::find()->admin(true)->status(null)->one();
    expect($admin)->not->toBeNull();
    Craft::$app->getUser()->setIdentity($admin);
    Plugin::$plugin->getSettings()->defaultSectionId = 999999;

    expect($this->hook->destinationFor(eih_context()))->toBeNull();
});

it('offers nothing to a user who cannot save entries in the destination', function () {
    // The endpoints already refuse this user (BaseController::requireImportPermission).
    // Showing them a button that leads to a 403 is a worse way to say so.
    Craft::$app->getUser()->setIdentity(null);

    expect($this->hook->destinationFor(eih_context()))->toBeNull();
});

it('returns nothing when the user lacks permission', function () {
    // This pins the refused path: when permission is denied, handle() returns
    // null early at the permission gate and never reaches registerAssetBundle()
    // or registerHtml(). The live path cannot be exercised here — handle()
    // pulls in CpAsset, which asks the request for the client OS, and this
    // suite boots a console app — so every decision lives in destinationFor(),
    // which is fully tested, and handle() is left as the thin registering wrapper.
    Craft::$app->getUser()->setIdentity(null);
    $context = eih_context();

    expect($this->hook->handle($context))->toBeNull();
});
