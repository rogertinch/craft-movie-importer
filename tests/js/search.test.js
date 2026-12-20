// @vitest-environment jsdom

import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { loadScript } from './helpers/load-script.js';

const searchPath = path.resolve(
    path.dirname(fileURLToPath(import.meta.url)),
    '../../src/web/assets/search/dist/search.js',
);

describe('search import actions', () => {
    let submit;

    beforeEach(() => {
        vi.useFakeTimers();
        document.body.innerHTML = `
            <div data-movie-importer-search data-mi-id-prefix="test-">
                <input data-mi-query>
                <p data-mi-status></p>
                <ul data-mi-results></ul>
                <p id="test-rules" data-mi-import-rules>Import rules</p>
            </div>
        `;

        submit = vi.fn(() => Promise.resolve());
        window.MovieImporterImportTracker = {
            announce: vi.fn(),
            submit,
            watch: vi.fn(),
        };
        window.Craft = {
            MovieImporter: {},
            cp: {
                announce: vi.fn(),
                displayError: vi.fn(),
                runQueue: vi.fn(),
            },
            sendActionRequest: vi.fn(() => Promise.resolve({
                data: {
                    results: [{
                        editUrl: '/admin/entries/movies/1-fight-club',
                        imported: true,
                        review: 'reviewed-version',
                        overview: '',
                        poster: null,
                        title: 'Fight Club',
                        tmdbId: 550,
                        year: '1999',
                    }],
                },
            })),
            t: vi.fn((category, message, params = {}) => message.replace(
                /\{(\w+)\}/g,
                (match, key) => (Object.prototype.hasOwnProperty.call(params, key)
                    ? params[key]
                    : match),
            )),
        };

        loadScript(searchPath);
        window.Craft.MovieImporter.boot(document);
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.restoreAllMocks();
        delete window.Craft;
        delete window.MovieImporterImportTracker;
        document.body.innerHTML = '';
    });

    it('directs a configuration failure to an admin without a retry loop', async () => {
        window.Craft.sendActionRequest.mockRejectedValueOnce({
            response: { status: 400, data: { reason: 'configuration', message: 'Ask an administrator.' } },
        });
        const input = document.querySelector('[data-mi-query]');
        input.value = 'Alien';
        input.dispatchEvent(new Event('input'));
        await vi.advanceTimersByTimeAsync(350);
        expect(document.querySelector('[data-mi-status]').textContent).toBe('Ask an administrator.');
        expect(document.querySelector('.mi-search__retry')).toBeNull();
    });

    it('keeps unexpected host diagnostics out of status and notifications', async () => {
        window.Craft.sendActionRequest.mockRejectedValueOnce({
            response: { status: 500, data: { message: 'PRIVATE_HOST SQL' } },
        });
        const input = document.querySelector('[data-mi-query]');
        input.value = 'Alien';
        input.dispatchEvent(new Event('input'));
        await vi.advanceTimersByTimeAsync(350);
        expect(document.querySelector('[data-mi-status]').textContent).not.toContain('PRIVATE_HOST');
        expect(window.Craft.cp.displayError.mock.calls[0][0]).not.toContain('PRIVATE_HOST');
    });

    it.each(['configuration', 'invalid-response', 'throttled', 'unavailable'])('shows %s guidance without immediate resubmission', async (reason) => {
        const input = document.querySelector('[data-mi-query]');
        input.value = 'Fight Club';
        input.dispatchEvent(new Event('input'));
        await vi.advanceTimersByTimeAsync(350);
        [...document.querySelectorAll('.mi-search__action')].find((button) => button.textContent === 'Re-import').click();
        submit.mock.calls[0][0].onResolve({
            state: 'failed', reason, retryAfter: reason === 'unavailable' ? 80 : null, error: 'Check before submitting again.',
        });
        const row = document.querySelector('[data-mi-results]');
        expect(row.textContent).toContain('Check before submitting again.');
        expect(row.textContent).not.toContain('Retry import');
    });

    it('submits explicit consent from the Re-import action', async () => {
        const input = document.querySelector('[data-mi-query]');
        input.value = 'Fight Club';
        input.dispatchEvent(new Event('input'));
        await vi.advanceTimersByTimeAsync(350);
        await Promise.resolve();

        const reimport = [...document.querySelectorAll('.mi-search__action')]
            .find((action) => action.textContent === 'Re-import');
        expect(reimport).toBeDefined();
        expect(reimport.getAttribute('aria-describedby')).toBe('test-rules');
        expect(reimport.closest('li').textContent).toContain('live');


        reimport.click();

        expect(submit).toHaveBeenCalledOnce();
        expect(submit.mock.calls[0][0].reimport).toBe(true);
        expect(submit.mock.calls[0][0].review).toBe('reviewed-version');
    });
    it.each(['resolve', 'reject'])('ignores an old %s during the next debounce window', async (action) => {
        const old = {};
        old.promise = new Promise((resolve, reject) => Object.assign(old, { resolve, reject }));
        window.Craft.sendActionRequest.mockReturnValueOnce(old.promise);
        const input = document.querySelector('[data-mi-query]');
        input.value = 'Alpha';
        input.dispatchEvent(new Event('input'));
        await vi.advanceTimersByTimeAsync(350);
        input.value = 'Beta';
        input.dispatchEvent(new Event('input'));
        old[action]({ data: { results: [{ title: 'Alpha', tmdbId: 1 }] } });
        await vi.advanceTimersByTimeAsync(5);
        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
        expect(submit).not.toHaveBeenCalled();
        expect(window.Craft.cp.displayError).not.toHaveBeenCalled();
        expect(document.querySelector('[data-mi-results]').textContent).not.toContain('Alpha');
        await vi.advanceTimersByTimeAsync(350);
        expect(window.Craft.sendActionRequest).toHaveBeenCalledTimes(2);
    });
    it('keeps the primary destination and overwrite label after a failed submission', async () => {
        const root = document.querySelector('[data-movie-importer-search]');
        root.dataset.miPrimarySite = '27';
        const input = root.querySelector('[data-mi-query]');
        input.value = 'Fight Club';
        input.dispatchEvent(new Event('input'));
        await vi.advanceTimersByTimeAsync(350);
        Array.from(root.querySelectorAll('.mi-search__action')).find(a => a.textContent === 'Re-import').click();
        const request = submit.mock.calls[0][0];
        expect(request.primarySiteId).toBe('27');
        request.onSubmitError(new Error('Offline'));
        const retry = root.querySelector('button.mi-search__row');
        expect(retry.getAttribute('aria-label')).toContain('Re-import');
        expect(retry.getAttribute('aria-describedby')).toContain('test-rules');
        expect(retry.textContent).toContain('live');
        expect(retry.querySelector('.mi-search__state').textContent).toBe('Re-import');
    });

});
