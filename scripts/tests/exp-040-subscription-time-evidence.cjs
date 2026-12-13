'use strict';

const assert = require('node:assert/strict');
const { createHash } = require('node:crypto');
const { mkdir, readFile } = require('node:fs/promises');
const { join } = require('node:path');

const username = 'fixture-time-user';
const selected = 'fixture-order+time';
const otherOrder = 'fixture-order#later';
const noEvidence = 'نامشخص';
const reported = 'وضعیت اتصال گزارش‌شده';
const historical = 'زمان اتصال ثبت‌شده';
const unavailable = 'شواهد اتصال';
const knownExpiry = unix_seconds => ({ state: 'known', unix_seconds });
const unknownExpiry = { state: 'unknown', unix_seconds: null };
const unboundedExpiry = { state: 'unbounded', unix_seconds: null };
const knownOnline = value => ({ state: 'known', value });
const timestamp = value => ({ state: 'timestamp', value });
const unknownOnline = { state: 'unknown', value: null };
const time = (expiry, online) => ({ expiry, online });
const knownExample = time(knownExpiry('1797193800'), timestamp('2026-12-13T21:15:30Z'));
const knownValues = ['۱۴۰۵/۰۹/۲۳', historical, '۱۴۰۵/۰۹/۲۳ ۰۰:۴۵:۳۰'];
const unknownValues = [noEvidence, unavailable, noEvidence];
const traffic = { usage: { state: 'known', bytes: '250' }, quota: { state: 'known', bytes: '1000' }, remaining: { state: 'known', bytes: '750' } };
const fixtureGrant = '42.2000000000.0123456789abcdef0123456789abcdef';
const bod = page => page.locator('#service-body');
const header = page => bod(page).getByRole('heading', { level: 1 });
const refresh = page => bod(page).locator('[data-action="update_info"]');
const expectedRead = (orderId, fresh = false, user = username) => ({ method: 'GET', query: {
    actions: 'service', username: user, order_id: orderId, ...(fresh ? { fresh: '1' } : {}),
} });
const result = (order, changes = {}) => ({
    username, order_id: order, display_username: order, product_name: 'اشتراک آزمایشی', is_stock: false, panel_type: 'rebecca',
    status: 'active', disabled_actions: ['renew', 'extra_volume', 'extra_time', 'transfer', 'toggle_status', 'report_problem', 'change_location', 'changelink', 'refund'],
    // These are intentionally plausible yet different from the new evidence.
    expiration_time: 'نامحدود', online_at: 'متصل نشده', last_subscription_update: '۱۴۰۵/۰۹/۱۴ ۰۹:۱۰:۱۱',
    traffic_evidence_v1: traffic, service_output: [{ type: 'file', value: 'data:text/plain,synthetic', filename: 'fixture.conf', file_index: 2 }],
    ...changes,
});

