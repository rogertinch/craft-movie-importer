/** global: Craft */
/**
 * Movie Importer — bulk parsing, preparation, and review rendering.
 *
 * The browser-local model owns row state and duplicate identity. This script
 * owns only DOM binding and request scheduling, with no production build step.
 */
(function () {
    'use strict';

    const MAX_PREPARATION_REQUESTS = 3;
    const MAX_AUTOMATIC_RATE_LIMIT_RETRIES = 2;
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
        '[data-mi-bulk-table]',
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
        return typeof data.message === 'string' && data.message !== ''
            ? data.message
            : t('Unable to resolve this movie. Please try again.');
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
        const inputStatus = root.querySelector('[data-mi-bulk-status]');
        const reviewButton = root.querySelector('[data-mi-bulk-review]');
        const reviewView = root.querySelector('[data-mi-bulk-review-view]');
        const editButton = root.querySelector('[data-mi-bulk-edit]');
        const batchStatus = root.querySelector('[data-mi-bulk-batch-status]');
        const summary = root.querySelector('[data-mi-bulk-summary]');
        const tableContainer = root.querySelector('[data-mi-bulk-table]');
        const importButton = root.querySelector('[data-mi-bulk-import]');
        const reviewHeading = reviewView.querySelector('h2');

        let model = null;
        let generation = 0;
        let activeRequests = 0;
        let preparationQueue = [];
        let pauseUntil = 0;
        let pauseTimer = null;
        let initialFocusPlaced = false;
        let lastSummary = null;
        const candidatesByRow = new Map();
        const retryableRows = new Set();
        const automaticRetries = new Map();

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
                poster.width = 46;
                preview.appendChild(poster);
            }

            const details = document.createElement('div');
            const title = document.createElement('strong');
            title.textContent = labelFor(movie);
            details.appendChild(title);

            if (movie.overview) {
                const overview = document.createElement('p');
                overview.textContent = movie.overview;
                details.appendChild(overview);
            }

            preview.appendChild(details);
            container.appendChild(preview);
        }

        function rowByKey(key) {
            return model ? model.rows().find(function (row) {
                return row.key === key;
            }) : null;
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
            generation += 1;
            activeRequests = 0;
            preparationQueue = [];
            pauseUntil = 0;
            if (pauseTimer !== null) {
                window.clearInterval(pauseTimer);
                pauseTimer = null;
            }

            model = null;
            candidatesByRow.clear();
            retryableRows.clear();
            automaticRetries.clear();
            inputStatus.textContent = '';
            batchStatus.textContent = '';
            summary.textContent = '';
            tableContainer.replaceChildren();
            importButton.disabled = true;
            importButton.textContent = t('Import {count, plural, =1{# ready movie} other{# ready movies}}', {
                count: 0,
            });
            reviewButton.disabled = false;
            reviewButton.removeAttribute('aria-busy');
            reviewView.classList.add('hidden');
            inputView.classList.remove('hidden');
            input.focus();
        }

        function appendCandidateChoices(container, row, candidates) {
            const fieldset = document.createElement('fieldset');
            const legend = document.createElement('legend');
            legend.textContent = t('Choose match');
            fieldset.appendChild(legend);

            candidates.forEach(function (candidate, index) {
                const option = document.createElement('div');
                const radio = document.createElement('input');
                const label = document.createElement('label');
                const optionId = 'mi-bulk-' + mountId + '-' + row.key + '-' + index;
                const candidateFocusKey = 'candidate:' + row.key + ':' + candidate.tmdbId;

                radio.type = 'radio';
                radio.id = optionId;
                radio.name = 'mi-bulk-candidate-' + mountId + '-' + row.key;
                radio.value = String(candidate.tmdbId);
                radio.checked = row.selectedTmdbId === candidate.tmdbId;
                radio.dataset.miBulkFocus = candidateFocusKey;
                radio.addEventListener('change', function () {
                    if (!radio.checked) {
                        return;
                    }

                    model.select(row.key, candidate.tmdbId);
                    renderTable(candidateFocusKey);
                });

                label.htmlFor = optionId;
                appendMovie(label, candidate);
                option.appendChild(radio);
                option.appendChild(label);
                fieldset.appendChild(option);
            });

            container.appendChild(fieldset);
        }

        function appendEditLink(container, row) {
            if (!row.movie || !row.movie.editUrl) {
                return;
            }

            const link = document.createElement('a');
            link.href = row.movie.editUrl;
            link.textContent = t('Edit entry');
            link.setAttribute('aria-label', t('Edit entry for {title}', {
                title: labelFor(row.movie),
            }));
            container.appendChild(link);
        }

        function appendReimport(container, row) {
            const wrapper = document.createElement('label');
            const checkbox = document.createElement('input');
            const reimportFocusKey = 'reimport:' + row.key;

            checkbox.type = 'checkbox';
            checkbox.checked = row.reimport;
            checkbox.dataset.miBulkFocus = reimportFocusKey;
            checkbox.setAttribute('aria-label', t('Re-import {title}: mapped fields will be overwritten.', {
                title: labelFor(row.movie),
            }));
            checkbox.addEventListener('change', function () {
                model.setReimport(row.key, checkbox.checked);
                renderTable(reimportFocusKey);
            });

            wrapper.appendChild(checkbox);
            wrapper.appendChild(document.createTextNode(t('Re-import')));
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

        function appendReviewRow(body, row, columnTitles) {
            const tableRow = document.createElement('tr');
            const pasted = cell(columnTitles[0]);
            const match = cell(columnTitles[1]);
            const status = cell(columnTitles[2]);
            const action = cell(columnTitles[3]);
            const candidates = candidatesByRow.get(row.key) || [];

            tableRow.dataset.miBulkRow = row.key;
            tableRow.dataset.miBulkState = row.state;
            pasted.textContent = row.original;

            if (candidates.length > 0) {
                appendCandidateChoices(match, row, candidates);
            } else if (row.movie) {
                appendMovie(match, row.movie);
            } else if (row.state === 'invalid' && row.error) {
                match.textContent = row.error;
            }

            status.textContent = stateLabel(row);

            if (row.state === 'duplicate') {
                action.textContent = t('Duplicate of pasted line {line}.', {
                    line: duplicateLine(row),
                });
            } else if (row.movie && row.movie.imported) {
                appendEditLink(action, row);
                appendReimport(action, row);
            } else if (row.state === 'invalid') {
                appendInvalidAction(action, row);
            }

            tableRow.appendChild(pasted);
            tableRow.appendChild(match);
            tableRow.appendChild(status);
            tableRow.appendChild(action);
            body.appendChild(tableRow);
        }

        function updateSummary() {
            const counts = model.counts();
            const signature = [counts.ready, counts.needsMatch, counts.invalid].join(':');

            if (signature !== lastSummary) {
                lastSummary = signature;
                summary.textContent = t('{ready, plural, =1{# ready} other{# ready}}, {needsMatch, plural, =1{# needs a match} other{# need a match}}, {invalid, plural, =1{# invalid} other{# invalid}}.', {
                    ready: counts.ready,
                    needsMatch: counts.needsMatch,
                    invalid: counts.invalid,
                });
            }

            importButton.textContent = t('Import {count, plural, =1{# ready movie} other{# ready movies}}', {
                count: counts.ready,
            });
            importButton.disabled = counts.ready === 0;
        }

        function renderTable(preferredFocusKey) {
            if (!model) {
                return;
            }

            const activeElement = document.activeElement;
            const previousFocusKey = activeElement && activeElement.dataset
                ? activeElement.dataset.miBulkFocus
                : null;
            const table = document.createElement('table');
            const head = document.createElement('thead');
            const headingRow = document.createElement('tr');
            const body = document.createElement('tbody');
            const columnTitles = [t('Pasted line'), t('TMDB match'), t('Status'), t('Action')];

            table.className = 'data fullwidth collapsible';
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

            model.rows().forEach(function (row) {
                appendReviewRow(body, row, columnTitles);
            });

            table.appendChild(head);
            table.appendChild(body);
            tableContainer.replaceChildren(table);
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

            pauseTimer = window.setInterval(function () {
                if (requestGeneration !== generation) {
                    window.clearInterval(pauseTimer);
                    pauseTimer = null;
                    return;
                }

                if (Date.now() >= pauseUntil) {
                    window.clearInterval(pauseTimer);
                    pauseTimer = null;
                    pauseUntil = 0;
                    updatePauseMessage();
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

            const status = error && error.response ? error.response.status : null;
            if (row.kind === 'tmdb-id' && status === 400) {
                retryableRows.delete(row.key);
                model.fail(row.key, t('No TMDB movie was found for this ID.'));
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
                    if (requestGeneration !== generation) {
                        return;
                    }

                    automaticRetries.delete(row.key);
                    retryableRows.delete(row.key);

                    if (row.kind === 'tmdb-id') {
                        const resolved = response.data && response.data.movie;
                        if (resolved) {
                            model.applyExact(row.key, resolved);
                        } else {
                            model.fail(row.key, t('No TMDB movie was found for this ID.'));
                        }
                    } else {
                        const results = response.data && Array.isArray(response.data.results)
                            ? response.data.results
                            : [];
                        if (results.length === 0) {
                            candidatesByRow.delete(row.key);
                            model.fail(row.key, t('No matches were found.'));
                        } else {
                            const updated = model.applyCandidates(row.key, results);
                            candidatesByRow.set(row.key, updated.candidates);
                        }
                    }
                    renderTable();
                })
                .catch(function (error) {
                    if (requestGeneration === generation) {
                        handlePreparationFailure(row, error, requestGeneration);
                    }
                })
                .finally(function () {
                    if (requestGeneration !== generation) {
                        return;
                    }

                    activeRequests -= 1;
                    pumpPreparation();
                });
        }

        function pumpPreparation() {
            if (!model || pauseUntil > Date.now()) {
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

                const rows = response.data && Array.isArray(response.data.rows)
                    ? response.data.rows
                    : [];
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
                candidatesByRow.clear();
                retryableRows.clear();
                automaticRetries.clear();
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

                reviewButton.disabled = false;
                reviewButton.removeAttribute('aria-busy');
                inputStatus.textContent = errorMessage(error);
            });
        }

        reviewButton.addEventListener('click', beginReview);
        editButton.addEventListener('click', editPastedList);
    }

    document.querySelectorAll('[data-movie-importer-bulk]').forEach(boot);
}());
