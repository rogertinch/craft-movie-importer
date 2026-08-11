<?php

use craft\web\View;
use tinch\movieimporter\models\ImportState;

/**
 * The search partial carries the whole CP interaction — markup, styles and the
 * behaviour script — and Twig errors in it are invisible to `php -l`. Render it
 * for real so a broken tag or filter fails here rather than in an editor's face.
 *
 * index.twig is not rendered directly: it extends _layouts/cp, which needs a
 * full CP request context. The partial is where all of this template's own
 * content lives.
 */
function str_render(array $vars = []): string
{
    return Craft::$app->getView()->renderTemplate(
        'movie-importer/_search-modal',
        $vars,
        View::TEMPLATE_MODE_CP,
    );
}

it('renders the search partial without error', function () {
    $html = str_render();

    expect($html)->toBeString();
    expect($html)->toContain('id="movie-importer-search"');
    expect($html)->toContain('id="movie-importer-query"');
    expect($html)->toContain('id="movie-importer-results"');
});

it('labels the search landmark so it is distinguishable from the CP’s own', function () {
    expect(str_render())->toContain('aria-label="Movie search"');
});

it('puts live status above the results and the standing explanation below them', function () {
    $html = str_render();

    $status = strpos($html, 'id="movie-importer-status"');
    $results = strpos($html, 'id="movie-importer-results"');
    $help = strpos($html, 'mi-search__help');

    // Feedback belongs next to the control that produced it; the boilerplate
    // that never changes does not sit between them.
    expect($status)->toBeLessThan($results);
    expect($results)->toBeLessThan($help);
});

it('renders the review link only when a review URL is supplied', function () {
    expect(str_render(['reviewUrl' => '/admin/entries/movies']))
        ->toContain('href="/admin/entries/movies"');

    expect(str_render())->not->toContain('Open Entries');
});

it('registers the behaviour script with the status endpoint and no leftover Twig', function () {
    str_render();
    $body = Craft::$app->getView()->getBodyHtml();

    expect($body)->toContain('movie-importer/status');
    expect($body)->toContain('movie-importer/import');
    expect($body)->toContain('movie-importer/search');
    // The one Twig expression in the script (the type hint) must have been
    // interpolated, not emitted raw.
    expect($body)->toContain('Type at least two characters to search.');
    expect($body)->not->toContain('{{');
});

it('speaks the same state vocabulary the server does', function () {
    str_render();
    $body = Craft::$app->getView()->getBodyHtml();

    // These four strings are the wire contract, not internal names: the server
    // produces them (ImportState) and the script's STATES table keys on them, so
    // a rename on one side alone silently routes every row to the pending
    // fallback. That makes this the one source-text assertion worth keeping —
    // it pins an interface, not an implementation detail.
    foreach ([
        ImportState::IMPORTED,
        ImportState::FAILED,
        ImportState::NOTHING_IMPORTED,
        ImportState::PENDING,
    ] as $state) {
        expect($body)->toContain("'{$state}'");
    }
});