async function openFixture(browser, origin, { width = 390, direction = 'rtl', theme = 'dark', profile = false } = {}) {
    const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: 'reduce' });
    page.setDefaultTimeout(7500);
    const trace = [], errors = [], external = [], resources = [];
    await page.route('**/*', route => {
        const address = new URL(route.request().url());
        if (address.origin !== origin) { external.push(address.origin); return route.abort(); }
        resources.push(address.pathname);
        return route.continue();
    });
    page.on('pageerror', error => errors.push(error.message));
    await page.addInitScript(({ direction, profile }) => {
        document.addEventListener('DOMContentLoaded', () => { document.documentElement.dir = direction; });
        if (!profile) return;
        let responseAt;
        window.timeEvidenceTimings = [];
        const send = window.fetch;
        window.fetch = async (...args) => {
            const response = await send(...args);
            if (new URL(response.url).searchParams.get('actions') === 'service') responseAt = performance.now();
            return response;
        };
        new MutationObserver(() => {
            const detail = document.querySelector('#service-body .sd-details');
            if (responseAt === undefined || !detail) return;
            detail.getBoundingClientRect();
            window.timeEvidenceTimings.push(performance.now() - responseAt);
            responseAt = undefined;
        }).observe(document, { childList: true, subtree: true });
    }, { direction, profile });
    async function respond(handler) {
        await page.route('**/api/miniapp.php?*', async route => {
            const request = route.request();
            const query = Object.fromEntries(new URL(request.url()).searchParams);
            const entry = { method: request.method(), query };
            trace.push(entry);
            const reply = await handler(entry);
            await route.fulfill(reply);
        });
    }
    const path = (order, user) => `#/services/${encodeURIComponent(user)}/${encodeURIComponent(order)}`;
    return { page, trace, respond, errors, external, resources,
        async open(order, user = username) {
            await page.goto(`${origin}/?experience-package=time-evidence${path(order, user)}`);
            await page.evaluate(async mode => {
                const style = await import('/v1.3.5/theme.js?v=0.0.52');
                style.applyMode(mode);
            }, theme);
        },
        async navigate(order, user = username) {
            await page.evaluate(hash => { location.hash = hash; }, path(order, user));
        },
    };
}

const jsonReply = obj => ({ json: { status: true, obj } });
const metricRow = (page, label) => page.locator('.sd-details .kv').filter({ has: page.getByText(label, { exact: true }) });
async function verifyTime(page, [expiry, label, online]) {
    assert.equal(await metricRow(page, 'تاریخ انقضا').locator('.kv-value').innerText(), expiry);
    if (label === null) {
        assert.equal(await page.locator('.sd-details .kv').filter({ hasText: /آخرین آنلاین|شواهد اتصال|زمان اتصال ثبت‌شده|وضعیت اتصال گزارش‌شده/ }).count(), 0);
    } else {
        assert.equal(await metricRow(page, label).locator('.kv-value').innerText(), online);
    }
}

async function capture(page, name) {
    const output = process.env.EXP040_SCREENSHOTS;
    if (!output) return;
    await mkdir(output, { recursive: true });
    await page.evaluate(() => document.fonts.ready);
    await page.screenshot({ path: join(output, name + '.png'), animations: 'disabled', fullPage: true });
}

