<?php

use craft\web\View;
use tinch\movieimporter\models\ImportState;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\web\assets\importtracker\ImportTrackerAsset;
use tinch\movieimporter\web\assets\search\SearchAsset;

/**
 * The search partial carries the CP interaction's markup, and Twig errors in it
 * are invisible to `php -l`. Render it for real so a broken tag or filter fails
 * here rather than in an editor's face.
 *
 * index.twig is not rendered directly: it extends _layouts/cp, which needs a
 * full CP request context. The partial is where all of this template's own
 * content lives.
 *
 * The behaviour script no longer lives in the template, so the assertions that
 * used to read it out of getBodyHtml() now read the shipped file instead. That
 * is a strictly better pin: it tests the artifact the browser runs, rather than
 * a rendering of it.
 */
function str_render(array $vars = []): string
{
    return Craft::$app->getView()->renderTemplate(
        'movie-importer/_search-modal',
        $vars,
        View::TEMPLATE_MODE_CP,
    );
}

/**
 * Read from the plugin's own base path rather than an alias: the test site
 * installs this via a Composer path repo, so @tinch/movieimporter resolves into
 * vendor/ while the source being tested lives at getBasePath().
 */
function str_asset(string $file, string $bundle = 'search'): string
{
    $path = Plugin::$plugin->getBasePath() . '/web/assets/' . $bundle . '/dist/' . $file;

    expect($path)->toBeReadableFile();

    return file_get_contents($path);
}

it('renders the search partial without error', function () {
    $html = str_render(['idPrefix' => 'mi-fixed-']);

    expect($html)->toBeString();
    expect($html)->toContain('id="mi-fixed-search"');
    expect($html)->toContain('id="mi-fixed-query"');
    expect($html)->toContain('id="mi-fixed-results"');
});

it('labels the search landmark so it is distinguishable from the CP’s own', function () {
    expect(str_render())->toContain('aria-label="Movie search"');
});

