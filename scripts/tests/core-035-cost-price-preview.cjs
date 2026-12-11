'use strict';

const assert = require('node:assert/strict');
const { readFileSync, mkdirSync } = require('node:fs');
const { join } = require('node:path');
const { chromium } = require('playwright');

// Serve both revisions with the admitted CORE-018 product route fixture.
const candidate = process.env.CORE035_ORIGIN || 'http://127.0.0.1:43535';
const baseline = process.env.CORE035_BASE_ORIGIN || 'http://127.0.0.1:43536';
const oracle = JSON.parse(readFileSync(process.env.CORE035_ORACLE, 'utf8'));
const screenshots = process.env.CORE035_SCREENSHOTS;
const scenarios = [
    { name: 'desktop-rtl-dark', width: 1280, height: 980, dir: 'rtl', theme: 'dark' },
    { name: 'mobile-rtl-light', width: 390, height: 844, dir: 'rtl', theme: 'light' },
    { name: 'desktop-ltr-light', width: 1280, height: 980, dir: 'ltr', theme: 'light' },
    { name: 'mobile-ltr-dark', width: 360, height: 800, dir: 'ltr', theme: 'dark' },
];
const section = page => page.locator('[data-cost-price-preview]');
const field = (page, name) => section(page).locator(`[data-cost-field="${name}"]`);
const result = (page, name) => section(page).locator(`[data-cost-result="${name}"]`);
const decimal = text => text.replace(/[۰-۹٠-٩]/g, digit => String('۰۱۲۳۴۵۶۷۸۹'.includes(digit)
    ? '۰۱۲۳۴۵۶۷۸۹'.indexOf(digit) : '٠١٢٣٤٥٦٧٨٩'.indexOf(digit))).replace(/٬/g, '');

async function session(browser, origin, mode, javaScriptEnabled = true) {
    const context = await browser.newContext({
        javaScriptEnabled, viewport: { width: mode.width, height: mode.height }, reducedMotion: 'reduce', serviceWorkers: 'block',
    });
    const trace = [];
    await context.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin || route.request().method() !== 'GET') return route.abort();
        return route.continue();
    });
    if (javaScriptEnabled) {
        await context.addInitScript(theme => localStorage.setItem('faoxima_theme', theme), mode.theme);
    }
    const page = await context.newPage();
    page.setDefaultTimeout(7500);
    page.on('request', request => trace.push([request.method(), request.url()]));
    return { context, page, trace };
}

async function adminPage(page, origin, mode) {
    assert.equal((await page.goto(origin + '/fixture-session', { waitUntil: 'networkidle' })).status(), 200);
    await page.waitForFunction(theme => document.documentElement.dataset.theme === theme, mode.theme);
    await page.evaluate(dir => { document.documentElement.dir = dir; }, mode.dir);
}

function checkRational([label, inputs, output]) {
    if (typeof output === 'string') return;
    const [cost, overhead, mode, rate, step] = inputs;
    const total = BigInt(decimal(cost)) + BigInt(decimal(overhead));
    const bp = BigInt(decimal(rate));
    const increment = BigInt(decimal(step));
    const price = BigInt(output.price_toman);
    const difference = price - total;
    const numerator = total * (mode === 'markup' ? 10000n + bp : 10000n);
    const denominator = mode === 'markup' ? 10000n : 10000n - bp;
    assert.equal(output.total_toman, String(total), label);
    assert.equal(output.difference_toman, String(difference), label);
    assert.equal(price % increment, 0n, label);
    assert.ok(price * denominator >= numerator && (price - increment) * denominator < numerator, label);
    if (price > 0n) {
        assert.deepEqual(output.achieved_margin, { numerator: String(difference), denominator: String(price) });
        const shown = BigInt(output.achieved_margin_bp);
        assert.ok((2n * shown - 1n) * price <= 20000n * difference && (2n * shown + 1n) * price > 20000n * difference);
    } else {
        assert.equal(output.achieved_margin, null, label);
    }
}

