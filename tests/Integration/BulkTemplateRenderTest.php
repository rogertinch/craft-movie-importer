<?php

use craft\web\View;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\web\assets\bulk\BulkAsset;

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

    expect($html)->toContain('data-movie-importer-bulk');
    expect($html)->toContain('role="region" aria-labelledby="mi-bulk-fixed-input-label"');
    expect($html)->toContain('id="mi-bulk-fixed-input-label" for="mi-bulk-fixed-input"');
    expect($html)->toContain('for="mi-bulk-fixed-input"');
    expect($html)->toContain('aria-describedby="mi-bulk-fixed-help mi-bulk-fixed-count mi-bulk-fixed-status"');
    expect($html)->toContain('id="mi-bulk-fixed-count" role="status" aria-live="polite" data-mi-bulk-count');
    expect($html)->toContain('data-mi-bulk-review');
    expect($html)->toContain('role="region" aria-labelledby="mi-bulk-fixed-review-heading" data-mi-bulk-review-view');
    expect($html)->toContain('id="mi-bulk-fixed-review-heading"');
    expect($html)->not->toContain('<script');
    expect($html)->not->toContain('<style');
});

it('ships and publishes the bulk asset files declared by its bundle', function () {
    $bundle = new BulkAsset();

    expect($bundle->css)->toBe(['bulk-import.css']);
    expect($bundle->js)->toBe(['bulk-model.js', 'bulk-import.js']);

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
        'Review movies',
        'Edit pasted list',
    ] as $string) {
        expect($translations)->toHaveKey($string);
    }
});
