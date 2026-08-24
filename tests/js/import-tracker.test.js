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
            },
            sendActionRequest: vi.fn((method, action, options) => {
                const request = deferred();
                const call = { method, action, options, request };

                if (action === 'movie-importer/import') {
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
});
