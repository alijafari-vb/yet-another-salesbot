const assert = require('node:assert/strict');
const { mkdir } = require('node:fs/promises');
const { join } = require('node:path');

const username = 'fixture-shared-username';
const order = 'fixture-order+primary';
const otherOrder = 'fixture-order#second';
const oneGiB = 1024 ** 3;
const savedLink = 'https://service.example.test/sub/synthetic';
const grant = '42.2000000000.0123456789abcdef0123456789abcdef';
const enabled = ['config', 'note', 'subscription', 'update_info'];
const disabled = ['renew', 'extra_volume', 'extra_time', 'transfer', 'toggle_status', 'report_problem', 'change_location', 'changelink', 'refund'];
const known = bytes => ({ state: 'known', bytes: String(bytes) });
const unknown = { state: 'unknown', bytes: null };
const unbounded = { state: 'unbounded', bytes: null };
const traffic = (usage, quota, remaining) => ({ usage, quota, remaining });
const ordinaryEvidence = traffic(known(8 * oneGiB), known(20 * oneGiB), known(12 * oneGiB));
const payload = (id = order, changes = {}) => ({
    username, order_id: id, display_username: id, product_name: 'پلن نمونه',
    is_stock: false, panel_type: 'marzban', status: 'active', invoice_status: 'active',
    used_traffic_bytes: 8 * oneGiB, total_traffic_bytes: 20 * oneGiB, remaining_traffic_bytes: 12 * oneGiB,
    used_traffic_gb: 8, total_traffic_gb: 20, remaining_traffic_gb: 12,
    online_at: 'آفلاین', expiration_time: '۱۴۰۵/۰۹/۲۲', last_subscription_update: '۱۴۰۵/۰۸/۰۱ ۰۱:۰۲:۰۳',
    allowed_users: '۲ کاربر', ip_summary: { count: 0, ips: [] }, hwid_info: { used: 0, limit: 3, devices: [] },
    disabled_actions: disabled, ambiguous_username: true, subscription_url: savedLink,
    service_output: [{ type: 'link', value: savedLink }, { type: 'file', value: 'data:text/plain,synthetic', filename: 'fixture.conf', file_index: 2 }],
    ...changes,
});
const section = page => page.locator('#service-body');
const refresh = page => page.locator('[data-action="update_info"]');
const heading = page => section(page).getByRole('heading', { level: 1 });
const status = page => page.locator('#service-status');
const metricValues = page => page.locator('.sd-traffic-metrics dd').allTextContents();
const progress = page => section(page).getByRole('progressbar', { name: 'درصد مصرف ترافیک' });
const isFocused = locator => locator.evaluate(el => el === document.activeElement);
const expectedRead = (id = order, fresh = false) => ({ method: 'GET', action: 'service',
    data: { actions: 'service', username, ...(id ? { order_id: id } : {}), ...(fresh ? { fresh: '1' } : {}) } });

function deferred() {
    let release;
    const promise = new Promise(resolve => { release = resolve; });
    return { promise, release };
}

async function openFixture(browser, origin, { width = 390, direction = 'rtl', theme = 'dark', profile = false } = {}) {
    const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: 'reduce' });
    page.setDefaultTimeout(7500);
    const requests = [], calls = [], errors = [], external = [];
    let responder = call => payload(call.data.order_id);
    await page.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        requests.push(url.pathname);
        if (url.origin !== origin) {
            external.push(url.origin);
            return route.abort();
        }
        if (url.pathname !== '/api/miniapp.php') return route.continue();
        const action = url.searchParams.get('actions');
        if (!['service', 'service_simple_action', 'config_dl_token'].includes(action)) return route.continue();
        const call = { action, method: request.method(), data: request.postDataJSON() || Object.fromEntries(url.searchParams) };
        calls.push(call);
        const result = await responder(call);
        return route.fulfill({ json: { status: true, obj: result }, ...result?.failure });
    });
    page.on('pageerror', error => errors.push(error.message));
    await page.addInitScript(({ direction, profile }) => {
        document.addEventListener('DOMContentLoaded', () => { document.documentElement.dir = direction; });
        if (!profile) return;
        window.detailTimings = [];
        const fetchApi = window.fetch;
        let responseAt;
        window.fetch = async (...args) => {
            const response = await fetchApi(...args);
            if (new URL(response.url).searchParams.get('actions') === 'service') responseAt = performance.now();
            return response;
        };
        const watch = new MutationObserver(() => {
            if (responseAt === undefined || !document.querySelector('#service-body h1')) return;
            // Include layout for the rendered detail without waiting for a frame or the fixture network.
            document.querySelector('#service-body').getBoundingClientRect();
            window.detailTimings.push(performance.now() - responseAt);
            responseAt = undefined;
        });
        watch.observe(document, { childList: true, subtree: true });
    }, { direction, profile });
    const path = id => `/services/${encodeURIComponent(username)}${id ? `/${encodeURIComponent(id)}` : ''}`;
    return { page, calls, requests, errors, external, respond: handler => { responder = handler; },
        async open(id = order) {
            await page.goto(`${origin}/?experience-package=service-detail-evidence#${path(id)}`);
            await page.evaluate(async mode => {
                const style = await import('/v1.3.5/theme.js?v=0.0.52');
                style.applyMode(mode);
            }, theme);
        },
        async navigate(id) { await page.evaluate(hash => { location.hash = hash; }, path(id)); },
    };
}

