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
            <div data-movie-importer-search data-mi-id-prefix="test-" data-mi-primary-site="17">
                <input data-mi-query>
                <p data-mi-status></p>
                <ul data-mi-results></ul>
                <p id="test-rules" data-mi-import-rules data-mi-rules-version="page-version">Import rules</p>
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

    async function linkedMovie(optIn = true) {
        if (optIn) {
            document.querySelector('[data-mi-import-rules]').dataset.miSelectiveRefresh = '1';
        }
        const input = document.querySelector('[data-mi-query]');
        input.value = 'Fight';
        input.dispatchEvent(new Event('input'));
        await vi.advanceTimersByTimeAsync(350);
        return [...document.querySelectorAll('button')].find(button => button.textContent === 'Review changes');
    }

    async function openReview() {
        const trigger = await linkedMovie();
        expect(trigger).toBeDefined();
        window.Craft.sendActionRequest.mockResolvedValueOnce({ data: {
            entryTitle: 'Our print', token: 'review-token',
            changes: [
                { handle: 'minutes', label: 'Runtime', current: '91', proposed: '98' },
                { handle: 'rating', label: 'Rating', current: '6', proposed: '0' },
                { handle: 'synopsis', label: 'Synopsis', current: '<em>Local</em>', proposed: '<img src=x>' },
                { handle: 'tagline', label: 'Tagline', current: '', proposed: 'From TMDB' },
                { handle: 'budget', label: 'Budget', current: '3', proposed: null },
            ],
        } });
        trigger.click();
        await vi.advanceTimersByTimeAsync(0);
        return document.querySelector('.mi-refresh');
    }

    it('leaves the ordinary search opt-out free of review controls and extra requests', async () => {
        expect(await linkedMovie(false)).toBeUndefined();
        expect(window.Craft.sendActionRequest).toHaveBeenCalledTimes(1);
    });

    it('distinguishes protected Craft Date fields from values stored as text', async () => {
        const panel = await openReview();
        expect(panel.textContent).toMatch(/entry title/i);
        expect(panel.textContent).toMatch(/Craft Date fields/);
    });

    it('renders inert values, keeps all choices off and submits only chosen handles', async () => {
        const panel = await openReview();
        expect(panel.textContent).toContain('<img src=x>');
        expect(panel.querySelector('img, em')).toBeNull();
        expect(panel.textContent).toContain('Unknown');
        expect(panel.textContent).toContain('Empty');
        expect(panel.textContent).toContain('Unavailable');
        const apply = panel.querySelector('button.submit');
        expect(apply.disabled).toBe(true);
        expect(panel.querySelectorAll('input:checked')).toHaveLength(0);
        expect(panel.querySelectorAll('input:not(:disabled)')).toHaveLength(4);
        panel.querySelector('[value=minutes]').click();
        panel.querySelector('[value=rating]').click();
        apply.click();
        apply.click();
        expect(submit).toHaveBeenCalledTimes(1);
        const request = submit.mock.calls[0][0];
        const pageContext = { primarySiteId: '17', rulesVersion: 'page-version' };
        expect(window.Craft.sendActionRequest).toHaveBeenCalledWith('POST', 'movie-importer/import/review', {
            data: { tmdbId: 550, review: 'reviewed-version', ...pageContext },
        });
        expect(request).toMatchObject(pageContext);
        expect(request.refresh).toEqual({ token: 'review-token', fields: ['minutes', 'rating'] });
        expect(request.reimport).not.toBe(true);
        request.onResolve({ state: 'failed', reason: 'failed' });
        expect(document.querySelector('li').textContent).not.toContain('Retry import');
        expect(document.querySelector('li').textContent).toContain('Search again');
    });

    it('cancels the selection with Escape and returns focus to Review changes', async () => {
        const panel = await openReview();
        panel.querySelector('input').dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        expect(panel.isConnected).toBe(false);
        expect(document.activeElement.textContent).toBe('Review changes');
        expect(submit).not.toHaveBeenCalled();
    });

    it('will not apply a review while a new query is debouncing', async () => {
        const panel = await openReview();
        panel.querySelector('input').click();
        const input = document.querySelector('[data-mi-query]');
        input.value = 'New search';
        input.dispatchEvent(new Event('input'));
        panel.querySelector('button.submit').click();
        expect(submit).not.toHaveBeenCalled();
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

    it.each([
        'Check <b>Logo</b>.',
        'Review People links, permissions and settings before re-importing.',
        'A separate person was created with the same name. Check the linked credits. Re-importing will not merge them.',
    ])('shows and announces partial saves as text with an edit link: %s', async (warningSummary) => {
        const input = document.querySelector('[data-mi-query]');
        input.value = 'Fight Club';
        input.dispatchEvent(new Event('input'));
        await vi.advanceTimersByTimeAsync(350);
        [...document.querySelectorAll('.mi-search__action')].find((button) => button.textContent === 'Re-import').click();
        submit.mock.calls[0][0].onResolve({
            state: 'imported', reason: 'warnings', warningSummary, editUrl: '/edit',
        });
        const result = document.querySelector('[data-mi-results]');
        expect(result.textContent).toContain('Saved with warnings');
        expect(result.textContent).toContain(warningSummary);
        expect(result.querySelector('a').getAttribute('href')).toBe('/edit');
        expect(result.textContent).not.toContain('Retry import');
        expect(window.MovieImporterImportTracker.announce.mock.calls.at(-1)[0].message).toContain('Saved with warnings. ' + warningSummary);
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
    it('never revives a failed re-import while the editor types another query', async () => {
        const input = document.querySelector('[data-mi-query]');
        input.value = 'Fight Club';
        input.dispatchEvent(new Event('input'));
        await vi.advanceTimersByTimeAsync(350);
        Array.from(document.querySelectorAll('.mi-search__action')).find(a => a.textContent === 'Re-import').click();
        input.value = 'Arrival';
        input.dispatchEvent(new Event('input'));
        submit.mock.calls[0][0].onSubmitError(new Error('Offline'));
        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
        expect(submit).toHaveBeenCalledOnce();
        expect(document.querySelector('button.mi-search__row').disabled).toBe(true);
    });

    it('ignores a retry for the old query during debounce', async () => {
        window.Craft.sendActionRequest.mockRejectedValueOnce(new Error('Offline'));
        const input = document.querySelector('[data-mi-query]');
        input.value = 'Alien';
        input.dispatchEvent(new Event('input'));
        await vi.advanceTimersByTimeAsync(350);
        const retry = document.querySelector('.mi-search__retry');
        input.value = 'Arrival';
        input.dispatchEvent(new Event('input'));
        retry.click();
        expect(window.Craft.sendActionRequest).toHaveBeenCalledOnce();
        await vi.advanceTimersByTimeAsync(350);
        expect(window.Craft.sendActionRequest.mock.calls[1][2].data.query).toBe('Arrival');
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
        expect(request.rulesVersion).toBe('page-version');
        request.onSubmitError(new Error('Offline'));
        const retry = root.querySelector('button.mi-search__row');
        expect(retry.getAttribute('aria-label')).toContain('Re-import');
        expect(retry.getAttribute('aria-describedby')).toContain('test-rules');
        expect(retry.textContent).toContain('live');
        expect(retry.querySelector('.mi-search__state').textContent).toBe('Re-import');
    });

});