async function contractVectors(browser, origin) {
    const cases = [
        ['missing', undefined, unknownValues], ['null', null, unknownValues], ['array', [knownExample.expiry, knownExample.online], unknownValues],
        ['extra-key', { ...knownExample, version: 1 }, unknownValues], ['omitted-expiry', { online: knownExample.online }, unknownValues],
        ['omitted-online', { expiry: knownExample.expiry }, unknownValues],
        ['unknown', time(unknownExpiry, unknownOnline), unknownValues],
        ['finite-history', knownExample, knownValues, ['2026-12-13T20:30:00.000Z', '2026-12-13T21:15:30.000Z']],
        ['minimum', time(knownExpiry('1'), unknownOnline), ['۱۳۴۸/۱۰/۱۱', unavailable, noEvidence], ['1970-01-01T00:00:01.000Z']],
        ['maximum', time(knownExpiry('253402300799'), unknownOnline), ['۹۳۷۸/۱۰/۱۱', unavailable, noEvidence], ['9999-12-31T23:59:59.000Z']],
        ['unbounded-online', time(unboundedExpiry, knownOnline('online')), ['نامحدود', reported, 'آنلاین · زمان مشاهده نامشخص']],
        ['unbounded-offline', time(unboundedExpiry, knownOnline('offline')), ['نامحدود', reported, 'آفلاین · زمان مشاهده نامشخص']],
        ['unbounded-contradiction', time({ state: 'unbounded', unix_seconds: '1' }, unknownOnline), unknownValues],
        ['unknown-contradiction', time({ state: 'unknown', unix_seconds: '1' }, { state: 'unknown', value: 'offline' }), unknownValues],
        ['wrong-expiry-key', time({ state: 'known', seconds: '1' }, unknownOnline), unknownValues],
        ['nested-expiry-extra', time({ ...knownExample.expiry, ts: '1' }, unknownOnline), unknownValues],
        ['nested-online-extra', time(unknownExpiry, { ...knownOnline('online'), at: null }), unknownValues],
        ['unsupported-source-state', time(unknownExpiry, knownOnline('never')), unknownValues],
        ['partial-expiry', time(knownExample.expiry, knownOnline(false)), [knownValues[0], unavailable, noEvidence], ['2026-12-13T20:30:00.000Z']],
        ['partial-online', time(knownExpiry(1), knownExample.online), [noEvidence, historical, knownValues[2]], ['2026-12-13T21:15:30.000Z']],
        ['leap-day', time(unknownExpiry, timestamp('2024-02-29T20:30:00Z')), [noEvidence, historical, '۱۴۰۲/۱۲/۱۱ ۰۰:۰۰:۰۰'], ['2024-02-29T20:30:00.000Z']],
        ['deferred', time(unknownExpiry, unknownOnline), unknownValues],
        ...['0', '-1', '+1', '01', ' 1', '1\n', '1.0', '1e3', '۱', '253402300800'].map((value, i) =>
            [`invalid-expiry-${i}`, time(knownExpiry(value), unknownOnline), unknownValues]),
        ...['2026-02-29T00:00:00Z', '2024-04-31T05:10:00Z', '2026-03-01T24:00:00Z', '2026-03-01T00:00:60Z',
            '2026-13-01T00:00:00Z', '2026-03-01T00:00:00z', '2026-03-01T00:00:00+00:00', '2026-03-01T00:00:00.000Z',
            ' 2026-03-01T00:00:00Z', '2026-03-01T00:00:00Z\n', '2026-03-01', 1234].map((value, i) =>
            [`invalid-online-${i}`, time(unknownExpiry, timestamp(value)), unknownValues]),
    ];
    const fixture = await openFixture(browser, origin);
    const { page, trace, errors, external } = fixture;
    const valuesById = new Map(cases.map(([id, value]) => [id, value]));
    await fixture.respond(({ query }) => jsonReply(result(query.order_id, {
        subscription_time_evidence_v1: valuesById.get(query.order_id),
        ...(query.order_id === 'deferred' ? { status: 'on_hold', expiration_time: 'پس از اولین اتصال' } : {}),
    })));
    try {
        for (const [index, [id, , values, machineDates = []]] of cases.entries()) {
            if (!index) await fixture.open(id); else await fixture.navigate(id);
            await header(page).getByText(id, { exact: true }).waitFor();
            await verifyTime(page, values);
            assert.deepEqual(await page.locator('.sd-details time').evaluateAll(nodes => nodes.map(node => node.getAttribute('datetime'))), machineDates, id);
            assert.equal(await bod(page).getByRole('progressbar').getAttribute('aria-valuenow'), '25.0', id);
            if (id === 'missing' || id === 'unbounded-offline') await capture(page, `exp040-${id}-390-rtl-dark`);
        }
        assert.deepEqual(trace, cases.map(([id]) => expectedRead(id)));
        assert.deepEqual(errors, []);
        assert.deepEqual(external, []);
        console.log(`EXP-040 ${cases.length} Rebecca time vectors passed; each entered the actual detail route with one GET.`);
    } finally { await page.close(); }
}