async function capture(page, name) {
    const folder = process.env.EXP038_SCREENSHOTS;
    if (!folder) return;
    await mkdir(folder, { recursive: true });
    await page.screenshot({ path: join(folder, name + '.png'), animations: 'disabled', fullPage: true });
}

async function checkValidFlow(browser, origin, baseline, width, direction, theme, panelType = 'rebecca') {
    const fixture = await openFixture(browser, origin, { width, direction, theme });
    const { page, calls, requests, errors, external } = fixture;
    let note;
    let refreshes = 0;
    fixture.respond(call => {
        if (call.action === 'config_dl_token') return { dl_token: grant };
        if (call.action === 'service_simple_action') {
            note = call.data.text;
            return { kind: 'done' };
        }
        const used = call.data.fresh === '1' ? (panelType === 'rebecca' ? 5 : 0) : 8;
        if (call.data.fresh === '1') ++refreshes;
        return payload(call.data.order_id, { note, panel_type: panelType, used_traffic_gb: used, used_traffic_bytes: used * oneGiB,
            remaining_traffic_gb: 20 - used, remaining_traffic_bytes: (20 - used) * oneGiB,
            traffic_evidence_v1: panelType === 'rebecca' ? traffic(known(used * oneGiB), ordinaryEvidence.quota, known((20 - used) * oneGiB)) : undefined });
    });
    try {
        await fixture.open();
        await heading(page).getByText(order).waitFor();
        await page.evaluate(() => document.fonts.ready);
        assert.deepEqual(await page.locator('html').evaluate(el => [el.dir, el.dataset.theme]), [direction, theme]);
        assert.deepEqual(calls, [expectedRead()]);
        assert.equal(await progress(page).getAttribute('aria-valuenow'), '40.0');
        assert.match(await section(page).innerText(), /8 GB.*20 GB.*12 GB/s);
        assert.match(await section(page).innerText(), /۱۴۰۵\/۰۹\/۲۲.*آفلاین.*۲ کاربر.*0 از 3 دستگاه/s);
        assert.deepEqual((await page.locator('#action-grid [data-action]').evaluateAll(nodes => nodes.map(node => node.dataset.action))).sort(), enabled);
        assert.equal(await page.locator('a[href^="#/tickets/new/"]').getAttribute('href'), `#/tickets/new/${encodeURIComponent(order)}`);
        assert.ok(await section(page).evaluate(node => {
            const rect = node.getBoundingClientRect();
            return rect.left >= 0 && rect.right <= innerWidth && document.documentElement.scrollWidth <= innerWidth;
        }), `${width}px ${direction}/${theme} has no horizontal clipping`);
        if (!baseline) assert.deepEqual(await metricValues(page), ['8 GB', '20 GB', '12 GB']);
        await capture(page, `exp039-${baseline ? 'base' : 'candidate'}-${panelType}-${width}-${direction}-${theme}`);
        const coldAssets = requests.filter(path => /\.(css|js|woff2)$/.test(path));
        await refresh(page).press('Enter');
        const refreshedPercent = panelType === 'rebecca' ? '25.0' : '0.0';
        await page.waitForFunction(expected => document.querySelector('#service-body [role="progressbar"]')?.getAttribute('aria-valuenow')
            === expected, refreshedPercent);
        assert.equal(refreshes, 1);
        assert.deepEqual(calls, [expectedRead(), expectedRead(order, true)]);
        assert.match(await section(page).innerText(), panelType === 'rebecca' ? /5 GB/ : /0 B/);
        assert.ok(await isFocused(refresh(page)));
        assert.equal(await status(page).innerText(), 'جزئیات اشتراک دریافت شد.');

        if (width === 390) {
            await page.locator('[data-action="note"]').press('Enter');
            await page.locator('#note-input').fill('یادداشت آزمایشی');
            await page.locator('#note-save').click();
            await section(page).locator('.sd-details').getByText('یادداشت آزمایشی').waitFor();
            assert.deepEqual(calls.slice(2), [
                { method: 'POST', action: 'service_simple_action', data: { actions: 'service_simple_action', action: 'note', username, order_id: order, text: note } },
                expectedRead(),
            ]);
            await page.evaluate(() => {
                window.Telegram.WebApp.platform = 'android';
                window.Telegram.WebApp.downloadFile = (file, callback) => { window.fixtureDownload = file; callback(true); };
            });
            await page.locator('[data-file-download]').press('Enter');
            await page.waitForFunction(() => window.fixtureDownload);
            const download = await page.evaluate(() => window.fixtureDownload);
            assert.equal(download.file_name, 'fixture.conf');
            const url = new URL(download.url);
            assert.equal(url.origin, origin);
            assert.deepEqual(Object.fromEntries(url.searchParams), { actions: 'config_file', username, i: '2',
                download_type: 'file', dl_token: grant, order_id: order });
            assert.deepEqual(calls.at(-1), { method: 'GET', action: 'config_dl_token', data: { actions: 'config_dl_token' } });
            console.log(`EXP-039 ${baseline ? 'base' : 'candidate'} ${panelType} cold detail: ${coldAssets.length} script/style/font requests, one service GET; refresh, note and grant traces verified.`);
        }
        assert.deepEqual(external, []);
        assert.deepEqual(errors, []);
    } finally { await page.close(); }
}

