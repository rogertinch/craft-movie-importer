/** global: Craft */
/** global: Garnish */
/**
 * Movie Importer — the entries-index entry point.
 *
 * Adds a "New Movie Import entry" button beside Craft's own "New entry" whenever
 * the selected source is the configured destination section, and opens the
 * shared search UI in a slideout. The search itself is SearchAsset's module,
 * which this bundle depends on and starts via Craft.MovieImporter.boot(scope).
 */
(function () {
    'use strict';

    // This integration is optional. Search and Bulk do not depend on the index.
    if (typeof window.Garnish?.on !== 'function'
        || typeof window.Craft?.BaseElementIndex !== 'function'
        || typeof Craft.Slideout !== 'function'
        || typeof Craft.ui?.createButton !== 'function'
        || typeof Craft.MovieImporter?.boot !== 'function'
        || typeof Craft.t !== 'function') {
        return;
    }

    function t(message, params) {
        return Craft.t('movie-importer', message, params || {});
    }

    /**
     * The mount EntryIndexHook rendered into this page, or null if it decided
     * this index should not have the entry point. Its presence *is* the server's
     * decision — the gate (right element type, configured destination, and
     * saveEntries permission on it) has already run.
     */
    function findTemplate() {
        return document.querySelector('template[data-movie-importer-slideout]');
    }

    /**
     * Whether the index is currently looking at the section imports land in.
     *
     * Imports always go to the one configured destination, so offering this
     * anywhere else would import into a section the editor isn't looking at,
     * and the updateElements() refresh would refresh a source the new entry
     * isn't in. Showing it only where the import lands is what makes the
     * arrival visible.
     */
    function isDestinationSource(index, sectionHandle) {
        return typeof index.$source?.data === 'function' && index.$source.data('handle') === sectionHandle;
    }

    // One slideout per page, built on first use. Not rebuilt per open, and never
    // destroyed: Slideout.close() only adds a `hidden` class rather than
    // detaching, so a row's li.isConnected stays true and an import started
    // before the editor closed the panel still resolves — and still refreshes
    // the index behind it. Destroying would abandon that poll silently.
    let slideout = null;

    function openSlideout(index, template, triggerElement) {
        if (slideout) {
            slideout.settings.triggerElement = triggerElement;
            slideout.open();
            return;
        }

        const content = document.createElement('div');
        content.className = 'mi-slideout';

        // h2, not h1: the entries index behind this panel already owns the
        // page's h1, and role="dialog" + aria-labelledby is what marks this as
        // a separate context — a second h1 would be doing that job twice. Its
        // h1-sized appearance is restored in entry-index.css.
        const heading = document.createElement('h2');
        heading.className = 'mi-slideout__heading';
        heading.textContent = template.dataset.miHeading;
        // Named for the dialog to point at. Suffixed rather than fixed because
        // ids resolve document-wide, following the same rule the search markup
        // follows for its own ARIA wiring.
        heading.id = 'mi-slideout-heading-' + Math.random().toString(36).slice(2, 8);

        // A header row, so the heading and the close control share a line.
        const header = document.createElement('div');
        header.className = 'mi-slideout__header';
        header.appendChild(heading);

        // Craft's own CP-screen slideouts ship a close button; the base
        // Craft.Slideout used here does not, and that gap shipped silently.
        // Measured before this: the panel contained zero focusable buttons or
        // links, so Tab cycled the one search input and the only exits were
        // Escape from an already-empty box, or a shade click. For a keyboard or
        // screen-reader user that is a dialog with no visible way out — and it
        // is the one place this plugin visibly fails "disappear into Craft",
        // because a fluent user goes looking for the control Craft trained them
        // to expect.
        //
        // A plain .btn with visible text, which is exactly what Craft builds
        // (CpScreenSlideout.js:137-141) — not an icon-only affordance, and not
        // a class Craft doesn't ship. The label comes from Craft's own `app`
        // category rather than this plugin's, so it is already translated
        // everywhere Craft is and needs no entry in EntryIndexAsset.
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'btn';
        close.textContent = Craft.t('app', 'Close');
        close.addEventListener('click', function () {
            slideout.close();
        });
        header.appendChild(close);

        content.appendChild(header);

        // Clone, don't adopt: moving the content would empty the <template>, and
        // this only reads as "built once" because the clone is kept.
        content.appendChild(template.content.cloneNode(true));

        // An import landing is the one thing the index behind this panel needs to
        // know about. Listening on the container rather than the search root is
        // why the event bubbles.
        //
        // `fresh` is not optional rigour: search.js re-renders already-imported
        // rows through the same resolve path on every debounced keystroke, so
        // without it a search whose results contain one imported film would
        // refresh the whole index on every keypress.
        content.addEventListener('movie-importer:resolved', function (event) {
            // In-flight polls deliberately outlive the slideout closing (see the
            // comment on `slideout` below), so this can fire after the editor has
            // switched the index to a different section: import a film, close the
            // panel, switch sources, and ~10s later the poll resolves here. The new
            // entry is not in whatever source is now showing, so refreshing it would
            // reset that source to page 1 and drop its selection for no reason. Only
            // refresh while the index is still looking at the section the import
            // actually landed in.
            // Read straight off `template` (already in scope here) rather than
            // threading `attach()`'s own `sectionHandle` local through — same
            // source of truth, no extra parameter to plumb.
            if (event.detail.state === 'imported' && event.detail.fresh
                && String(index.siteId ?? Craft.siteId) === template.dataset.miPrimarySite
                && isDestinationSource(index, template.dataset.miSectionHandle)) {
                // Fire-and-forget, but not *unhandled*. updateElements() returns
                // a promise that rejects on request failure and on cancellation
                // — and it cancels any in-flight call on entry
                // (BaseElementIndex::_cancelRequests). Two imports resolving
                // within a second of each other therefore reject the first
                // call, and with no catch that surfaces in the editor's console
                // as an uncaught error for something that worked. Craft already
                // reports a genuine failure itself, from inside updateElements()
                // (Craft.cp.displayError), so there is nothing left to do here.
                Promise.resolve(index.updateElements()).catch(function () {});
            }
        });

        slideout = new Craft.Slideout(content, {
            // Base Slideout, not the CP screen variant: that one wraps its
            // contents in a <form>, and Enter-to-submit would fight the
            // search's own Enter-to-import handler. This also restores focus
            // to the trigger on close for free.
            containerElement: 'div',
            triggerElement: triggerElement,
        });

        // Name the dialog. Garnish.addModalAttributes() sets role="dialog"
        // aria-modal="true" on $outerContainer and nothing else, so the panel
        // otherwise announces as an unnamed dialog. The `containerAttributes`
        // setting is not the fix — it applies to $container, one level inside
        // the element that actually carries the role.
        slideout.$outerContainer.attr('aria-labelledby', heading.id);

        // Put the keyboard in the search box on every REOPEN.
        //
        // The panel is built once and only hidden on close, so boot() below —
        // which focuses the input — runs for the first open alone. Every reopen
        // was left to Garnish's own handling, which lands on the first focusable
        // element in the layer: the Close button. A title typed straight after
        // reopening went nowhere.
        //
        // Why this is retried rather than called once. Slideout.open() reveals
        // the panel with jQuery's animated show() and triggers 'open' straight
        // away, so at handler time the input can still be unrendered — and
        // focus() on an unrendered element is silently dropped. Measured: a
        // single synchronous call left focus on <body>. Retrying across the next
        // few frames costs nothing and does not depend on Craft's animation
        // duration, which is not ours to pin.
        //
        // The activeElement guard is what makes retrying safe: the moment focus
        // is anywhere inside the panel — because a frame succeeded, or because
        // the editor clicked or tabbed somewhere themselves — this stops. It can
        // never yank focus back out from under someone mid-interaction.
        //
        // This does not fight boot() on the first open: Craft.Slideout opens
        // during construction, before this handler is registered, so the first
        // open is still boot()'s to focus.
        slideout.on('open', function () {
            // With reduced motion Craft synchronously focuses Close before
            // this event. Redirect only that initial focus. A subsequent
            // click or Tab to Close must still win over any delayed retry.
            if (document.activeElement === close) {
                content.querySelector('[data-mi-query]')?.focus();
                return;
            }
            let attempts = 10;

            const claimFocus = function () {
                if (content.contains(document.activeElement)) {
                    return;
                }

                const query = content.querySelector('[data-mi-query]');

                if (query) {
                    query.focus();
                }

                attempts--;

                if (attempts > 0 && !content.contains(document.activeElement)) {
                    requestAnimationFrame(claimFocus);
                }
            };

            claimFocus();
        });

        // The markup arrived after page load, which is exactly what boot(scope)
        // exists for — the nav page and this share one module rather than two
        // forked copies. Booting also focuses the input, which is right for a
        // panel that just opened to be typed into.
        Craft.MovieImporter.boot(content);
    }

    function attach(index) {
        const template = findTemplate();

        if (!template) {
            return;
        }

        const sectionHandle = template.dataset.miSectionHandle;
        let $button = null;

        function updateButton() {
            // Craft.EntryIndex.updateButton() calls .remove() on its own button
            // group and re-adds it on every one of these events, so ours has to
            // be re-appended too or it ends up in front of "New entry". Craft's
            // handler was bound in its init(), before this one, and Garnish
            // dispatches instance handlers in registration order — so by the
            // time we run, "New entry" is already back in place and appending
            // puts us after it.
            if ($button) {
                $button.remove();
                $button = null;
            }

            if (!isDestinationSource(index, sectionHandle)
                || String(index.siteId ?? Craft.siteId) !== template.dataset.miPrimarySite) {
                return;
            }

            // createButton already applies `btn`. `submit` is deliberately NOT
            // added: that is what makes a button primary, and this toolbar's one
            // primary action is Craft's "New entry", not ours.
            //
            // The extra class carries `order: 1`, so position comes from layout
            // rather than from whoever re-appends last. Re-appending on
            // selectSource/selectSite is necessary but not sufficient on its own,
            // and a race decided by event registration order is a poor thing to
            // depend on.
            //
            // Worth recording because it reads like a bug and is not: below
            // 973px (Craft's `@media (max-width: 60.8125rem)`) it sets the
            // button container to `flex-direction:
            // row-reverse`, so this button renders to the LEFT of "New entry"
            // there. That is correct. In row-reverse the LOWEST order sits
            // rightmost, which is how Craft keeps its own primary action against
            // the right edge on narrow screens; order 1 therefore means "after
            // Craft's group" in both directions, and the visual side simply
            // follows the host's convention. Do not "fix" this by flipping the
            // order — that would put a plugin's secondary action in the host's
            // primary position at exactly the widths where it matters most.
            $button = Craft.ui.createButton({
                label: t('New Movie Import entry'),
            });
            $button.addClass('mi-index-button');

            $button.on('click', function () {
                openSlideout(index, template, $button[0]);
            });

            // Craft's own layout writes <div id="action-buttons" class="flex">
            // (_layouts/cp.twig:231), but only when the page has server-rendered
            // action buttons — the entries index has none, so the container is
            // instead created bare by BaseElementIndex::getButtonContainer(),
            // with no class and therefore display:block. One child (Craft's own
            // button group) looks right either way; a second one stacks under it
            // rather than sitting beside it. Adding the class Craft's own markup
            // uses is what puts this button after "New entry" visually and not
            // just in the DOM. Idempotent, and a no-op on a page whose container
            // did come from the template.
            index.getButtonContainer().addClass('flex');

            index.addButton($button);
        }

        index.on('selectSource selectSite', updateButton);
        updateButton();
    }

    // Craft.elementIndex is assigned inside a POS_READY block that runs after
    // this file, so reading the global at load would be a race. Garnish's
    // class-level registration is not: Base.trigger() dispatches to handlers
    // whose registered target the instance is an instanceof, and this is
    // registered before any index is constructed.
    Garnish.on(Craft.BaseElementIndex, 'afterInit', function (ev) {
        const index = ev.target;

        // afterInit fires for element selector modals too, which are picking an
        // existing entry rather than making one.
        if (index?.settings?.context !== 'index'
            || typeof index.on !== 'function'
            || typeof index.getButtonContainer !== 'function'
            || typeof index.addButton !== 'function'
            || typeof index.updateElements !== 'function') {
            return;
        }

        attach(index);
    });
})();
