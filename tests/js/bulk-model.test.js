// @vitest-environment jsdom

import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { beforeEach, describe, expect, it } from 'vitest';
import { loadScript } from './helpers/load-script.js';

const modelPath = path.resolve(
    path.dirname(fileURLToPath(import.meta.url)),
    '../../src/web/assets/bulk/dist/bulk-model.js',
);

function createModel(rows) {
    return window.MovieImporterBulkModel.create(rows);
}

function movie(tmdbId, title, year, imported = false) {
    return { tmdbId, title, year, imported };
}

describe('bulk row state model', () => {
    beforeEach(() => {
        delete window.MovieImporterBulkModel;
        expect(() => loadScript(modelPath)).not.toThrow();
        expect(window.MovieImporterBulkModel).toBeDefined();
    });

    it('requires explicit choice for a single title candidate', () => {
        const model = createModel([{ key: 'line-1', kind: 'title', title: 'Alien', year: 1979 }]);

        model.applyCandidates('line-1', [movie(348, 'Alien', 1979)]);

        expect(model.rows()[0].state).toBe('choose-match');
        expect(model.rows()[0].selectable).toBe(false);
        expect(model.counts()).toMatchObject({ ready: 0, needsMatch: 1 });
    });

    it('marks the later row duplicate after title selection', () => {
        const model = createModel([
            { key: 'line-1', kind: 'tmdb-id', tmdbId: 550 },
            { key: 'line-2', kind: 'title', title: 'Fight Club' },
        ]);
        model.applyExact('line-1', movie(550, 'Fight Club', 1999));
        model.applyCandidates('line-2', [movie(550, 'Fight Club', 1999)]);
        model.select('line-2', 550);

        expect(model.rows()[1]).toMatchObject({ state: 'duplicate', duplicateOf: 'line-1', selectable: false });
        expect(model.counts()).toMatchObject({ ready: 1, duplicate: 1 });
    });

    it('promotes a later owner when the original owner loses its identity', () => {
        const model = createModel([
            { key: 'line-1', kind: 'tmdb-id', tmdbId: 550 },
            { key: 'line-2', kind: 'title', title: 'Fight Club' },
        ]);
        model.applyExact('line-1', movie(550, 'Fight Club', 1999));
        model.applyCandidates('line-2', [movie(550, 'Fight Club', 1999)]);
        model.select('line-2', 550);

        model.applyCandidates('line-1', [movie(550, 'Fight Club', 1999)]);

        expect(model.rows()[0]).toMatchObject({ state: 'choose-match', selectable: false });
        expect(model.rows()[1]).toMatchObject({ state: 'ready', duplicateOf: null, selectable: true });
    });

    it('retains parser duplicates before either row resolves', () => {
        const model = createModel([
            { key: 'line-1', kind: 'tmdb-id', tmdbId: 550 },
            { key: 'line-2', kind: 'tmdb-id', tmdbId: 550, duplicateOf: 'line-1' },
        ]);

        expect(model.rows()[1]).toMatchObject({ state: 'duplicate', duplicateOf: 'line-1' });
        expect(model.counts()).toMatchObject({ duplicate: 1, ready: 0 });
    });

    it('excludes imported movies until Re-import is explicitly enabled', () => {
        const model = createModel([{ key: 'line-1', kind: 'tmdb-id', tmdbId: 550 }]);
        model.applyExact('line-1', movie(550, 'Fight Club', 1999, true));

        expect(model.rows()[0]).toMatchObject({
            state: 'already-imported',
            selectable: false,
            reimport: false,
        });
        expect(model.counts()).toMatchObject({ ready: 0, alreadyImported: 1, selectable: 0 });

        model.setReimport('line-1', true);

        expect(model.rows()[0]).toMatchObject({ state: 'ready', selectable: true, reimport: true });
        expect(model.counts()).toMatchObject({ ready: 1, alreadyImported: 0, selectable: 1 });
    });

    it('keeps invalid and unresolved rows from blocking ready rows', () => {
        const model = createModel([
            { key: 'line-1', kind: 'title', title: 'Alien' },
            { key: 'line-2', kind: 'invalid', error: 'Unsupported input.' },
            { key: 'line-3', kind: 'tmdb-id', tmdbId: 550 },
        ]);
        model.fail('line-1', 'TMDB is unavailable.', 7);
        model.applyExact('line-3', movie(550, 'Fight Club', 1999));

        expect(model.rows()[0]).toMatchObject({ state: 'invalid', error: 'TMDB is unavailable.', retryAfter: 7 });
        expect(model.rows()[1].state).toBe('invalid');
        expect(model.rows()[2]).toMatchObject({ state: 'ready', selectable: true });
        expect(model.counts()).toMatchObject({ ready: 1, invalid: 2, selectable: 1, blocking: 0 });
    });

    it('counts each movie once by its current status, including a retry', () => {
        const model = createModel([1, 2, 3, 4, 5, 6, 7].map((id) => ({ key: String(id), kind: 'tmdb-id', tmdbId: id })));
        for (let id = 1; id <= 7; id += 1) {
            model.applyExact(String(id), movie(id, 'Film', 1999, true));
            model.setReimport(String(id), true);
        }
        ['queueing', 'queued', 'pending', 'failed', 'imported'].forEach((state, index) => {
            model.setImportState(String(index + 1), state);
        });
        model.setImportState('6', 'failed', { outcome: 'nothing-imported' });
        expect(model.counts()).toMatchObject({
            ready: 1, selectable: 1, reimports: 1, queueing: 1, queued: 1, pending: 1, failed: 1, imported: 1, nothingImported: 1,
        });
        model.setImportState('4', 'queueing');
        expect(model.counts()).toMatchObject({ ready: 1, failed: 0, queueing: 2 });
    });

    it('keeps a submitted movie excluded when an earlier title later matches it', () => {
        const model = createModel([{ key: 'first', kind: 'title' }, { key: 'next', kind: 'tmdb-id', tmdbId: 1 }]);
        model.applyExact('next', movie(1, 'Film', 1999, true));
        model.setReimport('next', true);
        model.setImportState('next', 'queued');
        model.applyCandidates('first', [movie(1, 'Film', 1999)]);
        model.select('first', 1);
        expect(model.row('first').state).toBe('duplicate');
        expect(model.counts()).toMatchObject({ duplicate: 1, ready: 0, reimports: 0, queued: 1 });
    });

    it('preserves import state and metadata without letting callers mutate rows', () => {
        const model = createModel([{ key: 'line-1', kind: 'tmdb-id', tmdbId: 550 }]);
        const selectedMovie = movie(550, 'Fight Club', 1999);
        model.applyExact('line-1', selectedMovie);
        model.setImportState('line-1', 'failed', { error: 'Queue offline.', retryAfter: 9 });

        selectedMovie.title = 'Changed outside model';
        const snapshot = model.rows();
        snapshot[0].state = 'invalid';
        snapshot[0].importData.error = 'Changed outside model';

        expect(model.rows()[0]).toMatchObject({
            state: 'ready',
            importState: 'failed',
            importData: { error: 'Queue offline.', retryAfter: 9 },
        });
        expect(model.rows()[0].movie.title).toBe('Fight Club');
    });

    it('reports exact aggregate counts for selectable and non-blocking rows', () => {
        const model = createModel([
            { key: 'line-1', kind: 'tmdb-id', tmdbId: 550 },
            { key: 'line-2', kind: 'title', title: 'Alien' },
            { key: 'line-3', kind: 'invalid', error: 'Bad input.' },
        ]);
        model.applyExact('line-1', movie(550, 'Fight Club', 1999));
        model.applyCandidates('line-2', [movie(348, 'Alien', 1979)]);

        expect(model.counts()).toEqual({
            total: 3,
            resolving: 0,
            ready: 1,
            selectable: 1,
            needsMatch: 1,
            alreadyImported: 0,
            duplicate: 0,
            invalid: 1,
            blocking: 0,
            reimports: 0,
            queueing: 0,
            queued: 0,
            pending: 0,
            imported: 0,
            withWarnings: 0,
            failed: 0,
            nothingImported: 0,
        });
    });
    it('changes candidates, moves duplicate ownership and resets overwrite consent', () => {
        const model = createModel([{ key: 'a', kind: 'title' }, { key: 'b', kind: 'tmdb-id', tmdbId: 2 }]);
        model.applyExact('b', movie(2, 'Dune', 2021));
        model.applyCandidates('a', [movie(1, 'Dune', 1984, true), movie(2, 'Dune', 2021)]);
        model.select('a', 1);
        model.setReimport('a', true);
        expect(model.select('a', 2)).toMatchObject({ selectedTmdbId: 2, reimport: false, state: 'ready' });
        expect(model.row('b').state).toBe('duplicate');
        expect(model.select('a', 1)).toMatchObject({ selectedTmdbId: 1, reimport: false, selectable: false });
        expect(model.row('b').state).toBe('ready');
    });
});