async function checkRebeccaEvidence(browser, origin) {
    const fixture = await openFixture(browser, origin);
    const { page, calls, errors, external } = fixture;
    const missing = ['نامشخص', 'نامشخص', 'نامشخص'];
    const cases = [
        ['rebecca-missing', undefined, missing],
        ['rebecca-null', null, missing],
        ['rebecca-unknown', traffic(unknown, unknown, unknown), missing],
        ['rebecca-live', ordinaryEvidence, ['8 GB', '20 GB', '12 GB'], '40.0'],
        ['rebecca-low-bytes', traffic(known(1), known(3), known(2)), ['1 B', '3 B', '2 B'], '33.3'],
        ['rebecca-remaining-zero', traffic(known(21), known(20), known(0)), ['21 B', '20 B', '0 B'], '100.0'],
        ['rebecca-quota-only', traffic(unknown, known(1024), unknown), ['نامشخص', '1 KB', 'نامشخص']],
        ['rebecca-usage-only', traffic(known(1024), unknown, unknown), ['1 KB', 'نامشخص', 'نامشخص']],
        ['rebecca-unbounded', traffic(unknown, unbounded, unbounded), ['نامشخص', 'نامحدود', 'نامحدود']],
        ['rebecca-quota-unbounded', traffic(known(64), unbounded, unknown), ['64 B', 'نامحدود', 'نامشخص']],
        ['rebecca-wide', traffic(known('9007199254740993'), known('18014398509481987'), known('9007199254740994')),
            ['9,007,199,254,740,993 B', '18,014,398,509,481,987 B', '9,007,199,254,740,994 B'], '50.0'],
        ['rebecca-limit', traffic(known('9223372036854775806'), known('9223372036854775807'), known(1)),
            ['9,223,372,036,854,775,806 B', '9,223,372,036,854,775,807 B', '1 B'], '100.0'],
        ['rebecca-usage-zero', traffic(known(0), known(100), known(100)), missing],
        ['rebecca-quota-zero', traffic(known(5), known(0), known(0)), missing],
        ['rebecca-usage-unbounded', traffic(unbounded, unbounded, unbounded), missing],
        ['rebecca-invalid-unbounded', traffic(known(5), known(6), unbounded), missing],
        ['rebecca-invalid-remaining', traffic(known(5), known(6), known(2)), missing],
        ['rebecca-remaining-without-pair', traffic(unknown, known(6), known(1)), missing],
        ['rebecca-remaining-omitted', { usage: known(5), quota: known(6) }, missing],
        ['rebecca-array', [known(5), known(6), known(1)], missing],
        ['rebecca-root-extra', { ...ordinaryEvidence, version: 1 }, missing],
        ['rebecca-member-extra', { ...ordinaryEvidence, usage: { ...ordinaryEvidence.usage, timestamp: 100 } }, missing],
        ['rebecca-unknown-bytes', traffic({ state: 'unknown', bytes: '0' }, known(6), unknown), missing],
        ['rebecca-state-omitted', traffic({ bytes: '5' }, known(6), known(1)), missing],
        ['rebecca-state-unrecognized', traffic({ state: 'unexpected', bytes: null }, unknown, unknown), missing],
        ['rebecca-number', traffic({ state: 'known', bytes: 5 }, known(6), known(1)), missing],
        ...['9223372036854775808', '0005', '+5', '-5', '5.0', '5e0', ' 5', '5\n', '۵'].map((value, index) =>
            [`rebecca-invalid-decimal-${index}`, traffic(known(value), known(6), known(1)), missing]),
    ];
    const byId = new Map(cases.map(([id, evidence]) => [id, evidence]));
    fixture.respond(({ data }) => payload(data.order_id, { panel_type: 'rebecca', traffic_evidence_v1: byId.get(data.order_id),
        used_traffic_bytes: 0, used_traffic_gb: 0, total_traffic_bytes: 0, total_traffic_gb: 0, remaining_traffic_bytes: 0, remaining_traffic_gb: 0 }));
    try {
        for (const [index, [id, , values, p]] of cases.entries()) {
            if (index === 0) await fixture.open(id); else await fixture.navigate(id);
            await heading(page).getByText(id, { exact: true }).waitFor();
            assert.deepEqual(await metricValues(page), values, id);
            if (p === undefined) assert.equal(await progress(page).count(), 0, id);
            else assert.equal(await progress(page).getAttribute('aria-valuenow'), p, id);
            assert.equal(await section(page).getByText(/انبار کانفیگ/).count(), 0, id);
            assert.ok(await refresh(page).isVisible(), id);
            if (id === 'rebecca-missing' || id === 'rebecca-wide') {
                assert.equal(await section(page).evaluate(node => node.scrollWidth <= node.clientWidth), true, id);
                await capture(page, `exp039-${id}-390-rtl-dark`);
            }
        }
        assert.deepEqual(calls, cases.map(([id]) => expectedRead(id)));
        assert.deepEqual(errors, []);
        assert.deepEqual(external, []);
        console.log(`EXP-039 ${cases.length} Rebecca evidence vectors passed with one detail GET per vector.`);
    } finally { await page.close(); }
}

