'use strict';

const assert = require('node:assert/strict');
const { spawn } = require('node:child_process');
const { once } = require('node:events');
const { createServer } = require('node:net');
const { mkdir, mkdtemp, readFile, rm, writeFile } = require('node:fs/promises');
const { tmpdir } = require('node:os');
const { join } = require('node:path');
const { gzipSync } = require('node:zlib');
const { chromium } = require('playwright');

const root = join(__dirname, '../..');
const entrypoint = join(root, 'scripts/storefront-preview.php');
const publication = join(__dirname, 'fixtures/exp-036-publication.json');
const ui = page => page.locator('#storefront .sf-root');
const active = page => ui(page).and(page.locator('[data-state="available"]'));
const persian = 'sepidar-stage';
const english = 'juniper-stage';
const largestAmounts = { fa: '۹٬۲۲۳٬۳۷۲٬۰۳۶٬۸۵۴٬۷۷۵٬۸۰۷', en: '9,007,199,254,740,993' };

async function fixture(prefix, json) {
    const temporary = await mkdtemp(join(tmpdir(), 'yasb-exp036-browser-'));
    const snapshot = join(temporary, 'synthetic-publication.json');
    await writeFile(snapshot, json, { mode: 0o600 });
    const probe = createServer().listen(0, '127.0.0.1');
    await once(probe, 'listening');
    const address = `127.0.0.1:${probe.address().port}`;
    await new Promise(resolve => probe.close(resolve));
    const server = spawn(process.env.FAOXIMA_PHP || 'php', ['-S', address, '-t', temporary, entrypoint], {
        env: { ...process.env, YASB_STOREFRONT_PREVIEW_PREFIX: prefix, YASB_STOREFRONT_PREVIEW_SNAPSHOT: snapshot },
        stdio: ['ignore', 'ignore', 'pipe'],
    });
    let startError;
    let stderr = '';
    server.on('error', error => { startError = error; });
    server.stderr.on('data', chunk => { stderr = (stderr + chunk).slice(-6000); });
    const closed = new Promise(resolve => server.once('close', resolve));
    const origin = `http://${address}`;
    const dispose = async () => {
        server.kill();
        await closed;
        await rm(temporary, { recursive: true, force: true });
    };
    for (let attempt = 0; attempt < 40 && !startError && server.exitCode === null; attempt++) {
        const response = await fetch(origin + prefix, { method: 'HEAD', signal: AbortSignal.timeout(500) }).catch(() => null);
        if (response?.ok) return { origin, prefix, url: origin + prefix, snapshot, json, dispose };
        await new Promise(resolve => setTimeout(resolve, 50));
    }
    await dispose();
    throw new Error(`Local preview fixture did not start: ${startError || stderr}`);
}

async function pageFixture(browser, server, width, run) {
    const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: 'reduce' });
    const requests = [];
    const errors = [];
    const external = [];
    page.on('request', request => requests.push([request.method(), request.url(), request.headers()]));
    page.on('pageerror', error => errors.push(error.message));
    page.on('console', message => { if (message.type() === 'error' && /Content Security Policy/i.test(message.text())) errors.push(message.text()); });
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin === server.origin) return route.continue();
        external.push(url.origin);
        return route.abort();
    });
    try {
        await run(page, requests);
        assert.deepEqual(external, []);
        assert.deepEqual(errors, []);
        assert.deepEqual(await page.context().cookies(), []);
        assert.deepEqual(await page.evaluate(async () => [localStorage.length, sessionStorage.length,
            (await indexedDB.databases()).length, (await caches.keys()).length]), [0, 0, 0, 0]);
    } finally { await page.context().close(); }
}

async function open(page, reference) {
    const input = page.locator('#store-reference');
    await input.fill(reference);
    await input.press('Enter');
}

async function capture(page, name) {
    const directory = process.env.EXP036_SCREENSHOTS;
    if (!directory) return;
    await mkdir(directory, { recursive: true });
    await page.screenshot({path: join(directory, `exp036-${name}.png`), fullPage: true});
}

