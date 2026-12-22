<?php

use craft\web\View;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\web\assets\bulk\BulkAsset;
use tinch\movieimporter\web\assets\importtracker\ImportTrackerAsset;

/**
 * bulk.twig extends Craft's CP layout, which needs a full CP request context.
 * Render the block body itself so these tests exercise the template's markup
 * contract without rebuilding Craft's layout in the integration harness.
 */
function bit_render(array $vars): string
{
    $source = file_get_contents(Plugin::$plugin->getBasePath() . '/templates/bulk.twig');
    $body = preg_replace(
        [
            '/\{%\s*extends[^%]+%\}/',
            '/\{%\s*set title[^%]+%\}/',
            '/\{%\s*set tabs[^%]+%\}/',
            '/\{%\s*set selectedTab[^%]+%\}/',
            '/\{%\s*block content\s*%\}/',
            '/\{%\s*endblock\s*%\}/',
        ],
        '',
        $source,
    );

    return Craft::$app->getView()->renderString($body, $vars, View::TEMPLATE_MODE_CP);
}

it('renders labelled paste and review regions without inline behavior', function () {
    $html = bit_render([
        'section' => Craft::$app->getEntries()->getSectionById(\tinch\movieimporter\tests\Integration\Support\Seeder::moviesSectionId()),
        'idPrefix' => 'mi-bulk-fixed-',
    ]);

    expect($html)->toContain('data-movie-importer-bulk', 'title: 1917');
    expect($html)->toContain('role="region" aria-labelledby="mi-bulk-fixed-input-label"');
    expect($html)->toContain('id="mi-bulk-fixed-input-label" for="mi-bulk-fixed-input"');
    expect($html)->toContain('for="mi-bulk-fixed-input"');
    expect($html)->toContain('aria-describedby="mi-bulk-fixed-help mi-bulk-fixed-session mi-bulk-fixed-count mi-bulk-fixed-status"');
    expect($html)->toContain('id="mi-bulk-fixed-session"');
    expect($html)->toContain('id="mi-bulk-fixed-count" data-mi-bulk-count');
    expect($html)->toContain('id="mi-bulk-fixed-status" role="alert" data-mi-bulk-status');
    expect($html)->toContain('data-mi-bulk-review');
    expect($html)->toContain('role="region" aria-labelledby="mi-bulk-fixed-review-heading" data-mi-bulk-review-view');
    expect($html)->toContain('id="mi-bulk-fixed-review-heading"');
    expect($html)->toContain('data-mi-bulk-edit');
    expect($html)->toContain('data-mi-bulk-batch-status');
    expect($html)->toContain('role="status" aria-live="polite" tabindex="-1" data-mi-bulk-summary');
    expect($html)->toContain('class="mi-bulk__review-tools"');
    expect($html)->toContain('aria-controls="mi-bulk-fixed-review-results" aria-pressed="false" data-mi-bulk-toggle');
    expect($html)->toContain('id="mi-bulk-fixed-review-results" class="mi-bulk__results"');
    expect($html)->toContain('data-mi-bulk-reimport-warning');
    expect($html)->toContain('data-mi-bulk-import');
    expect(substr_count($html, 'aria-live="polite"'))->toBe(1);
    expect($html)->not->toContain('<script');
    expect($html)->not->toContain('<style');
});

it('renders unique IDs for the paste, review, and action controls', function () {
    $html = bit_render([
        'section' => Craft::$app->getEntries()->getSectionById(\tinch\movieimporter\tests\Integration\Support\Seeder::moviesSectionId()),
        'idPrefix' => 'mi-bulk-fixed-',
    ]);

    preg_match_all('/\sid="([^"]+)"/', $html, $matches);

    expect($matches[1])->toContain(
        'mi-bulk-fixed-input',
        'mi-bulk-fixed-review-heading',
        'mi-bulk-fixed-review-action',
        'mi-bulk-fixed-edit-action',
        'mi-bulk-fixed-import-action',
    );
    expect($matches[1])->toHaveCount(count(array_unique($matches[1])));
});

it('ships and publishes the bulk asset files declared by its bundle', function () {
    $bundle = new BulkAsset();

    expect($bundle->css)->toBe(['bulk-import.css']);
    expect($bundle->js)->toBe(['bulk-model.js', 'bulk-import.js']);
    expect($bundle->depends)->toContain(ImportTrackerAsset::class);

    foreach ([...$bundle->css, ...$bundle->js] as $file) {
        $path = $bundle->sourcePath . '/' . $file;
        expect($path)->toBeReadableFile();
        expect(file_get_contents($path))->not->toBe('');
    }

    [$url] = Craft::$app->getAssetManager()->publish($bundle->sourcePath);
    expect($url)->toBeString()->not->toBe('');
});

it('registers every server-rendered bulk string in the English catalogue', function () {
    $translations = require Plugin::$plugin->getBasePath() . '/translations/en/movie-importer.php';

    foreach ([
        'Search',
        'Bulk import',
        'Paste movies',
        'One movie per line. Use a title, Title (Year), TMDB ID, or TMDB movie URL. Maximum 50.',
        'Your pasted list and review choices stay in this browser tab until you queue them.',
        'Review movies',
        'Edit pasted list',
        'Import ready movies',
    ] as $string) {
        expect($translations)->toHaveKey($string);
    }
});

it('registers every string the bulk script asks Craft to translate', function () {
    $path = Plugin::$plugin->getBasePath() . '/web/assets/bulk/dist/bulk-import.js';
    $js = file_get_contents($path);

    preg_match_all("/(?<![\w.])t\(\s*'((?:[^'\\\\]|\\\\.)*)'/", $js, $matches);

    expect($matches[1])->not->toBeEmpty();

    $used = array_unique(array_map('stripslashes', $matches[1]));
    $registered = BulkAsset::translations();

    foreach ($used as $string) {
        expect($registered)->toContain($string);
    }
});

it('registers no client string the bulk script has stopped using', function () {
    $path = Plugin::$plugin->getBasePath() . '/web/assets/bulk/dist/bulk-import.js';
    $js = file_get_contents($path);

    foreach (BulkAsset::translations() as $string) {
        expect($js)->toContain(addcslashes($string, "'\\"));
    }
});

it('includes every registered bulk client string in the English catalogue', function () {
    $translations = require Plugin::$plugin->getBasePath() . '/translations/en/movie-importer.php';

    foreach (BulkAsset::translations() as $string) {
        expect($translations)->toHaveKey($string);
    }
});

it('explains the publishing and overwrite rules to authors in BulkTemplate', function () {
    $html = bit_render(['section' => true, 'idPrefix' => 'review-']);
    expect($html)->toContain('data-mi-import-rules', 'New movies start disabled', 'new people and genres start enabled',
        'live entries', 'title', 'Missing values', 'linked files', 'manual headshots');
});
