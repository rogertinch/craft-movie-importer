import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { randomInt } from 'node:crypto';
import { once } from 'node:events';
import { createServer } from 'node:net';
import { setTimeout as delay } from 'node:timers/promises';
import { chromium } from 'playwright';

const movieId = String(randomInt(1000000, 9000000));
process.env.MITEST_MOVIE_ID = movieId;
const base = process.env.MITEST_CRAFT_BASE_PATH;
assert(base && process.env.MITEST_DISPOSABLE_DATABASE === process.env.MITEST_DB_DATABASE);
const fixture = (command) => execFileSync('php', ['tests/ci/cp.php', command], { stdio: 'inherit' });
fixture('prepare');
const password = readFileSync(base + '/.mi-password', 'utf8');
const port = createServer().listen(0, '127.0.0.1');
await once(port, 'listening');
const address = '127.0.0.1:' + port.address().port;
const origin = 'http://' + address;
port.close();
await once(port, 'close');
const server = spawn('php', ['-S', address, '-t', base + '/web'], { stdio: 'ignore' });
let browser;
const pageErrors = [];

async function login(username, destination, narrow = false) {
    const context = await browser.newContext({
        baseURL: origin,
        reducedMotion: 'reduce',
        viewport: narrow ? { width: 390, height: 844 } : { width: 1280, height: 900 },
    });
    await context.route('**/*', route => new URL(route.request().url()).origin === origin
        ? route.continue() : route.abort());
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    page.on('pageerror', error => pageErrors.push(error.message));
    await page.goto('/admin/' + destination);
    await page.getByRole('textbox', { name: 'Username or Email' }).fill(username);
    await page.locator('input[type=password]').first().fill(password);
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    await page.waitForURL('**/admin/' + destination + '*');
    return page;
}

async function smoke() {
    // A signed-in user with CP and plugin access but no save grant.
    const viewer = await login('viewer', 'dashboard');
    const forbidden = await viewer.request.get('/admin/movie-importer');
    assert.equal(forbidden.status(), 403, 'Viewer reached the import UI');
    await viewer.context().close();
    console.log('Read-only editor denied.');

    const editor = await login('editor', 'movie-importer/bulk');
    const review = editor.getByRole('button', { name: 'Review movies' });
    const input = editor.locator('[data-mi-bulk-input]');
    await input.waitFor();
    const csrf = await editor.request.post('/index.php/admin/actions/movie-importer/bulk/parse', {
        headers: { Accept: 'application/json' },
        form: { input: movieId },
    });
    assert.equal(csrf.status(), 400, 'Missing CSRF token was accepted');
    await input.fill(movieId);
    await input.press('Tab');
    assert(await review.evaluate(el => el === document.activeElement));
    await review.press('Enter');
    const submit = editor.getByRole('button', { name: 'Import 1 ready movie', exact: true });
    await submit.waitFor();
    await submit.press('Enter');
    const summary = editor.locator('[data-mi-bulk-summary]');
    await summary.getByText(/1 queued or importing/).waitFor();
    fixture('drain');
    await summary.getByText(/1 saved with warnings/).waitFor({ timeout: 20000 });
    assert(await summary.evaluate(el => el === document.activeElement), 'Focus left the completed batch');
    await editor.getByRole('link', { name: /Edit entry for Summer screening/ }).waitFor();
    const warning = editor.getByRole('status').filter({ hasText: /Summer screening.*Saved with warnings.*Mitest People Cast/ }).first();
    await warning.waitFor();
    assert.match(await warning.ariaSnapshot(), /Mitest People Cast/);
    await editor.reload();
    await editor.locator('[data-mi-recent] summary').click();
    await editor.locator('[data-mi-recent] tbody tr').filter({ hasText: '#' + movieId }).getByText(/Mitest People Cast/).waitFor();
    console.log('CSRF, keyboard submit, worker, live region and recent history verified.');

    await editor.goto('/admin/entries/mitest_movies');
    const trigger = editor.locator('.mi-index-button');
    await trigger.click();
    const search = editor.locator('.mi-slideout [data-mi-query]');
    await search.waitFor();
    await editor.waitForFunction(() => document.activeElement.matches('.mi-slideout [data-mi-query]'));
    await search.fill('Summer');
    await editor.locator('.mi-slideout').getByText('Summer screening', { exact: false }).first().waitFor();
    await search.press('Escape');
    assert.equal(await search.inputValue(), '', 'First Escape must clear the search');
    await search.press('Escape');
    await editor.waitForFunction(() => document.activeElement.matches('.mi-index-button'));
    await trigger.press('Enter');
    await editor.waitForFunction(() => document.activeElement.matches('.mi-slideout [data-mi-query]'));
    await editor.context().close();
    console.log('Entries slideout search and keyboard focus verified.');

    const admin = await login('admin', 'settings/plugins/movie-importer');
    const section = admin.locator('select[name$="[defaultSectionUid]"]');
    const type = admin.locator('select[name$="[defaultEntryTypeUid]"]');
    const saved = await section.inputValue();
    const film = await type.inputValue();
    assert(saved && film);
    await section.selectOption({ label: 'Mitest People' });
    assert(await admin.locator('[data-mi-entry-type-region]').evaluate(el => el.inert));
    assert(await admin.locator('[data-mi-stale-note]').isVisible());
    await section.selectOption(saved);
    assert.equal(await type.inputValue(), film);
    assert(!(await admin.locator('[data-mi-entry-type-region]').evaluate(el => el.inert)));
    await admin.context().close();
    console.log('Settings cascade and reversible mapping state verified.');

    const rtl = await login('editor', 'movie-importer/bulk', true);
    await rtl.context().addCookies([{ name: 'miRtl', value: '1', url: origin }]);
    await rtl.reload();
    await rtl.locator('html[lang=ar]').waitFor();
    assert.equal(await rtl.locator('[data-mi-bulk-review-view]').evaluate(el => getComputedStyle(el).direction), 'rtl');
    await rtl.locator('[data-mi-bulk-input]').fill('0\ntitle: 1917\nفيلم 1917 Movie فيلم 1917 Movie فيلم 1917 Movie');
    await rtl.locator('[data-mi-bulk-review]').click();
    await rtl.getByText('معرّف غير صالح').waitFor();
    await rtl.getByText('title: 1917', { exact: true }).waitFor();
    assert(await rtl.evaluate(() => matchMedia('(prefers-reduced-motion: reduce)').matches
        && document.documentElement.scrollWidth <= innerWidth + 1), 'Narrow RTL page overflows');
    await rtl.locator('.mi-bulk__table.collapsed').waitFor();
    assert(await rtl.locator('.mi-bulk__match').first().evaluate(cell =>
        cell.clientWidth >= cell.parentElement.clientWidth * 0.9), 'Collapsed matches must use the full row');
    await rtl.setViewportSize({ width: 1440, height: 900 });
    await rtl.locator('.mi-bulk__table:not(.collapsed)').waitFor();
    await rtl.getByText('معرّف غير صالح').waitFor();
    console.log('Narrow RTL review, localized validation and reduced motion verified.');
}

try {
    for (let i = 0; i < 50; i++) {
        assert.equal(server.exitCode, null);
        if (await fetch(origin + '/admin/login').catch(() => null)) {
            break;
        }
        await delay(100);
    }
    browser = await chromium.launch(process.env.MITEST_BROWSER_CHANNEL ? { channel: process.env.MITEST_BROWSER_CHANNEL } : {});
    await smoke();
    assert.deepEqual(pageErrors, [], 'Uncaught JavaScript errors in the Control Panel');
} finally {
    await browser?.close();
    server.kill();
}