async function checkEvidence(browser, origin) {
    const fixture = await openFixture(browser, origin);
    const { page, calls, errors, external } = fixture;
    const noTraffic = { used_traffic_bytes: undefined, total_traffic_bytes: undefined, remaining_traffic_bytes: undefined,
        used_traffic_gb: undefined, total_traffic_gb: undefined, remaining_traffic_gb: undefined };
    const missingStatus = { status: undefined, expiration_time: undefined, last_subscription_update: undefined, online_at: undefined,
        disabled_actions: [] };
    const cases = [
        ['missing', { ...noTraffic, ...missingStatus }, ['نامشخص', 'نامشخص', 'نامشخص'], null],
        ['invalid', { ...noTraffic, used_traffic_bytes: false, total_traffic_gb: '', remaining_traffic_bytes: -1,
            status: 'unlimited', online_at: [], expiration_time: 'invalid-date', last_subscription_update: {},
            ip_summary: { count: '', ips: {} }, hwid_info: { used: false, devices: {} }, allowed_users: {}, disabled_actions: [] }, ['نامشخص', 'نامشخص', 'نامشخص'], null],
        ['finite-unknown-used', { ...noTraffic, total_traffic_bytes: oneGiB, remaining_traffic_bytes: 1024 }, ['نامشخص', '1 GB', '1 KB'], null],
        ['finite-zero', { used_traffic_bytes: 0, used_traffic_gb: 0, remaining_traffic_bytes: 20 * oneGiB, remaining_traffic_gb: 20 },
            ['0 B', '20 GB', '20 GB'], '0.0'],
        ['empty-balance', { ...noTraffic, total_traffic_bytes: oneGiB, used_traffic_bytes: oneGiB, remaining_traffic_bytes: 0 }, ['1 GB', '1 GB', '0 B'], '100.0'],
        ['tiny-finite', { ...noTraffic, total_traffic_bytes: 1024, total_traffic_gb: 0, used_traffic_bytes: 512, remaining_traffic_bytes: 512 }, ['512 B', '1 KB', '512 B'], '50.0'],
        ['gb-fallback', { ...noTraffic, total_traffic_bytes: null, used_traffic_bytes: null, total_traffic_gb: 4, used_traffic_gb: 1, remaining_traffic_gb: 3,
            traffic_forecast: { estimated_at: 8640000000001, checked_at: 2000000000 } }, ['1 GB', '4 GB', '3 GB'], '25.0'],
        ['rounded-zero', { ...noTraffic, total_traffic_gb: 0, used_traffic_bytes: 0, remaining_traffic_bytes: null }, ['0 B', 'نامشخص', 'نامشخص'], null],
        ['unlimited', { total_traffic_bytes: 0, total_traffic_gb: 0, expiration_time: 'نامحدود', traffic_evidence_v1: ordinaryEvidence },
            ['8 GB', 'نامحدود', 'نامحدود'], null],
        ['stock', { ...noTraffic, is_stock: true, panel_type: 'stock', traffic_evidence_v1: ordinaryEvidence,
            disabled_actions: [...disabled, 'update_info'] }, [], null],
        ['manual', { ...noTraffic, panel_type: 'Manualsale', disabled_actions: [...disabled, 'update_info'] }, [], null],
        ['stale', { ...noTraffic, ...missingStatus, data_stale: true, disabled_actions: undefined }, [], null],
        ['ownership-review', { ...noTraffic, ...missingStatus, data_stale: true, ownership_review: true,
            panel_type: 'rebecca', subscription_url: '', service_output: [] }, [], null],
        ['unknown-actions', { disabled_actions: [null] }, ['8 GB', '20 GB', '12 GB'], '40.0'],
    ];
    const byId = new Map(cases.map(([id, fields]) => [id, fields]));
    fixture.respond(({ data }) => payload(data.order_id, byId.get(data.order_id)));
    try {
        for (const [index, [id, , values, p]] of cases.entries()) {
            if (index === 0) await fixture.open(id); else await fixture.navigate(id);
            await heading(page).getByText(id, { exact: true }).waitFor();
            assert.equal(await section(page).getByText(/انبار کانفیگ/).count(), id === 'stock' ? 1 : 0, `stock evidence for ${id}`);
            assert.deepEqual(await metricValues(page), values, id);
            if (p === null) assert.equal(await progress(page).count(), 0, id);
            else assert.equal(await progress(page).getAttribute('aria-valuenow'), p, id);
            if (['missing', 'invalid', 'stale'].includes(id)) {
                assert.match(await section(page).locator('.sd-hero').innerText(), /وضعیت نامشخص/);
                assert.equal(await section(page).locator('[data-action="toggle_status"]').count(), 0);
                assert.doesNotMatch(await section(page).innerText(), /نامحدود|\[object Object\]|undefined|NaN/);
            }
            if (id === 'missing') await capture(page, 'exp038-unknown-390-rtl-dark');
            if (id === 'stale') {
                assert.equal(await section(page).getByRole('heading', { name: 'اطلاعات پنل در دسترس نیست' }).count(), 1);
                assert.equal(await page.locator('[data-copy]').first().getAttribute('data-copy'), savedLink);
                assert.equal(await page.locator('[data-file-download], #action-grid').count(), 0);
            }
            if (id === 'ownership-review') {
                assert.equal(await section(page).getByRole('heading', { name: 'مالکیت اشتراک در حال بررسی است' }).count(), 1);
                assert.equal(await page.locator('[data-copy], [data-file-download], #action-grid').count(), 0);
            }
            if (id === 'stock' || id === 'manual') assert.equal(await refresh(page).count(), 0);
            if (id === 'unknown-actions') assert.equal(await page.locator('[data-file-download], #action-grid').count(), 0);
        }
        assert.deepEqual(calls, cases.map(([id]) => expectedRead(id)));
        assert.deepEqual(errors, []);
        assert.deepEqual(external, []);
    } finally { await page.close(); }
}

