import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { randomInt } from 'node:crypto';
import { once } from 'node:events';
import { createServer } from 'node:net';
import { createInterface } from 'node:readline/promises';
import { setTimeout as delay } from 'node:timers/promises';
import { chromium } from 'playwright';

const editorial = process.argv[2] === '--editorial';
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
    assert.equal(await editor.locator('[data-mi-selective-refresh]').count(), 0);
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

function isRefreshResponse(response) {
    return decodeURIComponent(response.url()).includes('movie-importer/import/refresh');
}

// The facilitator controls timing from the terminal. The editor only sees Craft.
async function editorialSession() {
    fixture('prepare-refresh');
    fixture('drain');
    const page = await login('editor', 'movie-importer');
    const terminal = createInterface({ input: process.stdin, output: process.stdout });
    const session = new AbortController();
    const abort = () => session.abort();
    page.once('close', abort);
    terminal.once('close', abort);
    terminal.once('SIGINT', abort);
    const pause = prompt => terminal.question(prompt + ' Press Enter to continue. ', { signal: session.signal });
    const finish = async (prompt, command) => {
        // An editor may submit before Enter, or the POST may still be in flight.
        const accepted = page.waitForResponse(
            response => isRefreshResponse(response) && response.status() === 200,
            { timeout: 0 },
        ).then(() => true, () => false);
        await pause(prompt);
        if (!await Promise.race([accepted, delay(20000, false, { ref: false, signal: session.signal })])) {
            throw new Error('Craft did not confirm the submission. Queue checks skipped.');
        }
        fixture('drain');
        fixture(command);
        await page.locator('[data-mi-results]').getByText('Selected fields updated').waitFor();
    };
    try {
        await finish('Summer screening. Ask for a prediction, then wait for the editor to submit both facts.', 'check-summer');
        await pause('Discuss the result and recent history. Continue when ready for Winter screening.');
        fixture('prepare-winter');
        fixture('drain');
        await page.goto('/admin/movie-importer');
        await pause('Pause with Winter screening open for comparison, before submitting. The next step changes local copy.');
        await page.locator('.mi-refresh input').first().waitFor();
        fixture('edit-refresh');
        await pause('Let the editor submit. Pause at the changed-review message.');
        await page.getByText(/This review is unavailable or has changed/).waitFor();
        fixture('check-stale');
        await finish('Let the editor recover without help. Wait for the new submission.', 'check-winter');
        await pause('Discuss what changed and record observations privately. Continue to close Craft.');
    } catch (error) {
        if (error.name !== 'AbortError') throw error;
        console.error('Editorial session interrupted before completion.');
        process.exitCode = 1;
    } finally {
        terminal.close();
    }
}

async function winterReview(page) {
    fixture('prepare-winter');
    fixture('drain');
    await page.goto('/admin/movie-importer');
    await page.locator('[data-mi-query]').fill('Winter');
    const review = page.getByRole('button', { name: /Review changes for Winter screening/ });
    await review.click();
    const panel = page.locator('.mi-refresh');
    const minutes = panel.getByRole('checkbox', { name: /Minutes/ });
    await minutes.check();
    assert(await panel.getByRole('checkbox', { name: /Score/ }).isDisabled());
    fixture('edit-refresh');
    await panel.locator('button.submit').click();
    await panel.getByText(/This review is unavailable or has changed/).waitFor();
    fixture('check-stale');
    await panel.getByRole('button', { name: 'Search again' }).click();
    await review.click();
    await panel.getByText('Revised festival copy.').waitFor();
    assert.equal(await panel.locator('input:checked').count(), 0);
    await minutes.check();
    const queued = page.waitForResponse(isRefreshResponse);
    await panel.locator('button.submit').click();
    assert.equal((await queued).status(), 200);
    fixture('drain');
    await page.locator('[data-mi-results]').getByText('Selected fields updated').waitFor();
    fixture('check-winter');
}

async function selectiveRefresh() {
    fixture('prepare-refresh');
    fixture('drain'); // Finish any revision pruning from the fixture save.
    const page = await login('editor', 'movie-importer');
    const query = page.locator('[data-mi-query]');
    await query.fill('Summer');
    const review = page.getByRole('button', { name: /Review changes for Summer screening/ });
    await review.press('Enter');
    const panel = page.locator('.mi-refresh');
    const apply = panel.locator('button.submit');
    await apply.waitFor();
    assert(await apply.isDisabled());
    assert.equal(await panel.locator('input:checked').count(), 0);
    assert.match(await panel.innerText(), /Our festival synopsis/);
    assert.match(await panel.innerText(), /Craft Date fields/);
    for (const width of [390, 1280]) {
        await page.setViewportSize({ width, height: 900 });
        assert(await panel.evaluate(el => el.scrollWidth <= el.clientWidth + 1 && document.documentElement.scrollWidth <= innerWidth + 1));
    }
    await panel.getByRole('checkbox', { name: /Minutes/ }).press('Space');
    await panel.getByRole('checkbox', { name: /Score/ }).press('Space');
    assert.equal(await panel.locator('input:checked').count(), 2);
    const queued = page.waitForResponse(isRefreshResponse);
    await apply.press('Enter');
    assert.equal((await queued).status(), 200);
    fixture('drain');
    await page.locator('[data-mi-results]').getByText('Selected fields updated').waitFor();
    fixture('check-summer');
    await page.reload();
    await page.locator('[data-mi-recent] summary').press('Enter');
    await page.locator('[data-mi-recent] tbody tr').filter({ hasText: '#' + (Number(movieId) + 10000000) }).getByText('Selected fields updated').waitFor();
    await query.fill('Summer');
    await review.press('Enter');
    await panel.getByText('Our festival synopsis.').waitFor();
    assert.equal(await panel.getByRole('checkbox').count(), 2);
    assert.equal(await panel.getByRole('checkbox', { name: /Score|Minutes/ }).count(), 0);
    fixture('edit-refresh');
    await panel.getByRole('checkbox', { name: /Synopsis/ }).press('Space');
    await apply.press('Enter');
    await panel.getByText(/This review is unavailable or has changed/).waitFor();
    await panel.getByRole('button', { name: 'Search again' }).press('Enter');
    await panel.waitFor({ state: 'detached' });
    await review.press('Enter');
    await panel.getByText('Revised festival copy.').waitFor();
    assert.equal(await panel.locator('input:checked').count(), 0);
    await panel.getByRole('checkbox').first().press('Escape');
    assert(await review.evaluate(el => document.activeElement === el));
    await winterReview(page);
    await page.context().close();
    console.log('Selective refresh, keyboard review, narrow layout, history and conflict recovery verified.');
}

try {
    for (let i = 0; i < 50; i++) {
        assert.equal(server.exitCode, null);
        if (await fetch(origin + '/admin/login').catch(() => null)) {
            break;
        }
        await delay(100);
    }
    browser = await chromium.launch({ channel: process.env.MITEST_BROWSER_CHANNEL, headless: !editorial });
    if (editorial) {
        await editorialSession();
    } else {
        await smoke();
        await selectiveRefresh();
    }
    assert.deepEqual(pageErrors, [], 'Uncaught JavaScript errors in the Control Panel');
} finally {
    try {
        await browser?.close();
    } finally {
        server.kill();
        // The PHP development server may still be waiting on an idle browser connection.
        const deadline = setTimeout(() => server.kill('SIGKILL'), 2000);
        deadline.unref();
        server.once('exit', () => clearTimeout(deadline));
    }
}
