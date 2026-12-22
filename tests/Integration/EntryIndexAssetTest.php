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

it('attaches to the element index through Garnish’s class-level afterInit', function () {
    $js = eia_asset('entry-index.js');

    // Craft.elementIndex is assigned inside a POS_READY block that runs after
    // this script, so reading the global at load is a race. Registering a
    // class-level handler before the index is constructed is not.
    expect($js)->toContain("Garnish.on(Craft.BaseElementIndex, 'afterInit'");
});

it('does not try to register its own element index class', function () {
    // Craft.registerElementIndexClass throws if one is already registered for
    // the element type, and Craft registers Craft.EntryIndex at load.
    expect(eia_asset('entry-index.js'))->not->toContain('registerElementIndexClass');
});

it('re-asserts the button on source and site changes', function () {
    $js = eia_asset('entry-index.js');

    // Craft.EntryIndex.updateButton() removes and re-appends its own "New entry"
    // group on both events, so a button added once at init drifts in front of it.
    expect($js)->toContain("'selectSource selectSite'");
});

it('adds the button through Craft’s own API rather than reaching into the DOM', function () {
    $js = eia_asset('entry-index.js');

    expect($js)->toContain('addButton');
    expect($js)->not->toContain('#action-buttons');
});

it('lays the button out beside Craft’s own rather than under it', function () {
    // Craft's layout writes <div id="action-buttons" class="flex"> only when the
    // page has server-rendered action buttons (_layouts/cp.twig:231). The entries
    // index has none, so BaseElementIndex::getButtonContainer() creates the
    // container bare — no class, therefore display:block — and a second child
    // stacks under the first instead of sitting beside it. Live-verified on a
    // real install: without this the button wrapped to its own row at every
    // viewport width.
    $js = eia_asset('entry-index.js');

    expect($js)->toContain("getButtonContainer().addClass('flex')");
});

it('keeps the primary slot for Craft’s own New entry button', function () {
    // Craft.ui.createButton already applies `btn`; what must never appear is the
    // `submit` that makes a button primary. There is one primary action on this
    // toolbar and it is Craft's "New entry", not ours.
    $js = eia_asset('entry-index.js');

    // Matched narrowly: the word "submit" also appears in the comments
    // explaining why CpScreenSlideout's form wrapper was rejected.
    expect($js)->toContain('Craft.ui.createButton(');
    expect($js)->not->toContain("addClass('submit')");
    expect($js)->not->toContain('btn submit');
});

it('registers every string the script asks Craft to translate', function () {
    $js = eia_asset('entry-index.js');
    // The lookbehind matters: a bare \b would also match the t( inside
    // Craft.t(, capturing the category name as if it were a message (see the
    // identical fix in SearchTemplateRenderTest).
    preg_match_all("/(?<![\w.])t\(\s*'((?:[^'\\\\]|\\\\.)*)'/", $js, $matches);

    $used = array_unique($matches[1]);
    expect($used)->not->toBeEmpty();

    foreach ($used as $string) {
        expect(EntryIndexAsset::translations())->toContain(stripslashes($string));
    }
});

it('registers no string the script has stopped using', function () {
    $js = eia_asset('entry-index.js');
    preg_match_all("/(?<![\w.])t\(\s*'((?:[^'\\\\]|\\\\.)*)'/", $js, $matches);

    $used = array_map('stripslashes', array_unique($matches[1]));

    foreach (EntryIndexAsset::translations() as $string) {
        expect($used)->toContain($string);
    }
});

it('uses the base Slideout, not the CP screen one', function () {
    $js = eia_asset('entry-index.js');

    // CpScreenSlideout defaults to containerElement: 'form', and a form wrapper
    // makes Enter submit — which fights the search's own Enter-to-import handler.
    expect($js)->toContain('new Craft.Slideout(');

    // Asserted on CONSTRUCTION, not on the bare name. This was
    // `not->toContain('CpScreenSlideout')`, which also forbade *citing* the
    // class in a comment — and this file's whole convention is explaining which
    // alternative was rejected and why, with a vendor file:line to check it
    // against. A guard that makes the rationale unwritable is guarding the
    // wrong thing; what matters is that we never instantiate it.
    expect($js)->not->toContain('new Craft.CpScreenSlideout');
});

it('boots the shared search module rather than reimplementing it', function () {
    expect(eia_asset('entry-index.js'))->toContain('Craft.MovieImporter.boot(');
});

it('refreshes the index when an import resolves', function () {
    $js = eia_asset('entry-index.js');

    // The whole argument for a slideout over navigating away: the new disabled
    // entry appears in the index behind the open panel.
    expect($js)->toContain("'movie-importer:resolved'");
    expect($js)->toContain('updateElements(');
});

it('does not leave the index refresh promise unhandled', function () {
    $js = eia_asset('entry-index.js');

    // updateElements() rejects on cancellation as well as failure, and it
    // cancels any in-flight call on entry — so two imports resolving close
    // together put an uncaught error in the editor's console for something
    // that worked. Browser-verified 2026-08-11: without the catch, the console
    // carries "Uncaught (in promise) Error: Request cancelled".
    expect($js)->toContain('Promise.resolve(index.updateElements()).catch(');
});

it('gives the slideout dialog an accessible name', function () {
    $js = eia_asset('entry-index.js');

    // Garnish.addModalAttributes() puts role="dialog" aria-modal="true" on the
    // Slideout's $outerContainer with no label, and containerAttributes cannot
    // reach that element. Without this the panel announces as "dialog".
    expect($js)->toContain('aria-labelledby');
});

it('refreshes only for a row that just resolved, not every re-render', function () {
    $js = eia_asset('entry-index.js');

    // search.js re-runs its resolve path for already-imported rows on every
    // debounced keystroke. Without this guard, searching while one result is
    // already imported reloads the entire index on every keypress.
    expect($js)->toContain('fresh');
});

it('does not refresh a source the newly imported entry is not in', function () {
    // In-flight polls deliberately outlive the slideout closing, so a resolve can
    // fire after the editor has closed the panel and switched the index to a
    // different section — import a film, close the panel, switch sources, and
    // ~10s later the poll resolves against a source the entry was never imported
    // into. Refreshing it anyway would reset that source to page 1 and drop its
    // selection for an entry it doesn't contain. Gate on isDestinationSource().
    $js = eia_asset('entry-index.js');

    expect($js)->toContain('isDestinationSource(index, template.dataset.miSectionHandle)');
});

it('builds the slideout once and reuses it', function () {
    $js = eia_asset('entry-index.js');

    // Slideout.close() only adds a `hidden` class; the container stays in the
    // DOM. Reusing it means an in-flight poll's li.isConnected stays true, so
    // an import started before the editor closed the panel still resolves and
    // still refreshes the index. Destroying it would silently lose that outcome.
    expect($js)->not->toContain('.destroy()');
});

it('clones the template rather than moving its content', function () {
    $js = eia_asset('entry-index.js');

    // Moving it would empty the <template>, so a second open would mount nothing.
    expect($js)->toContain('cloneNode(true)');
});