function fail(message, httpStatus = 503) {
    return { failure: { status: httpStatus, json: { status: false, msg: message } } };
}

async function checkRecovery(browser, origin) {
    const fixture = await openFixture(browser, origin);
    const { page, calls, errors } = fixture;
    const held = deferred();
    const sent = deferred();
    let first = true;
    let retries = 0;
    fixture.respond(async ({ data }) => {
        if (first) {
            first = false;
            return fail('fixture-private-read-error');
        }
        if (data.fresh && retries++ === 0) {
            sent.release();
            await held.promise;
            return fail('fixture-private-refresh-error');
        }
        return payload(data.order_id || order);
    });
    try {
        // The legacy username-only URL resolves once without a fake order; refresh pins the result.
        await fixture.open('');
        const retry = section(page).getByRole('button', { name: 'تلاش مجدد' });
        await retry.waitFor();
        assert.deepEqual(calls, [expectedRead('')]);
        assert.doesNotMatch(await section(page).innerText(), /fixture-private/);
        await retry.press('Enter');
        await heading(page).getByText(order).waitFor();
        assert.ok(await isFocused(heading(page)));
        await refresh(page).press('Enter');
        await sent.promise;
        assert.match(await status(page).innerText(), /در حال به‌روزرسانی/);
        assert.ok(await isFocused(status(page)));
        assert.equal(await section(page).getAttribute('aria-busy'), 'true');
        held.release();
        await retry.waitFor();
        assert.ok(await isFocused(retry));
        assert.doesNotMatch(await section(page).innerText(), /fixture-private/);
        await retry.press('Enter');
        await heading(page).getByText(order).waitFor();
        assert.ok(await isFocused(refresh(page)));
        assert.deepEqual(calls, [expectedRead(''), expectedRead(''), expectedRead(order, true), expectedRead(order, true)]);
        assert.deepEqual(errors, []);
    } finally { held.release(); await page.close(); }
}

