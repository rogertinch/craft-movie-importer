/**
 * Movie Importer — pure bulk review row state.
 *
 * This is deliberately a plain browser script. It owns the decisions that
 * should stay the same whether rows are rendered by a table or another view:
 * accepted TMDB identity, duplicate ownership, readiness, and import state.
 */
(function () {
    'use strict';

    const importStates = new Set([
        'queueing',
        'queued',
        'imported',
        'failed',
        'pending',
    ]);

    function clone(value) {
        if (Array.isArray(value)) {
            return value.map(clone);
        }

        if (value && typeof value === 'object') {
            return Object.keys(value).reduce(function (copy, key) {
                copy[key] = clone(value[key]);
                return copy;
            }, {});
        }

        return value;
    }

    function positiveInteger(value) {
        if (typeof value === 'number' && Number.isInteger(value) && value > 0) {
            return value;
        }

        if (typeof value === 'string' && /^\d+$/.test(value)) {
            const parsed = Number(value);
            return Number.isSafeInteger(parsed) && parsed > 0 ? parsed : null;
        }

        return null;
    }

    function normalizeMovie(movie) {
        if (!movie || typeof movie !== 'object') {
            return null;
        }

        const normalized = clone(movie);
        const tmdbId = positiveInteger(normalized.tmdbId ?? normalized.id);

        if (tmdbId === null) {
            return null;
        }

        normalized.tmdbId = tmdbId;
        return normalized;
    }

    function create(parsedRows) {
        const records = new Map();
        const order = [];

        (Array.isArray(parsedRows) ? parsedRows : []).forEach(function (input, index) {
            const source = input && typeof input === 'object' ? clone(input) : {};
            const key = typeof source.key === 'string' && source.key !== ''
                ? source.key
                : `line-${index + 1}`;
            const parserDuplicateOf = typeof source.duplicateOf === 'string' && source.duplicateOf !== ''
                ? source.duplicateOf
                : null;
            const kind = typeof source.kind === 'string' ? source.kind : 'invalid';
            const initialState = kind === 'invalid'
                ? 'invalid'
                : parserDuplicateOf
                    ? 'duplicate'
                    : 'resolving';

            records.set(key, {
                key,
                line: source.line ?? index + 1,
                original: source.original ?? '',
                kind,
                tmdbId: positiveInteger(source.tmdbId),
                title: source.title ?? null,
                year: source.year ?? null,
                duplicateOf: parserDuplicateOf,
                parserDuplicateOf,
                error: source.error ?? null,
                retryAfter: source.retryAfter ?? null,
                state: initialState,
                selectable: false,
                movie: null,
                candidates: [],
                selectedTmdbId: null,
                reimport: false,
                importState: null,
                importData: null,
                identity: null,
            });
            order.push(key);
        });

        function get(key) {
            return records.get(key);
        }

        function setPreparationState(record) {
            if (record.movie && record.identity !== null) {
                if (record.movie.imported === true && !record.reimport) {
                    record.state = 'already-imported';
                    record.selectable = false;
                } else {
                    record.state = 'ready';
                    record.selectable = true;
                }
                return;
            }

            record.selectable = false;
        }

        function recomputeOwnership() {
            const owners = new Map();

            order.forEach(function (key) {
                const record = get(key);
                if (record.identity !== null && !owners.has(record.identity)) {
                    owners.set(record.identity, key);
                }
            });

            order.forEach(function (key) {
                const record = get(key);

                if (record.identity !== null) {
                    const owner = owners.get(record.identity);
                    if (owner !== key) {
                        record.state = 'duplicate';
                        record.duplicateOf = owner;
                        record.selectable = false;
                        return;
                    }

                    record.duplicateOf = null;
                    setPreparationState(record);
                    return;
                }

                if (record.parserDuplicateOf) {
                    record.state = 'duplicate';
                    record.duplicateOf = record.parserDuplicateOf;
                    record.selectable = false;
                }
            });
        }

        function snapshot(record) {
            const result = clone(record);
            delete result.parserDuplicateOf;
            delete result.identity;
            return result;
        }

        function rows() {
            return order.map(function (key) {
                return snapshot(get(key));
            });
        }

        function row(key) {
            const record = get(key);
            return record ? snapshot(record) : null;
        }

        function counts() {
            const result = {
                total: order.length,
                resolving: 0,
                ready: 0,
                selectable: 0,
                needsMatch: 0,
                alreadyImported: 0,
                duplicate: 0,
                invalid: 0,
                blocking: 0,
            };

            order.forEach(function (key) {
                const record = get(key);
                if (Object.prototype.hasOwnProperty.call(result, record.state)) {
                    result[record.state] += 1;
                }
                if (record.state === 'already-imported') {
                    result.alreadyImported += 1;
                }
                if (record.state === 'choose-match') {
                    result.needsMatch += 1;
                }
                if (record.selectable) {
                    result.selectable += 1;
                }
            });

            return result;
        }

        function begin(key) {
            const record = get(key);
            if (!record) {
                return null;
            }

            record.state = 'resolving';
            record.error = null;
            record.retryAfter = null;
            record.selectable = false;
            return snapshot(record);
        }

        function applyExact(key, movie) {
            const record = get(key);
            const normalized = normalizeMovie(movie);
            if (!record) {
                return null;
            }

            record.movie = normalized;
            record.identity = normalized ? normalized.tmdbId : null;
            record.tmdbId = normalized ? normalized.tmdbId : record.tmdbId;
            record.selectedTmdbId = normalized ? normalized.tmdbId : null;
            record.candidates = [];
            record.error = normalized ? null : 'TMDB returned no usable movie.';
            record.retryAfter = null;
            record.state = normalized ? 'ready' : 'invalid';
            recomputeOwnership();
            return snapshot(record);
        }

        function applyCandidates(key, movies) {
            const record = get(key);
            if (!record) {
                return null;
            }

            record.movie = null;
            record.identity = null;
            record.selectedTmdbId = null;
            record.candidates = (Array.isArray(movies) ? movies : [])
                .map(normalizeMovie)
                .filter(function (candidate) {
                    return candidate !== null;
                });
            record.error = null;
            record.retryAfter = null;
            if (record.candidates.length === 0) {
                record.state = 'invalid';
                record.error = 'No TMDB matches found.';
            } else {
                record.state = 'choose-match';
            }
            record.selectable = false;
            recomputeOwnership();
            return snapshot(record);
        }

        function select(key, tmdbId) {
            const record = get(key);
            const selectedId = positiveInteger(tmdbId);
            if (!record || selectedId === null) {
                return null;
            }

            const selected = record.candidates.find(function (candidate) {
                return candidate.tmdbId === selectedId;
            });
            if (!selected) {
                return snapshot(record);
            }

            return applyExact(key, selected);
        }

        function fail(key, message, retryAfter) {
            const record = get(key);
            if (!record) {
                return null;
            }

            record.movie = null;
            record.identity = null;
            record.selectedTmdbId = null;
            record.candidates = [];
            record.state = 'invalid';
            record.selectable = false;
            record.error = message ?? 'Unable to resolve movie.';
            record.retryAfter = retryAfter ?? null;
            recomputeOwnership();
            return snapshot(record);
        }

        function setReimport(key, enabled) {
            const record = get(key);
            if (!record) {
                return null;
            }

            record.reimport = enabled === true;
            recomputeOwnership();
            return snapshot(record);
        }

        function setImportState(key, state, data) {
            const record = get(key);
            if (!record || !importStates.has(state)) {
                return null;
            }

            record.importState = state;
            record.importData = data && typeof data === 'object' ? clone(data) : {};
            return snapshot(record);
        }

        recomputeOwnership();

        return {
            row,
            rows,
            counts,
            begin,
            applyExact,
            applyCandidates,
            select,
            fail,
            setReimport,
            setImportState,
        };
    }

    window.MovieImporterBulkModel = { create };
}());