async function enterScenario(page, entries) {
    const [cost, overhead, mode, rate, increment] = entries;
    await field(page, 'cost').fill(cost);
    await field(page, 'overhead').fill(overhead);
    await field(page, 'mode').selectOption(mode);
    await field(page, 'rate').fill(rate);
    await field(page, 'increment').fill(increment);
}

async function checkResult(page, label, want) {
    const summary = section(page).locator('[data-cost-summary]');
    const error = section(page).getByRole('alert');
    if (typeof want === 'string') {
        assert.equal(await summary.isVisible(), false, label);
        assert.ok((await error.innerText()).length > 0, label);
        if (want !== 'overflow') {
            assert.equal(await field(page, want).getAttribute('aria-invalid'), 'true', label);
            assert.equal(await field(page, want).evaluate(el => el === document.activeElement), true, label);
        }
        return;
    }
    assert.equal(await summary.isVisible(), true, label);
    for (const key of ['total_toman', 'price_toman', 'difference_toman']) {
        assert.equal(decimal(await result(page, key).innerText()), want[key], label);
    }
    const marginText = await result(page, 'achieved_margin_bp').innerText();
    if (want.achieved_margin_bp === null) {
        assert.equal(marginText, 'تعریف‌نشده', label);
    } else {
        const [whole, fraction = ''] = decimal(marginText).replace('٪', '').split('٫');
        assert.equal(String(BigInt(whole) * 100n + BigInt(fraction.padEnd(2, '0'))), want.achieved_margin_bp, label);
    }
    assert.equal(await error.innerText(), '', label);
    assert.match(await section(page).getByRole('status').innerText(), /قیمت پیشنهادی/, label);
}

async function forms(page) {
    return page.evaluate(() => Array.from(document.forms, form => ({
        id: form.id, method: form.method, action: form.getAttribute('action'),
        data: [...new FormData(form)].map(([key, value]) => [key, key === '_csrf' ? '<token>' : value]),
    })));
}

async function existingPriceActions(page, origin) {
    const snapshot = await forms(page);
    const selectors = {
        create: '#modal-add-product form',
        clone: '#modal-clone-product form',
    };
    const catalog = await page.locator('#productsTable tr[data-detail-row]').evaluateAll(rows => rows.map(row => [
        row.querySelector('.product-id').textContent, row.querySelector('.product-prices-cell').textContent.trim(),
        row.querySelector('a[href^="productedit.php"]').getAttribute('href'),
    ]));

    const serialized = (form, values) => form.evaluate((node, entries) => {
        for (const [name, value] of entries) {
            const input = node.elements.namedItem(name);
            input.value = value;
            input.dispatchEvent(new Event('input', { bubbles: true }));
        }
        const event = new Event('submit', { bubbles: true, cancelable: true });
        node.dispatchEvent(event);
        return [node.method, node.getAttribute('action'), event.defaultPrevented,
            [...new FormData(node)].map(([name, value]) => [name, name === '_csrf' ? '<token>' : value])];
    }, values);
    await page.locator('button[onclick="openModal(\'modal-add-product\')"]').click();
    const create = await serialized(page.locator(selectors.create), [
        ['nameproduct', 'Fixture plan'], ['volume_product', '20'], ['time_product', '30'],
        ['price_product', '12345'], ['role_price[n]', '9876'],
    ]);
    assert.deepEqual(create.slice(0, 3), ['post', 'product.php', false]);
    assert.equal(new Map(create[3]).get('price_product'), '12345');
    assert.equal(new Map(create[3]).get('role_price[n]'), '9876');
    await page.locator('#modal-add-product .modal-close').click();
    await page.locator('#productsTable button[aria-label="ساخت کپی محصول"]').first().click();
    const clone = await serialized(page.locator(selectors.clone), []);
    assert.deepEqual(clone.slice(0, 3), ['post', 'product.php', false]);
    assert.equal(new Map(clone[3]).get('price_product'), '5000');
    await page.locator('#modal-clone-product .modal-close').click();

    // Observe the legacy bulk client against synthetic responses. The apply request never reaches a database.
    const bulk = [];
    await page.route(origin + '/panel/bulk_price.php*', route => {
        const request = route.request();
        const params = request.method() === 'GET' ? new URL(request.url()).searchParams : new URLSearchParams(request.postData());
        for (const key of ['_csrf', '_', 'request_id']) if (params.has(key)) params.set(key, '<token>');
        bulk.push([request.method(), Object.fromEntries(params)]);
        if (params.get('action') === 'options') return route.fulfill({ json: { ok: true, categories: [], panels: [] } });
        if (params.get('action') === 'list') return route.fulfill({
            json: { ok: true, total: 1, page: 1, pages: 1, items: [{ id: 1, name: 'Fixture plan', price: 5000 }] },
        });
        return route.fulfill({ status: 422, json: { ok: false, message: 'Fixture applied no write' } });
    });
    await page.locator('.product-tools > summary').click();
    await page.locator('[data-bp-open="modal-bulk-price"]').click();
    await page.locator('.bp-op--increase').click();
    await page.locator('.bp-check').check();
    await page.locator('#bp-amount').fill('240');
    await page.locator('.bp-submit').click();
    await page.getByText('Fixture applied no write').waitFor();
    assert.deepEqual(bulk.find(([method]) => method === 'POST')?.[1], {
        action: 'apply', _csrf: '<token>', operation: 'increase', amount: '240', request_id: '<token>', items: '[{"id":1,"price":"5000"}]',
    });
    bulk.sort((a, b) => a[1].action.localeCompare(b[1].action));
    return { snapshot, catalog, create, clone, bulk };
}

