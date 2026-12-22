// @vitest-environment jsdom

import fs from 'node:fs';
import { beforeEach, expect, it } from 'vitest';
import { loadScript } from './helpers/load-script.js';

const pilot = 'tests/pilot/';
const get = selector => document.querySelector(selector);
const choose = (selector, value) => {
    const control = get(selector);
    control.value = value;
    control.dispatchEvent(new Event('change', { bubbles: true }));
};
const row = key => get('[data-field="' + key + '"]');
const check = key => row(key).querySelector('input').click();
const value = key => row(key).querySelector('.current').textContent;

beforeEach(() => {
    document.body.innerHTML = new DOMParser()
        .parseFromString(fs.readFileSync(pilot + 'index.html', 'utf8'), 'text/html').body.innerHTML;
    loadScript(pilot + 'review.js');
    loadScript(pilot + 'pilot.js');
});

it('copies two facts into the published example, preserving editorial and related content', () => {
    const synopsis = value('overview');
    const extras = get('#preserved').textContent;
    expect(get('#apply').disabled).toBe(true);
    expect(row('overview').textContent).toContain('Edited locally');
    expect(row('tagline').textContent).toContain('Cleared locally');
    expect(row('revenue').querySelector('input').disabled).toBe(true);
    check('runtime');
    check('vote_average');
    get('#apply').click();
    expect(value('runtime')).toBe('112 min');
    expect(value('vote_average')).toBe('7.8');
    expect(value('overview')).toBe(synopsis);
    expect(value('tagline')).toBe('Empty');
    expect(get('#preserved').textContent).toBe(extras);
    expect(get('#result').textContent).toContain('2 fields');
    expect(row('runtime').querySelector('input').disabled).toBe(true);
    expect(get('#apply').disabled).toBe(true);
    get('#next-source').click();
    get('#reload').click();
    expect(row('runtime').textContent).toContain('New value');
    expect(row('overview').textContent).toContain('Edited locally');
});

it.each(['#other-editor', '#next-source'])('rejects the whole stale selection after %s', trigger => {
    check('runtime');
    check('vote_average');
    get(trigger).click();
    get('#apply').click();
    expect(get('#result').textContent).toContain('Review again');
    expect(get('#apply').disabled).toBe(true);
    get('#reload').click();
    expect(value('vote_average')).toBe('7.4');
    expect(value('runtime')).toBe(trigger === '#other-editor' ? '109 min' : '106 min');
    expect(document.querySelectorAll('input:checked')).toHaveLength(0);
});

it('does not infer ownership from a legacy link or carry approval to another movie', () => {
    check('runtime');
    choose('#example', 'legacy');
    expect(get('#apply').disabled).toBe(true);
    expect(row('runtime').textContent).toContain('No history');
    expect(row('runtime').querySelector('input').checked).toBe(false);
    expect(row('runtime').textContent).toContain('Replace');
    check('runtime');
    get('#apply').click();
    expect(value('runtime')).toBe('112 min');
    expect(row('overview').textContent).toContain('No history');
    choose('#example', 'draft');
    expect(get('#apply').disabled).toBe(true);
    expect(document.querySelectorAll('#changes input:enabled')).toHaveLength(0);
});

it('distinguishes typed zeros, missing values, cleared fields and unknown history', () => {
    const { classify } = window.MovieReview;
    expect(classify('7.40', 7.4, 7.4, 'number')).toBe('same');
    expect(classify('7.40', 0, 7.4, 'number')).toBe('new');
    expect(classify(null, 0, 1, 'number')).toBe('cleared');
    expect(classify('My text', null, 'Old text', 'text')).toBe('missing');
    expect(classify('007', '7', undefined, 'text')).toBe('unknown');
    expect(classify('Original', 'Changed', null, 'text')).toBe('edited');
});