async function direct(browser, server, width, locale) {
    const reference = locale === 'fa' ? persian : english;
    const [direction, theme] = locale === 'fa' ? ['rtl', 'dark'] : ['ltr', 'light'];
    await pageFixture(browser, server, width, async (page, requests) => {
        const response = await page.goto(`${server.url}?store=${reference}&lang=${locale}`);
        assert.equal(response.status(), 200);
        assert.equal(response.headers()['cache-control'], 'no-store');
        assert.match(response.headers()['content-security-policy'], /connect-src 'self'/);
        await active(page).waitFor();
        await page.locator(`html[lang="${locale}"][dir="${direction}"][data-preview-theme="${theme}"]`).waitFor({state: 'attached'});
        assert.equal(await active(page).locator('h1').innerText(), locale === 'fa' ? 'فروشگاه سپیدار' : 'Juniper Access');
        assert.equal(await page.locator('.sf-card').count(), 3);
        assert.equal(await page.locator('.sf-amount').last().innerText(), largestAmounts[locale]);
        assert.equal(await page.locator('.sf-currency').last().innerText(), locale === 'fa' ? 'ریال' : 'IRR');
        assert.equal(await page.locator('.sf-root').evaluate(el => getComputedStyle(el).getPropertyValue('--sf-accent').trim()),
            locale === 'fa' ? '#49a89c' : '#39679a');
        assert.equal(await page.locator('main :is(a, form, input)').count(), 0);
        assert.doesNotMatch(await page.content(), /fixture-private|synthetic-publication\.json/);
        const details = active(page).locator('summary').first();
        assert.ok((await details.boundingBox()).height >= 44);
        assert.match(await details.getAttribute('aria-label'), locale === 'fa' ? /جزئیات طرح.*دسترسی روزمره/ : /Plan details.*Everyday plan/);
        await details.focus();
        await details.press('Enter');
        assert.equal(await details.evaluate(el => [el.parentElement.open, el === document.activeElement].every(Boolean)), true);
        assert.ok(await details.evaluate(el => getComputedStyle(el).outlineStyle !== 'none'));
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
        await page.waitForLoadState('networkidle');
        const paths = requests.map(([, url]) => new URL(url).pathname.slice(server.prefix.length));
        assert.deepEqual(paths.sort(), ['', 'publication', 'public-store-contract.js', 'standalone-preview.js',
            'storefront-read-controller.js', 'storefront-view.js', 'storefront.css'].sort());
        assert.ok(requests.every(([method, , headers]) => method === 'GET' && !headers.cookie && !headers.authorization));
        assert.equal(requests.find(([, url]) => new URL(url).pathname.endsWith('/publication'))[1],
            `${server.url}publication?store=${reference}`);
        await capture(page, `${width}-${direction}-${theme}`);
    });
}

async function waitStore(page, name) {
    await active(page).getByRole('heading', { name, exact: true }).waitFor();
}

async function journey(browser, server) {
    await pageFixture(browser, server, 390, async (page, requests) => {
        await page.goto(`${server.url}?store=${persian}&lang=fa`);
        await waitStore(page, 'فروشگاه سپیدار');
        const held = Promise.withResolvers();
        const arrived = Promise.withResolvers();
        const route = `**/publication?store=${english}`;
        const delay = async intercept => {
            try {
                const response = await intercept.fetch({ timeout: 5000 });
                assert.equal(response.status(), 200);
                arrived.resolve();
                await held.promise;
                await intercept.fulfill({ response }).catch(() => {});
            } catch (error) {
                arrived.reject(error);
                await intercept.abort().catch(() => {});
            }
        };
        await page.route(route, delay, { times: 1 });
        const request = page.waitForRequest(item => item.url().endsWith(`publication?store=${english}`));
        const aborted = page.waitForEvent('requestfailed', request => request.url().endsWith(`publication?store=${english}`));
        const reached = Promise.all([request, arrived.promise]);
        await open(page, english);
        await reached;
        assert.equal(await ui(page).getAttribute('data-state'), 'loading');
        assert.equal(await page.locator('.sf-card').count(), 0);
        assert.equal(await page.locator('.sf-announcement').textContent(), 'در حال بارگیری فروشگاه');
        await open(page, persian);
        await waitStore(page, 'فروشگاه سپیدار');
        assert.match((await aborted).failure().errorText, /ERR_ABORTED/);
        held.resolve();
        await waitStore(page, 'فروشگاه سپیدار');
        assert.equal(await page.locator('#store-reference').evaluate(el => el === document.activeElement), true);
        await page.goBack();
        await waitStore(page, 'Juniper Access');
        assert.equal(new URL(page.url()).searchParams.get('store'), english);

        await writeFile(server.snapshot, '{fixture-private-broken');
        try {
            const failed = page.waitForResponse(response => response.url().endsWith(`publication?store=${persian}`));
            await open(page, persian);
            assert.equal((await failed).status(), 503);
            await ui(page).and(page.locator('[data-state="read-error"]')).waitFor();
            assert.doesNotMatch(await page.content(), /Juniper Access|fixture-private-broken|synthetic-publication\.json/);
        } finally { await writeFile(server.snapshot, server.json); }
        const retry = page.locator('.sf-retry');
        await retry.focus();
        await retry.press('Enter');
        await waitStore(page, 'فروشگاه سپیدار');
        assert.equal(await page.locator('html').getAttribute('lang'), 'fa');
        assert.equal(await active(page).locator('h1').evaluate(el => document.activeElement === el), true);

        for (const reference of ['inactive-stage', 'unknown-stage']) {
            await open(page, reference);
            await ui(page).and(page.locator('[data-state="unavailable"]')).waitFor();
            assert.equal(await page.locator('.sf-card, .sf-brand').count(), 0);
            assert.equal(await ui(page).locator('h1').innerText(), 'فروشگاه در دسترس نیست');
        }
        assert.equal(await page.locator('.sf-retry').count(), 0);
        await page.goto(`${server.url}?store=${persian}&store=${english}&lang=fa`);
        await ui(page).and(page.locator('[data-state="unavailable"]')).waitFor();
        assert.equal(await page.locator('#store-reference').inputValue(), '');
        assert.deepEqual(requests.filter(([, url]) => new URL(url).pathname.endsWith('/publication'))
            .map(([, url]) => new URL(url).searchParams.get('store')),
        [persian, english, persian, english, persian, persian, 'inactive-stage', 'unknown-stage']);
        await capture(page, 'unavailable');
    });
}