async function layouts(browser, origin) {
    for (const [width, direction, theme] of [[320, 'rtl', 'dark'], [390, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1280, 'rtl', 'light']]) {
        const fixture = await openFixture(browser, origin, { width, direction, theme });
        const { page, trace, errors, external } = fixture;
        await fixture.respond(({ query }) => query.actions === 'config_dl_token' ? jsonReply({ dl_token: fixtureGrant }) : jsonReply(result(query.order_id, {
            subscription_time_evidence_v1: query.fresh ? time(unboundedExpiry, knownOnline('offline')) : knownExample,
        })));
        try {
            await fixture.open(selected);
            await header(page).getByText(selected).waitFor();
            await verifyTime(page, knownValues);
            assert.deepEqual(await page.locator('html').evaluate(el => [el.dir, el.dataset.theme]), [direction, theme]);
            const row = metricRow(page, historical);
            assert.ok(await row.evaluate(node => {
                const rect = node.getBoundingClientRect();
                return node.scrollWidth <= node.clientWidth && rect.left >= 0 && rect.right <= innerWidth && document.documentElement.scrollWidth <= innerWidth;
            }));
            await capture(page, `exp040-finite-${width}-${direction}-${theme}`);
            await refresh(page).press('Enter');
            await metricRow(page, reported).getByText(/آفلاین/).waitFor();
            await verifyTime(page, ['نامحدود', reported, 'آفلاین · زمان مشاهده نامشخص']);
            assert.ok(await refresh(page).evaluate(node => document.activeElement === node));
            assert.equal(await page.locator('#service-status').innerText(), 'جزئیات اشتراک دریافت شد.');
            assert.deepEqual(trace, [expectedRead(selected), expectedRead(selected, true)]);
            if (width === 390) {
                await page.evaluate(() => {
                    window.Telegram.WebApp.platform = 'android';
                    window.Telegram.WebApp.downloadFile = (file, callback) => { window.fixtureTimeDownload = file; callback(true); };
                });
                await page.locator('[data-file-download]').press('Enter');
                await page.waitForFunction(() => window.fixtureTimeDownload);
                const download = await page.evaluate(() => window.fixtureTimeDownload);
                const url = new URL(download.url);
                assert.equal(url.origin, origin);
                assert.equal(download.file_name, 'fixture.conf');
                assert.deepEqual(Object.fromEntries(url.searchParams), { actions: 'config_file', username, order_id: selected, i: '2',
                    download_type: 'file', dl_token: fixtureGrant });
                assert.deepEqual(trace.at(-1), { method: 'GET', query: { actions: 'config_dl_token' } });
            }
            assert.deepEqual(errors, []);
            assert.deepEqual(external, []);
        } finally { await page.close(); }
    }
}

async function legacyParity(browser, origin) {
    const fixture = await openFixture(browser, origin);
    const { page, trace, errors, external } = fixture;
    const legacy = { subscription_time_evidence_v1: knownExample, expiration_time: '۱۴۰۵/۰۹/۲۲', online_at: 'آفلاین' };
    await fixture.respond(({ query }) => jsonReply(result(query.order_id, { ...legacy, panel_type: query.order_id,
        is_stock: query.order_id === 'stock', disabled_actions: query.order_id === 'marzban' ? [] : ['update_info'],
    })));
    try {
        for (const [index, id] of ['marzban', 'Manualsale', 'stock'].entries()) {
            if (!index) await fixture.open(id); else await fixture.navigate(id);
            await header(page).getByText(id, { exact: true }).waitFor();
            await verifyTime(page, id === 'stock' ? ['۱۴۰۵/۰۹/۲۲', null] : ['۱۴۰۵/۰۹/۲۲', 'آخرین آنلاین', 'آفلاین']);
            assert.equal(await page.locator('.sd-details time').count(), 0);
            assert.equal(await refresh(page).count(), id === 'marzban' ? 1 : 0);
        }
        assert.deepEqual(trace, ['marzban', 'Manualsale', 'stock'].map(id => expectedRead(id)));
        assert.deepEqual(errors, []);
        assert.deepEqual(external, []);
    } finally { await page.close(); }
}

