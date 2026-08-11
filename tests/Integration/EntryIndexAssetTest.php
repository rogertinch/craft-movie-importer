<?php

use craft\web\assets\cp\CpAsset;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\web\assets\entryindex\EntryIndexAsset;
use tinch\movieimporter\web\assets\search\SearchAsset;

/**
 * Read from the plugin's own base path rather than an alias: the test site
 * installs this via a Composer path repo, so @tinch/movieimporter resolves into
 * vendor/ while the source being tested lives at getBasePath().
 */
function eia_asset(string $file): string
{
    $path = Plugin::$plugin->getBasePath() . '/web/assets/entryindex/dist/' . $file;

    expect($path)->toBeReadableFile();

    return file_get_contents($path);
}

it('ships the asset files its bundle declares', function () {
    $bundle = new EntryIndexAsset();

    expect($bundle->js)->toBe(['entry-index.js']);
    expect($bundle->css)->toBe(['entry-index.css']);

    foreach ([...$bundle->js, ...$bundle->css] as $file) {
        expect(eia_asset($file))->not->toBe('');
    }
});

it('depends on the search bundle rather than duplicating it', function () {
    // The whole point of the extraction: one module, two mounts. If this
    // dependency is dropped, the slideout boots into a script that isn't there.
    expect((new EntryIndexAsset())->depends)->toContain(SearchAsset::class);
});

it('depends on the CP bundle for Craft and Garnish globals', function () {
    // entry-index.js reaches for Craft.Slideout and Garnish.on at load.
    expect((new EntryIndexAsset())->depends)->toContain(CpAsset::class);
});

it('publishes its assets through Craft rather than only existing on disk', function () {
    $bundle = new EntryIndexAsset();
    [$url] = Craft::$app->getAssetManager()->publish($bundle->sourcePath);

    expect($url)->toBeString()->not->toBe('');
});

it('keeps PHP out of the published directory', function () {
    // Sources live under dist/ following Craft's own bundles, so publishing
    // never copies the bundle class into cpresources.
    $bundle = new EntryIndexAsset();

    expect(glob($bundle->sourcePath . '/*.php'))->toBe([]);
});