async function benchmark(browser, server) {
    const data = JSON.parse(server.json);
    const items = data.publications[0].offers.items;
    for (let index = items.length; index < 24; index++) items.push({ ...items[index % 3], local_id: `fixture-private-${index}` });
    await writeFile(server.snapshot, JSON.stringify(data));
    try {
        await pageFixture(browser, server, 390, async page => {
            await page.goto(`${server.url}?store=${english}`);
            await waitStore(page, 'Juniper Access');
            const readings = await page.evaluate(async ({ persian, english }) => {
                const main = document.querySelector('#storefront');
                const form = document.querySelector('form');
                const input = document.getElementById('store-reference');
                const samples = [];
                for (let index = 0; index < 50; index++) {
                    const started = performance.now();
                    const settled = Promise.withResolvers();
                    const watch = new MutationObserver(() => {
                        if (!main.querySelector('[data-state="available"]')) return;
                        watch.disconnect();
                        const cards = main.querySelectorAll('.sf-card');
                        const bottom = cards[cards.length - 1].getBoundingClientRect().bottom;
                        settled.resolve({ ms: performance.now() - started, bottom, cards: cards.length });
                    });
                    watch.observe(main, { childList: true, subtree: true });
                    input.value = index % 2 === 0 ? persian : english;
                    form.requestSubmit();
                    const measured = await settled.promise;
                    if (index >= 8 && index % 2 === 0) samples.push(measured);
                }
                return samples;
            }, { persian, english });
            assert.equal(readings.length, 21);
            assert.ok(readings.every(sample => sample.cards === 24 && sample.bottom > 0));
            const ordered = readings.map(sample => sample.ms).sort((a, b) => a - b);
            console.log(`EXP-036 21 warmed local HTTP reads + 24-card render/layout at 390px: ${ordered[10].toFixed(2)} ms median / ${ordered[19].toFixed(2)} ms p95.`);
        });
    } finally { await writeFile(server.snapshot, server.json); }
}

async function main() {
    const json = await readFile(publication, 'utf8');
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN || undefined });
    const servers = [];
    try {
        const primary = await fixture('/', json);
        servers.push(primary);
        const nested = await fixture('/staging/storefront/', json);
        servers.push(nested);
        await direct(browser, primary, 320, 'fa');
        await direct(browser, primary, 1440, 'en');
        await direct(browser, nested, 390, 'en');
        await direct(browser, nested, 1024, 'fa');
        await journey(browser, nested);
        if (process.env.EXP036_BENCHMARK) await benchmark(browser, nested);
        const files = await Promise.all(['css/storefront.css', ...['standalone-preview.js', 'storefront-read-controller.js',
            'storefront-view.js', 'public-store-contract.js'].map(file => `v1.3.5/storefront/${file}`)]
            .map(file => readFile(join(root, 'app/assets', file))));
        const bytes = files.reduce((total, file) => total + gzipSync(file, { level: 9 }).length, 0);
        assert.ok(bytes < 8192, `Local storefront 8 KiB gzip budget, got ${bytes} bytes`);
        console.log(`EXP-036 Chromium ${browser.version()}: four real HTTP layouts, six cold static GETs + one read, ${bytes} gzip asset bytes, exact IRR, retry, and stale cancellation passed.`);
    } finally {
        await browser.close();
        await Promise.all(servers.map(server => server.dispose()));
    }
}

main().catch(error => { console.error(error); process.exitCode = 1; });