async function staleRead(browser, origin) {
    const fixture = await openFixture(browser, origin);
    const { page, trace, errors, external } = fixture;
    let release;
    const delayed = new Promise(resolve => { release = resolve; });
    await fixture.respond(async ({ query }) => {
        if (query.fresh) await delayed;
        return jsonReply(result(query.order_id, { subscription_time_evidence_v1: query.order_id === selected ? knownExample : time(unboundedExpiry, unknownOnline) }));
    });
    try {
        await fixture.open(selected);
        await header(page).getByText(selected).waitFor();
        const sent = page.waitForRequest(request => new URL(request.url()).searchParams.get('fresh') === '1');
        await refresh(page).press('Enter');
        await sent;
        assert.equal(await bod(page).getAttribute('aria-busy'), 'true');
        await fixture.navigate(otherOrder);
        await header(page).getByText(otherOrder).waitFor();
        const older = page.waitForResponse(response => new URL(response.url()).searchParams.get('fresh') === '1');
        release();
        await (await older).finished();
        await page.evaluate(() => new Promise(requestAnimationFrame));
        await verifyTime(page, ['نامحدود', unavailable, noEvidence]);
        assert.equal(await header(page).innerText(), otherOrder);
        assert.equal(await bod(page).getAttribute('aria-busy'), 'false');
        assert.deepEqual(trace, [expectedRead(selected), expectedRead(selected, true), expectedRead(otherOrder)]);
        assert.deepEqual(errors, []);
        assert.deepEqual(external, []);
    } finally { release(); await page.close(); }
}