async function checkLatestRead(browser, origin) {
    const fixture = await openFixture(browser, origin);
    const { page, calls, errors } = fixture;
    const saveHit = deferred(), releaseSave = deferred();
    const refreshHit = deferred(), releaseRefresh = deferred();
    const secondHit = deferred(), releaseSecond = deferred();
    let saved = false;
    fixture.respond(async call => {
        if (call.action === 'service_simple_action') {
            saveHit.release();
            await releaseSave.promise;
            saved = true;
            return { kind: 'done' };
        }
        if (call.data.fresh && call.data.order_id === order) {
            refreshHit.release();
            await releaseRefresh.promise;
            return payload(order, { display_username: 'old-refresh-response' });
        }
        if (call.data.order_id === otherOrder) {
            secondHit.release();
            await releaseSecond.promise;
            return payload(otherOrder, { display_username: 'obsolete-navigation-response' });
        }
        return payload(order, { note: saved ? 'یادداشت ثبت شد' : '' });
    });
    try {
        await fixture.open();
        await heading(page).getByText(order).waitFor();
        await page.locator('[data-action="note"]').press('Enter');
        await page.locator('#note-input').fill('یادداشت ثبت شد');
        await page.locator('#note-save').click();
        await saveHit.promise;
        await refresh(page).press('Enter');
        await refreshHit.promise;
        releaseSave.release();
        await section(page).getByText('یادداشت ثبت شد', { exact: true }).waitFor();
        const oldResponse = page.waitForResponse(response => new URL(response.url()).searchParams.get('fresh') === '1');
        releaseRefresh.release();
        await (await oldResponse).finished();
        await page.evaluate(() => new Promise(requestAnimationFrame));
        assert.equal(await heading(page).innerText(), order);
        assert.equal(await section(page).getByText('یادداشت ثبت شد', { exact: true }).count(), 1);
        assert.deepEqual(calls.filter(call => call.action === 'service'), [expectedRead(), expectedRead(order, true), expectedRead()]);

        await fixture.navigate(otherOrder);
        await secondHit.promise;
        await fixture.navigate(order);
        await heading(page).getByText(order, { exact: true }).waitFor();
        const secondResponse = page.waitForResponse(response => new URL(response.url()).searchParams.get('order_id') === otherOrder);
        releaseSecond.release();
        await (await secondResponse).finished();
        await page.evaluate(() => new Promise(requestAnimationFrame));
        assert.equal(await heading(page).innerText(), order);
        assert.equal(await page.locator('[data-file-download]').getAttribute('data-order-id'), order);
        assert.equal(await section(page).getAttribute('aria-busy'), 'false');
        assert.deepEqual(calls.filter(call => call.action === 'service').slice(-2), [expectedRead(otherOrder), expectedRead()]);
        assert.deepEqual(errors, []);
    } finally {
        releaseSave.release(); releaseRefresh.release(); releaseSecond.release();
        await page.close();
    }
}