async function checkLayout(control, direction) {
    const result = await control.evaluate(root => {
        function luminance(raw) {
            return raw.match(/[\d.]+/g).slice(0, 3).map((value, i) => {
                const channel = Number(value) / 255;
                return (channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4) * [0.2126, 0.7152, 0.0722][i];
            }).reduce((sum, channel) => sum + channel, 0);
        }
        const label = root.querySelector('.cost-price-preview__summary dt');
        const foreground = luminance(getComputedStyle(label).color);
        const background = luminance(getComputedStyle(label.parentElement).backgroundColor);
        const box = root.getBoundingClientRect();
        return {
            fits: root.scrollWidth <= root.clientWidth && box.left >= 0 && box.right <= innerWidth,
            direction: getComputedStyle(root).direction,
            contrast: (Math.max(foreground, background) + 0.05) / (Math.min(foreground, background) + 0.05),
            inputs: [...root.querySelectorAll('input, select, button')].map(el => [
                el.getBoundingClientRect().height, el.matches('button') ? Boolean(el.textContent.trim()) : el.labels?.length === 1,
            ]),
        };
    });
    assert.ok(result.fits);
    assert.equal(result.direction, direction);
    assert.ok(result.contrast >= 4.5, 'Result label contrast meets AA');
    assert.ok(result.inputs.every(([height, labelled]) => height >= 44 && labelled), JSON.stringify(result.inputs));
    return result.contrast;
}

