<?php

use craft\web\View;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\tests\Integration\Support\Seeder;

/**
 * The CP index has two shapes — the search UI, and the explain-yourself state a
 * fresh install lands on — and only one of them was ever reachable in a test.
 * Render both for real; Twig errors here are invisible to `php -l`.
 *
 * index.twig extends _layouts/cp, which needs a full CP request context, so the
 * block is rendered on its own rather than through the layout.
 */
function itr_render(array $vars): string
{
    // Read from the plugin's own base path rather than an alias: the test site
    // installs this via a Composer path repo, so @tinch/movieimporter resolves
    // into vendor/ while the source being tested lives at getBasePath().
    $source = file_get_contents(Plugin::$plugin->getBasePath() . '/templates/index.twig');

    // Strip the layout wrapper — _layouts/cp needs a full CP request context —
    // leaving the block body, which is all of this template's own content.
    $body = preg_replace(
        ['/\{%\s*extends[^%]+%\}/', '/\{%\s*set title[^%]+%\}/', '/\{%\s*block content\s*%\}/', '/\{%\s*endblock\s*%\}/'],
        '',
        $source,
    );

    return Craft::$app->getView()->renderString($body, $vars, View::TEMPLATE_MODE_CP);
}

it('renders the search UI when a destination section is configured', function () {
    $html = itr_render([
        'section' => Craft::$app->getEntries()->getSectionById(
            Seeder::moviesSectionId(),
        ),
        'reviewUrl' => '/admin/entries/movies',
    ]);

    // The mount contract, not an id — the partial's default id prefix is now
    // unique per render, and this attribute is what the script actually binds.
    expect($html)->toContain('data-movie-importer-search');
    expect($html)->not->toContain('mi-empty');
});

it('explains itself instead of refusing when nothing is configured', function () {
    // This is the path that used to throw a raw Yii 403 straight from the nav
    // item the install had just added.
    $html = itr_render([
        'section' => null,
        'sectionMissing' => false,
        'canConfigure' => true,
        'settingsUrl' => '/admin/settings/plugins/movie-importer',
    ]);

    expect($html)->toContain('isn’t set up yet');
    expect($html)->toContain('/admin/settings/plugins/movie-importer');
    expect($html)->toContain('Go to settings');
    expect($html)->not->toContain('data-movie-importer-search');
});

it('distinguishes a deleted section from a never-configured one', function () {
    // The fix differs — pick a new one versus pick one — so the copy must too.
    $html = itr_render([
        'section' => null,
        'sectionMissing' => true,
        'canConfigure' => true,
        'settingsUrl' => '/admin/settings/plugins/movie-importer',
    ]);

    expect($html)->toContain('no longer exists');
    expect($html)->not->toContain('isn’t set up yet');
});

it('points a non-admin at an administrator rather than a settings screen', function () {
    // Plugin settings are an admin surface, and read-only when admin changes are
    // disallowed; linking someone to a screen they cannot act on is worse than
    // telling them who can.
    $html = itr_render([
        'section' => null,
        'sectionMissing' => false,
        'canConfigure' => false,
        'settingsUrl' => '/admin/settings/plugins/movie-importer',
    ]);

    expect($html)->toContain('An administrator needs to');
    expect($html)->not->toContain('Go to settings');
    expect($html)->not->toContain('/admin/settings/plugins/movie-importer');
});

it('keeps a saved warning and safe edit link visible on a read-only deployment with missing credentials', function () {
    $html = itr_render([
        'section' => null, 'setupIssue' => 'Missing API key', 'readOnlyAdmin' => true, 'canConfigure' => false,
        'recentImports' => [[
            'title' => '<b>Movie</b>', 'tmdbId' => 123, 'submitted' => new DateTime(), 'editUrl' => '/edit',
            'state' => 'imported', 'reason' => 'warnings', 'warningSummary' => 'Check <b>Logo</b>.',
        ]],
    ]);
    expect($html)->toContain('read-only here', 'Missing API key', 'Saved with warnings', '&lt;b&gt;Movie&lt;/b&gt;', 'Check &lt;b&gt;Logo&lt;/b&gt;.', 'href="/edit"')
        ->not->toContain('Go to settings', 'data-movie-importer-search');
});
