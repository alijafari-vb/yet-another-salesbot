const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require('playwright');

const baseline = process.env.CORE022_BASE === '1';
const origin = 'http://127.0.0.1:' + (baseline ? 38222 : 38221);
const screenshots = process.env.CORE022_SCREENSHOTS;
const defaultIds = [6, 5, 4, 3, 2, 1];
const modes = [
    { name: 'desktop-rtl-dark', width: 1280, height: 960, dir: 'rtl', theme: 'dark' },
    { name: 'mobile-rtl-light', width: 390, height: 844, dir: 'rtl', theme: 'light' },
    { name: 'desktop-ltr-light', width: 1280, height: 960, dir: 'ltr', theme: 'light' },
    { name: 'mobile-ltr-dark', width: 390, height: 844, dir: 'ltr', theme: 'dark' },
];

async function localContext(browser, options, onRequest = () => {}) {
    const context = await browser.newContext(options);
    await context.route('**/*', route => {
        const request = route.request();
        if (request.method() !== 'GET' || !request.url().startsWith(origin + '/')) return route.abort();
        onRequest(request.url());
        return route.continue();
    });
    return context;
}

function visibleShelfIds(page) {
    return page.locator('.shelf-card:visible .shelf-card__manage').evaluateAll(links =>
        links.map(a => Number(new URL(a.href).searchParams.get('shelf'))));
}

async function journey(browser, mode) {
    const requests = [];
    const context = await localContext(browser, { viewport: { width: mode.width, height: mode.height } }, url => requests.push(url));
    try {
        const anon = await context.request.get(origin + '/panel/stock.php', { maxRedirects: 0 });
        assert.equal(anon.status(), 303);
        for (const role of ['support', 'seller']) {
            const forbidden = await context.request.get(origin + '/fixture-session?role=' + role);
            assert.equal(forbidden.status(), 403);
        }
        await context.addInitScript(theme => localStorage.setItem('faoxima_theme', theme), mode.theme);
        const page = await context.newPage();
        await page.goto(origin + '/fixture-session');
        await page.waitForFunction(theme => document.documentElement.dataset.theme === theme, mode.theme);
        if (mode.dir === 'ltr') await page.evaluate(() => { document.documentElement.dir = 'ltr'; });
        assert.deepEqual(await visibleShelfIds(page), defaultIds);
        const region = page.getByRole('region', { name: 'یافتن انبار' });
        if (!baseline) {
            assert.equal(await region.evaluate(el => el.scrollWidth <= el.clientWidth), true);
            assert.match(await page.locator('#shelf-result-count').innerText(), /۶ از ۶/);
        }
        await page.evaluate(() => document.fonts.ready);
        if (screenshots) {
            await page.screenshot({ path: path.join(screenshots, `${baseline ? 'base' : 'head'}-${mode.name}.png`), animations: 'disabled' });
        }

        if (!baseline) {
            // The shared header schedules its one startup ad request after page load.
            await page.waitForFunction(() => !document.getElementById('fxAdModalHost') || window.__fxAdModalState === 'none');
            const startedWith = requests.length;
            const search = page.getByRole('searchbox', { name: 'جست‌وجو', exact: true });
            const status = page.locator('#shelf-status');
            const stock = page.locator('#shelf-stock');
            const sort = page.locator('#shelf-order');
            await search.focus();
            await search.press('Tab');
            assert.equal(await status.evaluate(el => el === document.activeElement), true);
            await search.fill('استاندارد پنل');
            assert.deepEqual(await visibleShelfIds(page), [2]);
            await search.fill('northern');
            assert.deepEqual(await visibleShelfIds(page), [1]);
            await search.fill('WEST node');
            assert.deepEqual(await visibleShelfIds(page), [3, 1]);
            await search.fill('غرب كره');
            assert.deepEqual(await visibleShelfIds(page), []);
            assert.equal(await page.locator('#shelf-no-results').isVisible(), true);
            await search.fill('ويژه');
            assert.deepEqual(await visibleShelfIds(page), [4]);
            await status.selectOption('active');
            assert.deepEqual(await visibleShelfIds(page), []);
            await page.locator('#shelf-reset').focus();
            await page.locator('#shelf-reset').press('Enter');
            assert.equal(await search.evaluate(el => el === document.activeElement), true);
            assert.deepEqual(await visibleShelfIds(page), defaultIds);
            await stock.selectOption('zero');
            assert.deepEqual(await visibleShelfIds(page), [6, 3]);
            await stock.selectOption('unknown');
            assert.deepEqual(await visibleShelfIds(page), [5, 1]);
            await stock.selectOption('positive');
            assert.deepEqual(await visibleShelfIds(page), [4, 2]);
            await status.selectOption('inactive');
            assert.deepEqual(await visibleShelfIds(page), [4]);
            await page.locator('#shelf-reset').click();
            await sort.selectOption('stock');
            assert.deepEqual(await visibleShelfIds(page), [4, 2, 6, 3, 5, 1]);
            await sort.selectOption('default');
            assert.deepEqual(await visibleShelfIds(page), defaultIds);
            assert.deepEqual(requests.slice(startedWith), [], 'Directory filtering, search and sorting issue zero requests');
        }

        const manage = page.locator('.shelf-card__manage[href="stock.php?shelf=2"]');
        await manage.focus();
        await manage.press('Enter');
        await page.locator('.stock-configs-list').waitFor();
        assert.equal(new URL(page.url()).searchParams.get('shelf'), '2');
        assert.equal(await page.locator('input[name="_action"][value="delete_config_hard"]').count(), 3);
        assert.equal(await page.locator('#add-configs-form input[name="_action"]').inputValue(), 'add_configs');
        assert.equal(await page.locator('#shelf-discovery-controls').count(), 0);

        await page.goto(origin + '/panel/stock.php?fixture=empty');
        assert.equal(await page.getByText('هنوز انباری ثبت نشده است.').isVisible(), true);
        await page.goto(origin + '/panel/stock.php?fixture=schema-missing');
        assert.equal(await page.getByText(/جدول‌های انبار هنوز ساخته نشده‌اند/).isVisible(), true);
        if (!baseline) {
            await page.goto(origin + '/panel/stock.php?fixture=counts-unavailable');
            await page.locator('#shelf-stock').selectOption('unknown');
            assert.deepEqual(await visibleShelfIds(page), defaultIds);
            await page.locator('#shelf-stock').selectOption('zero');
            assert.deepEqual(await visibleShelfIds(page), []);
        }
        console.log(`${baseline ? 'base' : 'head'} ${mode.name} passed`);
    } finally {
        await context.close();
    }
}

