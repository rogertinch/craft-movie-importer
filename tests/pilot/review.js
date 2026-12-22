// Isolated editorial exercise. All three snapshots are fictional and live in memory only.
(function () {
    'use strict';

    const fields = [
        ['runtime', 'Runtime', 'number'],
        ['vote_average', 'Rating', 'number'],
        ['overview', 'Synopsis', 'text'],
        ['tagline', 'Tagline', 'text'],
        ['revenue', 'Revenue', 'number'],
    ];

    function sample(example) {
        const imported = {
            runtime: 106,
            vote_average: 7.4,
            overview: 'Two sisters run an island cinema.',
            tagline: 'One island. One screen.',
            revenue: 125000,
        };
        return {
            id: example === 'legacy' ? 413 : 412,
            title: 'The Island Cinema',
            site: 'Main',
            actor: 17,
            mapping: 'movie-v1',
            writable: true,
            published: example !== 'draft',
            draft: example === 'draft',
            baseline: example === 'legacy' ? {} : imported,
            current: {
                ...imported,
                overview: 'Two sisters reopen their island’s last cinema. Join us for a conversation with the director after Friday’s screening.',
                tagline: '',
                poster: 'Festival poster',
                credits: ['Director', 'Guest introduction'],
            },
            // Matches the plugin’s missing-value semantics after DTO normalization.
            source: {
                runtime: 112,
                vote_average: 7.8,
                overview: 'Two sisters race to reopen a shuttered cinema before the last ferry of the summer.',
                tagline: 'Every seat has a story.',
                revenue: null,
                poster: 'Theatrical poster',
                credits: ['Director'],
            },
        };
    }

    function normalize(value, type) {
        if (value === null || value === undefined || value === '') {
            return value;
        }
        return type === 'number' ? Number(value) : String(value);
    }

    function classify(current, proposed, previous, type) {
        const here = normalize(current, type);
        const there = normalize(proposed, type);
        if (there == null || there === '' || (type === 'number' && !Number.isFinite(there))) {
            return 'missing';
        }
        if (here === there) {
            return 'same';
        }
        if (previous === undefined) {
            return 'unknown';
        }
        if (here === normalize(previous, type)) {
            return 'new';
        }
        return here === '' || here === null ? 'cleared' : 'edited';
    }

    function compare(movie) {
        const rows = fields.map(([key, label, type]) => {
            const current = movie.current[key];
            const proposed = movie.source[key];
            const state = classify(current, proposed, movie.baseline[key], type);
            const allowed = movie.writable && !movie.draft && !['missing', 'same'].includes(state);
            return { key, label, current, proposed, state, allowed };
        });
        // Stand-in for a server-side approval in this local exercise only.
        return { rows, snapshot: JSON.stringify(movie) };
    }

    function apply(movie, review, selected) {
        const fresh = compare(movie);
        const allowed = new Set(fresh.rows.filter(row => row.allowed).map(row => row.key));
        if (fresh.snapshot !== review.snapshot || !selected.length || new Set(selected).size !== selected.length
            || selected.some(key => !allowed.has(key))) {
            return null;
        }

        const current = { ...movie.current };
        const baseline = { ...movie.baseline };
        for (const key of selected) {
            current[key] = movie.source[key];
            baseline[key] = current[key];
        }
        return { ...movie, current, baseline };
    }

    window.MovieReview = { sample, compare, classify, apply };
})();