async function journey(browser, mode, allVectors) {
    const { context, page, trace } = await session(browser, candidate, mode);
    try {
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        const guest = await context.request.get(candidate + '/panel/product.php', { maxRedirects: 0 });
        assert.equal(guest.status(), 303);
        await page.goto(candidate + '/fixture-session?role=staff');
        assert.equal(await section(page).count(), 0);
        assert.equal(await page.locator('script[src*="cost-price-preview"]').count(), 0);
        assert.equal(await page.locator('#productsTable tbody .product-id').count(), 5);
        await adminPage(page, candidate, mode);
        const beforeForms = await forms(page);
        const beforeStorage = await page.evaluate(() => [Object.entries(sessionStorage), Object.entries(localStorage)]);
        const requestStart = trace.length;
        await section(page).locator('summary').press('Enter');
        await page.keyboard.press('Tab');
        assert.equal(await field(page, 'cost').evaluate(el => el === document.activeElement), true);
        assert.equal(await field(page, 'cost').evaluate(el => getComputedStyle(el).outlineStyle), 'solid');
        await field(page, 'cost').press('Enter');
        await checkResult(page, 'missing initial value', 'cost');
        const cases = allVectors ? oracle : [oracle[0], oracle[1], oracle[5], oracle[11]];
        for (const [label, entries, want] of cases) {
            await enterScenario(page, entries);
            assert.equal(await section(page).locator('[data-cost-summary]').isVisible(), false, label);
            await field(page, 'increment').press('Enter');
            await checkResult(page, label, want);
            if (label === 'maximum') await checkLayout(section(page), mode.dir);
        }
        await enterScenario(page, oracle[0][1]);
        await section(page).getByRole('button', { name: 'محاسبهٔ پیش‌نمایش' }).click();
        await checkResult(page, oracle[0][0], oracle[0][2]);
        const contrast = await checkLayout(section(page), mode.dir);
        if (screenshots) {
            mkdirSync(screenshots, { recursive: true });
            await page.evaluate(() => document.fonts.ready);
            await section(page).evaluate(el => el.scrollIntoView({ block: 'start' }));
            await page.screenshot({ path: join(screenshots, mode.name + '.png'), animations: 'disabled' });
        }
        const timings = await section(page).evaluate(root => {
            const button = root.querySelector('[data-cost-confirm]');
            const summary = root.querySelector('[data-cost-summary]');
            const samples = [];
            for (let i = 0; i < 80; i++) {
                const start = performance.now();
                button.click();
                summary.getBoundingClientRect();
                if (i >= 10) samples.push(performance.now() - start);
            }
            return samples.sort((a, b) => a - b);
        });
        assert.ok(timings[66] <= 25, 'Preview remains responsive on warm runs');
        assert.deepEqual(await forms(page), beforeForms, 'No legacy fields or prices changed');
        assert.deepEqual(await page.evaluate(() => [Object.entries(sessionStorage), Object.entries(localStorage)]), beforeStorage);
        assert.deepEqual(trace.slice(requestStart), [], 'No GET, POST or other browser request during scenarios');
        assert.deepEqual(errors, [], 'No errors on the product route');
        console.log(`${mode.name}: ${cases.length} vectors, contrast ${contrast.toFixed(2)}, preview median ${timings[35].toFixed(2)} ms / p95 ${timings[66].toFixed(2)} ms`);
        await page.reload({ waitUntil: 'networkidle' });
        assert.equal(await field(page, 'cost').inputValue(), '');
        assert.equal(await section(page).locator('[data-cost-summary]').isVisible(), false);
        if (allVectors) return await existingPriceActions(page, candidate);
    } finally {
        await context.close();
    }
}

(async () => {
    oracle.forEach(checkRational);
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN });
    try {
        let candidateTrace;
        for (const [i, mode] of scenarios.entries()) {
            const tested = await journey(browser, mode, i === 0);
            if (i === 0) candidateTrace = tested;
        }
        const { context, page } = await session(browser, baseline, scenarios[0]);
        try {
            await adminPage(page, baseline, scenarios[0]);
            assert.equal(await section(page).count(), 0);
            assert.deepEqual(candidateTrace, await existingPriceActions(page, baseline), 'Pinned baseline form, catalog and bulk network traces');
        } finally {
            await context.close();
        }
        const fallback = await session(browser, candidate, scenarios[1], false);
        try {
            await fallback.page.goto(candidate + '/fixture-session');
            await section(fallback.page).locator('summary').click();
            assert.ok(await section(fallback.page).locator('[data-cost-unavailable]').isVisible());
            assert.ok(await section(fallback.page).locator('[data-cost-confirm]').isDisabled());
        } finally {
            await fallback.context.close();
        }
        console.log('CORE-035 product routes, fallback and pinned legacy traces passed.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
