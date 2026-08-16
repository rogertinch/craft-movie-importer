/** global: Craft */
/**
 * Movie Importer — CP search behaviour.
 *
 * Scoped to a root element rather than to the document. Every part is found by
 * data attribute *within* that root, and every piece of state lives in the
 * init() closure, so a second mount (the entries-index slideout) boots its own
 * instance without colliding on ids or sharing a poll schedule with the first.
 * The markup contract is: [data-movie-importer-search] containing [data-mi-query],
 * [data-mi-status] and [data-mi-results].
 */
(function () {
    'use strict';

    const MIN_CHARS = 2;
    const DEBOUNCE_MS = 350;

    // Resolving an import means waiting on a queue runner we do not control, so
    // poll on a widening interval and stop rather than hammer: ~40s of cover,
    // after which the row says so honestly instead of claiming a result.
    const POLL_STEPS_MS = [1200, 1800, 2600, 3600, 5000, 6500, 8000, 10000];

    // The give-up budget is wall-clock, not a step count. A row can be answered
    // early on another row's tick (see tick()), and if those free answers spent
    // its steps its window would shrink from ~39s to a few seconds.
    const POLL_TOTAL_MS = POLL_STEPS_MS.reduce(function (total, ms) {
        return total + ms;
    }, 0);

    // Craft.cp.announce() REPLACES the CP's one live region rather than queuing
    // (CP.js: $activeLiveRegion.empty().text(t)). Two announcements less than
    // this far apart mean the first is never heard — and that is not only a
    // single tick resolving several rows in one synchronous forEach. The queue
    // runner typically resolves a few rows per tick, so survivors from tick N
    // carry forward into tick N+1, and a per-tick-only stagger would let tick
    // N+1's first announcement land right on top of tick N's last one. The
    // stagger cursor is therefore module-level (see nextAnnounceSlot below),
    // not reset per tick. Staggering the announce call alone — never the row's
    // visual update — keeps each one on screen long enough to be heard. 800ms
    // comfortably exceeds typical screen-reader speech rate for a short
    // sentence.
    const ANNOUNCE_STAGGER_MS = 800;

    // One loop for every in-flight import, across every mount. Rows are keyed by
    // TMDB id and each carries its own mount's resolve callback, so the loop is
    // global while resolution stays local to the mount that started the import.
    // Module scope is also what lets a poll outlive the slideout that started it,
    // which is deliberate: the import still resolves and still refreshes the
    // index behind the closed panel.
    const inFlight = new Map();
    let pollTimer = null;

    // The next free announce slot, in nowMs() units. Module-level — not local
    // to tick() — so the ANNOUNCE_STAGGER_MS spacing holds ACROSS ticks. A
    // per-tick counter only staggers resolves within one synchronous forEach;
    // survivors that carry into the next tick would then announce with no
    // gap from the previous tick's last one, cutting it off mid-read.
    let nextAnnounceSlot = 0;

    // Every Craft.cp.announce() call currently deferred by scheduleAnnounce(),
    // so a row that leaves the document before its slot arrives — a
    // re-search, Escape, or restartImport's li.replaceWith() — does not later
    // announce a message describing a row that no longer reads that way, or
    // that is not even on screen any more. Each entry is {li, timerId}.
    const pendingAnnouncements = new Set();

    /**
     * Reserve the next announce slot at least ANNOUNCE_STAGGER_MS after the
     * previously reserved one, but never earlier than now. Returns the delay
     * in ms to wait before that slot arrives.
     *
     * The cursor never rewinds to `now` — it only advances — which is what
     * makes the spacing hold across tick boundaries: a slot reserved by tick
     * N is still respected when tick N+1 reserves the next one, even though
     * tick N+1 runs on its own fresh call stack.
     *
     * When nothing has been announced in a while, `now` overtakes
     * nextAnnounceSlot and Math.max picks `now`, so a single resolve with an
     * otherwise-quiet queue gets a delay of exactly 0 — synchronous, not a
     * deferred 0ms timer — rather than inheriting a stale reservation from
     * long ago.
     */
    function reserveAnnounceSlot() {
        const now = nowMs();
        const slot = Math.max(now, nextAnnounceSlot);
        nextAnnounceSlot = slot + ANNOUNCE_STAGGER_MS;
        return Math.max(0, slot - now);
    }

    /**
     * Announce `message` for row `li`, honouring the module-level stagger
     * cursor. A delay of 0 announces synchronously, in the same tick as the
     * row's own visual update — only a genuine pile-up of resolves defers at
     * all.
     *
     * A deferred announcement re-checks li.isConnected at fire time before
     * calling Craft.cp.announce(). That check is the backstop for
     * restartImport(), which replaces a resolved row's <li> outright without
     * going through pruneDetached()/pruneAnnouncements() at all — so a timer
     * scheduled for the old <li> must refuse to fire once it is no longer the
     * row on screen, rather than announcing over whatever replaced it.
     */
    function scheduleAnnounce(li, message) {
        const delay = reserveAnnounceSlot();

        if (delay === 0) {
            Craft.cp.announce(message);
            return;
        }

        const entry = { li: li, timerId: null };
        entry.timerId = window.setTimeout(function () {
            pendingAnnouncements.delete(entry);
            if (li.isConnected) {
                Craft.cp.announce(message);
            }
        }, delay);
        pendingAnnouncements.add(entry);
    }

    /**
     * Cancel and drop every pending announcement whose <li> has already left
     * the document — cheap hygiene so a cleared results list does not carry
     * dead timers around until they fire and no-op. This is a proactive
     * counterpart to scheduleAnnounce()'s fire-time check, not a replacement
     * for it: it only catches detachment that happens through the two places
     * that call it (see below), not restartImport()'s li.replaceWith(), which
     * the fire-time check exists to cover.
     *
     * Deliberately per-entry (checking each li.isConnected) rather than
     * clearing pendingAnnouncements wholesale, even though this module is
     * shared across mounts: a blanket clear on one mount's clearResults()
     * would also cancel a still-valid, still-on-screen announcement
     * in-flight on a different mount. Checking connectivity costs nothing
     * extra and stays correct in that case.
     */
    function pruneAnnouncements() {
        pendingAnnouncements.forEach(function (entry) {
            if (!entry.li.isConnected) {
                window.clearTimeout(entry.timerId);
                pendingAnnouncements.delete(entry);
            }
        });
    }

    // Date.now() is wall-clock time and can jump backward (an NTP correction,
    // the system clock being adjusted). advance() gates giving up on
    // `now - entry.startedAt >= POLL_TOTAL_MS`; a backward jump while a row is
    // mid-poll can make that difference negative indefinitely, capping `step`
    // at its last value and polling every 10s forever — an unbounded request
    // loop until the tab closes. performance.now() is monotonic (relative to
    // page load, never wall-clock, never runs backward), so every reading this
    // loop takes — dueAt, startedAt, and the `now` passed to advance() — comes
    // from this instead. Named nowMs() rather than now() so it does not shadow
    // the local `const now` readings taken from it throughout this file.
    function nowMs() {
        return window.performance && typeof window.performance.now === 'function'
            ? window.performance.now()
            : Date.now();
    }

    function reschedule() {
        if (pollTimer !== null) {
            window.clearTimeout(pollTimer);
            pollTimer = null;
        }

        if (inFlight.size === 0) {
            return;
        }

        let soonest = Infinity;
        inFlight.forEach(function (entry) {
            if (entry.dueAt < soonest) {
                soonest = entry.dueAt;
            }
        });

        pollTimer = window.setTimeout(tick, Math.max(0, soonest - nowMs()));
    }

    // Step drives the backoff only. A row included in a request advances even if
    // it was not strictly due, which is what makes staggered rows converge onto
    // one shared ramp instead of each keeping its own — the whole reason the
    // request count collapses.
    //
    // resolveEntry is threaded through rather than called directly so a give-up
    // here shares the same announcement stagger cursor as a real terminal
    // state (see resolveRow()'s call to scheduleAnnounce()) — a wall-clock
    // timeout resolving several rows at once is exactly the case
    // ANNOUNCE_STAGGER_MS exists for.
    function advance(entry, now, resolveEntry) {
        if (now - entry.startedAt >= POLL_TOTAL_MS) {
            resolveEntry(entry, {
                state: 'pending',
                error: null,
                editUrl: null,
                jobId: entry.jobId,
            });
            return;
        }

        entry.step = Math.min(entry.step + 1, POLL_STEPS_MS.length - 1);
        entry.dueAt = now + POLL_STEPS_MS[entry.step];
    }

    /**
     * Drop any in-flight row whose <li> is no longer in the document — a
     * re-search, Escape, or restartImport's li.replaceWith() has left it
     * behind. Resolving a detached row would waste the request and could pull
     * focus out of whatever the user is doing now, and until pruned, the
     * entry — and via entry.li the whole row subtree and its closures — sits
     * retained in the module-level inFlight map for nothing.
     *
     * Also runs pruneAnnouncements(), for the same reason and at the same two
     * moments: a row can leave the document after it has already resolved
     * (and left inFlight) but before its deferred Craft.cp.announce() call
     * has fired, and that pending timer is otherwise invisible here.
     *
     * Called from two places: tick() (the backstop — it runs regardless of
     * how a row was detached) and clearResults() (the common case, so a
     * cleared list does not wait up to 10s for the next tick to notice).
     * Does not reschedule itself; callers that need the pending timer
     * cancelled or recomputed after pruning do that explicitly.
     */
    function pruneDetached() {
        inFlight.forEach(function (entry, tmdbId) {
            if (!entry.li.isConnected) {
                inFlight.delete(tmdbId);
            }
        });
        pruneAnnouncements();
    }

    function tick() {
        pollTimer = null;

        // The user has searched again and these rows are gone. Drop them: the
        // request would be wasted, and resolving a detached row could pull focus
        // out of whatever they are doing now.
        pruneDetached();

        if (inFlight.size === 0) {
            return;
        }

        const items = [];
        inFlight.forEach(function (entry) {
            items.push({ tmdbId: entry.tmdbId, jobId: entry.jobId });
        });

        function resolveEntry(entry, outcome) {
            inFlight.delete(entry.tmdbId);
            entry.onResolve(outcome);
        }

        const onResponse = function (response) {
            const statuses = (response && response.data && response.data.statuses) || {};
            const now = nowMs();

            items.forEach(function (item) {
                const entry = inFlight.get(item.tmdbId);

                if (!entry) {
                    return;
                }

                const status = statuses[String(item.tmdbId)];
                const state = status && status.state;

                if (!state || state === 'pending' || state === 'unknown') {
                    advance(entry, now, resolveEntry);
                    return;
                }

                resolveEntry(entry, {
                    state: state,
                    error: status.error || null,
                    editUrl: status.editUrl || null,
                    jobId: entry.jobId,
                });
            });
        };

        // A failed status check says nothing about the imports themselves; keep
        // waiting rather than reporting failures that may not have happened.
        const onFailure = function () {
            const now = nowMs();

            items.forEach(function (item) {
                const entry = inFlight.get(item.tmdbId);

                if (entry) {
                    advance(entry, now, resolveEntry);
                }
            });
        };

        // Two-argument then, so a throw inside onResponse cannot also run
        // onFailure and advance the same rows twice. The trailing pair keeps the
        // loop alive whichever way the request went.
        Craft.sendActionRequest('POST', 'movie-importer/status', { data: { items: items } })
            .then(onResponse, onFailure)
            .then(reschedule, reschedule);
    }

    function trackImport(entry) {
        const now = nowMs();

        entry.step = 0;
        entry.startedAt = now;
        entry.dueAt = now + POLL_STEPS_MS[0];
        inFlight.set(entry.tmdbId, entry);

        // A newcomer at step 0 pulls the next tick forward, so it gets its fast
        // first check regardless of where the loop had got to.
        reschedule();
    }

    // U+2068 FIRST STRONG ISOLATE / U+2069 POP DIRECTIONAL ISOLATE.
    const FSI = String.fromCharCode(0x2068);
    const PDI = String.fromCharCode(0x2069);

    let warnedAboutTranslation = false;

    function t(message, params) {
        try {
            return Craft.t('movie-importer', message, params || {});
        } catch (e) {
            // Craft.formatMessage() throws 'Message pattern is invalid.' on a
            // malformed ICU pattern (Craft.js: _tokenizePattern/_parseToken).
            // That is a translator's typo in a shipped .php translation file —
            // not something the editor did, or can fix, or should be punished
            // for. This runs inside render(), so letting it propagate lands in
            // search()'s catch: the results are discarded and the editor is
            // told the search failed, for a string that has nothing to do with
            // the search. This plugin goes to the Plugin Store, where third
            // parties will write those files, and an unbalanced brace in one
            // plural form should not take the whole surface down.
            //
            // Warn once. Degrading silently would hide the very thing that
            // needs fixing, and this catch is broad enough to also swallow a
            // missing Craft global — an asset-ordering bug that must not look
            // like a working page. Once per session, not per row: a search
            // renders ten of these.
            if (!warnedAboutTranslation) {
                warnedAboutTranslation = true;
                window.console && console.warn(
                    '[movie-importer] Falling back to untranslated strings: ' + e,
                );
            }

            // Fall back to plain named substitution on the source string.
            // Degraded and in English — an ICU form the fallback can't render
            // stays visible as its pattern — but legible and still usable,
            // which is the entire difference that matters here.
            return String(message).replace(/\{(\w+)\}/g, function (match, key) {
                return params && key in params ? params[key] : match;
            });
        }
    }

    const ICONS = {
        check: '<svg class="mi-search__glyph" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>',
        alert: '<svg class="mi-search__glyph" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16.5v.01"/></svg>',
        film: '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M8 4v16M16 4v16"/></svg>',
    };

    // The terminal-state vocabulary, matching StatusController's ImportState
    // constants. Presentation stays here — the server decides which state, the
    // client decides how it looks — but the keys are the wire contract and must
    // not drift from the PHP side.
    const STATES = {
        imported: { modifier: 'mi-search__state--done', icon: ICONS.check, label: 'Imported' },
        failed: { modifier: 'mi-search__state--failed', icon: ICONS.alert, label: 'Import failed' },
        'nothing-imported': { modifier: 'mi-search__state--failed', icon: ICONS.alert, label: 'Nothing imported' },
        // Pending is the state that actually requires the user to do something,
        // so it cannot be the only one rendered as plain caption grey.
        pending: { modifier: 'mi-search__state--waiting', icon: ICONS.alert, label: 'Still queued' },
    };

    /**
     * Craft.sendActionRequest rejects with an axios-style error. On an
     * application error (4xx/5xx with JSON) the message is in
     * error.response.data.message; on a network/offline failure there is no
     * response at all, so reaching for .data.message would itself throw and
     * swallow the feedback. Extract defensively and fall back to a clear line.
     */
    function errorMessage(error) {
        const message = error && error.response && error.response.data
            && error.response.data.message;
        return message || t('Something went wrong. Please check your connection and try again.');
    }

    /**
     * Queuing a job does not run it. craft\queue\Queue::push() only registers a
     * runner for non-AJAX *site* requests, and everything here is a CP AJAX
     * request — so without this the job waits for whatever else happens to
     * trigger the queue, which in a CP-only session may be nothing. Craft's own
     * CP calls this after every push it cares about; the guard keeps a site
     * running an external runner (or a stubbed Craft) from throwing.
     */
    function runQueue() {
        if (Craft.cp && typeof Craft.cp.runQueue === 'function') {
            Craft.cp.runQueue();
        }
    }

    /**
     * Tell whatever is hosting this mount that a row reached a terminal state.
     *
     * The nav page has no listener and is unaffected. The entries-index slideout
     * uses it to refresh the index behind itself, so the new disabled entry
     * appears without the editor navigating anywhere. Bubbling, because the
     * listener sits on the slideout container rather than on the search root.
     *
     * The `fresh` flag is essential for expensive host operations: `true` means
     * the row just transitioned to this state (a direct import outcome or a poll
     * reaching 'pending'), while `false` means the row was already in this state
     * when the search rendered (re-rendering an already-imported row on every
     * keystroke). A host that refreshes an expensive resource must gate on `fresh`,
     * otherwise every search keystroke that includes already-imported results
     * triggers unnecessary refresh cycles.
     */
    function announceResolved(root, result, state, editUrl, fresh) {
        root.dispatchEvent(new CustomEvent('movie-importer:resolved', {
            bubbles: true,
            detail: {
                tmdbId: result.tmdbId,
                state: state,
                editUrl: editUrl || null,
                fresh: fresh,
            },
        }));
    }

    function labelFor(result) {
        return (result.title || t('Untitled')) + (result.year ? ' (' + result.year + ')' : '');
    }

    /**
     * Wrap a value in U+2068 FIRST STRONG ISOLATE … U+2069 POP DIRECTIONAL
     * ISOLATE.
     *
     * The same job <bdi> does for a rendered node, for a value being
     * interpolated into a translated sentence where no element can wrap it.
     * TMDB is a global catalogue: a search for an Arabic or Hebrew title puts
     * an RTL run inside an otherwise-LTR sentence, and the bidi algorithm then
     * drags the neutral characters around it — the quotation marks and the
     * full stop — to the wrong end of the line. Isolating the substitution
     * pins them. Invisible; safe in textContent.
     *
     * Applied to the two status lines and deliberately NOT to labelFor() where
     * it feeds aria-label and Craft.cp.announce: those are never rendered as
     * glyphs, so there is no visual order to protect, and salting an accessible
     * name with invisible control characters is a cost with no matching
     * benefit. The asymmetry is a decision, not an oversight.
     */
    function isolate(text) {
        // Built from code points rather than written literally: these
        // characters are invisible, and a literal pair in the source is
        // indistinguishable from a typo or from an accidental paste.
        return FSI + text + PDI;
    }

    function posterNode(result) {
        if (result.poster) {
            const img = document.createElement('img');
            img.className = 'mi-search__poster';
            img.src = result.poster;
            img.alt = '';
            img.loading = 'lazy';
            img.width = 40;
            img.height = 60;
            return img;
        }

        const placeholder = document.createElement('span');
        placeholder.className = 'mi-search__poster mi-search__poster--empty';
        placeholder.setAttribute('aria-hidden', 'true');
        // A CP-consistent line icon rather than an emoji glyph.
        placeholder.innerHTML = ICONS.film;
        return placeholder;
    }

    function bodyNode(result) {
        const body = document.createElement('span');
        body.className = 'mi-search__body';

        const title = document.createElement('span');
        title.className = 'mi-search__title';

        // <bdi>, not a bare text node, and this is load-bearing rather than
        // pedantic. TMDB is a global catalogue that returns each film's title
        // in its own language, so an Arabic or Hebrew title routinely lands
        // inside a control panel running the other way. Measured in Chrome
        // before this: "الرسالة" with the year appended rendered as
        // "(1976) الرسالة" — the year BEFORE the title — because the bidi
        // algorithm reordered the whole line around the strong RTL run.
        // <bdi> isolates the title so it reads correctly and the parenthetical
        // stays where it was written. Symmetric, and that is the point: on an
        // Arabic or Hebrew control panel it is the Latin titles that break
        // without this, which is the half a left-to-right developer never sees.
        const name = document.createElement('bdi');
        name.textContent = result.title || t('Untitled');
        title.appendChild(name);

        if (result.year) {
            const year = document.createElement('span');
            year.className = 'mi-search__year';
            year.textContent = '\u00a0(' + result.year + ')';
            title.appendChild(year);
        }
        body.appendChild(title);

        if (result.overview) {
            const overview = document.createElement('span');
            overview.className = 'mi-search__overview';
            // NOT aria-hidden, though it was. The intent was sound — arrowing a
            // list should not read a plot summary before each choice — but the
            // mechanism was wrong twice over. On an actionable row the button's
            // aria-label already overrides its contents for the accessible name,
            // so the synopsis was never in the name to begin with — the attribute
            // was solving a problem that did not exist. It also fought the
            // aria-describedby pointed at this same element. ACCName does exempt
            // a node directly referenced by describedby from the hidden rule, so
            // "the description resolved to nothing" would overstate it; but
            // relying on that exemption to hold across engines, to expose text
            // explicitly marked hidden, is a bet with nothing to win. On a
            // resolved row, where there is no aria-label, the synopsis is simply
            // part of the row's text and belongs there.
            // A whole sentence in the film's own language, so it needs its own
            // direction rather than the interface's: dir="auto" resolves from
            // the first strong character, and the HTML UA stylesheet gives
            // [dir=auto] unicode-bidi: isolate for free. Without it an Arabic
            // synopsis rendered its closing full stop at the LEFT end of the
            // line, which reads as a typesetting fault rather than a language.
            overview.dir = 'auto';
            overview.textContent = result.overview;
            body.appendChild(overview);
        }

        return body;
    }

    function actionButton(label, ariaLabel, onClick) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'mi-search__action mi-search__action--button';
        button.textContent = label;
        button.setAttribute('aria-label', ariaLabel);
        button.addEventListener('click', onClick);
        return button;
    }

    /**
     * Wire up one search instance. Everything below closes over this root's own
     * elements and its own timers — nothing reaches out to the document.
     */
    function init(root) {
        const input = root.querySelector('[data-mi-query]');
        const list = root.querySelector('[data-mi-results]');
        const status = root.querySelector('[data-mi-status]');

        if (!input || !list || !status) {
            return;
        }

        // Ids have to be unique per mount, because two instances can be on the
        // page at once and aria-describedby is a document-wide reference.
        const idPrefix = root.dataset.miIdPrefix || 'movie-importer-';

        let timer = null;
        // Monotonic token so an earlier, slower response can never overwrite the
        // results of a later query.
        let latestRequest = 0;
        let lastQuery = '';
        // The query the rendered rows actually answer. Staleness begins the moment
        // the input diverges from it — not when the next request goes out — because
        // the debounce leaves a window in which the old rows are still on screen,
        // still focusable, and still one keystroke from being imported.
        let resultsQuery = null;

        // Rung 1 of the Escape ladder, for RESOLVED rows.
        //
        // The per-row handler in renderResult() is bound to the actionable
        // <button>, but resolveRow() REPLACES that button with a <div> — so once
        // a row resolved, its "Edit entry" / "Re-import" / "Retry import"
        // controls carried no Escape handler at all and the keypress travelled
        // on to an enclosing slideout's closeOnEsc, closing the whole panel.
        //
        // That is the one place this module puts focus by itself
        // (resolveRow()'s restoreFocus lands on the first action), so it was the
        // likeliest spot for an editor to press Escape: import a film, then back
        // out to type the next title.
        //
        // Delegated to the list because the element focus sits on is replaced
        // rather than mutated. It cannot double-fire with the per-row handler:
        // that one calls stopPropagation(), so an actionable row's Escape never
        // reaches this listener. Rungs 2 and 3 live on the input, which is
        // outside this subtree and so is untouched by this.
        list.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape') {
                return;
            }

            event.preventDefault();
            // Same reasoning as the per-row handler: backing out to the input
            // must not also close the panel that contains it.
            event.stopPropagation();
            input.focus();
        });

        // Three classes of message share one slot, so the slot has to distinguish
        // them: an error is not a quieter version of a hint.
        function setStatus(message, variant) {
            status.className = 'mi-search__status'
                + (variant === 'error' ? ' mi-search__status--error' : '');
            status.innerHTML = variant === 'error' ? ICONS.alert : '';

            const text = document.createElement('span');
            text.className = 'mi-search__status-text';
            text.textContent = message;
            status.appendChild(text);

            if (variant === 'error' && lastQuery) {
                const retry = document.createElement('button');
                retry.type = 'button';
                retry.className = 'mi-search__retry';
                retry.textContent = t('Try again');
                retry.addEventListener('click', function () {
                    // search() calls setStatus(), which rebuilds this element's own
                    // container — destroying the button the keyboard is on. Move
                    // focus somewhere deliberate first rather than letting it fall
                    // to <body>; the input is where a retry naturally continues.
                    if (document.activeElement === retry) {
                        input.focus();
                    }
                    search(lastQuery);
                });
                status.appendChild(retry);
            }
        }

        function clearResults() {
            list.innerHTML = '';
            list.classList.remove('mi-search__results--stale');
            list.inert = false;
            resultsQuery = null;

            // The rows just removed above (and any already detached the same
            // way, e.g. by restartImport's li.replaceWith()) no longer need
            // polling. Prune now rather than leaving it to the next tick — up
            // to 10s away — and reschedule so an emptied inFlight also cancels
            // the pending timer instead of waking up for nothing.
            pruneDetached();
            reschedule();
        }

        /**
         * Take the on-screen rows out of play. They answer a question the user has
         * already moved on from, and every route into them has to close at once:
         * pointer-events stops a real pointer but not element.click(), not Enter on
         * a focused row, and not the arrow-key ring. Disabling the buttons is what
         * actually does it — and it makes the existing :not(:disabled) selectors
         * skip them for free.
         */
        function markStale() {
            if (!list.children.length || list.classList.contains('mi-search__results--stale')) {
                return;
            }

            // Disabling the element the keyboard is standing on removes it from the
            // focus order and drops the user to <body> with no way back. Rescue
            // first, then freeze.
            if (list.contains(document.activeElement)) {
                input.focus();
            }

            list.classList.add('mi-search__results--stale');

            // inert covers every route at once — buttons, the edit links, and the
            // retry/check actions on resolved rows — where the previous selector
            // caught only `button.mi-search__row`. That left "Retry import" on a
            // resolved row focusable and Enter-activatable in a stale list, firing
            // an import for the query the user had already moved on from.
            list.inert = true;
            list.querySelectorAll('button.mi-search__row:not(:disabled)').forEach(function (button) {
                button.disabled = true; // also the visual disabled state, not just inertness
            });
        }

        // Roving keyboard navigation between the input and the actionable rows.
        // Resolved rows drop out of the ring — their link is reachable by Tab.
        function focusables() {
            return [input].concat(Array.prototype.slice.call(
                list.querySelectorAll('button.mi-search__row:not(:disabled)')
            ));
        }

        function move(current, delta) {
            const items = focusables();
            const index = items.indexOf(current);
            if (index === -1) {
                return;
            }
            const next = items[index + delta];
            if (next) {
                next.focus();
            }
        }

        /**
         * Render a row's terminal state. A resolved row is no longer a choice, so it
         * stops being a button entirely — which also keeps the edit link out of a
         * button, where it would be invalid and unreachable.
         *
         * Takes an options object rather than a tail of positional flags: three of
         * these decide whether a keyboard user keeps their place or is dropped to
         * <body>, and a bare `false` in the fifth argument slot is too easy to get
         * wrong silently. Named at every call site, it has to be considered.
         *
         * @param options.state        imported | failed | nothing-imported | pending
         * @param options.editUrl      CP edit URL when the entry exists
         * @param options.restoreFocus move focus into the row's new action
         * @param options.error        failure reason from the queue, when it has one
         * @param options.jobId        'pending' rows only — "Check again" resumes
         *                             polling with it; other states never read it
         * @param options.announce     announce the outcome to assistive tech; false
         *                             for rows that were already in this state when
         *                             the search rendered. When true, the actual
         *                             Craft.cp.announce() call goes through
         *                             scheduleAnnounce(), which may defer it (never
         *                             the DOM update above, only the announcement)
         *                             to honour the module-level stagger cursor —
         *                             Craft.cp.announce() replaces the CP's one live
         *                             region rather than queuing, so two calls too
         *                             close together lose the first.
         * @param options.fresh        whether this row just transitioned to `state`,
         *                             as opposed to being re-rendered in a state it
         *                             was already in. This is a *different* concept
         *                             from `announce` even though the two agree at
         *                             every call site today: `announce` is about
         *                             screen readers, `fresh` is what a host
         *                             (the entries-index slideout) gates an
         *                             expensive refresh on. Do not collapse them —
         *                             muting the announcement for a genuinely fresh
         *                             resolve must not also silence the host refresh.
         */
        function resolveRow(li, result, options) {
            const state = options.state;
            const editUrl = options.editUrl;
            const restoreFocus = options.restoreFocus;
            const jobId = options.jobId;
            const row = document.createElement('div');
            row.className = 'mi-search__row';
            row.appendChild(posterNode(result));
            row.appendChild(bodyNode(result));

            const stateEl = document.createElement('span');
            stateEl.className = 'mi-search__state';

            // An unrecognised state falls through to pending, which is the only
            // honest reading of "the server said something we don't understand".
            const spec = STATES[state] || STATES.pending;
            if (spec.modifier) {
                stateEl.className += ' ' + spec.modifier;
            }
            stateEl.innerHTML = spec.icon;
            stateEl.appendChild(document.createTextNode(t(spec.label)));
            row.appendChild(stateEl);

            // Name the cause. "Import failed" with no reason leaves retrying as the
            // only move, which is useless against a bad API key or an unmappable
            // field; "Still queued" after ~40s almost always means no queue runner
            // ever claimed the job, which the code knew and never said.
            const detail = state === 'failed'
                ? (options.error || null)
                : (state === 'pending' ? t('No queue runner has picked this up yet.') : null);

            if (detail) {
                const note = document.createElement('span');
                note.className = 'mi-search__detail';
                // Same reasoning as the synopsis: a queue failure reason can
                // carry a message from TMDB in any language.
                note.dir = 'auto';
                note.textContent = detail;
                row.querySelector('.mi-search__body').appendChild(note);
            }

            // Every state a user can act on gets a next step. Without this the two
            // non-success outcomes are dead ends: the editor is told the import
            // failed, or that it never ran, and given nothing to do about it.
            //
            // The actions live in a group rather than directly on the row so the
            // reserved column can hold more than one of them without the two row
            // types drifting apart — the group is what carries the reserved width,
            // and the spacer on an actionable row is the same element.
            const actions = document.createElement('span');
            actions.className = 'mi-search__actions';
            row.appendChild(actions);

            if (editUrl) {
                const link = document.createElement('a');
                link.className = 'mi-search__action';
                link.href = editUrl;
                link.textContent = t('Edit entry');
                link.setAttribute('aria-label', t('Edit entry for {title}', { title: labelFor(result) }));
                actions.appendChild(link);

                // A second step, and one the product's own principles ask for:
                // PRODUCT.md wants a re-import to be reachable rather than
                // avoided. Until now the interface made it impossible — an editor
                // whose film changed on TMDB had no path at all.
                //
                // The accessible name says what the import ACTUALLY does, which
                // is not the reassurance it is tempting to write. A first draft
                // promised "fields you have edited are not cleared"; that is
                // false. ImportService is explicit — "a non-null TMDB value
                // overwrites local edits" (ImportService.php) — and
                // MappingService::resolveScalars() skips only NULL values, so
                // every mapped field with a value, and the title unconditionally,
                // is rewritten from TMDB. What genuinely survives is everything
                // OUTSIDE the mapping. "Say what actually happened" is a stated
                // principle here; a comforting label on a destructive-ish action
                // is the exact failure it exists to prevent.
                if (state === 'imported') {
                    actions.appendChild(actionButton(
                        t('Re-import'),
                        t('Re-import {title}: mapped fields are overwritten with the latest TMDB values. Fields you have not mapped are left alone.', {
                            title: labelFor(result),
                        }),
                        function () {
                            restartImport(li, result);
                        },
                    ));
                }
            } else if (state === 'failed') {
                // A failed import is usually transient — a TMDB hiccup or a rate
                // limit — so the useful action is to queue it again, not to explain.
                actions.appendChild(actionButton(
                    t('Retry import'),
                    t('Retry importing {title}', { title: labelFor(result) }),
                    function () {
                        restartImport(li, result);
                    },
                ));
            } else if (state === 'pending') {
                // The job outlived the poll schedule. Checking again is only useful
                // if something also runs it — the usual cause is that no runner ever
                // picked it up — so this nudges the queue before it resumes waiting.
                actions.appendChild(actionButton(
                    t('Check again'),
                    t('Check again for {title}', { title: labelFor(result) }),
                    function (event) {
                        // Read this before removing the button: it is the element the
                        // keyboard is standing on, and removing it drops focus to
                        // <body> with nothing to return to. Same trap as the disabled
                        // import button, one caller further out.
                        const hadFocus = document.activeElement === event.currentTarget;

                        stateEl.innerHTML = '<span class="spinner small" aria-hidden="true"></span>';
                        stateEl.appendChild(document.createTextNode(t('Checking…')));
                        event.currentTarget.remove();
                        runQueue();
                        beginPoll(li, result, jobId, hadFocus);
                    },
                ));
            }

            li.replaceChildren(row);

            announceResolved(root, result, state, editUrl, options.fresh);

            // A row's outcome lives in a plain <div> outside any live region, so a
            // screen-reader user whose focus is not in the row would never hear it —
            // they'd get "Import queued." and then silence.
            if (options.announce) {
                // Craft's own CP live region, not a second one: it re-points at the
                // topmost modal/slideout layer and self-clears, which a local region
                // would not. It empties before setting, so an identical message still
                // re-announces. (CP.js announce())
                //
                // The message itself is read now, synchronously, so a delayed call
                // still announces what this row said at resolve time rather than
                // whatever it says by the time the timer fires.
                const message = t('{title}: {state}', {
                    title: labelFor(result),
                    state: stateEl.textContent.trim(),
                });

                scheduleAnnounce(li, message);
            }

            // The keyboard user who started this import has already lost focus:
            // disabling the button dropped it to <body> long before we got here, so
            // this cannot be inferred from document.activeElement — the caller has
            // to remember. Land them on whatever this row now offers, or the input.
            if (restoreFocus && li.isConnected) {
                (row.querySelector('.mi-search__action') || input).focus();
            }
        }

        /**
         * Put a resolved row back into play and immediately re-run the import, so a
         * retry is the same code path as the original click rather than a parallel
         * one that can drift from it.
         */
        //
        // One accepted rough edge: if the POST itself fails, the click handler's
        // catch restores the row to its actionable "Import" presentation — which
        // for a row that arrived here from `imported` briefly loses the
        // "Imported" record and its edit link. Left alone deliberately. The
        // editor gets an explicit error alongside it, the entry is untouched,
        // clicking Import again is the same safe update path, and the next
        // search restores the truth from the server. Threading the prior state
        // through renderResult() to repaint it would add a hidden field to the
        // result object for a transient, self-correcting display.
        function restartImport(li, result) {
            // Swap the whole <li>, not just its contents: renderResult() builds its
            // own element and everything it wires up — the click handler, the poll,
            // the eventual resolveRow — closes over that one. Keeping the old <li>
            // and moving only the children would leave all of it pointing at a
            // detached node, and the retry would stall after "Importing…".
            const fresh = renderResult(Object.assign({}, result, { imported: false }));
            li.replaceWith(fresh);

            const button = fresh.querySelector('button.mi-search__row');
            if (button) {
                button.focus(); // the retry came from a click or Enter; keep the keyboard here
                button.click();
            }
        }

        /**
         * Hand this row to the shared poll loop. The loop is module-level, but
         * resolveRow closes over this mount, so the entry carries this mount's
         * own resolve callback. Same argument order as the pollStatus this
         * replaces, minus the step index the loop now owns.
         */
        function beginPoll(li, result, jobId, hadFocus) {
            trackImport({
                tmdbId: result.tmdbId,
                jobId: jobId,
                li: li,
                onResolve: function (outcome) {
                    resolveRow(li, result, {
                        state: outcome.state,
                        error: outcome.error,
                        editUrl: outcome.editUrl,
                        restoreFocus: hadFocus,
                        jobId: outcome.jobId,
                        announce: true,
                        fresh: true,
                    });
                },
            });
        }

        function renderResult(result) {
            const li = document.createElement('li');

            // Already imported on a previous visit: a record, not an offer.
            if (result.imported) {
                resolveRow(li, result, {
                    state: 'imported',
                    editUrl: result.editUrl || null,
                    restoreFocus: false,
                    jobId: null,
                    // Already imported when the search ran — a standing fact, not
                    // an outcome. Announcing every one of these would read the
                    // whole result set aloud on each keystroke.
                    announce: false,
                    // Not a transition either, for the same reason: the row
                    // arrived in this state, it did not just reach it.
                    fresh: false,
                });
                return li;
            }

            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'mi-search__row';
            button.appendChild(posterNode(result));
            button.appendChild(bodyNode(result));

            const state = document.createElement('span');
            state.className = 'mi-search__state mi-search__state--cta';
            // Something has to say the row is clickable. Nothing did: no chevron, no
            // border, and a hover tint ~4% lighter than the pane. Worse, the only
            // rows carrying visible right-side content were the ones you *cannot*
            // act on, which inverted the affordance. This label is always rendered
            // so the column never shifts, and strengthens on hover/focus.
            state.textContent = t('Import');
            // The button's aria-label overrides its contents for the accessible
            // name, so state is carried there rather than here — one source, no
            // double announcement. Rows that have already resolved aren't buttons
            // at all, which is what puts their state in reach of a screen reader.
            state.setAttribute('aria-hidden', 'true');
            button.appendChild(state);

            // Holds the column a resolved row fills with "Edit entry" / "Retry", so
            // the two kinds of row line up instead of differing by ~79px.
            const spacer = document.createElement('span');
            spacer.className = 'mi-search__actions';
            spacer.setAttribute('aria-hidden', 'true');
            button.appendChild(spacer);

            // Name the verb. "Blade Runner (1982), button" told a screen-reader user
            // nothing about what pressing it would do, so the primary action — an
            // irreversible content write — was discoverable only by performing it.
            button.setAttribute('aria-label', t('Import {title}', { title: labelFor(result) }));

            // The synopsis stays out of the accessible *name* (arrowing a list
            // shouldn't read a plot summary before each choice) but is reachable on
            // demand as a description, so disambiguating two same-titled films
            // doesn't require sight.
            if (result.overview) {
                const overviewId = idPrefix + 'overview-' + result.tmdbId;
                button.querySelector('.mi-search__overview').id = overviewId;
                button.setAttribute('aria-describedby', overviewId);
            }

            button.addEventListener('keydown', function (event) {
                if (event.key === 'ArrowDown') {
                    event.preventDefault();
                    move(button, 1);
                } else if (event.key === 'ArrowUp') {
                    event.preventDefault();
                    move(button, -1);
                } else if (event.key === 'Escape') {
                    event.preventDefault();
                    // Rung 1 of the Escape ladder. Stop here: a slideout mount
                    // binds Escape at the document level to close itself, and
                    // backing out to the input must not also close the panel.
                    event.stopPropagation();
                    input.focus(); // back out to the input; keep the results
                }
            });

            button.addEventListener('click', function () {
                // Read this before disabling: a disabled button is dropped from the
                // focus order immediately, so by the time the import resolves there
                // is no longer any evidence the keyboard was ever here.
                const hadFocus = document.activeElement === button;

                button.disabled = true;
                button.setAttribute('aria-busy', 'true');
                state.classList.remove('mi-search__state--cta');
                state.innerHTML = '<span class="spinner small" aria-hidden="true"></span>';
                state.appendChild(document.createTextNode(t('Importing…')));
                button.setAttribute('aria-label', t('{title} — importing', { title: labelFor(result) }));

                Craft.sendActionRequest('POST', 'movie-importer/import', {
                    data: { tmdbId: result.tmdbId, title: result.title || t('Untitled') },
                }).then(function (response) {
                    // aria-busy stays set for the whole wait, not just the POST —
                    // the row is still resolving, and the spinner still says so.
                    // No toast. The row said "Importing…" in the same tick as the
                    // click and will say what actually happened about a second
                    // later — a notice reading "Import queued." was the louder of
                    // the two channels carrying the less true message, and it went
                    // stale while still on screen.
                    //
                    // The acknowledgement itself is not dropped, only moved:
                    // displayNotice was also what announced the click to assistive
                    // tech, and an aria-label change on a freshly disabled button
                    // announces nothing. This says the same thing scoped to the row
                    // rather than to the queue, and the outcome announcement on
                    // resolve replaces it.
                    Craft.cp.announce(t('Importing {title}…', { title: labelFor(result) }));
                    runQueue();
                    beginPoll(li, result, response.data.jobId || null, hadFocus);
                }).catch(function (error) {
                    button.disabled = false;
                    button.removeAttribute('aria-busy');
                    state.className = 'mi-search__state mi-search__state--cta';
                    state.textContent = t('Import');
                    button.setAttribute('aria-label', t('Import {title}', { title: labelFor(result) }));
                    Craft.cp.displayError(errorMessage(error));
                });
            });

            li.appendChild(button);
            return li;
        }

        function render(results, query) {
            clearResults();

            if (!results.length) {
                setStatus(t('No matches for “{query}”.', { query: isolate(query) }));
                return;
            }

            const fragment = document.createDocumentFragment();
            results.forEach(function (result) {
                fragment.appendChild(renderResult(result));
            });
            list.appendChild(fragment);

            resultsQuery = query;

            // "Top N", not "N results": TmdbClient::search() slices to 10, so on a
            // broad query the old wording claimed an exhaustive count it had not
            // been given. True whether TMDB returned fewer than 10 or was sliced.
            setStatus(t('Top {count, number} {count, plural, =1{match} other{matches}} for “{query}”.', {
                count: results.length,
                query: isolate(query),
            }));
        }

        function reset() {
            window.clearTimeout(timer);
            latestRequest += 1; // invalidate any in-flight request
            lastQuery = '';
            clearResults();
            setStatus(t('Type at least two characters to search.'));
        }

        function search(query) {
            const requestId = ++latestRequest;
            lastQuery = query;
            setStatus(t('Searching…'));
            markStale();

            Craft.sendActionRequest('POST', 'movie-importer/search', {
                data: { query: query },
            }).then(function (response) {
                if (requestId !== latestRequest) {
                    return; // a newer search has superseded this one
                }
                render(response.data.results, query);
            }).catch(function (error) {
                if (requestId !== latestRequest) {
                    return;
                }
                clearResults();
                const message = errorMessage(error);
                setStatus(message, 'error');
                Craft.cp.displayError(message);
            });
        }

        input.addEventListener('input', function () {
            window.clearTimeout(timer);
            const query = input.value.trim();

            // The moment the box stops matching what is on screen, those rows are
            // stale — including for the whole debounce, before any request goes out.
            // Without this, typing "the matr", continuing to "ix", and pressing
            // Enter inside 350ms imports the top result for "the matr": a real
            // content write for a film the editor never chose.
            if (query !== resultsQuery) {
                markStale();
            }

            if (query.length < MIN_CHARS) {
                reset();
                return;
            }

            // TMDB is rate limited; do not fire on every keystroke.
            timer = window.setTimeout(function () {
                search(query);
            }, DEBOUNCE_MS);
        });

        input.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowDown') {
                const first = list.querySelector('button.mi-search__row:not(:disabled)');
                if (first) {
                    event.preventDefault();
                    first.focus();
                }
            } else if (event.key === 'Enter') {
                // Commit the row the user is actually looking at — the FIRST one —
                // not the first one that happens to be actionable. Targeting the
                // first enabled button silently skipped past already-imported rows
                // and imported something several rows down that the editor never
                // chose: a content write for the wrong film, reported as success.
                const top = list.firstElementChild;
                if (!top) {
                    return;
                }

                event.preventDefault();

                const actionable = top.querySelector('button.mi-search__row:not(:disabled)');
                if (actionable) {
                    actionable.click();
                    return;
                }

                // The top result is already resolved. Move to whatever it offers
                // rather than reaching past it, and say so — a silent no-op reads
                // as a broken key.
                const action = top.querySelector('.mi-search__action');
                if (action) {
                    action.focus();
                }
                Craft.cp.announce(t('{title} is already imported.', {
                    title: top.querySelector('.mi-search__title').textContent.trim(),
                }));
            } else if (event.key === 'Escape' && input.value !== '') {
                event.preventDefault();
                // Rung 2 of the Escape ladder: clear the box. Only an *empty* box
                // lets Escape through to close an enclosing slideout, so the two
                // meanings never fire on the same keypress.
                event.stopPropagation();
                input.value = '';
                reset();
            }
        });

        // This surface exists to be typed into. Don't charge a click for that.
        input.focus();
    }

    /**
     * Boot every un-booted search root inside `scope`. Exposed so a mount whose
     * markup arrives after page load — the entries-index slideout — can start
     * its own instance on the content it just inserted.
     */
    function boot(scope) {
        (scope || document).querySelectorAll('[data-movie-importer-search]').forEach(function (root) {
            // Idempotent: booting a scope twice must not wire a second set of
            // listeners onto the same root.
            if (root.dataset.miBooted) {
                return;
            }
            root.dataset.miBooted = '1';
            init(root);
        });
    }

    Craft.MovieImporter = Craft.MovieImporter || {};
    Craft.MovieImporter.boot = boot;

    if (document.readyState === 'loading') {
        // Not `addEventListener('DOMContentLoaded', boot)` — that hands the
        // Event to boot() as `scope`, and an Event has no querySelectorAll.
        document.addEventListener('DOMContentLoaded', function () {
            boot();
        });
    } else {
        boot();
    }
})();
