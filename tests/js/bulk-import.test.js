// @vitest-environment jsdom

import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { loadScript } from './helpers/load-script.js';

const testDirectory = path.dirname(fileURLToPath(import.meta.url));
const modelPath = path.resolve(testDirectory, '../../src/web/assets/bulk/dist/bulk-model.js');
const importPath = path.resolve(testDirectory, '../../src/web/assets/bulk/dist/bulk-import.js');

function deferred() {
    let resolve;
    let reject;
    const promise = new Promise((resolvePromise, rejectPromise) => {
        resolve = resolvePromise;
        reject = rejectPromise;
    });

    return { promise, reject, resolve };
}

function fixture() {
    return `
        <div class="mi-bulk pane" data-movie-importer-bulk>
            <div role="region" aria-labelledby="mi-bulk-fixed-input-label" data-mi-bulk-input-view>
                <label id="mi-bulk-fixed-input-label" for="mi-bulk-fixed-input">Paste movies</label>
                <textarea id="mi-bulk-fixed-input" aria-describedby="mi-bulk-fixed-help mi-bulk-fixed-session mi-bulk-fixed-count mi-bulk-fixed-status" data-mi-bulk-input></textarea>
                <p id="mi-bulk-fixed-help">Input help</p>
                <p id="mi-bulk-fixed-session">This list stays in this tab.</p>
                <p id="mi-bulk-fixed-count" data-mi-bulk-count></p>
                <p id="mi-bulk-fixed-status" role="alert" data-mi-bulk-status></p>
                <button type="button" data-mi-bulk-review>Review movies</button>
            </div>
            <div class="hidden" role="region" aria-labelledby="mi-bulk-fixed-review-heading" data-mi-bulk-review-view>
                <h2 id="mi-bulk-fixed-review-heading">Review movies</h2>
                <button type="button" data-mi-bulk-edit>Edit pasted list</button>
                <p data-mi-bulk-batch-status></p>
                <div class="mi-bulk__review-tools">
                    <div role="status" aria-live="polite" tabindex="-1" data-mi-bulk-summary></div>
                    <button type="button" aria-controls="mi-bulk-fixed-review-results" aria-pressed="false" data-mi-bulk-toggle>Show all movies</button>
                </div>
                <div id="mi-bulk-fixed-review-results" class="mi-bulk__results">
                    <div data-mi-bulk-table></div>
                    <p class="hidden" data-mi-bulk-empty>No movies need your attention.</p>
                </div>
                <p id="test-rules" data-mi-import-rules>Import rules</p>
                <p data-mi-bulk-reimport-warning></p>
                <button type="button" disabled data-mi-bulk-import>Import ready movies</button>
            </div>
        </div>
    `;
}

function formatMessage(message, params = {}) {
    if (message.startsWith('{total} total:')) {
        const needsReview = message.includes('{needsReview, plural,') && params.needsReview === 1
            ? '1 needs review'
            : `${params.needsReview} need review`;

        return `${params.total} total: ${params.ready} ready, ${needsReview}, ${params.excluded} excluded, ${params.resolving} resolving, ${params.failed} failed.`;
    }

    if (message.startsWith('{count, plural, =1{# re-import')) {
        return params.count === 1
            ? '1 re-import will update an existing entry. Changes to live movies can appear immediately.'
            : `${params.count} re-imports will update existing entries. Changes to live movies can appear immediately.`;
    }

    if (message.startsWith('{ready, plural,')) {
        return `${params.ready} ready, ${params.needsMatch} ${params.needsMatch === 1 ? 'needs' : 'need'} a match, ${params.invalid} invalid.`;
    }

    if (message.startsWith('Import {count, plural,')) {
        return `Import ${params.count} ready ${params.count === 1 ? 'movie' : 'movies'}`;
    }

    if (message.startsWith('Queueing {count, plural,')) {
        return `Queueing ${params.count} ${params.count === 1 ? 'movie' : 'movies'}—keep this page open.`;
    }

    if (message.startsWith('{count, plural, =1{# movie was queued.')) {
        return params.count === 1
            ? '1 movie was queued. You can leave this page while Craft processes it.'
            : 'All ' + params.count + ' movies were queued. You can leave this page while Craft processes them.';
    }

    if (message.startsWith('Show {count, plural,')) {
        return `Show ${params.count} more ${params.count === 1 ? 'match' : 'matches'}`;
    }

    return message.replace(/\{(\w+)\}/g, (match, key) => (
        Object.prototype.hasOwnProperty.call(params, key) ? params[key] : match
    ));
}

function parsedRow(line, values = {}) {
    return {
        key: `line-${line}`,
        line,
        original: values.original ?? String(values.tmdbId ?? values.title ?? ''),
        kind: values.kind ?? (values.tmdbId ? 'tmdb-id' : 'title'),
        tmdbId: values.tmdbId ?? null,
        title: values.title ?? null,
        year: values.year ?? null,
        duplicateOf: values.duplicateOf ?? null,
        error: values.error ?? null,
    };
}

function parsedSixRows() {
    return [
        parsedRow(1, { tmdbId: 550 }),
        parsedRow(2, { title: 'Alien' }),
        parsedRow(3, { tmdbId: 603 }),
        parsedRow(4, { title: 'Heat' }),
        parsedRow(5, { tmdbId: 680 }),
        parsedRow(6, { title: 'Amélie' }),
    ];
}

function movie(tmdbId, title, year, overrides = {}) {
    return {
        tmdbId,
        title,
        year,
        poster: null,
        overview: '',
        imported: false,
        editUrl: null,
        ...overrides,
    };
}