it('rechecks entry identity, permissions, context and the exact approved values', () => {
    const { compare, apply, sample } = window.MovieReview;
    for (const field of ['id', 'site', 'mapping', 'actor', 'writable', 'draft', 'published']) {
        const movie = sample('published');
        const review = compare(movie);
        movie[field] = typeof movie[field] === 'boolean' ? !movie[field] : 'other';
        expect(apply(movie, review, ['runtime'])).toBeNull();
    }
    const movie = sample('published');
    const review = compare(movie);
    for (const keys of [[], ['poster'], ['revenue'], ['runtime', 'runtime'], ['runtime', 'credits']]) {
        expect(apply(movie, review, keys)).toBeNull();
    }
    movie.current.overview = '<img src=x>';
    expect(apply(movie, review, ['runtime'])).toBeNull();
    expect(movie.current.runtime).toBe(106);
});

it('keeps the custom poster and a credit missing from the source after successive updates', () => {
    const { sample, compare, apply } = window.MovieReview;
    const movie = sample('published');
    expect(movie.current.poster).toBe('Festival poster');
    expect(movie.source.poster).not.toBe(movie.current.poster);
    expect(movie.source.credits).not.toContain('Guest introduction');
    const first = apply(movie, compare(movie), ['runtime', 'vote_average']);
    first.source.runtime = 113;
    const next = apply(first, compare(first), ['runtime']);
    expect(next.current.poster).toBe('Festival poster');
    expect(next.current.credits).toContain('Guest introduction');
    expect(next.current.overview).toBe(movie.current.overview);
    expect(next.current.runtime).toBe(113);
    expect(get('#preserved').textContent).toContain('Festival poster');
});

it('requires a fresh choice after a stale selection and keeps a subsequent manual edit', () => {
    const { sample, compare, apply } = window.MovieReview;
    const movie = sample('published');
    const first = apply(movie, compare(movie), ['runtime']);
    first.current.runtime = 119;
    first.source.runtime = 123;
    const review = compare(first);
    expect(review.rows.find(row => row.key === 'runtime').state).toBe('edited');
    const next = apply(first, review, ['vote_average']);
    expect(next.current.runtime).toBe(119);
    expect(next.baseline.runtime).toBe(112);
});

function market() {
    document.body.innerHTML = new DOMParser()
        .parseFromString(fs.readFileSync(pilot + 'market.html', 'utf8'), 'text/html').body.innerHTML;
    loadScript(pilot + 'market.js');
}

it('compares an opt-in market against the generic release without losing the movie ID', () => {
    market();
    expect(get('#date').textContent).toBe('2026-02-04');
    choose('#language', 'fr-CA');
    expect(get('#title').textContent).toBe('Le cinéma de l’île');
    expect(get('#logo').textContent).toContain('French');
    expect(get('#date').textContent).toBe('2026-02-04');
    choose('#region', 'CA');
    expect(get('#date').textContent).toBe('2026-04-10');
    expect(get('#method').textContent).toContain('Theatrical');
    expect(get('#movie').value).toBe('412');
    choose('#region', 'US');
    expect(get('#date').textContent).toBe('2026-03-06');
    expect(get('#method').textContent).toContain('limited');
    expect(get('#title').textContent).toBe('Le cinéma de l’île');
});

it('keeps missing dates separate, labels fallbacks and distinguishes same-year titles by ID', () => {
    market();
    choose('#region', 'MX');
    choose('#language', 'es-MX');
    expect(get('#date').textContent).toBe('No theatrical date');
    expect(get('#fallback').textContent).toContain('English');
    expect(get('#logo').textContent).toContain('English');
    choose('#movie', '626');
    expect(get('#title').textContent).toBe('El cine de la isla');
    expect(get('#movie').value).toBe('626');
    expect(get('#date').textContent).toBe('2026-06-19');
    expect(get('#fallback').textContent).not.toContain('English');
    expect(get('#logo').textContent).toContain('No logo');
    get('#reset').click();
    expect(get('#date').textContent).toBe('2026-02-04');
    expect(get('#language').value).toBe('');
    expect(get('#region').value).toBe('');
});