it('puts live status above the results and the standing explanation below them', function () {
    $html = str_render(['idPrefix' => 'mi-fixed-']);

    $status = strpos($html, 'id="mi-fixed-status"');
    $results = strpos($html, 'id="mi-fixed-results"');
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

it('carries markup only — no inline behaviour or styles', function () {
    // The whole point of the extraction: a second mount point cannot share a
    // script that only exists as a rendering of one template, and neither test
    // suite can execute a {% js %} block. If either block comes back, the
    // duplication it forces comes back with it.
    $html = str_render();

    expect($html)->not->toContain('<script');
    expect($html)->not->toContain('<style');
    expect($html)->not->toContain('addEventListener');
});

it('exposes the mount contract the script binds to', function () {
    // The script finds its parts by data attribute within a root, not by
    // document-wide id lookup, so that a second mount (the entries-index
    // slideout) can boot its own instance without colliding. These attributes
    // are that contract; renaming one here alone leaves a dead search box.
    $html = str_render();

    expect($html)->toContain('data-movie-importer-search');
    expect($html)->toContain('data-mi-query');
    expect($html)->toContain('data-mi-status');
    expect($html)->toContain('data-mi-results');
});

it('namespaces its ids so a second mount cannot collide', function () {
    $html = str_render(['idPrefix' => 'mi-slideout-']);

    expect($html)->toContain('id="mi-slideout-query"');
    expect($html)->not->toContain('id="movie-importer-query"');
});

it('gives each render a unique id prefix by default', function () {
    // Ids exist only to wire ARIA, and ARIA references resolve document-wide:
    // two mounts sharing a prefix would point mount 2's <label for> and
    // aria-describedby at mount 1's elements. Craft's own macros default to a
    // unique id for exactly this reason (_includes/forms.twig:215). A fixed
    // default would make the collision the *easy* path, on a partial whose
    // whole point is being mountable twice.
    preg_match('/id="([^"]*)search"/', str_render(), $first);
    preg_match('/id="([^"]*)search"/', str_render(), $second);

    expect($first[1])->not->toBe($second[1]);

    // Still internally consistent within one render.
    $html = str_render();
    preg_match('/id="([^"]*)search"/', $html, $m);
    expect($html)->toContain('id="' . $m[1] . 'query"');
    expect($html)->toContain('for="' . $m[1] . 'query"');
    expect($html)->toContain('aria-describedby="' . $m[1] . 'status"');
    expect($html)->toContain('data-mi-id-prefix="' . $m[1] . '"');
});

it('ships the asset files its bundle declares', function () {
    $bundle = new SearchAsset();

    expect($bundle->js)->toContain('search.js');
    expect($bundle->css)->toContain('search.css');
    expect($bundle->depends)->toContain(ImportTrackerAsset::class);

    // Declaring a file the bundle cannot publish is a 404 in the CP and a dead
    // search box, and nothing else in the suite would notice.
    foreach ([...$bundle->js, ...$bundle->css] as $file) {
        expect($bundle->sourcePath . '/' . $file)->toBeReadableFile();
    }
});

it('publishes its assets through Craft rather than only existing on disk', function () {
    // The file-existence check above is self-consistent: it reads the same
    // sourcePath Craft would. This asserts the step that can fail for reasons
    // no static check sees — Craft actually resolving and publishing the
    // directory into cpresources, which is where a path-repo symlink or a
    // permissions problem would surface.
    //
    // Publishing is as far as this suite reaches. Registering the bundle pulls
    // in its CpAsset dependency, which calls getClientOs() on the request, and
    // this suite boots a *console* app — so "DefaultController registers it"
    // stays browser-verified, not automated.
    [$dir, $url] = Craft::$app->getAssetManager()->publish((new SearchAsset())->sourcePath);

    expect($url)->toBeString()->not->toBeEmpty();
    expect($dir . '/search.js')->toBeReadableFile();
    expect($dir . '/search.css')->toBeReadableFile();
});

it('targets the three endpoints the controllers expose', function () {
    $search = str_asset('search.js');
    $tracker = str_asset('import-tracker.js', 'importtracker');

    expect($search)->toContain('movie-importer/search');
    expect($search)->toContain('MovieImporterImportTracker.submit');
    expect($search)->toContain('MovieImporterImportTracker.watch');
    // Search handles errors through onSubmitError, but the reusable tracker
    // promise still rejects honestly for other callers. This terminal catch
    // keeps the callback-only Search consumer from creating an unhandled rejection.
    expect($search)->toContain('}).catch(function () {});');
    expect($tracker)->toContain('movie-importer/import');
    expect($tracker)->toContain('movie-importer/status');
});

it('speaks the same state vocabulary the server does', function () {
    $js = str_asset('search.js');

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
        expect($js)->toContain("'{$state}'");
    }
});

it('registers every string the script asks Craft to translate', function () {
    $js = str_asset('search.js');

    // Craft.t() falls back to the source string, so a string the bundle forgets
    // to register is invisible in English and untranslatable everywhere else —
    // exactly the failure the {% js %} block hid. Match the script's own t()
    // helper calls and require the bundle to declare each one.
    // The lookbehind matters: a bare \b would also match the t( inside
    // Craft.t(, capturing the category name as if it were a message.
    preg_match_all("/(?<![\w.])t\(\s*'((?:[^'\\\\]|\\\\.)*)'/", $js, $matches);

    expect($matches[1])->not->toBeEmpty();

    // The STATES labels never appear as a literal inside t(): they are reached
    // indirectly as t(spec.label), so the regex above cannot see them and a
    // fifth state added later would pass green with an unregistered label.
    preg_match_all("/\blabel:\s*'((?:[^'\\\\]|\\\\.)*)'/", $js, $labels);

    expect($labels[1])->not->toBeEmpty();

    $used = array_unique(array_merge($matches[1], $labels[1]));
    $registered = SearchAsset::translations();

    foreach ($used as $string) {
        expect($registered)->toContain(stripslashes($string));
    }
});

it('registers no string the script has stopped using', function () {
    // The reverse direction. Without it a string dropped from the script leaves
    // a dead entry in translations() forever, and translators keep being asked
    // for copy nothing renders.
    $js = str_asset('search.js');

    foreach (SearchAsset::translations() as $string) {
        expect($js)->toContain(addcslashes($string, "'\\"));
    }
});

it('announces a resolved import so a host surface can react to it', function () {
    $js = str_asset('search.js');

    // The entries-index slideout turns this into Craft.elementIndex.updateElements(),
    // which is the entire argument for a slideout over navigating away: the new
    // disabled entry appears in the index behind the open panel.
    expect($js)->toContain("'movie-importer:resolved'");
    // It must bubble: the listener is on the slideout container, not the root.
    expect($js)->toContain('bubbles: true');
});

it('carries enough in the resolve event for a host to act without re-querying', function () {
    $js = str_asset('search.js');

    expect($js)->toContain('tmdbId:');
    expect($js)->toContain('state: state');
});

it('signals whether a resolved row just transitioned or was already in that state', function () {
    $js = str_asset('search.js');

    // The `fresh` flag gates expensive host operations like index refresh: `true`
    // means the row just imported (or reached pending), while `false` means it
    // was already imported when the search rendered. Without this distinction,
    // every keystroke that returns already-imported results would trigger
    // refresh cycles on the host side.
    expect($js)->toContain('fresh: fresh');

    // `fresh` and `announce` are different concepts that only happen to agree at
    // every call site today: `announce` is "read this outcome to a screen reader",
    // `fresh` is "this row just transitioned". They must not be re-coupled — if a
    // later change sets `announce: false` on a genuinely fresh resolve to mute a
    // duplicate screen-reader announcement, the entries index must keep refreshing.
    // Match the actual announceResolved() call, not merely the docblock mentioning
    // `options.fresh` as a name, so a regression to `..., options.announce)` here
    // is what turns this assertion red.
    expect($js)->toContain('editUrl, options.fresh)');
});

it('explains the publishing and overwrite rules to authors in SearchTemplate', function () {
    $html = str_render();
    expect($html)->toContain('data-mi-import-rules', 'New movies start disabled', 'new people and genres start enabled',
        'live entries', 'title', 'Missing values', 'linked files', 'manual headshots');
});

it('explains the selected replacement policy to editors', function ($policy, $copy) {
    $settings = \tinch\movieimporter\Plugin::$plugin->getSettings();
    $prior = $settings->artworkPolicy;
    try {
        $settings->artworkPolicy = $policy;
        expect(str_render())->toContain($copy)->not->toContain('Existing linked files are reused.');
    } finally {
        $settings->artworkPolicy = $prior;
    }
})->with([['preserve', 'manual headshots are kept'], ['refresh', 'Older files stay in Craft']]);