describe('bulk review preparation', () => {
    let announcements;
    let importSubmissions;
    let maximumImportSubmissions;
    let requests;
    let statusChecks;
    let maximumPreparationRequests;
    let confirmEdit;

    function callsFor(action) {
        return requests.filter((request) => request.action === action);
    }

    function preparationCalls() {
        return requests.filter((request) => [
            'movie-importer/bulk/movie',
            'movie-importer/search',
        ].includes(request.action));
    }

    function activePreparationRequests() {
        return preparationCalls().filter((request) => !request.settled).length;
    }

    function resolve(request, data) {
        request.settled = true;
        request.operation.resolve({ data });
    }

    function reject(request, data, status = 500) {
        request.settled = true;
        request.operation.reject({ response: { data, status } });
    }

    async function flushPromises() {
        await Promise.resolve();
        await Promise.resolve();
        await Promise.resolve();
    }

    function paste(input) {
        const textarea = document.querySelector('[data-mi-bulk-input]');
        textarea.value = input;
        textarea.dispatchEvent(new Event('input', { bubbles: true }));
    }

    function clickReview() {
        document.querySelector('[data-mi-bulk-review]').click();
    }

    function resolveParse(rows) {
        const parseRequest = callsFor('movie-importer/bulk/parse')[0];
        expect(parseRequest, 'Review movies should submit the pasted input for parsing').toBeDefined();
        resolve(parseRequest, { rows });
    }

    function row(key) {
        return document.querySelector(`[data-mi-bulk-row="${key}"]`);
    }

    function showAllMovies() {
        const toggle = document.querySelector('[data-mi-bulk-toggle]');
        if (toggle.getAttribute('aria-pressed') === 'false') {
            toggle.click();
        }
    }

    function activeImportSubmissions() {
        return importSubmissions.filter((submission) => !submission.settled).length;
    }

    function clickImportReady() {
        const button = document.querySelector('[data-mi-bulk-import]');
        button.focus();
        button.click();
    }

    function resolveImportSubmission(submission, jobId) {
        submission.options.onQueued(jobId);
        submission.settled = true;
        submission.operation.resolve();
    }

    function rejectImportSubmission(submission, message) {
        const error = { response: { data: { message, reason: 'submission' }, status: 400 } };
        submission.options.onSubmitError(error);
        submission.settled = true;
        submission.operation.reject(error);
    }

    async function prepareExactMovies(movies) {
        paste(movies.map((item) => item.tmdbId).join('\n'));
        clickReview();
        resolveParse(movies.map((item, index) => parsedRow(index + 1, {
            tmdbId: item.tmdbId,
        })));
        await flushPromises();

        let resolved = 0;
        while (resolved < movies.length) {
            const request = preparationCalls()[resolved];
            expect(request, `Preparation request ${resolved + 1} should start`).toBeDefined();
            resolve(request, { movie: movies[resolved] });
            resolved += 1;
            await flushPromises();
        }
    }

    beforeEach(() => {
        announcements = [];
        importSubmissions = [];
        maximumImportSubmissions = 0;
        requests = [];
        statusChecks = [];
        maximumPreparationRequests = 0;
        confirmEdit = vi.spyOn(window, 'confirm').mockReturnValue(true);
        document.body.innerHTML = fixture();

        window.Craft = {
            t: vi.fn((category, message, params) => formatMessage(message, params)),
            sendActionRequest: vi.fn((method, action, options) => {
                const operation = deferred();
                const request = { action, method, operation, options, settled: false };
                requests.push(request);

                if (action !== 'movie-importer/bulk/parse') {
                    maximumPreparationRequests = Math.max(
                        maximumPreparationRequests,
                        activePreparationRequests(),
                    );
                }

                return operation.promise;
            }),
        };
        window.MovieImporterImportTracker = {
            announce: vi.fn((options) => {
                announcements.push(options);
            }),
            submit: vi.fn((options) => {
                const operation = deferred();
                const submission = { operation, options, settled: false };
                importSubmissions.push(submission);
                maximumImportSubmissions = Math.max(
                    maximumImportSubmissions,
                    activeImportSubmissions(),
                );
                return operation.promise;
            }),
            watch: vi.fn((options) => {
                statusChecks.push(options);
            }),
        };
        delete window.MovieImporterBulkModel;

        expect(() => loadScript(modelPath)).not.toThrow();
        expect(() => loadScript(importPath)).not.toThrow();
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.restoreAllMocks();
        delete window.Craft;
        delete window.MovieImporterBulkModel;
        delete window.MovieImporterImportTracker;
        document.body.innerHTML = '';
    });

    it('counts non-empty pasted rows and blocks empty or oversized batches before parsing', () => {
        const input = document.querySelector('[data-mi-bulk-input]');
        const count = document.querySelector('[data-mi-bulk-count]');
        const status = document.querySelector('[data-mi-bulk-status]');
        const review = document.querySelector('[data-mi-bulk-review]');

        expect(count.textContent).toBe('0 of 50 movies');
        expect(review.disabled).toBe(true);

        paste('Alien\n\n550');
        expect(count.textContent).toBe('2 of 50 movies');
        expect(review.disabled).toBe(false);
        expect(input.hasAttribute('aria-invalid')).toBe(false);

        paste(Array.from({ length: 51 }, (_, index) => String(index + 1)).join('\n'));
        expect(count.textContent).toBe('51 of 50 movies');
        expect(status.textContent).toBe('Paste no more than 50 movies at a time.');
        expect(input.getAttribute('aria-invalid')).toBe('true');
        expect(review.disabled).toBe(true);

        review.click();
        expect(callsFor('movie-importer/bulk/parse')).toHaveLength(0);
    });

    it('exposes a parse failure through the production alert contract', async () => {
        paste('Alien');
        clickReview();
        reject(callsFor('movie-importer/bulk/parse')[0], { reason: 'invalid', message: 'Could not parse this list.' }, 400);
        await flushPromises();

        const status = document.querySelector('[data-mi-bulk-status]');
        expect(status.getAttribute('role')).toBe('alert');
        expect(status.textContent).toBe('Could not parse this list.');
        expect(document.querySelector('[data-mi-bulk-review]').disabled).toBe(false);
    });

    it('keeps the pasted list editable when the parse response is malformed', async () => {
        paste('Alien');
        clickReview();
        resolve(callsFor('movie-importer/bulk/parse')[0], { rows: null });
        await flushPromises();

        expect(document.querySelector('[data-mi-bulk-input-view]').classList.contains('hidden')).toBe(false);
        expect(document.querySelector('[data-mi-bulk-review-view]').classList.contains('hidden')).toBe(true);
        expect(document.querySelector('[data-mi-bulk-status]').textContent)
            .toBe('Movie Importer received an invalid response. Please try again.');
        expect(document.querySelector('[data-mi-bulk-review]').disabled).toBe(false);
    });

    it('parses once and never exceeds three simultaneous preparation requests', async () => {
        paste('550\nAlien\n603\nHeat\n680\nAmélie');
        clickReview();

        expect(callsFor('movie-importer/bulk/parse')).toHaveLength(1);
        expect(callsFor('movie-importer/bulk/parse')[0]).toMatchObject({
            method: 'POST',
            options: { data: { input: '550\nAlien\n603\nHeat\n680\nAmélie' } },
        });

        resolveParse(parsedSixRows());
        await flushPromises();

        expect(activePreparationRequests()).toBe(3);
        resolve(preparationCalls()[0], { movie: movie(550, 'Fight Club', '1999') });
        await flushPromises();

        expect(activePreparationRequests()).toBe(3);
        expect(maximumPreparationRequests).toBe(3);
    });

    it('passes a parsed year to title search and never prepares parser duplicates', async () => {
        paste('Alien (1979)\n550\nhttps://www.themoviedb.org/movie/550');
        clickReview();
        resolveParse([
            parsedRow(1, { original: 'Alien (1979)', title: 'Alien', year: 1979 }),
            parsedRow(2, { tmdbId: 550 }),
            parsedRow(3, { tmdbId: 550, duplicateOf: 'line-2' }),
        ]);
        await flushPromises();

        expect(preparationCalls()).toHaveLength(2);
        expect(callsFor('movie-importer/search')[0].options.data).toEqual({ query: 'Alien', year: 1979 });
        expect(callsFor('movie-importer/bulk/movie')[0].options.data).toEqual({ tmdbId: 550 });
        showAllMovies();
        expect(row('line-3').textContent).toContain('Duplicate of pasted line 2.');
        expect(row('line-3').querySelector('button, input, a')).toBeNull();
    });

    it('requires an explicit radio choice even when a title has one candidate', async () => {
        paste('Alien');
        clickReview();
        resolveParse([parsedRow(1, { title: 'Alien' })]);
        await flushPromises();
        resolve(preparationCalls()[0], {
            results: [movie(348, 'Alien', '1979', {
                poster: 'https://image.tmdb.org/t/p/w92/alien.jpg',
                overview: 'The crew encounters a lethal organism.',
            })],
        });
        await flushPromises();

        const choice = row('line-1').querySelector('input[type="radio"]');
        const poster = row('line-1').querySelector('img');
        expect(choice).not.toBeNull();
        expect(choice.checked).toBe(false);
        expect(poster.loading).toBe('lazy');
        expect(poster.decoding).toBe('async');
        expect(choice.labels[0].textContent).toContain('Alien (1979)');
        expect(choice.labels[0].textContent).toContain('The crew encounters a lethal organism.');
        expect(row('line-1').querySelector('img').alt).toBe('');
        expect(row('line-1').textContent).toContain('Choose match');
        expect(document.querySelector('[data-mi-bulk-import]').textContent).toBe('Import 0 ready movies');
        expect(document.activeElement).toBe(choice);

        poster.dispatchEvent(new Event('error'));
        expect(row('line-1').querySelector('img')).toBeNull();

        choice.click();
        await flushPromises();

        expect(row('line-1')).toBeNull();
        expect(document.querySelector('[data-mi-bulk-import]').textContent).toBe('Import 1 ready movie');
        expect(document.activeElement).toBe(document.querySelector('[data-mi-bulk-summary]'));
    });

    it('shows only attention rows by default and can reveal the complete batch', async () => {
        paste('550\nAlien\nhttps://www.themoviedb.org/movie/550');
        clickReview();
        resolveParse([
            parsedRow(1, { tmdbId: 550 }),
            parsedRow(2, { title: 'Alien' }),
            parsedRow(3, { tmdbId: 550, duplicateOf: 'line-1' }),
        ]);
        await flushPromises();

        resolve(callsFor('movie-importer/bulk/movie')[0], {
            movie: movie(550, 'Fight Club', '1999'),
        });
        resolve(callsFor('movie-importer/search')[0], {
            results: [movie(348, 'Alien', '1979')],
        });
        await flushPromises();

        expect([...document.querySelectorAll('[data-mi-bulk-row]')]
            .map((element) => element.dataset.miBulkRow)).toEqual(['line-2']);
        expect(document.querySelector('[data-mi-bulk-summary]').textContent)
            .toBe('3 total: 1 ready, 1 needs review, 1 excluded, 0 resolving, 0 failed.');

        const toggle = document.querySelector('[data-mi-bulk-toggle]');
        expect(toggle.textContent).toBe('Show all movies');
        expect(toggle.getAttribute('aria-pressed')).toBe('false');
        toggle.click();

        expect([...document.querySelectorAll('[data-mi-bulk-row]')]
            .map((element) => element.dataset.miBulkRow)).toEqual(['line-1', 'line-2', 'line-3']);
        expect(toggle.textContent).toBe('Show movies needing attention');
        expect(toggle.getAttribute('aria-pressed')).toBe('true');
    });

    it('discloses only four title candidates until the editor asks for more', async () => {
        paste('Alien');
        clickReview();
        resolveParse([parsedRow(1, { title: 'Alien' })]);
        await flushPromises();
        resolve(preparationCalls()[0], {
            results: Array.from({ length: 6 }, (_, index) => movie(
                100 + index,
                `Alien ${index + 1}`,
                String(1979 + index),
            )),
        });
        await flushPromises();

        expect(row('line-1').querySelectorAll('input[type="radio"]')).toHaveLength(4);
        const more = row('line-1').querySelector('[data-mi-bulk-show-more]');
        expect(more.textContent).toBe('Show 2 more matches');
        expect(more.getAttribute('aria-expanded')).toBe('false');

        more.click();

        expect(row('line-1').querySelectorAll('input[type="radio"]')).toHaveLength(6);
        expect(row('line-1').querySelector('[data-mi-bulk-show-more]')).toBeNull();
        expect(document.activeElement.value).toBe('104');
    });

    it('protects review progress while preparation is active and confirms before clearing it', async () => {
        paste('550');
        clickReview();
        resolveParse([parsedRow(1, { tmdbId: 550 })]);
        await flushPromises();

        const edit = document.querySelector('[data-mi-bulk-edit]');
        expect(edit.disabled).toBe(true);
        edit.click();
        expect(confirmEdit).not.toHaveBeenCalled();

        resolve(preparationCalls()[0], { movie: movie(550, 'Fight Club', '1999') });
        await flushPromises();
        expect(edit.disabled).toBe(false);

        confirmEdit.mockReturnValueOnce(false);
        edit.click();
        expect(document.querySelector('[data-mi-bulk-review-view]').classList.contains('hidden')).toBe(false);
        expect(confirmEdit).toHaveBeenCalledWith(
            'Return to the pasted list? Your match choices and review progress will be cleared.',
        );

        confirmEdit.mockReturnValueOnce(true);
        edit.click();
        expect(document.querySelector('[data-mi-bulk-input-view]').classList.contains('hidden')).toBe(false);
    });

    it('keeps an imported exact match excluded until Re-import is checked', async () => {
        paste('550');
        clickReview();
        resolveParse([parsedRow(1, { tmdbId: 550 })]);
        await flushPromises();
        resolve(preparationCalls()[0], {
            movie: movie(550, 'Fight Club', '1999', {
                imported: true,
                editUrl: '/admin/entries/movies/17-fight-club',
            }),
        });
        await flushPromises();
        showAllMovies();

        const checkbox = row('line-1').querySelector('input[type="checkbox"]');
        expect(checkbox.checked).toBe(false);
        expect(checkbox.getAttribute('aria-describedby')).toBe('test-rules');
        expect(checkbox.getAttribute('aria-label')).toContain('Re-import');
        expect(checkbox.parentElement.textContent).toContain('Re-import and overwrite the title and mapped values');
        expect(row('line-1').querySelector('a').getAttribute('href')).toBe('/admin/entries/movies/17-fight-club');
        expect(row('line-1').textContent).toContain('Already imported');
        expect(document.querySelector('[data-mi-bulk-import]').textContent).toBe('Import 0 ready movies');

        checkbox.click();

        const checked = row('line-1').querySelector('input[type="checkbox"]');
        expect(checked.checked).toBe(true);
        expect(row('line-1').textContent).toContain('Ready');
        expect(document.querySelector('[data-mi-bulk-import]').textContent).toBe('Import 1 ready movie');
        expect(document.querySelector('[data-mi-bulk-reimport-warning]').textContent)
            .toBe('1 re-import will update an existing entry. Changes to live movies can appear immediately.');
        expect(document.activeElement).toBe(checked);
    });

    it('renders one named table and counts only ready rows while siblings remain unresolved or invalid', async () => {
        paste('550\nAlien\n0');
        clickReview();
        resolveParse([
            parsedRow(1, { tmdbId: 550 }),
            parsedRow(2, { title: 'Alien' }),
            parsedRow(3, { original: '0', kind: 'invalid', error: 'TMDB IDs must be positive integers.' }),
        ]);
        await flushPromises();
        resolve(callsFor('movie-importer/bulk/movie')[0], { movie: movie(550, 'Fight Club', '1999') });
        await flushPromises();
        showAllMovies();

        const table = document.querySelector('table.data.fullwidth.collapsible');
        expect(document.querySelectorAll('table')).toHaveLength(1);
        expect([...table.querySelectorAll('th')].map((cell) => cell.textContent)).toEqual([
            'Pasted line',
            'TMDB match',
            'Status',
            'Action',
        ]);
        expect([...table.querySelectorAll('td')].every((cell) => cell.hasAttribute('data-title'))).toBe(true);
        expect(table.closest('[aria-live]')).toBeNull();
        expect(row('line-1').textContent).toContain('Ready');
        expect(row('line-2').textContent).toContain('Resolving');
        expect(row('line-3').textContent).toContain('Invalid');
        expect(document.querySelector('[data-mi-bulk-import]').textContent).toBe('Import 1 ready movie');
        expect(document.querySelector('[data-mi-bulk-import]').disabled).toBe(false);
    });

    it.each([
        ['not-found', false, 'No TMDB movie was found'],
        ['configuration', false, 'Ask an administrator'],
        ['invalid', false, 'Invalid input'],
        ['unavailable', true, 'Try later'],
        [undefined, true, 'Unable to resolve'],
    ])('uses the failure reason for HTTP 400 (%s)', async (reason, canRetry, message) => {
        paste('550');
        clickReview();
        resolveParse([parsedRow(1, { tmdbId: 550 })]);
        await flushPromises();
        reject(preparationCalls()[0], { reason, message: reason ? message : undefined }, 400);
        await flushPromises();
        expect(row('line-1').textContent).toContain(message);
        const action = row('line-1').querySelector('button')?.textContent;
        expect(action === 'Retry').toBe(canRetry);
        if (reason === 'configuration') {
            expect(action).toBeUndefined();
        }
    });

    it('stops unsent work when the shared TMDB key is rejected', async () => {
        paste('1\n2\n3\n4');
        clickReview();
        resolveParse([1, 2, 3, 4].map((tmdbId) => parsedRow(tmdbId, { tmdbId })));
        await flushPromises();
        reject(preparationCalls()[0], { reason: 'configuration', message: 'Ask an administrator.' }, 400);
        await flushPromises();
        expect(preparationCalls()).toHaveLength(3);
        expect(row('line-4').textContent).toContain('Ask an administrator.');
    });

    it('allows retry after a missing preview payload', async () => {
        paste('550');
        clickReview();
        resolveParse([parsedRow(1, { tmdbId: 550 })]);
        await flushPromises();
        resolve(preparationCalls()[0], {});
        await flushPromises();
        expect(row('line-1').querySelector('button')?.textContent).toBe('Retry');
    });

    it('never displays an unexpected server diagnostic in a review row', async () => {
        paste('550');
        clickReview();
        resolveParse([parsedRow(1, { tmdbId: 550 })]);
        await flushPromises();
        reject(preparationCalls()[0], { message: 'PRIVATE_HOST SQL' }, 500);
        await flushPromises();
        expect(row('line-1').textContent).not.toContain('PRIVATE_HOST');
        expect(row('line-1').querySelector('button').textContent).toBe('Retry');
    });

    it('starts a normal-failure sibling immediately and renders a row-local Retry action', async () => {
        paste('1\n2\n3\n4');
        clickReview();
        resolveParse([1, 2, 3, 4].map((tmdbId) => parsedRow(tmdbId, { tmdbId })));
        await flushPromises();

        reject(preparationCalls()[0], { reason: 'unavailable', message: 'Network unavailable.' }, 400);
        await flushPromises();

        expect(preparationCalls()).toHaveLength(4);
        expect(activePreparationRequests()).toBe(3);
        expect(row('line-1').textContent).toContain('Network unavailable.');
        expect(row('line-1').querySelector('button').textContent).toBe('Retry');
    });

    it('turns a malformed exact-match response into a recoverable row error', async () => {
        paste('550');
        clickReview();
        resolveParse([parsedRow(1, { tmdbId: 550 })]);
        await flushPromises();

        resolve(preparationCalls()[0], { movie: { title: 'Missing TMDB ID' } });
        await flushPromises();

        expect(row('line-1').textContent)
            .toContain('Movie Importer received an invalid response. Please try again.');
        expect(row('line-1').querySelector('button').textContent).toBe('Retry');
    });

    it('turns malformed title candidates into a recoverable row error', async () => {
        paste('Alien');
        clickReview();
        resolveParse([parsedRow(1, { title: 'Alien' })]);
        await flushPromises();

        resolve(preparationCalls()[0], { results: [{ title: 'Missing TMDB ID' }] });
        await flushPromises();

        expect(row('line-1').textContent)
            .toContain('Movie Importer received an invalid response. Please try again.');
        expect(row('line-1').querySelector('button').textContent).toBe('Retry');
    });

    it('pauses all new preparation work for the positive Retry-After duration', async () => {
        vi.useFakeTimers();
        paste('1\n2\n3\n4');
        clickReview();
        resolveParse([1, 2, 3, 4].map((tmdbId) => parsedRow(tmdbId, { tmdbId })));
        await flushPromises();

        expect(preparationCalls()).toHaveLength(3);
        reject(preparationCalls()[0], { message: 'TMDB rate limit reached', retryAfter: 7 }, 429);
        await flushPromises();

        expect(document.querySelector('[data-mi-bulk-batch-status]').textContent)
            .toBe('TMDB asked Movie Importer to slow down. Retrying in 7 seconds.');
        expect(document.querySelector('[data-mi-bulk-batch-status]').hasAttribute('aria-live')).toBe(false);
        expect(announcements.map((item) => item.message)).toContain(
            'TMDB asked Movie Importer to slow down. Movie review is paused briefly.',
        );

        await vi.advanceTimersByTimeAsync(6999);
        expect(preparationCalls()).toHaveLength(3);

        await vi.advanceTimersByTimeAsync(1);
        expect(preparationCalls()).toHaveLength(4);
        expect(preparationCalls()[3].options.data).toEqual({ tmdbId: 1 });
        expect(maximumPreparationRequests).toBe(3);
        expect(announcements.map((item) => item.message)).toContain('Retrying movie review now.');
    });

    it('does not resume paused work after the bulk interface disconnects', async () => {
        vi.useFakeTimers();
        paste('1\n2\n3\n4');
        clickReview();
        resolveParse([1, 2, 3, 4].map((tmdbId) => parsedRow(tmdbId, { tmdbId })));
        await flushPromises();

        reject(preparationCalls()[0], { message: 'TMDB rate limit reached', retryAfter: 7 }, 429);
        await flushPromises();
        document.querySelector('[data-movie-importer-bulk]').remove();

        await vi.advanceTimersByTimeAsync(7000);

        expect(preparationCalls()).toHaveLength(3);
        expect(announcements.map((item) => item.message)).not.toContain('Retrying movie review now.');
    });

    it('reuses unchanged review rows when a sibling resolves', async () => {
        paste('1\n2');
        clickReview();
        resolveParse([
            parsedRow(1, { tmdbId: 1 }),
            parsedRow(2, { tmdbId: 2 }),
        ]);
        await flushPromises();

        resolve(preparationCalls()[0], { movie: movie(1, 'First', '2001') });
        await flushPromises();
        showAllMovies();
        const firstRow = row('line-1');

        resolve(preparationCalls()[1], { movie: movie(2, 'Second', '2002') });
        await flushPromises();

        expect(row('line-1')).toBe(firstRow);
    });

    it('automatically retries a rate-limited row only twice before offering manual Retry', async () => {
        vi.useFakeTimers();
        paste('550');
        clickReview();
        resolveParse([parsedRow(1, { tmdbId: 550 })]);
        await flushPromises();

        reject(preparationCalls()[0], { message: 'TMDB rate limit reached', retryAfter: 7 }, 429);
        await flushPromises();
        await vi.advanceTimersByTimeAsync(7000);

        reject(preparationCalls()[1], { message: 'TMDB rate limit reached', retryAfter: 7 }, 429);
        await flushPromises();
        await vi.advanceTimersByTimeAsync(7000);

        reject(preparationCalls()[2], { message: 'TMDB rate limit reached', retryAfter: 7 }, 429);
        await flushPromises();
        await vi.advanceTimersByTimeAsync(7000);

        expect(preparationCalls()).toHaveLength(3);
        const retry = row('line-1').querySelector('button');
        expect(row('line-1').textContent).toContain('Invalid');
        expect(retry.textContent).toBe('Retry');
        expect(document.activeElement).toBe(retry);

        retry.click();
        await flushPromises();

        expect(preparationCalls()).toHaveLength(4);
    });

    it('focuses the summary when every prepared row is ready or excluded', async () => {
        paste('550');
        clickReview();
        resolveParse([parsedRow(1, { tmdbId: 550 })]);
        await flushPromises();
        resolve(preparationCalls()[0], { movie: movie(550, 'Fight Club', '1999') });
        await flushPromises();

        const summary = document.querySelector('[data-mi-bulk-summary]');
        expect(summary.getAttribute('role')).toBe('status');
        expect(summary.getAttribute('aria-live')).toBe('polite');
        expect(summary.textContent).toBe('1 total: 1 ready, 0 need review, 0 excluded, 0 resolving, 0 failed.');
        expect(document.querySelector('[data-mi-bulk-empty]').classList.contains('hidden')).toBe(false);
        expect(document.activeElement).toBe(summary);
    });

    it('submits only ready and opted-in rows from the reviewed snapshot', async () => {
        paste('550\nAlien\n0\n603\nhttps://www.themoviedb.org/movie/550');
        clickReview();
        resolveParse([
            parsedRow(1, { tmdbId: 550 }),
            parsedRow(2, { title: 'Alien' }),
            parsedRow(3, { original: '0', kind: 'invalid', error: 'TMDB IDs must be positive integers.' }),
            parsedRow(4, { tmdbId: 603 }),
            parsedRow(5, { tmdbId: 550, duplicateOf: 'line-1' }),
        ]);
        await flushPromises();

        resolve(callsFor('movie-importer/bulk/movie')[0], {
            movie: movie(550, 'Fight Club', '1999'),
        });
        resolve(callsFor('movie-importer/search')[0], {
            results: [movie(348, 'Alien', '1979')],
        });
        resolve(callsFor('movie-importer/bulk/movie')[1], {
            movie: movie(603, 'The Matrix', '1999', {
                editUrl: '/admin/entries/movies/18-the-matrix',
                imported: true,
            }),
        });
        await flushPromises();
        showAllMovies();

        row('line-4').querySelector('input[type="checkbox"]').click();
        clickImportReady();

        expect(importSubmissions.map((submission) => submission.options.tmdbId)).toEqual([550, 603]);
        expect(importSubmissions.map((submission) => submission.options.title)).toEqual([
            'Fight Club',
            'The Matrix',
        ]);
        expect(importSubmissions.map((submission) => submission.options.reimport)).toEqual([false, true]);
        expect(row('line-2').textContent).toContain('Choose match');
        expect(row('line-3').textContent).toContain('Invalid');
        expect(row('line-5').textContent).toContain('Duplicate');
        expect(row('line-4').querySelector('input[type="checkbox"]').disabled).toBe(true);
        expect(document.activeElement).toBe(document.querySelector('[data-mi-bulk-batch-status]'));
        expect(document.querySelector('[data-mi-bulk-batch-status]').textContent)
            .toBe('Queueing 2 movies—keep this page open.');
    });

    it('stops preparation when its review UI disconnects', async () => {
        paste('1\n2\n3\n4\n5\n6');
        clickReview();
        resolveParse(parsedSixRows());
        await flushPromises();

        expect(preparationCalls()).toHaveLength(3);
        document.querySelector('[data-movie-importer-bulk]').remove();
        resolve(preparationCalls()[0], { movie: movie(1, 'One', '2001') });
        await flushPromises();

        expect(preparationCalls()).toHaveLength(3);
    });

    it('uses singular candidate and queue labels for one movie', async () => {
        paste('Alien');
        clickReview();
        resolveParse([parsedRow(1, { title: 'Alien' })]);
        await flushPromises();
        resolve(preparationCalls()[0], {
            results: [
                movie(1, 'One', '2001'),
                movie(2, 'Two', '2002'),
                movie(3, 'Three', '2003'),
                movie(4, 'Four', '2004'),
                movie(5, 'Five', '2005'),
            ],
        });
        await flushPromises();

        expect(document.querySelector('[data-mi-bulk-show-more]').textContent).toBe('Show 1 more match');
        row('line-1').querySelector('input[type="radio"]').click();
        clickImportReady();
        expect(document.querySelector('[data-mi-bulk-batch-status]').textContent)
            .toBe('Queueing 1 movie—keep this page open.');

        resolveImportSubmission(importSubmissions[0], 101);
        await flushPromises();
        expect(document.querySelector('[data-mi-bulk-batch-status]').textContent)
            .toBe('1 movie was queued. You can leave this page while Craft processes it.');
    });

    it('locks the selected match while its snapshotted row is queueing', async () => {
        paste('Alien');
        clickReview();
        resolveParse([parsedRow(1, { title: 'Alien' })]);
        await flushPromises();
        resolve(preparationCalls()[0], {
            results: [movie(348, 'Alien', '1979')],
        });
        await flushPromises();

        row('line-1').querySelector('input[type="radio"]').click();
        clickImportReady();

        expect(importSubmissions.map((submission) => submission.options.tmdbId)).toEqual([348]);
        expect(row('line-1').querySelector('input[type="radio"]').disabled).toBe(true);
        expect(row('line-1').textContent).toContain('Queueing');
    });

    it('keeps at most three import submissions active while filling freed slots', async () => {
        await prepareExactMovies([
            movie(1, 'One', '2001'),
            movie(2, 'Two', '2002'),
            movie(3, 'Three', '2003'),
            movie(4, 'Four', '2004'),
            movie(5, 'Five', '2005'),
        ]);

        clickImportReady();

        expect(importSubmissions).toHaveLength(3);
        expect(activeImportSubmissions()).toBe(3);
        resolveImportSubmission(importSubmissions[0], 101);
        await flushPromises();

        expect(importSubmissions).toHaveLength(4);
        expect(activeImportSubmissions()).toBe(3);
        resolveImportSubmission(importSubmissions[1], 102);
        await flushPromises();

        expect(importSubmissions).toHaveLength(5);
        expect(maximumImportSubmissions).toBe(3);

        resolveImportSubmission(importSubmissions[2], 103);
        resolveImportSubmission(importSubmissions[3], 104);
        resolveImportSubmission(importSubmissions[4], 105);
        await flushPromises();

        expect(document.querySelector('[data-mi-bulk-batch-status]').textContent)
            .toBe('All 5 movies were queued. You can leave this page while Craft processes them.');
    });

    it('keeps queueing siblings after a failed post and offers a row-local retry', async () => {
        await prepareExactMovies([
            movie(1, 'One', '2001'),
            movie(2, 'Two', '2002'),
            movie(3, 'Three', '2003'),
            movie(4, 'Four', '2004'),
        ]);
        clickImportReady();

        rejectImportSubmission(importSubmissions[0], 'Craft could not queue One.');
        await flushPromises();

        expect(importSubmissions).toHaveLength(4);
        expect(row('line-1').textContent).toContain('Import failed');
        expect(row('line-1').textContent).toContain('Craft could not queue One.');
        expect(row('line-1').querySelector('button').textContent).toBe('Retry import');

        resolveImportSubmission(importSubmissions[1], 102);
        resolveImportSubmission(importSubmissions[2], 103);
        resolveImportSubmission(importSubmissions[3], 104);
        await flushPromises();

        expect(document.querySelector('[data-mi-bulk-batch-status]').textContent)
            .toBe('3 queued, 1 could not be queued.');

        const retry = row('line-1').querySelector('button');
        retry.focus();
        retry.click();

        expect(importSubmissions).toHaveLength(5);
        expect(importSubmissions[4].options.tmdbId).toBe(1);
        expect(row('line-2').textContent).toContain('Queued/importing');
        expect(document.querySelector('[data-mi-bulk-batch-status]').textContent).toBe('');

        resolveImportSubmission(importSubmissions[4], 105);
        await flushPromises();
        expect(document.querySelector('[data-mi-bulk-batch-status]').textContent).toBe('');
        importSubmissions[4].options.onResolve({
            editUrl: '/admin/entries/movies/1-one',
            error: null,
            jobId: 105,
            state: 'imported',
        });

        expect(document.activeElement).toBe(row('line-1').querySelector('a'));
        expect(row('line-2').textContent).toContain('Queued/importing');
        expect(document.querySelector('[data-mi-bulk-batch-status]').textContent).toBe('');
    });

    it('does not restore a settled aggregate banner when a retry post fails again', async () => {
        await prepareExactMovies([
            movie(1, 'One', '2001'),
            movie(2, 'Two', '2002'),
        ]);
        clickImportReady();
        rejectImportSubmission(importSubmissions[0], 'First queue failure.');
        resolveImportSubmission(importSubmissions[1], 102);
        await flushPromises();

        expect(document.querySelector('[data-mi-bulk-batch-status]').textContent)
            .toBe('1 queued, 1 could not be queued.');

        const retry = row('line-1').querySelector('button');
        retry.click();
        expect(document.querySelector('[data-mi-bulk-batch-status]').textContent).toBe('');

        rejectImportSubmission(importSubmissions[2], 'Second queue failure.');
        await flushPromises();

        expect(row('line-1').textContent).toContain('Second queue failure.');
        expect(document.querySelector('[data-mi-bulk-batch-status]').textContent).toBe('');
    });

    it('tracks hidden submissions, counts only eligible overwrites and preserves focus', async () => {
        await prepareExactMovies([
            movie(1, 'One', '2001', { imported: true }), movie(2, 'Two', '2002'), movie(3, 'Three', '2003'),
        ]);
        showAllMovies();
        const summary = document.querySelector('[data-mi-bulk-summary]');
        const warning = document.querySelector('[data-mi-bulk-reimport-warning]');
        const toggle = document.querySelector('[data-mi-bulk-toggle]');
        row('line-1').querySelector('input[type="checkbox"]').click();
        expect(warning.textContent).toContain('1 re-import');
        clickImportReady();
        expect(summary.textContent).toContain('0 ready');
        expect(summary.textContent).toContain('3 submitting');
        expect(warning.textContent).toBe('');
        toggle.focus();
        toggle.click();
        expect(row('line-1')).toBeNull();
        expect(importSubmissions[0].options.isConnected()).toBe(true);
        importSubmissions.forEach((submission, i) => resolveImportSubmission(submission, i + 1));
        await flushPromises();
        expect(summary.textContent).toContain('3 queued or importing');
        importSubmissions[0].options.onResolve({ state: 'imported' });
        importSubmissions[1].options.onResolve({ state: 'pending' });
        importSubmissions[2].options.onResolve({ state: 'failed' });
        expect(summary.textContent).toContain('1 imported');
        expect(summary.textContent).toContain('1 unconfirmed');
        expect(summary.textContent).toContain('1 failed');
        expect(summary.textContent).not.toContain('queued or importing');
        expect(document.querySelector('[data-mi-bulk-import]').disabled).toBe(true);
        expect(document.querySelector('[data-mi-bulk-batch-status]').textContent).toBe('');
        expect(document.activeElement).toBe(toggle);
        const summaryText = summary.firstChild;
        toggle.click();
        expect(summary.firstChild).toBe(summaryText);
        expect(row('line-1').textContent).toContain('Imported');
        document.querySelector('[data-movie-importer-bulk]').remove();
        expect(importSubmissions[0].options.isConnected()).toBe(false);
    });

    it.each([
        'Check <b>Logo</b>.',
        'Review People links, permissions and settings before re-importing.',
        'A separate person was created with the same name. Check the linked credits. Re-importing will not merge them.',
    ])('shows and announces partial saves as text with an edit link: %s', async (warningSummary) => {
        await prepareExactMovies([movie(550, 'Fight Club', '1999')]);
        clickImportReady();
        resolveImportSubmission(importSubmissions[0], 17);
        await flushPromises();
        importSubmissions[0].options.onResolve({
            state: 'imported', reason: 'warnings', warningSummary, editUrl: '/edit',
        });
        const result = row('line-1');
        expect(result.textContent).toContain('Saved with warnings');
        expect(document.querySelector('[data-mi-bulk-summary]').textContent).toContain('1 saved with warnings.');
        expect(result.textContent).toContain(warningSummary);
        expect(result.querySelector('a').getAttribute('href')).toBe('/edit');
        expect(result.textContent).not.toContain('Retry import');
        expect(announcements.at(-1).message).toContain('Saved with warnings. ' + warningSummary);
    });

    it.each(['configuration', 'invalid-response', 'throttled', 'unavailable'])('keeps %s guidance visible without immediate resubmission', async (reason) => {
        await prepareExactMovies([movie(550, 'Fight Club', '1999')]);
        clickImportReady();
        resolveImportSubmission(importSubmissions[0], 17);
        await flushPromises();
        importSubmissions[0].options.onResolve({
            state: 'failed', reason, retryAfter: reason === 'unavailable' ? 80 : null, error: 'Check before submitting again.',
        });
        expect(row('line-1').textContent).toContain('Check before submitting again.');
        expect(row('line-1').textContent).not.toContain('Retry import');
    });

    it('renders imported entries and announces each terminal row outcome', async () => {
        await prepareExactMovies([movie(550, 'Fight Club', '1999')]);
        clickImportReady();
        resolveImportSubmission(importSubmissions[0], 17);
        await flushPromises();

        importSubmissions[0].options.onResolve({
            editUrl: '/admin/entries/movies/17-fight-club',
            error: null,
            jobId: 17,
            state: 'imported',
        });

        expect(document.activeElement).toBe(document.querySelector('[data-mi-bulk-summary]'));
        const editLink = row('line-1').querySelector('a');
        expect(row('line-1').textContent).toContain('Imported');
        expect(editLink.getAttribute('href')).toBe('/admin/entries/movies/17-fight-club');
        expect(announcements.at(-1).message).toBe('Fight Club (1999): Imported');
        expect(announcements.at(-1).isConnected()).toBe(true);
    });

    it('keeps a delayed row announcement connected across a sibling rerender', async () => {
        await prepareExactMovies([
            movie(1, 'One', '2001'),
            movie(2, 'Two', '2002'),
        ]);
        clickImportReady();
        resolveImportSubmission(importSubmissions[0], 101);
        resolveImportSubmission(importSubmissions[1], 102);
        await flushPromises();

        importSubmissions[0].options.onResolve({
            editUrl: '/admin/entries/movies/1-one',
            error: null,
            jobId: 101,
            state: 'imported',
        });
        const firstAnnouncement = announcements.find((item) => item.message === 'One (2001): Imported');
        expect(firstAnnouncement.isConnected()).toBe(true);

        importSubmissions[1].options.onResolve({
            editUrl: null,
            error: 'Two failed.',
            jobId: 102,
            state: 'failed',
        });

        expect(firstAnnouncement.isConnected()).toBe(true);
    });

    it('keeps failed and nothing-imported outcomes distinct and retryable', async () => {
        await prepareExactMovies([
            movie(1, 'One', '2001'),
            movie(2, 'Two', '2002'),
        ]);
        clickImportReady();
        resolveImportSubmission(importSubmissions[0], 101);
        resolveImportSubmission(importSubmissions[1], 102);
        await flushPromises();

        importSubmissions[0].options.onResolve({
            editUrl: null,
            error: 'TMDB was unavailable.',
            jobId: 101,
            state: 'failed',
        });
        importSubmissions[1].options.onResolve({
            editUrl: null,
            error: null,
            jobId: 102,
            state: 'nothing-imported',
        });

        expect(row('line-1').textContent).toContain('Import failed');
        expect(row('line-1').textContent).toContain('TMDB was unavailable.');
        expect(row('line-2').textContent).toContain('Nothing imported');
        expect(row('line-1').querySelector('button').textContent).toBe('Retry import');
        expect(row('line-2').querySelector('button').textContent).toBe('Retry import');
    });

    it('checks a timed-out job without submitting or running the queue again', async () => {
        await prepareExactMovies([movie(550, 'Fight Club', '1999')]);
        clickImportReady();
        resolveImportSubmission(importSubmissions[0], 17);
        await flushPromises();
        importSubmissions[0].options.onResolve({
            editUrl: null,
            error: null,
            jobId: 17,
            state: 'pending',
        });

        const check = row('line-1').querySelector('button');
        expect(row('line-1').textContent).toContain('Completion unconfirmed');
        expect(check.textContent).toBe('Check status');
        check.focus();
        check.click();
        check.click();

        expect(row('line-1').textContent).toContain('Checking…');
        expect(statusChecks).toHaveLength(1);
        expect(statusChecks[0]).toMatchObject({ jobId: 17, tmdbId: 550 });
        expect(importSubmissions).toHaveLength(1);
        expect(callsFor('queue/run')).toHaveLength(0);

        statusChecks[0].onResolve({
            editUrl: '/admin/entries/movies/17-fight-club',
            error: null,
            jobId: 17,
            state: 'imported',
        });

        expect(row('line-1').textContent).toContain('Imported');
        expect(document.activeElement).toBe(row('line-1').querySelector('a'));
    });

    it('keeps a status check subscribed across a sibling checking rerender', async () => {
        await prepareExactMovies([
            movie(1, 'One', '2001'),
            movie(2, 'Two', '2002'),
        ]);
        clickImportReady();
        resolveImportSubmission(importSubmissions[0], 101);
        resolveImportSubmission(importSubmissions[1], 102);
        await flushPromises();
        importSubmissions[0].options.onResolve({
            editUrl: null,
            error: null,
            jobId: 101,
            state: 'pending',
        });
        importSubmissions[1].options.onResolve({
            editUrl: null,
            error: null,
            jobId: 102,
            state: 'pending',
        });

        row('line-1').querySelector('button').click();
        expect(statusChecks).toHaveLength(1);
        expect(statusChecks[0].isConnected()).toBe(true);

        row('line-2').querySelector('button').click();
        expect(statusChecks).toHaveLength(2);
        expect(statusChecks[0].isConnected()).toBe(true);

        statusChecks[0].onResolve({
            editUrl: '/admin/entries/movies/1-one',
            error: null,
            jobId: 101,
            state: 'imported',
        });

        expect(row('line-1').textContent).toContain('Imported');
        expect(row('line-2').textContent).toContain('Checking…');
    });

    it('keeps the review visible when edit is attempted during preparation', async () => {
        paste('550');
        clickReview();
        resolveParse([parsedRow(1, { tmdbId: 550 })]);
        await flushPromises();

        const edit = document.querySelector('[data-mi-bulk-edit]');
        expect(edit.disabled).toBe(true);
        edit.click();
        resolve(preparationCalls()[0], { movie: movie(550, 'Fight Club', '1999') });
        await flushPromises();

        expect(document.querySelector('[data-mi-bulk-input-view]').classList.contains('hidden')).toBe(true);
        expect(document.querySelector('[data-mi-bulk-review-view]').classList.contains('hidden')).toBe(false);
        expect(document.querySelector('[data-mi-bulk-summary]').textContent).toContain('1 ready');
        expect(document.querySelector('[data-mi-bulk-import]').disabled).toBe(false);
    });

    it('keeps queue context visible when edit is attempted during submission', async () => {
        await prepareExactMovies([movie(550, 'Fight Club', '1999')]);
        clickImportReady();

        const edit = document.querySelector('[data-mi-bulk-edit]');
        expect(edit.disabled).toBe(true);
        edit.click();
        resolveImportSubmission(importSubmissions[0], 17);
        await flushPromises();
        importSubmissions[0].options.onResolve({
            editUrl: '/admin/entries/movies/17-fight-club',
            error: null,
            jobId: 17,
            state: 'imported',
        });

        expect(document.querySelector('[data-mi-bulk-input-view]').classList.contains('hidden')).toBe(true);
        expect(document.querySelector('[data-mi-bulk-review-view]').classList.contains('hidden')).toBe(false);
        expect(row('line-1').textContent).toContain('Imported');
        expect(announcements.some((item) => item.message.includes('Fight Club'))).toBe(true);
    });

    it('submits the corrected match after the initial choice is changed', async () => {
        paste('Dune');
        clickReview();
        resolveParse([parsedRow(1, { title: 'Dune' })]);
        await flushPromises();
        resolve(preparationCalls()[0], { results: [movie(1, 'Dune', '1984'), movie(2, 'Dune', '2021')] });
        await flushPromises();
        row('line-1').querySelector('input[value="1"]').click();
        showAllMovies();
        row('line-1').querySelector('input[value="2"]').click();
        expect(row('line-1').querySelector('input:checked').value).toBe('2');
        document.querySelector('[data-mi-bulk-import]').click();
        await flushPromises();
        expect(importSubmissions[0].options.tmdbId).toBe(2);
    });
});
