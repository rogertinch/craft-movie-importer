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

    it('submits explicit consent from the Re-import action', async () => {
        const input = document.querySelector('[data-mi-query]');
        input.value = 'Fight Club';
        input.dispatchEvent(new Event('input'));
        await vi.advanceTimersByTimeAsync(350);
        await Promise.resolve();

        const reimport = [...document.querySelectorAll('.mi-search__action')]
            .find((action) => action.textContent === 'Re-import');
        expect(reimport).toBeDefined();

        reimport.click();

        expect(submit).toHaveBeenCalledOnce();
        expect(submit.mock.calls[0][0].reimport).toBe(true);
    });
});