async function checkRejectedResults(browser, origin) {
    const fixture = await openFixture(browser, origin);
    const { page, calls } = fixture;
    fixture.respond(({ data }) => {
        if (data.order_id === 'national') return fail('🌐 وضعیت نت ملی این پنل روشن است؛ متن آزمایشی خصوصی', 200);
        if (data.order_id === 'empty') return null;
        return payload(otherOrder);
    });
    try {
        for (const [index, id] of ['mismatched', 'empty', 'national'].entries()) {
            if (!index) await fixture.open(id); else await fixture.navigate(id);
            await section(page).getByRole('button', { name: 'تلاش مجدد' }).waitFor();
            assert.equal(await heading(page).count(), 0);
            assert.equal(await section(page).getAttribute('aria-busy'), 'false');
            assert.doesNotMatch(await section(page).innerText(), /متن آزمایشی خصوصی|fixture-order/);
            assert.equal(await section(page).getByRole('heading', { name: 'وضعیت نت ملی روشن است' }).count(), id === 'national' ? 1 : 0);
        }
        assert.deepEqual(calls, ['mismatched', 'empty', 'national'].map(id => expectedRead(id)));
    } finally { await page.close(); }
}

async function benchmark(browser, origin, baseline) {
    const fixture = await openFixture(browser, origin, { profile: true });
    const { page, calls } = fixture;
    fixture.respond(({ data }) => payload(data.order_id, { panel_type: 'rebecca', traffic_evidence_v1: ordinaryEvidence }));
    try {
        await fixture.open();
        await heading(page).getByText(order).waitFor();
        await page.evaluate(() => document.fonts.ready);
        for (let iteration = 0; iteration < 23; ++iteration) {
            await refresh(page).press('Enter');
            await page.waitForFunction(count => window.detailTimings.length === count, iteration + 2);
        }
        const times = await page.evaluate(() => window.detailTimings.slice(3).sort((a, b) => a - b));
        assert.equal(times.length, 21);
        assert.deepEqual(calls, [expectedRead(), ...Array.from({ length: 23 }, () => expectedRead(order, true))]);
        console.log(`EXP-039 ${baseline ? 'base' : 'candidate'} response-to-layout median ${times[10].toFixed(2)} ms / p95 ${times[19].toFixed(2)} ms (21 reads).`);
    } finally { await page.close(); }
}

async function testServiceDetailEvidence(browser, origin, mode) {
    if (mode === 'red') return checkEvidence(browser, origin);
    if (mode === 'contract-red') return checkRebeccaEvidence(browser, origin);
    const baseline = mode === 'baseline';
    for (const args of [[320, 'rtl', 'dark'], [390, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1280, 'rtl', 'light']]) {
        await checkValidFlow(browser, origin, baseline, ...args);
    }
    await checkValidFlow(browser, origin, baseline, 390, 'ltr', 'light', 'marzban');
    if (!baseline) {
        await checkRebeccaEvidence(browser, origin);
        await checkEvidence(browser, origin);
        await checkRecovery(browser, origin);
        await checkLatestRead(browser, origin);
        await checkRejectedResults(browser, origin);
        console.log('EXP-038 four layouts, evidence cases, exact-order requests, manual recovery and discarded obsolete reads passed.');
    }
    if (process.env.EXP038_BENCH === '1') await benchmark(browser, origin, baseline);
}

module.exports = { testServiceDetailEvidence };
