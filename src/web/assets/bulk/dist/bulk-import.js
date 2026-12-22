/** global: Craft, MovieImporterImportTracker */
/**
 * Movie Importer — bulk parsing, preparation, and review rendering.
 *
 * The browser-local model owns row state and duplicate identity. This script
 * owns only DOM binding and request scheduling, with no production build step.
 */
(function () {
    'use strict';

    const MAX_PREPARATION_REQUESTS = 3;
    const MAX_IMPORT_SUBMISSIONS = 3;
    const MAX_AUTOMATIC_RATE_LIMIT_RETRIES = 2;
    const MAX_BULK_ROWS = 50;
    const MAX_VISIBLE_CANDIDATES = 4;
    const requiredHooks = [
        '[data-mi-bulk-input-view]',
        '[data-mi-bulk-input]',
        '[data-mi-bulk-count]',
        '[data-mi-bulk-status]',
        '[data-mi-bulk-review]',
        '[data-mi-bulk-review-view]',
        '[data-mi-bulk-edit]',
        '[data-mi-bulk-batch-status]',
        '[data-mi-bulk-summary]',
        '[data-mi-bulk-toggle]',
        '[data-mi-bulk-table]',
        '[data-mi-bulk-empty]',
        '[data-mi-bulk-reimport-warning]',
        '[data-mi-bulk-import]',
    ];
    let nextMountId = 1;

    function t(message, params) {
        return Craft.t('movie-importer', message, params || {});
    }

    function hasRequiredHooks(root) {
        return requiredHooks.every(function (selector) {
            return root.querySelector(selector) !== null;
        });
    }

    function responseData(error) {
        return error && error.response && error.response.data
            && typeof error.response.data === 'object'
            ? error.response.data
            : {};
    }

    function errorMessage(error) {
        const data = responseData(error);
        return error?.response?.status === 400
            && ['invalid', 'configuration', 'unavailable', 'throttled'].includes(data.reason)
            && typeof data.message === 'string' && data.message !== ''
            ? data.message
            : t('Unable to resolve this movie. Please try again.');
    }

    function submissionErrorMessage(error) {
        const data = responseData(error);
        return error?.response?.status === 400 && data.reason === 'submission'
            && typeof data.message === 'string' && data.message !== ''
            ? data.message
            : t('Movie Importer could not queue this movie. Please try again.');
    }

    function invalidResponseMessage() {
        return t('Movie Importer received an invalid response. Please try again.');
    }

    function positiveRetryAfter(error) {
        const value = Number(responseData(error).retryAfter);
        return Number.isFinite(value) && value > 0 ? Math.ceil(value) : null;
    }

    function labelFor(movie) {
        const title = movie && movie.title ? movie.title : t('Untitled');
        return title + (movie && movie.year ? ' (' + movie.year + ')' : '');
    }

    function boot(root) {
        if (root.dataset.miBulkBound !== undefined || !hasRequiredHooks(root)
            || !window.MovieImporterBulkModel) {
            return;
        }

        root.dataset.miBulkBound = 'true';

        const mountId = nextMountId;
        nextMountId += 1;

        const inputView = root.querySelector('[data-mi-bulk-input-view]');
        const input = root.querySelector('[data-mi-bulk-input]');
        const inputCount = root.querySelector('[data-mi-bulk-count]');
        const inputStatus = root.querySelector('[data-mi-bulk-status]');
        const reviewButton = root.querySelector('[data-mi-bulk-review]');
        const reviewView = root.querySelector('[data-mi-bulk-review-view]');
        const editButton = root.querySelector('[data-mi-bulk-edit]');
        const batchStatus = root.querySelector('[data-mi-bulk-batch-status]');
        const summary = root.querySelector('[data-mi-bulk-summary]');
        const toggleButton = root.querySelector('[data-mi-bulk-toggle]');
        const tableContainer = root.querySelector('[data-mi-bulk-table]');
        const emptyState = root.querySelector('[data-mi-bulk-empty]');
        const reimportWarning = root.querySelector('[data-mi-bulk-reimport-warning]');
        const importButton = root.querySelector('[data-mi-bulk-import]');
        const rules = root.querySelector('[data-mi-import-rules]');
        const reviewHeading = reviewView.querySelector('h2');

        let model = null;
        let generation = 0;
        let activeRequests = 0;
        let preparationQueue = [];
        let pauseUntil = 0;
        let pauseTimer = null;
        let initialFocusPlaced = false;
        let lastSummary = null;
        let activeBatch = null;
        let importBatchMessage = '';
        let importScheduler = { active: 0, queue: [] };
        let showAllRows = false;
        const expandedCandidateRows = new Set();
        const retryableRows = new Set();
        const automaticRetries = new Map();
        const renderedRowSignatures = new Map();

        // Craft discovers collapsible tables on page load. Review rows arrive
        // later, so apply the same layout based on the available pane width.
        if (window.ResizeObserver) {
            new window.ResizeObserver(function ([entry]) {
                const table = tableContainer.querySelector('.mi-bulk__table');
                if (table) {
                    table.classList.toggle('collapsed', entry.contentRect.width < 720);
                }
            }).observe(tableContainer);
        }

        function pastedRowCount(value) {
            return value.replace(/\r\n?/g, '\n').split('\n').filter(function (line) {
                return line.trim() !== '';
            }).length;
        }

        function updateReviewAvailability(count) {
            const busy = reviewButton.getAttribute('aria-busy') === 'true';
            reviewButton.disabled = busy || count === 0 || count > MAX_BULK_ROWS;
        }

        function updateInputValidation() {
            const count = pastedRowCount(input.value);
            const tooMany = count > MAX_BULK_ROWS;

            inputCount.textContent = t('{count} of {limit} movies', {
                count: count,
                limit: MAX_BULK_ROWS,
            });
            const validationMessage = tooMany
                ? t('Paste no more than 50 movies at a time.')
                : '';
            if (inputStatus.textContent !== validationMessage) {
                inputStatus.textContent = validationMessage;
            }
            if (tooMany) {
                input.setAttribute('aria-invalid', 'true');
            } else {
                input.removeAttribute('aria-invalid');
            }
            updateReviewAvailability(count);
        }

        function reviewIsBusy() {
            return activeBatch !== null || activeRequests !== 0 || preparationQueue.length !== 0
                || pauseUntil > Date.now();
        }

        function updateEditAvailability() {
            editButton.disabled = reviewIsBusy();
        }

        function focusKey(key) {
            return [...tableContainer.querySelectorAll('[data-mi-bulk-focus]')]
                .find(function (element) {
                    return element.dataset.miBulkFocus === key;
                }) || null;
        }

        function focusAfterRender(preferredKey, previousKey) {
            const target = preferredKey ? focusKey(preferredKey) : focusKey(previousKey);
            if (target) {
                target.focus();
                return;
            }

            if (preferredKey) {
                const next = tableContainer.querySelector(
                    '[data-mi-bulk-state="choose-match"] input[type="radio"], '
                    + '[data-mi-bulk-state="invalid"] [data-mi-bulk-row-action]',
                );
                (next || summary).focus();
            }
        }

        function cell(title) {
            const element = document.createElement('td');
            element.dataset.title = title;
            return element;
        }

        function appendMovie(container, movie) {
            const preview = document.createElement('div');
            preview.className = 'mi-bulk__movie';

            if (movie.poster) {
                const poster = document.createElement('img');
                poster.src = movie.poster;
                poster.alt = '';
                poster.loading = 'lazy';
                poster.decoding = 'async';
                poster.width = 46;
                poster.height = 69;
                poster.className = 'mi-bulk__poster';
                poster.addEventListener('error', function () {
                    poster.remove();
                }, { once: true });
                preview.appendChild(poster);
            }

            const details = document.createElement('div');
            details.className = 'mi-bulk__movie-details';
            const title = document.createElement('strong');
            title.className = 'mi-bulk__movie-title';
            title.textContent = labelFor(movie);
            details.appendChild(title);

            if (movie.overview) {
                const overview = document.createElement('p');
                overview.className = 'mi-bulk__overview';
                overview.textContent = movie.overview;
                details.appendChild(overview);
            }

            preview.appendChild(details);
            container.appendChild(preview);
        }

        function rowByKey(key) {
            return model ? model.row(key) : null;
        }

        function rowElement(key) {
            return tableContainer.querySelector('[data-mi-bulk-row="' + key + '"]');
        }

        function rowIsConnected(key, expectedGeneration) {
            const element = rowElement(key);
            return generation === expectedGeneration && Boolean(element && element.isConnected);
        }

        function importIsLocked(row) {
            return row.importState !== null;
        }

        function retryPreparation(key) {
            automaticRetries.set(key, 0);
            retryableRows.delete(key);
            model.begin(key);
            renderTable();
            preparationQueue.unshift(key);
            pumpPreparation();
        }

        function editPastedList() {
            if (!model || reviewIsBusy()) {
                return;
            }

            if (!window.confirm(t('Return to the pasted list? Your match choices and review progress will be cleared.'))) {
                return;
            }

            generation += 1;
            activeRequests = 0;
            preparationQueue = [];
            pauseUntil = 0;
            if (pauseTimer !== null) {
                window.clearInterval(pauseTimer);
                pauseTimer = null;
            }

            model = null;
            activeBatch = null;
            importBatchMessage = '';
            importScheduler = { active: 0, queue: [] };
            showAllRows = false;
            expandedCandidateRows.clear();
            retryableRows.clear();
            automaticRetries.clear();
            renderedRowSignatures.clear();
            inputStatus.textContent = '';
            batchStatus.textContent = '';
            summary.textContent = '';
            tableContainer.replaceChildren();
            emptyState.classList.add('hidden');
            toggleButton.classList.add('hidden');
            toggleButton.setAttribute('aria-pressed', 'false');
            toggleButton.textContent = t('Show all movies');
            reimportWarning.textContent = '';
            importButton.disabled = true;
            importButton.textContent = t('Import {count, plural, =1{# ready movie} other{# ready movies}}', {
                count: 0,
            });
            reviewButton.removeAttribute('aria-busy');
            reviewView.classList.add('hidden');
            inputView.classList.remove('hidden');
            updateInputValidation();
            input.focus();
        }

        function appendCandidateChoices(container, row, candidates) {
            const fieldset = document.createElement('fieldset');
            const options = document.createElement('div');
            fieldset.className = 'mi-bulk__candidates';
            const legend = document.createElement('legend');
            legend.className = 'mi-bulk__candidate-legend';
            legend.textContent = t('Choose match');
            fieldset.appendChild(legend);
            options.id = 'mi-bulk-' + mountId + '-' + row.key + '-candidates';

            const expanded = expandedCandidateRows.has(row.key);
            const visibleCandidates = expanded
                ? candidates
                : candidates.slice(0, MAX_VISIBLE_CANDIDATES);

            visibleCandidates.forEach(function (candidate, index) {
                const option = document.createElement('div');
                const radio = document.createElement('input');
                const label = document.createElement('label');
                const optionId = 'mi-bulk-' + mountId + '-' + row.key + '-' + index;
                const candidateFocusKey = 'candidate:' + row.key + ':' + candidate.tmdbId;

                option.className = 'mi-bulk__candidate';

                radio.type = 'radio';
                radio.id = optionId;
                radio.name = 'mi-bulk-candidate-' + mountId + '-' + row.key;
                radio.value = String(candidate.tmdbId);
                radio.checked = row.selectedTmdbId === candidate.tmdbId;
                radio.disabled = importIsLocked(row);
                radio.dataset.miBulkFocus = candidateFocusKey;
                radio.addEventListener('change', function () {
                    if (!radio.checked) {
                        return;
                    }

                    model.select(row.key, candidate.tmdbId);
                    renderTable(candidateFocusKey);
                });

                label.htmlFor = optionId;
                label.className = 'mi-bulk__candidate-label';
                appendMovie(label, candidate);
                option.appendChild(radio);
                option.appendChild(label);
                options.appendChild(option);
            });

            fieldset.appendChild(options);

            if (!expanded && candidates.length > MAX_VISIBLE_CANDIDATES) {
                const remaining = candidates.length - MAX_VISIBLE_CANDIDATES;
                const showMore = document.createElement('button');
                showMore.type = 'button';
                showMore.className = 'btn small mi-bulk__show-more';
                showMore.dataset.miBulkShowMore = '';
                showMore.setAttribute('aria-controls', options.id);
                showMore.setAttribute('aria-expanded', 'false');
                showMore.textContent = t('Show {count, plural, =1{# more match} other{# more matches}}', {
                    count: remaining,
                });
                showMore.addEventListener('click', function () {
                    expandedCandidateRows.add(row.key);
                    const firstRevealed = candidates[MAX_VISIBLE_CANDIDATES];
                    renderTable('candidate:' + row.key + ':' + firstRevealed.tmdbId);
                });
                fieldset.appendChild(showMore);
            }

            container.appendChild(fieldset);
        }

        function appendEditLink(container, row, editUrl) {
            const url = editUrl || (row.movie && row.movie.editUrl);
            if (!row.movie || !url) {
                return;
            }

            const link = document.createElement('a');
            link.href = url;
            link.textContent = t('Edit entry');
            link.dataset.miBulkFocus = 'import-edit:' + row.key;
            link.setAttribute('aria-label', t('Edit entry for {title}', {
                title: labelFor(row.movie),
            }));
            container.appendChild(link);
        }

        function appendReimport(container, row) {
            const wrapper = document.createElement('label');
            const checkbox = document.createElement('input');
            const reimportFocusKey = 'reimport:' + row.key;

            wrapper.className = 'mi-bulk__reimport';

            checkbox.type = 'checkbox';
            if (rules) {
                checkbox.setAttribute('aria-describedby', rules.id);
            }
            checkbox.checked = row.reimport;
            checkbox.disabled = importIsLocked(row);
            checkbox.dataset.miBulkFocus = reimportFocusKey;
            checkbox.setAttribute('aria-label', t('Re-import {title} and overwrite its title and mapped values', {
                title: labelFor(row.movie),
            }));
            checkbox.addEventListener('change', function () {
                model.setReimport(row.key, checkbox.checked);
                renderTable(reimportFocusKey);
            });

            wrapper.appendChild(checkbox);
            wrapper.appendChild(document.createTextNode(t('Re-import and overwrite the title and mapped values')));
            container.appendChild(wrapper);
        }

        function appendInvalidAction(container, row) {
            const button = document.createElement('button');
            const invalidFocusKey = 'invalid:' + row.key;
            button.type = 'button';
            button.className = 'btn small';
            button.dataset.miBulkFocus = invalidFocusKey;
            button.dataset.miBulkRowAction = '';

            if (retryableRows.has(row.key)) {
                button.textContent = t('Retry');
                button.setAttribute('aria-label', t('Retry resolving {title}', {
                    title: row.original,
                }));
                button.addEventListener('click', function () {
                    retryPreparation(row.key);
                });
            } else {
                button.textContent = t('Edit pasted list');
                button.addEventListener('click', editPastedList);
            }

            container.appendChild(button);
        }

        function stateLabel(row) {
            if (row.importState === 'imported' && row.importData?.warningSummary) {
                return t('Saved with warnings');
            }

            if (row.importState !== null) {
                if (row.importState === 'failed'
                    && row.importData && row.importData.outcome === 'nothing-imported') {
                    return t('Nothing imported');
                }

                if (row.importState === 'pending'
                    && row.importData && row.importData.checking === true) {
                    return t('Checking…');
                }

                const importLabels = {
                    queueing: 'Queueing',
                    queued: 'Queued/importing',
                    imported: 'Imported',
                    failed: 'Import failed',
                    pending: 'Completion unconfirmed',
                };
                return t(importLabels[row.importState] || 'Import failed');
            }

            const labels = {
                resolving: 'Resolving',
                'choose-match': 'Choose match',
                ready: 'Ready',
                'already-imported': 'Already imported',
                duplicate: 'Duplicate',
                invalid: 'Invalid',
            };
            return t(labels[row.state] || 'Invalid');
        }

        function duplicateLine(row) {
            const owner = rowByKey(row.duplicateOf);
            return owner ? owner.line : row.duplicateOf;
        }

        function appendImportAction(container, row) {
            const data = row.importData || {};

            if (row.movie && row.movie.imported
                && ['queueing', 'queued'].includes(row.importState)) {
                appendEditLink(container, row);
                appendReimport(container, row);
                return;
            }

            if (row.importState === 'imported') {
                appendEditLink(container, row, data.editUrl);
                if (data.warningSummary) {
                    const note = document.createElement('p');
                    note.dir = 'auto';
                    note.textContent = data.warningSummary;
                    container.appendChild(note);
                }
                return;
            }

            if (row.importState === 'failed') {
                if (data.error) {
                    const reason = document.createElement('p');
                    reason.textContent = data.error;
                    container.appendChild(reason);
                }

                if (data.needsReview) {
                    return;
                }
                const retry = document.createElement('button');
                retry.type = 'button';
                retry.className = 'btn small';
                retry.textContent = t('Retry import');
                retry.dataset.miBulkFocus = 'import-retry:' + row.key;
                retry.setAttribute('aria-label', t('Retry importing {title}', {
                    title: labelFor(row.movie),
                }));
                retry.addEventListener('click', function () {
                    retryImport(row.key, document.activeElement === retry);
                });
                container.appendChild(retry);
                return;
            }

            if (row.importState === 'pending' && data.checking !== true) {
                const check = document.createElement('button');
                check.type = 'button';
                check.className = 'btn small';
                check.textContent = t('Check status');
                check.dataset.miBulkFocus = 'import-check:' + row.key;
                check.setAttribute('aria-label', t('Check status for {title}', {
                    title: labelFor(row.movie),
                }));
                check.addEventListener('click', function () {
                    checkImportStatus(row.key, document.activeElement === check);
                });
                container.appendChild(check);
            }
        }

        function appendReviewRow(body, row, columnTitles) {
            const tableRow = document.createElement('tr');
            const pasted = cell(columnTitles[0]);
            const match = cell(columnTitles[1]);
            const status = cell(columnTitles[2]);
            const action = cell(columnTitles[3]);
            const candidates = row.candidates;

            tableRow.dataset.miBulkRow = row.key;
            tableRow.dataset.miBulkState = row.importState || row.state;
            pasted.className = 'mi-bulk__source';
            match.className = 'mi-bulk__match';
            status.className = 'mi-bulk__status-cell';
            action.className = 'mi-bulk__action';
            pasted.textContent = row.original;

            if (candidates.length > 0) {
                appendCandidateChoices(match, row, candidates);
            } else if (row.movie) {
                appendMovie(match, row.movie);
            } else if (row.state === 'invalid' && row.error) {
                match.textContent = row.error;
            }

            status.textContent = stateLabel(row);

            if (row.importState !== null) {
                appendImportAction(action, row);
            } else if (row.state === 'duplicate') {
                action.textContent = t('Duplicate of pasted line {line}.', {
                    line: duplicateLine(row),
                });
            } else if (row.movie && row.movie.blocked) {
                action.textContent = t('This linked entry is unavailable for re-import.');
            } else if (row.movie && row.movie.imported) {
                appendEditLink(action, row);
                appendReimport(action, row);
            } else if (row.state === 'invalid' && row.failureReason !== 'configuration') {
                appendInvalidAction(action, row);
            }

            tableRow.appendChild(pasted);
            tableRow.appendChild(match);
            tableRow.appendChild(status);
            tableRow.appendChild(action);
            body.appendChild(tableRow);
            return tableRow;
        }

        function rowRenderSignature(row) {
            return JSON.stringify({
                candidatesExpanded: expandedCandidateRows.has(row.key),
                retryable: retryableRows.has(row.key),
                row: row,
            });
        }

        function rowNeedsAttention(row) {
            if (row.importState !== null) {
                return !!row.importData?.warningSummary || ['failed', 'pending'].includes(row.importState);
            }

            return ['resolving', 'choose-match', 'invalid'].includes(row.state);
        }

        function updateSummary() {
            const counts = model.counts();
            const excluded = counts.alreadyImported + counts.duplicate;
            const signature = [
                counts.total,
                counts.ready,
                counts.needsMatch,
                excluded,
                counts.resolving,
                counts.invalid + counts.failed,
                counts.queueing,
                counts.queued,
                counts.pending,
                counts.imported,
                counts.withWarnings,
                counts.nothingImported,
            ].join(':');

            if (signature !== lastSummary) {
                lastSummary = signature;
                const parts = [t('{total} total: {ready} ready, {needsReview, plural, =1{# needs review} other{# need review}}, {excluded} excluded, {resolving} resolving, {failed} failed.', {
                    excluded: excluded,
                    failed: counts.invalid + counts.failed,
                    needsReview: counts.needsMatch,
                    ready: counts.ready,
                    resolving: counts.resolving,
                    total: counts.total,
                })];
                if (counts.queueing) {
                    parts.push(t('{count} submitting.', { count: counts.queueing }));
                }
                if (counts.queued) {
                    parts.push(t('{count} queued or importing.', { count: counts.queued }));
                }
                if (counts.imported > counts.withWarnings) {
                    parts.push(t('{count} imported.', { count: counts.imported - counts.withWarnings }));
                }
                if (counts.withWarnings) {
                    parts.push(t('{count} saved with warnings.', { count: counts.withWarnings }));
                }
                if (counts.pending) {
                    parts.push(t('{count} unconfirmed.', { count: counts.pending }));
                }
                if (counts.nothingImported) {
                    parts.push(t('{count} no longer found on TMDB.', { count: counts.nothingImported }));
                }
                summary.textContent = parts.join(' ');
            }

            const readyCount = counts.ready;
            importButton.textContent = t('Import {count, plural, =1{# ready movie} other{# ready movies}}', {
                count: readyCount,
            });
            importButton.disabled = readyCount === 0 || activeBatch !== null;

            const reimportCount = counts.reimports;
            reimportWarning.textContent = reimportCount === 0
                ? ''
                : t('{count, plural, =1{# re-import will update an existing entry.} other{# re-imports will update existing entries.}} Changes to live movies can appear immediately.', {
                    count: reimportCount,
                });
            updateEditAvailability();
        }

        function announce(message, isConnected) {
            MovieImporterImportTracker.announce({
                isConnected: isConnected,
                message: message,
            });
        }

        function setImportBatchMessage(message) {
            importBatchMessage = message;
            batchStatus.textContent = message;
            announce(message, function () {
                return root.isConnected && importBatchMessage === message;
            });
        }

        function clearImportBatchMessage() {
            importBatchMessage = '';
            batchStatus.textContent = '';
        }

        function batchRowSettled(batch, key, queued) {
            if (!batch || activeBatch !== batch || !batch.awaiting.has(key)) {
                return;
            }

            batch.awaiting.delete(key);
            if (queued) {
                batch.queued += 1;
            } else {
                batch.failed += 1;
            }

            if (batch.awaiting.size !== 0) {
                return;
            }

            activeBatch = null;
            updateEditAvailability();
            if (batch.failed === 0) {
                setImportBatchMessage(t('{count, plural, =1{# movie was queued. You can leave this page while Craft processes it.} other{All # movies were queued. You can leave this page while Craft processes them.}}', {
                    count: batch.total,
                }));
            } else {
                setImportBatchMessage(t('{queued} queued, {failed} could not be queued.', {
                    failed: batch.failed,
                    queued: batch.queued,
                }));
            }
        }

        function importTaskIsCurrent(task) {
            return importScheduler === task.scheduler
                && generation === task.generation
                && rowByKey(task.key) !== null;
        }

        function importFocusKey(row) {
            if (row.importState === 'imported') {
                return 'import-edit:' + row.key;
            }

            if (row.importState === 'pending') {
                return 'import-check:' + row.key;
            }

            return 'import-retry:' + row.key;
        }

        function announceImportOutcome(row) {
            const key = row.key;
            const outcomeGeneration = generation;
            if (!rowIsConnected(key, outcomeGeneration)) {
                return;
            }

            announce(t('{title}: {state}', {
                state: row.importData?.warningSummary
                    ? t('{state}. {detail}', { state: stateLabel(row), detail: row.importData.warningSummary })
                    : stateLabel(row),
                title: labelFor(row.movie),
            }), function () {
                return rowIsConnected(key, outcomeGeneration);
            });
        }

        function applyImportOutcome(key, outcome, restoreFocus) {
            const current = rowByKey(key);
            if (!current) {
                return;
            }

            const result = outcome && typeof outcome === 'object' ? outcome : {};
            const jobId = result.jobId ?? (current.importData && current.importData.jobId) ?? null;
            let state = result.state;
            if (!['imported', 'failed', 'nothing-imported', 'pending'].includes(state)) {
                state = 'failed';
            }

            if (state === 'imported') {
                model.setImportState(key, 'imported', {
                    editUrl: result.editUrl || null,
                    warningSummary: result.reason === 'warnings'
                        ? result.warningSummary || t('Review the entry and ask an administrator to check the logs.')
                        : null,
                    jobId: jobId,
                    outcome: state,
                });
            } else if (state === 'pending') {
                model.setImportState(key, 'pending', {
                    checking: false,
                    jobId: jobId,
                    outcome: state,
                });
            } else {
                model.setImportState(key, 'failed', {
                    error: result.error || null,
                    needsReview: Boolean(result.retryAfter)
                        || ['conflict', 'permission', 'expired', 'interrupted', 'configuration', 'invalid-response', 'throttled', 'asset-move'].includes(result.reason),
                    jobId: jobId,
                    outcome: state,
                });
            }

            const leavingBanner = !activeBatch && document.activeElement === batchStatus;
            if (!activeBatch && importBatchMessage !== '') {
                clearImportBatchMessage();
            }
            const updated = rowByKey(key);
            renderTable(restoreFocus ? importFocusKey(updated) : null);
            if (leavingBanner) {
                summary.focus();
            }
            announceImportOutcome(updated);
        }

        function handleImportSubmitError(task, error) {
            if (!importTaskIsCurrent(task)) {
                return;
            }

            model.setImportState(task.key, 'failed', {
                error: submissionErrorMessage(error),
                jobId: null,
                outcome: 'failed',
            });
            batchRowSettled(task.batch, task.key, false);

            const updated = rowByKey(task.key);
            renderTable(task.restoreFocus ? importFocusKey(updated) : null);
            announceImportOutcome(updated);
        }

        function finishImportTask(task) {
            task.scheduler.active -= 1;
            if (importScheduler === task.scheduler) {
                pumpImportSubmissions();
            }
        }

        function submitImportTask(task) {
            const current = rowByKey(task.key);
            if (!current || !current.movie) {
                finishImportTask(task);
                return;
            }

            const options = {
                tmdbId: current.movie.tmdbId,
                title: current.movie.title || t('Untitled'),
                reimport: current.reimport === true,
                review: current.movie.review,
                primarySiteId: root.dataset.miPrimarySite,
                rulesVersion: rules?.dataset.miRulesVersion,
                isConnected: function () {
                    // Filtering the table removes the row node, not the subscription.
                    return root.isConnected && importTaskIsCurrent(task);
                },
                onQueued: function (jobId) {
                    if (!importTaskIsCurrent(task)) {
                        return;
                    }

                    model.setImportState(task.key, 'queued', {
                        jobId: jobId,
                        outcome: 'queued',
                    });
                    batchRowSettled(task.batch, task.key, true);
                    renderTable();
                },
                onResolve: function (outcome) {
                    if (importTaskIsCurrent(task)) {
                        applyImportOutcome(task.key, outcome, task.restoreFocus);
                    }
                },
                onSubmitError: function (error) {
                    handleImportSubmitError(task, error);
                },
            };

            let submission;
            try {
                submission = MovieImporterImportTracker.submit(options);
            } catch (error) {
                handleImportSubmitError(task, error);
                finishImportTask(task);
                return;
            }

            Promise.resolve(submission)
                .catch(function () {})
                .finally(function () {
                    finishImportTask(task);
                });
        }

        function pumpImportSubmissions() {
            const scheduler = importScheduler;

            while (scheduler.active < MAX_IMPORT_SUBMISSIONS && scheduler.queue.length > 0) {
                const task = scheduler.queue.shift();
                if (!importTaskIsCurrent(task)) {
                    continue;
                }

                scheduler.active += 1;
                submitImportTask(task);
            }
        }

        function enqueueImport(key, batch, restoreFocus) {
            importScheduler.queue.push({
                batch: batch,
                generation: generation,
                key: key,
                restoreFocus: restoreFocus,
                scheduler: importScheduler,
            });
            pumpImportSubmissions();
        }

        function retryImport(key, restoreFocus) {
            const row = rowByKey(key);
            if (!row || row.importState !== 'failed') {
                return;
            }

            clearImportBatchMessage();
            model.setImportState(key, 'queueing', { outcome: 'queueing' });
            renderTable();
            if (restoreFocus) {
                summary.focus();
            }
            enqueueImport(key, null, restoreFocus);
        }

        function checkImportStatus(key, restoreFocus) {
            const row = rowByKey(key);
            if (!row || row.importState !== 'pending' || !row.importData.jobId
                || row.importData.checking === true) {
                return;
            }

            const jobId = row.importData.jobId;
            const checkGeneration = generation;
            model.setImportState(key, 'pending', {
                checking: true,
                jobId: jobId,
                outcome: 'pending',
            });
            renderTable();
            if (restoreFocus) {
                summary.focus();
            }

            MovieImporterImportTracker.watch({
                tmdbId: row.movie.tmdbId,
                jobId: jobId,
                isConnected: function () {
                    return rowIsConnected(key, checkGeneration);
                },
                onResolve: function (outcome) {
                    if (generation === checkGeneration && rowByKey(key)) {
                        applyImportOutcome(key, outcome, restoreFocus);
                    }
                },
            });
        }

        function beginImport() {
            if (!model || activeBatch !== null) {
                return;
            }

            const ready = model.readyRows();
            if (ready.length === 0) {
                return;
            }

            const hadFocus = document.activeElement === importButton;
            const batch = {
                awaiting: new Set(ready.map(function (row) {
                    return row.key;
                })),
                failed: 0,
                queued: 0,
                total: ready.length,
            };
            activeBatch = batch;
            showAllRows = true;

            ready.forEach(function (row) {
                model.setImportState(row.key, 'queueing', { outcome: 'queueing' });
            });
            setImportBatchMessage(t('Queueing {count, plural, =1{# movie} other{# movies}}—keep this page open.', {
                count: ready.length,
            }));
            renderTable();

            if (hadFocus) {
                batchStatus.tabIndex = -1;
                batchStatus.focus();
            }

            ready.forEach(function (row) {
                enqueueImport(row.key, batch, false);
            });
        }

        function renderTable(preferredFocusKey) {
            if (!model) {
                return;
            }

            const activeElement = document.activeElement;
            const previousFocusKey = activeElement && activeElement.dataset
                ? activeElement.dataset.miBulkFocus
                : null;
            let table = tableContainer.querySelector('.mi-bulk__table');
            let body;
            const columnTitles = [t('Pasted line'), t('TMDB match'), t('Status'), t('Action')];

            if (!table) {
                table = document.createElement('table');
                const head = document.createElement('thead');
                const headingRow = document.createElement('tr');
                body = document.createElement('tbody');

                table.className = 'data fullwidth collapsible mi-bulk__table';
                if (reviewHeading && reviewHeading.id) {
                    table.setAttribute('aria-labelledby', reviewHeading.id);
                } else {
                    table.setAttribute('aria-label', t('Review movies'));
                }

                columnTitles.forEach(function (title) {
                    const heading = document.createElement('th');
                    heading.scope = 'col';
                    heading.textContent = title;
                    headingRow.appendChild(heading);
                });
                head.appendChild(headingRow);
                table.appendChild(head);
                table.appendChild(body);
                tableContainer.appendChild(table);
            } else {
                body = table.tBodies[0];
            }

            const allRows = model.rows();
            const attentionRows = allRows.filter(rowNeedsAttention);
            const visibleRows = showAllRows ? allRows : attentionRows;
            const hiddenRowCount = allRows.length - attentionRows.length;

            toggleButton.classList.toggle('hidden', hiddenRowCount === 0);
            toggleButton.setAttribute('aria-pressed', showAllRows ? 'true' : 'false');
            toggleButton.textContent = showAllRows
                ? t('Show movies needing attention')
                : t('Show all movies');
            table.classList.toggle('hidden', visibleRows.length === 0);
            emptyState.classList.toggle('hidden', visibleRows.length !== 0);

            const existingRows = new Map([...body.querySelectorAll('[data-mi-bulk-row]')]
                .map(function (element) {
                    return [element.dataset.miBulkRow, element];
                }));
            const nextSignatures = new Map();
            const rows = document.createDocumentFragment();
            visibleRows.forEach(function (row) {
                const signature = rowRenderSignature(row);
                const existing = existingRows.get(row.key);

                if (existing && renderedRowSignatures.get(row.key) === signature) {
                    rows.appendChild(existing);
                } else {
                    appendReviewRow(rows, row, columnTitles);
                }
                nextSignatures.set(row.key, signature);
            });

            body.replaceChildren(rows);
            renderedRowSignatures.clear();
            nextSignatures.forEach(function (signature, key) {
                renderedRowSignatures.set(key, signature);
            });
            updateSummary();
            focusAfterRender(preferredFocusKey, previousFocusKey);
        }

        function placeInitialFocus() {
            if (initialFocusPlaced || activeRequests !== 0 || preparationQueue.length !== 0
                || pauseUntil > Date.now()) {
                return;
            }

            initialFocusPlaced = true;
            const target = tableContainer.querySelector(
                '[data-mi-bulk-state="choose-match"] input[type="radio"], '
                + '[data-mi-bulk-state="invalid"] [data-mi-bulk-row-action]',
            );
            (target || summary).focus();
        }

        function updatePauseMessage() {
            if (importBatchMessage !== '') {
                batchStatus.textContent = importBatchMessage;
                return;
            }

            const seconds = Math.max(0, Math.ceil((pauseUntil - Date.now()) / 1000));
            if (seconds === 0) {
                batchStatus.textContent = '';
                return;
            }

            batchStatus.textContent = t('TMDB asked Movie Importer to slow down. Retrying in {seconds} seconds.', {
                seconds,
            });
        }

        function startPause(seconds, requestGeneration) {
            pauseUntil = Math.max(pauseUntil, Date.now() + (seconds * 1000));
            updatePauseMessage();

            if (pauseTimer !== null) {
                return;
            }

            announce(t('TMDB asked Movie Importer to slow down. Movie review is paused briefly.'), function () {
                return requestGeneration === generation && root.isConnected;
            });

            pauseTimer = window.setInterval(function () {
                if (requestGeneration !== generation || !root.isConnected) {
                    window.clearInterval(pauseTimer);
                    pauseTimer = null;
                    return;
                }

                if (Date.now() >= pauseUntil) {
                    window.clearInterval(pauseTimer);
                    pauseTimer = null;
                    pauseUntil = 0;
                    updatePauseMessage();
                    announce(t('Retrying movie review now.'), function () {
                        return requestGeneration === generation && root.isConnected;
                    });
                    pumpPreparation();
                    return;
                }

                updatePauseMessage();
            }, 1000);
        }

        function handlePreparationFailure(row, error, requestGeneration) {
            const retryAfter = positiveRetryAfter(error);

            if (retryAfter !== null) {
                const retries = automaticRetries.get(row.key) || 0;
                if (retries < MAX_AUTOMATIC_RATE_LIMIT_RETRIES) {
                    automaticRetries.set(row.key, retries + 1);
                    preparationQueue.unshift(row.key);
                    startPause(retryAfter, requestGeneration);
                    return;
                }

                retryableRows.add(row.key);
                model.fail(row.key, errorMessage(error), retryAfter);
                renderTable();
                return;
            }

            const reason = responseData(error).reason;
            if (row.kind === 'tmdb-id' && reason === 'not-found') {
                retryableRows.delete(row.key);
                model.fail(row.key, t('No TMDB movie was found for this ID.'));
            } else if (reason === 'configuration' || reason === 'invalid') {
                retryableRows.delete(row.key);
                model.fail(row.key, errorMessage(error), null, reason);
                if (reason === 'configuration') {
                    // The remaining rows use the same key. Leave requests already in flight alone.
                    preparationQueue.splice(0).forEach(function (key) {
                        retryableRows.delete(key);
                        model.fail(key, errorMessage(error), null, reason);
                    });
                }
            } else {
                retryableRows.add(row.key);
                model.fail(row.key, errorMessage(error));
            }
            renderTable();
        }

        function prepare(row, requestGeneration) {
            const action = row.kind === 'tmdb-id'
                ? 'movie-importer/bulk/movie'
                : 'movie-importer/search';
            const data = row.kind === 'tmdb-id'
                ? { tmdbId: row.tmdbId }
                : { query: row.title };

            if (row.kind === 'title' && row.year !== null) {
                data.year = row.year;
            }

            activeRequests += 1;
            model.begin(row.key);
            renderTable();

            Craft.sendActionRequest('POST', action, { data })
                .then(function (response) {
                    if (requestGeneration !== generation || !root.isConnected) {
                        return;
                    }

                    automaticRetries.delete(row.key);
                    retryableRows.delete(row.key);

                    if (row.kind === 'tmdb-id') {
                        const resolved = response.data && response.data.movie;
                        if (resolved) {
                            const updated = model.applyExact(row.key, resolved);
                            if (!updated || !updated.movie) {
                                retryableRows.add(row.key);
                                model.fail(row.key, invalidResponseMessage());
                            }
                        } else {
                            retryableRows.add(row.key);
                            model.fail(row.key, invalidResponseMessage());
                        }
                    } else {
                        const results = response.data && Array.isArray(response.data.results)
                            ? response.data.results
                            : null;
                        if (results === null) {
                            retryableRows.add(row.key);
                            model.fail(row.key, invalidResponseMessage());
                        } else if (results.length === 0) {
                            model.fail(row.key, t('No matches were found.'));
                        } else {
                            const updated = model.applyCandidates(row.key, results);
                            if (!updated || updated.candidates.length === 0) {
                                retryableRows.add(row.key);
                                model.fail(row.key, invalidResponseMessage());
                            }
                        }
                    }
                    renderTable();
                })
                .catch(function (error) {
                    if (requestGeneration === generation && root.isConnected) {
                        handlePreparationFailure(row, error, requestGeneration);
                    }
                })
                .finally(function () {
                    if (requestGeneration !== generation) {
                        return;
                    }

                    activeRequests -= 1;
                    if (!root.isConnected) {
                        return;
                    }
                    pumpPreparation();
                    updateEditAvailability();
                });
        }

        function pumpPreparation() {
            if (!root.isConnected || !model || pauseUntil > Date.now()) {
                return;
            }

            while (activeRequests < MAX_PREPARATION_REQUESTS && preparationQueue.length > 0) {
                const key = preparationQueue.shift();
                const row = rowByKey(key);
                if (row) {
                    prepare(row, generation);
                }
            }

            placeInitialFocus();
        }

        function beginReview() {
            const requestGeneration = generation + 1;
            generation = requestGeneration;
            reviewButton.disabled = true;
            reviewButton.setAttribute('aria-busy', 'true');
            inputStatus.textContent = '';

            Craft.sendActionRequest('POST', 'movie-importer/bulk/parse', {
                data: { input: input.value },
            }).then(function (response) {
                if (requestGeneration !== generation) {
                    return;
                }

                const rows = response.data && response.data.rows;
                if (!Array.isArray(rows) || rows.length === 0) {
                    reviewButton.removeAttribute('aria-busy');
                    inputStatus.textContent = invalidResponseMessage();
                    updateReviewAvailability(pastedRowCount(input.value));
                    return;
                }
                model = window.MovieImporterBulkModel.create(rows);
                activeRequests = 0;
                preparationQueue = rows.filter(function (row) {
                    return row.kind !== 'invalid' && !row.duplicateOf;
                }).map(function (row) {
                    return row.key;
                });
                pauseUntil = 0;
                initialFocusPlaced = false;
                lastSummary = null;
                activeBatch = null;
                importBatchMessage = '';
                importScheduler = { active: 0, queue: [] };
                showAllRows = false;
                expandedCandidateRows.clear();
                retryableRows.clear();
                automaticRetries.clear();
                renderedRowSignatures.clear();
                batchStatus.textContent = '';
                inputView.classList.add('hidden');
                reviewView.classList.remove('hidden');
                reviewButton.removeAttribute('aria-busy');
                renderTable();
                pumpPreparation();
            }).catch(function (error) {
                if (requestGeneration !== generation) {
                    return;
                }

                reviewButton.removeAttribute('aria-busy');
                inputStatus.textContent = errorMessage(error);
                updateReviewAvailability(pastedRowCount(input.value));
            });
        }

        input.addEventListener('input', updateInputValidation);
        toggleButton.addEventListener('click', function () {
            showAllRows = !showAllRows;
            renderTable();
        });
        reviewButton.addEventListener('click', beginReview);
        editButton.addEventListener('click', editPastedList);
        importButton.addEventListener('click', beginImport);
        updateInputValidation();
    }

    document.querySelectorAll('[data-movie-importer-bulk]').forEach(boot);
}());
