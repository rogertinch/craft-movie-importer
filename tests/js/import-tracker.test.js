// @vitest-environment jsdom

import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterAll, afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { loadScript } from './helpers/load-script.js';

const trackerPath = path.resolve(
    path.dirname(fileURLToPath(import.meta.url)),
    '../../src/web/assets/importtracker/dist/import-tracker.js',
);

describe('plain-script test harness', () => {
    const fixturePath = path.join(os.tmpdir(), `movie-importer-harness-${process.pid}.js`);

    afterAll(() => {
        fs.rmSync(fixturePath, { force: true });
    });

    it('loads a plain script into the browser global', () => {
        fs.writeFileSync(fixturePath, 'window.HarnessLoaded = true;\n');

        loadScript(fixturePath);

        expect(window.HarnessLoaded).toBe(true);
    });
});

describe('shared import tracker', () => {
    let imports;
    let statuses;
    let tracker;

    function deferred() {
        let resolve;
        let reject;
        const promise = new Promise((resolvePromise, rejectPromise) => {
            resolve = resolvePromise;
            reject = rejectPromise;
        });

        return { promise, reject, resolve };
    }

    function requestFor(tmdbId, onResolve, overrides = {}) {
        return {
            tmdbId,
            title: `Movie ${tmdbId}`,
            isConnected: () => true,
            onQueued: vi.fn(),
            onResolve,
            onSubmitError: vi.fn(),
            ...overrides,
        };
    }

    function resolveImport(jobId, index = 0) {
        imports[index].request.resolve({ data: { jobId } });
    }

    async function flushPromises() {
        await Promise.resolve();
        await Promise.resolve();
    }

    async function beginNextStatusTick() {
        const before = statuses.length;

        await vi.advanceTimersToNextTimerAsync();

        expect(statuses).toHaveLength(before + 1);
        return statuses[before];
    }

    async function nextStatusTick(statusMap) {
        const status = await beginNextStatusTick();
        status.request.resolve({ data: { statuses: statusMap } });
        await flushPromises();
        return status;
    }

    beforeEach(() => {
        vi.useFakeTimers();
        imports = [];
        statuses = [];

        window.Craft = {
            cp: {
                announce: vi.fn(),
                runQueue: vi.fn(),
            },
            sendActionRequest: vi.fn((method, action, options) => {
                const request = deferred();
                const call = { method, action, options, request };

                if (action === 'movie-importer/import' || action === 'movie-importer/import/refresh') {
                    imports.push(call);
                } else if (action === 'movie-importer/status') {
                    statuses.push(call);
                }

                return request.promise;
            }),
        };
        delete window.MovieImporterImportTracker;

        expect(() => loadScript(trackerPath)).not.toThrow();
        tracker = window.MovieImporterImportTracker;
        expect(tracker).toBeDefined();
    });

    afterEach(() => {
        vi.useRealTimers();
        delete window.Craft;
        delete window.MovieImporterImportTracker;
    });

    it('keeps selective submissions distinct from full re-imports and different selections', () => {
        const one = { token: 'approved', fields: ['runtime'] };
        const two = { token: 'approved', fields: ['score'] };
        const pageContext = { primarySiteId: '17', rulesVersion: 'page-version' };
        for (const refresh of [one, one, two]) {
            tracker.submit(requestFor(100, vi.fn(), { refresh, ...pageContext }));
        }
        tracker.submit(requestFor(100, vi.fn(), { reimport: true }));
        const calls = window.Craft.sendActionRequest.mock.calls;
        expect(calls).toHaveLength(3);
        expect(calls[0]).toEqual(['POST', 'movie-importer/import/refresh', { data: { tmdbId: 100, ...pageContext, ...one } }]);
        expect(calls[1][2].data.fields).toEqual(['score']);
        expect(calls[2][1]).toBe('movie-importer/import');
    });

    it('polls selective updates without interrupting Craft queue tracking on worker-run sites', async () => {
        window.Craft.runQueueAutomatically = false;
        const onResult = vi.fn();
        void tracker.submit(requestFor(550, onResult, { refresh: { token: 'review', fields: ['score'] } }));
        resolveImport(17);
        await flushPromises();
        expect(window.Craft.cp.runQueue).not.toHaveBeenCalled();
        await nextStatusTick({ 550: { state: 'imported', reason: 'selective' } });
        expect(onResult).toHaveBeenCalledOnce();
    });

    it.each([1, 10, 50])('polls %i simultaneously due attempts with one request', async (count) => {
        const items = Array.from({ length: count }, (_, index) => ({
            tmdbId: 200 + index, jobId: 'operation-' + index,
        }));
        for (const item of items) {
            tracker.watch(requestFor(item.tmdbId, vi.fn(), { jobId: item.jobId }));
        }
        const result = Object.fromEntries(items.map(({ tmdbId }) => [tmdbId, { state: 'failed' }]));
        const poll = await nextStatusTick(result);
        expect(poll.options.data.items).toEqual(items);
        await vi.advanceTimersByTimeAsync(60000);
        expect(statuses).toHaveLength(1);
        expect(imports).toHaveLength(0);
    });

    it('submits one job and resolves two subscribers for the same TMDB id', async () => {
        const first = vi.fn();
        const second = vi.fn();
        const firstRequest = requestFor(550, first);
        const secondRequest = requestFor(550, second);

        void tracker.submit(firstRequest);
        void tracker.submit(secondRequest);

        expect(imports).toHaveLength(1);
        resolveImport(17);
        await flushPromises();
        expect(firstRequest.onQueued).toHaveBeenCalledWith(17);
        expect(secondRequest.onQueued).toHaveBeenCalledWith(17);
        expect(window.Craft.cp.runQueue).toHaveBeenCalledOnce();

        await nextStatusTick({ 550: { state: 'imported', editUrl: '/entries/1' } });

        expect(first).toHaveBeenCalledOnce();
        expect(second).toHaveBeenCalledOnce();
        expect(first).toHaveBeenCalledWith({
            state: 'imported',
            error: null,
            editUrl: '/entries/1',
            jobId: 17,
        });
    });

    it('forwards explicit re-import consent to the import action', () => {
        void tracker.submit(requestFor(550, vi.fn(), { reimport: true, primarySiteId: '7', rulesVersion: 'page-version', review: 'confirmed' }));

        expect(imports[0].options.data).toEqual({
            reimport: true,
            review: 'confirmed',
            primarySiteId: '7',
            rulesVersion: 'page-version',
            title: 'Movie 550',
            tmdbId: 550,
        });
    });

    it('rejects a malformed enqueue response and allows the movie to be retried', async () => {
        const first = requestFor(550, vi.fn());
        const firstPromise = tracker.submit(first);
        const firstRejection = expect(firstPromise).rejects.toThrow('invalid import response');

        imports[0].request.resolve({ data: {} });

        await firstRejection;
        expect(first.onSubmitError).toHaveBeenCalledOnce();

        void tracker.submit(requestFor(550, vi.fn()));
        expect(imports).toHaveLength(2);
    });

    it('rejects the shared submit promise after notifying live subscribers', async () => {
        const error = new Error('submission failed');
        const firstRequest = requestFor(550, vi.fn());
        const secondRequest = requestFor(550, vi.fn());

        const firstPromise = tracker.submit(firstRequest);
        const secondPromise = tracker.submit(secondRequest);
        const firstRejection = expect(firstPromise).rejects.toBe(error);
        const secondRejection = expect(secondPromise).rejects.toBe(error);

        imports[0].request.reject(error);

        await Promise.all([firstRejection, secondRejection]);
        expect(firstRequest.onSubmitError).toHaveBeenCalledOnce();
        expect(firstRequest.onSubmitError).toHaveBeenCalledWith(error);
        expect(secondRequest.onSubmitError).toHaveBeenCalledOnce();
        expect(secondRequest.onSubmitError).toHaveBeenCalledWith(error);
    });

    it('batches ten active TMDB ids into one status request', async () => {
        for (let tmdbId = 1; tmdbId <= 10; tmdbId += 1) {
            tracker.watch(requestFor(tmdbId, vi.fn(), { jobId: tmdbId + 100 }));
        }

        const status = await beginNextStatusTick();

        expect(statuses).toHaveLength(1);
        expect(status.options.data.items).toEqual([
            { tmdbId: 1, jobId: 101 },
            { tmdbId: 2, jobId: 102 },
            { tmdbId: 3, jobId: 103 },
            { tmdbId: 4, jobId: 104 },
            { tmdbId: 5, jobId: 105 },
            { tmdbId: 6, jobId: 106 },
            { tmdbId: 7, jobId: 107 },
            { tmdbId: 8, jobId: 108 },
            { tmdbId: 9, jobId: 109 },
            { tmdbId: 10, jobId: 110 },
        ]);
    });

    it('prunes detached subscribers without removing live siblings', async () => {
        let firstConnected = true;
        const first = vi.fn();
        const second = vi.fn();

        void tracker.submit(requestFor(550, first, { isConnected: () => firstConnected }));
        void tracker.submit(requestFor(550, second));
        resolveImport(17);
        await flushPromises();
        firstConnected = false;

        await nextStatusTick({ 550: { state: 'imported', editUrl: '/entries/1' } });

        expect(first).not.toHaveBeenCalled();
        expect(second).toHaveBeenCalledOnce();
    });

    it('reschedules when the browser fires a poll timer just before its deadline', async () => {
        const time = vi.spyOn(window.performance, 'now');
        const onResolve = vi.fn();
        try {
            tracker.watch(requestFor(550, onResolve, { jobId: 'operation' }));
            time.mockReturnValueOnce(1199.75);
            await vi.advanceTimersByTimeAsync(1202);
            expect(statuses).toHaveLength(1);
            statuses[0].request.resolve({ data: { statuses: { 550: { state: 'imported' } } } });
            await flushPromises();
            expect(onResolve).toHaveBeenCalledOnce();
            expect(imports).toHaveLength(0);
        } finally {
            time.mockRestore();
        }
    });

    it('retains the remaining delay for a temporarily unavailable movie', async () => {
        const done = vi.fn();
        tracker.watch(requestFor(550, done, { jobId: 'pending' }));
        await nextStatusTick({ 550: { state: 'failed', reason: 'unavailable', retryAfter: 80 } });
        expect(done).toHaveBeenCalledWith(expect.objectContaining({ reason: 'unavailable', retryAfter: 80 }));
    });

    it('keeps an import pending when a status request fails', async () => {
        const onResolve = vi.fn();
        tracker.watch(requestFor(550, onResolve, { jobId: 17 }));

        const failedStatus = await beginNextStatusTick();
        failedStatus.request.reject(new Error('offline'));
        await flushPromises();

        expect(onResolve).not.toHaveBeenCalled();

        await nextStatusTick({ 550: { state: 'imported', editUrl: '/entries/1' } });

        expect(onResolve).toHaveBeenCalledOnce();
        expect(onResolve.mock.calls[0][0].state).toBe('imported');
    });

    it('does not overlap a status request when another movie starts polling', async () => {
        tracker.watch(requestFor(550, vi.fn(), { jobId: 17 }));
        const firstStatus = await beginNextStatusTick();

        tracker.watch(requestFor(603, vi.fn(), { jobId: 18 }));
        await vi.advanceTimersByTimeAsync(1200);

        expect(statuses).toHaveLength(2);
        expect(statuses[1].options.data.items).toEqual([{ tmdbId: 603, jobId: 18 }]);

        firstStatus.request.resolve({ data: { statuses: { 550: { state: 'pending' } } } });
        statuses[1].request.resolve({ data: { statuses: { 603: { state: 'pending' } } } });
        await flushPromises();
    });

    it('resolves pending when the widening poll budget is exhausted', async () => {
        const onResolve = vi.fn();
        tracker.watch(requestFor(550, onResolve, { jobId: 17 }));

        for (let tick = 0; tick < 8; tick += 1) {
            await nextStatusTick({ 550: { state: 'pending' } });
        }

        expect(onResolve).toHaveBeenCalledOnce();
        expect(onResolve).toHaveBeenCalledWith({
            state: 'pending',
            error: null,
            editUrl: null,
            jobId: 17,
        });
        expect(window.performance.now()).toBe(38700);
    });

    it('spaces two announcements by at least 800ms', async () => {
        const announcedAt = [];
        window.Craft.cp.announce.mockImplementation(() => {
            announcedAt.push(window.performance.now());
        });

        tracker.announce({ isConnected: () => true, message: 'First' });
        tracker.announce({ isConnected: () => true, message: 'Second' });

        expect(window.Craft.cp.announce).toHaveBeenCalledTimes(1);
        await vi.advanceTimersByTimeAsync(799);
        expect(window.Craft.cp.announce).toHaveBeenCalledTimes(1);
        await vi.advanceTimersByTimeAsync(1);

        expect(window.Craft.cp.announce).toHaveBeenCalledTimes(2);
        expect(announcedAt[1] - announcedAt[0]).toBeGreaterThanOrEqual(800);
    });
    it('delivers a live announcement on early Craft 5 without the CP helper', () => {
        delete window.Craft.cp.announce;
        tracker.announce({ isConnected: () => true, message: 'Import complete' });
        expect(document.querySelector('[role="status"]').textContent).toBe('Import complete');
    });
    it('passes the reviewed version and the new version after completion', async () => {
        const done = vi.fn();
        void tracker.submit(requestFor(42, done, { reimport: true, review: 'first' }));
        expect(imports[0].options.data.review).toBe('first');
        resolveImport('token');
        await flushPromises();
        await nextStatusTick({ 42: { state: 'imported', review: 'next', reason: 'warnings', warningSummary: 'Check Logo.' } });
        expect(done.mock.calls[0][0]).toMatchObject({ review: 'next', reason: 'warnings', warningSummary: 'Check Logo.' });
    });

    it('keeps two attempts for the same film distinct when rechecking status', async () => {
        const first = vi.fn();
        const second = vi.fn();
        tracker.watch(requestFor(550, first, { jobId: 'earlier' }));
        const older = await beginNextStatusTick();
        tracker.watch(requestFor(550, second, { jobId: 'latest' }));
        older.request.resolve({ data: { statuses: { 550: { state: 'failed' } } } });
        await flushPromises();
        expect(first).toHaveBeenCalledOnce();
        expect(second).not.toHaveBeenCalled();
        const newer = await nextStatusTick({ 550: { state: 'imported' } });
        expect(newer.options.data.items).toEqual([{ tmdbId: 550, jobId: 'latest' }]);
        expect(second).toHaveBeenCalledWith(expect.objectContaining({ state: 'imported', jobId: 'latest' }));
    });

});