async function noScript(browser) {
    const context = await localContext(browser, { javaScriptEnabled: false });
    try {
        const page = await context.newPage();
        await page.goto(origin + '/fixture-session');
        assert.deepEqual(await visibleShelfIds(page), defaultIds);
        assert.equal(await page.locator('#shelf-discovery-controls').isVisible(), false);
        assert.equal(await page.locator('form input[name="_action"][value="delete_shelf"]').count(), 6);
        await page.locator('.shelf-card__manage[href="stock.php?shelf=2"]').click();
        assert.equal(new URL(page.url()).searchParams.get('shelf'), '2');
    } finally {
        await context.close();
    }
}

async function benchmark(browser) {
    const context = await localContext(browser, { viewport: { width: 1280, height: 960 } });
    try {
        const page = await context.newPage();
        await page.goto(origin + '/fixture-session');
        await page.goto(origin + '/panel/stock.php?fixture=large');
        assert.equal(await page.locator('.shelf-card').count(), 500);
        const times = await page.evaluate(() => {
            const search = document.getElementById('shelf-search');
            const sort = document.getElementById('shelf-order');
            const grid = document.getElementById('shelf-grid');
            const measure = (field, event, values) => Array.from({ length: 31 }, (_, i) => {
                const start = performance.now();
                field.value = values[i % 2];
                field.dispatchEvent(new Event(event));
                void grid.offsetHeight; // Include the synchronous layout of the new result.
                return performance.now() - start;
            }).sort((a, b) => a - b)[15];
            return { searchMs: measure(search, 'input', ['bulk sample 49', '']),
                sortMs: measure(sort, 'change', ['stock', 'default']) };
        });
        console.log(JSON.stringify(times));
    } finally {
        await context.close();
    }
}

(async () => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN });
    try {
        if (process.argv.includes('--benchmark')) {
            await benchmark(browser);
        } else {
            for (const mode of modes) await journey(browser, mode);
            await noScript(browser);
            console.log('No-script directory and management navigation passed');
        }
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