async function capturedWires(path, captures) {
    const syscalls = await readFile(path, 'utf8');
    const bodies = Array.from(syscalls.matchAll(/\bsendto\(\d+, "((?:\\x[0-9a-f]{2})+)"/g), ([, hex]) =>
        Buffer.from(hex.replaceAll('\\x', ''), 'hex')).filter(bytes => bytes.toString('utf8').startsWith('{"status":'));
    const names = Object.keys(captures);
    assert.equal(bodies.length, names.length, 'Use the sendto trace from the same isolated CORE-039 --export run');
    return new Map(bodies.map((wire, index) => {
        const name = names[index];
        const legacy = JSON.parse(wire);
        if (legacy.obj && Object.hasOwn(legacy.obj, 'traffic_evidence_v1')) delete legacy.obj.traffic_evidence_v1;
        assert.deepEqual(legacy, JSON.parse(captures[name].legacy), name);
        return [name, wire];
    }));
}

async function replayCore039(browser, origin, file) {
    const captures = JSON.parse(await readFile(file, 'utf8'));
    const traceFile = process.env.EXP040_CORE039_TRACE;
    const captured = traceFile ? await capturedWires(traceFile, captures) : new Map();
    const cases = [
        ['finite', ['250 B', '1000 B', '750 B'], '25.0'],
        ['old-cache', [noEvidence, noEvidence, noEvidence]],
        ['nullable-quota', ['250 B', 'نامحدود', 'نامحدود']],
        ['saved-link', []],
    ];
    for (const [name, realTraffic, realPercent] of cases) {
        const record = captures[name];
        assert.equal(record.http, '200', name);
        assert.equal(typeof record.legacy, 'string', name);
        const legacy = Buffer.from(record.legacy, 'utf8');
        const variants = captured.has(name) ? [['export', legacy], ['wire', captured.get(name)]] : [['export', legacy]];
        for (const [variant, raw] of variants) {
            const payload = JSON.parse(raw).obj;
            assert.equal(payload.panel_type, 'rebecca', name);
            assert.equal(payload.order_id, 'ord-1', name);
            assert.equal(payload.username, 'alice', name);
            const isWire = variant === 'wire';
            assert.equal(Object.hasOwn(payload, 'traffic_evidence_v1'), isWire, name);
            assert.equal(Object.hasOwn(payload, 'subscription_time_evidence_v1'), false);
            assert.equal(payload.data_stale === true, name === 'saved-link');
            const fixture = await openFixture(browser, origin);
            const { page, trace, errors, external } = fixture;
            await fixture.respond(() => ({ status: Number(record.http), contentType: 'application/json; charset=utf-8', body: raw }));
            try {
                const received = page.waitForResponse(response => new URL(response.url()).searchParams.get('actions') === 'service');
                await fixture.open('ord-1', 'alice');
                assert.deepEqual(await (await received).body(), raw, name);
                await header(page).waitFor();
                await verifyTime(page, unknownValues);
                const meter = bod(page).getByRole('progressbar');
                if (isWire && realPercent) assert.equal(await meter.getAttribute('aria-valuenow'), realPercent);
                else assert.equal(await meter.count(), 0);
                if (name === 'saved-link') {
                    assert.equal(await page.locator('#action-grid').count(), 0);
                    assert.equal(await page.locator('#service-config-host [data-copy]').first().getAttribute('data-copy'), 'https://fixture.invalid/sub/saved');
                    assert.deepEqual(await bod(page).locator('.sd-traffic-metrics dd').allTextContents(), []);
                } else {
                    const expected = isWire ? realTraffic : [noEvidence, noEvidence, noEvidence];
                    assert.deepEqual(await bod(page).locator('.sd-traffic-metrics dd').allTextContents(), expected);
                }
                assert.deepEqual(trace, [expectedRead('ord-1', false, 'alice')]);
                assert.deepEqual(errors, []);
                assert.deepEqual(external, []);
                console.log(`EXP-040 CORE-039 ${name} ${variant}: ${raw.length} identical response bytes, SHA-256 ${createHash('sha256').update(raw).digest('hex')}.`);
            } finally { await page.close(); }
        }
    }
}

async function benchmark(browser, origin, baseline) {
    const fixture = await openFixture(browser, origin, { profile: true });
    const { page, trace, resources } = fixture;
    await fixture.respond(({ query }) => jsonReply(result(query.order_id, {
        subscription_time_evidence_v1: knownExample, expiration_time: '۱۴۰۵/۰۹/۲۳', online_at: '۱۴۰۵/۰۹/۲۳ ۰۰:۴۵:۳۰',
    })));
    try {
        await fixture.open(selected);
        await header(page).getByText(selected).waitFor();
        await page.evaluate(() => document.fonts.ready);
        const cold = resources.filter(path => /\.(css|js|woff2)$/.test(path)).length;
        for (let iteration = 0; iteration < 23; ++iteration) {
            await refresh(page).press('Enter');
            await page.waitForFunction(count => window.timeEvidenceTimings.length === count, iteration + 2);
        }
        const times = await page.evaluate(() => window.timeEvidenceTimings.slice(3).sort((a, b) => a - b));
        assert.equal(times.length, 21);
        assert.deepEqual(trace, [expectedRead(selected), ...Array.from({ length: 23 }, () => expectedRead(selected, true))]);
        console.log(`EXP-040 ${baseline ? 'base' : 'candidate'} cold assets ${cold}, 1 detail GET; response-to-layout median/p95 ${times[10].toFixed(2)}/${times[19].toFixed(2)} ms (21 reads).`);
    } finally { await page.close(); }
}

async function testSubscriptionTimeEvidence(browser, origin, mode) {
    if (mode === 'red') return contractVectors(browser, origin);
    const baseline = mode === 'baseline';
    await legacyParity(browser, origin);
    if (!baseline) {
        await contractVectors(browser, origin);
        await layouts(browser, origin);
        await staleRead(browser, origin);
        console.log('EXP-040 four RTL/LTR light/dark layouts, keyboard, exact download, legacy parity and stale navigation passed.');
        if (process.env.EXP040_CORE039_EXPORT) await replayCore039(browser, origin, process.env.EXP040_CORE039_EXPORT);
    }
    if (process.env.EXP040_BENCH === '1') await benchmark(browser, origin, baseline);
}

module.exports = { testSubscriptionTimeEvidence };
