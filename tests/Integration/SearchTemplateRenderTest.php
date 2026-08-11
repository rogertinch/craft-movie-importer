<?php

use craft\web\View;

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

it('kicks off a queue runner after queuing an import', function () {
    str_render();

    // Craft only auto-starts a runner from non-AJAX site requests
    // (craft\queue\Queue::push), and importing is a CP AJAX request — so without
    // this call the job can sit unclaimed indefinitely. Found by a live run, not
    // by review: the first import happened to get a runner and the second did not.
    expect(Craft::$app->getView()->getBodyHtml())->toContain('Craft.cp.runQueue()');
});

it('offers a next step from every recoverable terminal state', function () {
    str_render();
    $body = Craft::$app->getView()->getBodyHtml();

    // A row that resolves must never be a dead end. Success links to the entry;
    // a failure can be re-queued; a job that outlived the poll schedule can be
    // chased. "Nothing imported" is deliberately actionless — TMDB had no movie
    // for that id, and retrying will not change that.
    expect($body)->toContain('Edit entry');
    expect($body)->toContain('Retry import');
    expect($body)->toContain('Check again');
});
