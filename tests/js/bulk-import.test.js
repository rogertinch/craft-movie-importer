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
                <textarea id="mi-bulk-fixed-input" aria-describedby="mi-bulk-fixed-help mi-bulk-fixed-count mi-bulk-fixed-status" data-mi-bulk-input></textarea>
                <p id="mi-bulk-fixed-help">Input help</p>
                <p id="mi-bulk-fixed-count" role="status" aria-live="polite" data-mi-bulk-count></p>
                <p id="mi-bulk-fixed-status" role="status" aria-live="polite" data-mi-bulk-status></p>
                <button type="button" data-mi-bulk-review>Review movies</button>
            </div>
            <div class="hidden" role="region" aria-labelledby="mi-bulk-fixed-review-heading" data-mi-bulk-review-view>
                <h2 id="mi-bulk-fixed-review-heading">Review movies</h2>
                <button type="button" data-mi-bulk-edit>Edit pasted list</button>
                <p data-mi-bulk-batch-status></p>
                <div role="status" aria-live="polite" tabindex="-1" data-mi-bulk-summary></div>
                <div data-mi-bulk-table></div>
                <button type="button" disabled data-mi-bulk-import>Import ready movies</button>
            </div>
        </div>
    `;
}

function formatMessage(message, params = {}) {
    if (message.startsWith('{ready, plural,')) {
        return `${params.ready} ready, ${params.needsMatch} ${params.needsMatch === 1 ? 'needs' : 'need'} a match, ${params.invalid} invalid.`;
    }

    if (message.startsWith('Import {count, plural,')) {
        return `Import ${params.count} ready ${params.count === 1 ? 'movie' : 'movies'}`;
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
        document.querySelector('[data-mi-bulk-input]').value = input;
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
        const error = { response: { data: { message }, status: 500 } };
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
        delete window.Craft;
        delete window.MovieImporterBulkModel;
        delete window.MovieImporterImportTracker;
        document.body.innerHTML = '';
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
        expect(choice).not.toBeNull();
        expect(choice.checked).toBe(false);
        expect(choice.labels[0].textContent).toContain('Alien (1979)');
        expect(choice.labels[0].textContent).toContain('The crew encounters a lethal organism.');
        expect(row('line-1').querySelector('img').alt).toBe('');
        expect(row('line-1').textContent).toContain('Choose match');
        expect(document.querySelector('[data-mi-bulk-import]').textContent).toBe('Import 0 ready movies');
        expect(document.activeElement).toBe(choice);

        choice.click();
        await flushPromises();

        const selectedChoice = row('line-1').querySelector('input[type="radio"]');
        expect(selectedChoice.checked).toBe(true);
        expect(row('line-1').textContent).toContain('Ready');
        expect(document.querySelector('[data-mi-bulk-import]').textContent).toBe('Import 1 ready movie');
        expect(document.activeElement).toBe(selectedChoice);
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

        const checkbox = row('line-1').querySelector('input[type="checkbox"]');
        expect(checkbox.checked).toBe(false);
        expect(checkbox.getAttribute('aria-label')).toContain('mapped fields will be overwritten');
        expect(row('line-1').querySelector('a').getAttribute('href')).toBe('/admin/entries/movies/17-fight-club');
        expect(row('line-1').textContent).toContain('Already imported');
        expect(document.querySelector('[data-mi-bulk-import]').textContent).toBe('Import 0 ready movies');

        checkbox.click();

        const checked = row('line-1').querySelector('input[type="checkbox"]');
        expect(checked.checked).toBe(true);
        expect(row('line-1').textContent).toContain('Ready');
        expect(document.querySelector('[data-mi-bulk-import]').textContent).toBe('Import 1 ready movie');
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

    it('starts a normal-failure sibling immediately and renders a row-local Retry action', async () => {
        paste('1\n2\n3\n4');
        clickReview();
        resolveParse([1, 2, 3, 4].map((tmdbId) => parsedRow(tmdbId, { tmdbId })));
        await flushPromises();

        reject(preparationCalls()[0], { message: 'Network unavailable.' });
        await flushPromises();

        expect(preparationCalls()).toHaveLength(4);
        expect(activePreparationRequests()).toBe(3);
        expect(row('line-1').textContent).toContain('Network unavailable.');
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

        await vi.advanceTimersByTimeAsync(6999);
        expect(preparationCalls()).toHaveLength(3);

        await vi.advanceTimersByTimeAsync(1);
        expect(preparationCalls()).toHaveLength(4);
        expect(preparationCalls()[3].options.data).toEqual({ tmdbId: 1 });
        expect(maximumPreparationRequests).toBe(3);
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
        expect(summary.textContent).toBe('1 ready, 0 need a match, 0 invalid.');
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

        row('line-4').querySelector('input[type="checkbox"]').click();
        clickImportReady();

        expect(importSubmissions.map((submission) => submission.options.tmdbId)).toEqual([550, 603]);
        expect(importSubmissions.map((submission) => submission.options.title)).toEqual([
            'Fight Club',
            'The Matrix',
        ]);
        expect(row('line-2').textContent).toContain('Choose match');
        expect(row('line-3').textContent).toContain('Invalid');
        expect(row('line-5').textContent).toContain('Duplicate');
        expect(row('line-4').querySelector('input[type="checkbox"]').disabled).toBe(true);
        expect(document.activeElement).toBe(document.querySelector('[data-mi-bulk-batch-status]'));
        expect(document.querySelector('[data-mi-bulk-batch-status]').textContent)
            .toBe('Queueing 2 movies—keep this page open.');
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
        expect(row('line-1').textContent).toContain('Still processing');
        expect(check.textContent).toBe('Check status');
        check.focus();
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

    it('ignores a preparation response that arrives after editing the pasted list', async () => {
        paste('550');
        clickReview();
        resolveParse([parsedRow(1, { tmdbId: 550 })]);
        await flushPromises();
        const staleRequest = preparationCalls()[0];

        document.querySelector('[data-mi-bulk-edit]').click();
        resolve(staleRequest, { movie: movie(550, 'Fight Club', '1999') });
        await flushPromises();

        expect(document.querySelector('[data-mi-bulk-input-view]').classList.contains('hidden')).toBe(false);
        expect(document.querySelector('[data-mi-bulk-review-view]').classList.contains('hidden')).toBe(true);
        expect(document.querySelector('[data-mi-bulk-table]').children).toHaveLength(0);
        expect(document.querySelector('[data-mi-bulk-import]').disabled).toBe(true);
    });

    it('ignores import callbacks that arrive after editing the pasted list', async () => {
        await prepareExactMovies([movie(550, 'Fight Club', '1999')]);
        clickImportReady();
        const staleSubmission = importSubmissions[0];

        document.querySelector('[data-mi-bulk-edit]').click();
        resolveImportSubmission(staleSubmission, 17);
        await flushPromises();
        staleSubmission.options.onResolve({
            editUrl: '/admin/entries/movies/17-fight-club',
            error: null,
            jobId: 17,
            state: 'imported',
        });

        expect(document.querySelector('[data-mi-bulk-input-view]').classList.contains('hidden')).toBe(false);
        expect(document.querySelector('[data-mi-bulk-review-view]').classList.contains('hidden')).toBe(true);
        expect(document.querySelector('[data-mi-bulk-table]').children).toHaveLength(0);
        expect(announcements.some((item) => item.message.includes('Fight Club'))).toBe(false);
    });
});
