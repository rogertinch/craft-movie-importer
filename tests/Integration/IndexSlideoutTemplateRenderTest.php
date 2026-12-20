<?php

use craft\web\View;

/**
 * The entries-index mount ships as an inert <template> rendered into every
 * entries-index page. Twig errors in it are invisible to `php -l`, and the
 * inertness is load-bearing rather than cosmetic: search.js auto-boots across
 * the whole document, and a mount it could see would steal focus on every
 * page load.
 */
function ist_render(array $vars = []): string
{
    return Craft::$app->getView()->renderTemplate(
        'movie-importer/_index-slideout',
        array_merge(['sectionHandle' => 'movies'], $vars),
        View::TEMPLATE_MODE_CP,
    );
}

it('renders without error', function () {
    expect(ist_render())->toBeString()->toContain('<template');
});

it('wraps the mount in a template element so it stays inert until cloned', function () {
    $html = ist_render();

    // The search root must not be reachable by a document-wide query, which is
    // exactly what a <template> guarantees — hence the ordering assertion
    // rather than a mere "contains" on both.
    expect($html)->toContain('data-movie-importer-slideout');
    expect(strpos($html, '<template'))
        ->toBeLessThan(strpos($html, 'data-movie-importer-search'));
    expect($html)->toContain('</template>');
});

it('carries the destination section handle the button gates on', function () {
    expect(ist_render(['sectionHandle' => 'films']))
        ->toContain('data-mi-section-handle="films"');
});

it('escapes the section handle', function () {
    expect(ist_render(['sectionHandle' => 'a"b']))->not->toContain('data-mi-section-handle="a"b"');
});

it('includes the same search partial the nav page uses', function () {
    $html = ist_render();

    // The mount contract search.js binds to. If this drifts, the slideout
    // renders and does nothing.
    expect($html)->toContain('data-movie-importer-search');
    expect($html)->toContain('data-mi-query');
    expect($html)->toContain('data-mi-status');
    expect($html)->toContain('data-mi-results');
});

it('gives the slideout an accessible name', function () {
    expect(ist_render())->toContain('New Movie Import entry');
});

it('explains the publishing and overwrite rules to authors in IndexSlideoutTemplate', function () {
    $html = ist_render();
    expect($html)->toContain('data-mi-import-rules', 'New movies start disabled', 'new people and genres start enabled',
        'live entries', 'title', 'Missing values', 'linked files', 'manual headshots');
});
