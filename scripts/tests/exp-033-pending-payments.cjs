'use strict';

const assert = require('node:assert/strict');
const { mkdir, readFile, writeFile } = require('node:fs/promises');
const { join } = require('node:path');
const { gzipSync } = require('node:zlib');

const methodLabel = 'کیوب‌پی / CubePay';
const trackingId = 'Ref+ 0/پرداخت%?#="<> 01';
const expiredId = 'REF-001';
const readOnlyId = 'ref-001';
const hostile = '<img src="https://example.invalid/leak" onerror="window.pendingMarkupRan = true">';
const accountInfo = balance => ({ balance, group_type: 'کاربر آزمایشی', count_order: 2, count_payment: 3,
    time_join: '۱۴۰۵/۰۱/۱۲', phone: '09120000000' });
const payment = (id, status, extra = {}) => ({ order_id: id, status, amount: 12500, method_label: methodLabel, ...extra });
const first = payment(trackingId, 'manual_review', { read_only: true, tracking_only: true });
const three = [first, payment(expiredId, 'expire'), payment(readOnlyId, 'Unpaid', { read_only: true, verify: true })];
const thirty = [...three, payment('unknown-prototype', 'constructor', { method_label: hostile }),
    payment('bad-label-shape', 'pending', { method_label: { hidden: hostile }, amount: null }),
    ...Array.from({ length: 25 }, (_, index) => payment(`bounded-${index}-${'پ'.repeat(index === 0 ? 75 : 0)}`,
        ['Unpaid', 'AwaitingHash', 'waiting', 'pending', 'processing'][index % 5]))];
const info = 'user_info';
const pending = 'pending_payments';
const watch = 'payment_status';
const get = (actions, order_id) => ({ method: 'GET', query: order_id === undefined ? { actions } : { actions, order_id }, body: null });
const ok = obj => ({ status: 200, json: { status: true, obj } });
const list = rows => ok({ pending: rows });
const failure = { status: 503, json: { status: false, msg: 'synthetic private upstream detail' } };
const disconnected = Symbol('disconnected fixture transport');
const items = page => page.locator('.account-pending');
const section = page => page.getByRole('region', { name: 'پیگیری پرداخت‌ها' });
const retry = page => section(page).getByRole('button', { name: 'تلاش مجدد دریافت پرداخت‌ها' });
const wallet = page => page.locator('.account-wallet');
const accountRoute = '#/account';
const href = id => '#/watch/' + encodeURIComponent(id);
const globalUser = page => page.evaluate(async () => (await import('/v1.3.5/state.js?v=0.0.52')).getUser());
const storage = page => page.evaluate(() => [Object.entries(sessionStorage), Object.entries(localStorage)]);

function gate() {
    let release;
    const response = new Promise(resolve => { release = resolve; });
    return { response, release };
}

async function waitForCalls(trace, length) {
    const until = Date.now() + 5000;
    while (trace.length < length && Date.now() < until) await new Promise(resolve => setTimeout(resolve, 20));
    assert.equal(trace.length, length);
}

async function state(page, expected) {
    await section(page).locator(`[data-state="${expected}"]`).waitFor({ state: 'attached' });
}

async function capture(page, name) {
    const dir = process.env.EXP033_PENDING_SCREENSHOTS;
    if (!dir) return;
    await mkdir(dir, { recursive: true });
    await page.evaluate(() => document.fonts.ready);
    await page.screenshot({ path: join(dir, `exp033-${name}.png`), fullPage: true, animations: 'disabled' });
}

async function fixture(browser, origin, receive, exercise, layout = {}) {
    const { width = 390, height = 900, dir = 'rtl', theme = 'dark', freeze = true,
        scenario = 'pending-follow-up', prepare } = layout;
    const page = await browser.newPage({ viewport: { width, height }, reducedMotion: 'reduce' });
    const trace = [];
    const errors = [];
    const external = [];
    const assets = [];
    page.setDefaultTimeout(7500);
    page.on('pageerror', err => errors.push(err.message));
    page.on('request', request => assets.push(new URL(request.url()).pathname));
    if (freeze) {
        await page.clock.install({ time: new Date('2026-01-01T00:00:00Z') });
        await page.clock.pauseAt(new Date('2026-01-01T00:00:01Z'));
    }
    await page.addInitScript(dir => {
        document.addEventListener('DOMContentLoaded', () => { document.documentElement.dir = dir; });
    }, dir);
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin === origin) return route.continue();
        external.push(url.origin);
        return route.abort();
    });
    await page.route('**/api/**', async route => {
        const request = route.request();
        const query = Object.fromEntries(new URL(request.url()).searchParams);
        try {
            assert.equal(request.headers().authorization, 'Bearer buyer');
            const entry = { method: request.method(), query, body: request.postData() };
            assert.equal(entry.method, 'GET');
            trace.push(entry);
            const response = await receive(entry, trace);
            if (response === disconnected) await route.abort('connectionreset');
            else await route.fulfill(response);
        } catch (error) {
            errors.push(error.message);
            await route.abort().catch(() => {});
        }
    });
    const go = hash => page.evaluate(target => { location.hash = target; }, hash);
    try {
        await prepare?.(page);
        await page.goto(`${origin}/?experience-package=${scenario}${accountRoute}`);
        await page.evaluate(async mode => {
            const theme = await import('/v1.3.5/theme.js?v=0.0.52');
            theme.applyMode(mode);
        }, theme);
        const value = await exercise({ page, trace, assets, go });
        assert.deepEqual(errors, []);
        assert.deepEqual(external, []);
        return value;
    } finally {
        await page.close();
    }
}

async function actionParity(browser, origin, baseline) {
    return fixture(browser, origin, ({ query }) => {
        if (query.actions === info) return ok(accountInfo(45000));
        if (query.actions === pending) return list(three);
        assert.equal(query.actions, watch);
        if (query.order_id === trackingId) return ok({ payment_status: 'manual_review', method: 'cubepay' });
        if (query.order_id === readOnlyId) return ok({ payment_status: 'Unpaid', method: 'cubepay', read_only: true });
        assert.equal(query.order_id, expiredId);
        return ok({ payment_status: 'expire', method: 'cubepay' });
    }, async ({ page, trace, assets, go }) => {
        await wallet(page).waitFor();
        await items(page).nth(2).waitFor();
        assert.deepEqual(trace, [get(info), get(pending)]);
        const links = await items(page).evaluateAll(anchors => anchors.map(a => a.getAttribute('href')));
        assert.deepEqual(links, three.map(row => href(row.order_id)));
        const html = await page.locator('.account-content').evaluate(host => Array.from(host.children)
            .filter(node => !node.matches('.account-pending-section')).map(node => node.outerHTML));
        for (const [index, title] of ['نیازمند بررسی', 'فاکتور منقضی شده است', 'در انتظار پرداخت'].entries()) {
            const anchor = items(page).nth(index);
            if (!baseline && index === 2) assert.match(await anchor.innerText(), /فقط مشاهدهٔ وضعیت/);
            const text = await anchor.innerText();
            assert.ok(text.includes(three[index].order_id));
            assert.ok(text.includes('12,500 تومان'));
            assert.ok(text.includes(methodLabel));
            await anchor.press('Enter');
            await page.getByRole('heading', { name: title, exact: true }).waitFor();
            assert.equal(new URL(page.url()).hash, href(three[index].order_id));
            if (index === 0) {
                await page.getByRole('button', { name: 'بررسی دوباره' }).press('Enter');
                await waitForCalls(trace, 4);
                await page.getByRole('link', { name: 'بازگشت به حساب' }).press('Enter');
            } else if (index === 1) {
                assert.equal(await page.locator('.payment-outcome').getByRole('link', { name: 'تلاش مجدد' }).getAttribute('href'), '#/recharge');
                await go(accountRoute);
            }
            if (index < 2) await items(page).nth(2).waitFor();
        }
        await page.clock.runFor(10000);
        assert.deepEqual(trace, [get(info), get(pending), get(watch, trackingId), get(watch, trackingId),
            get(info), get(pending), get(watch, expiredId), get(info), get(pending), get(watch, readOnlyId)]);
        const moduleCount = assets.filter(path => path.endsWith('/pending-payment-view.js')).length;
        assert.equal(moduleCount, baseline ? 0 : 1);
        return { trace, links, html };
    });
}

async function retryEvidence(browser, origin) {
    const profile = gate();
    const firstRead = gate();
    const retryRead = gate();
    let called = 0;
    await fixture(browser, origin, ({ query }) => {
        if (query.actions === info) return profile.response;
        assert.equal(query.actions, pending);
        return [firstRead.response, failure, retryRead.response][called++];
    }, async ({ page, trace }) => {
        await waitForCalls(trace, 2);
        assert.deepEqual(trace, [get(info), get(pending)], 'Both reads start before either response is released');
        firstRead.release(failure);
        await page.locator('#account-body[aria-busy="true"]').waitFor();
        profile.release(ok(accountInfo(45000)));
        await state(page, 'unavailable');
        assert.equal(await page.getByText('synthetic private upstream detail').count(), 0);
        assert.equal(await wallet(page).locator('.wallet-hero-amount').innerText(), '45,000 تومان');
        const originalWallet = await wallet(page).elementHandle();
        const originalProfile = await page.locator('.account-profile').elementHandle();
        const initialStorage = await storage(page);
        await page.clock.runFor(60000);
        assert.deepEqual(trace, [get(info), get(pending)]);
        await capture(page, 'unavailable');
        await retry(page).press('Enter');
        await waitForCalls(trace, 3);
        await section(page).locator('button:not([aria-disabled])').waitFor();
        assert.ok(await retry(page).evaluate(el => el === document.activeElement));
        await retry(page).press('Enter');
        await waitForCalls(trace, 4);
        assert.equal(await retry(page).getAttribute('aria-disabled'), 'true');
        assert.equal(await section(page).locator('.account-pending-results').getAttribute('aria-busy'), 'true');
        await page.keyboard.press('Enter');
        assert.equal(trace.length, 4, 'A loading retry must not issue another read');
        retryRead.release(list([first]));
        await state(page, 'ready');
        assert.ok(await page.locator('#account-pending-title').evaluate(el => el === document.activeElement));
        assert.ok(await originalWallet.evaluate(el => el === document.querySelector('.account-wallet')));
        assert.ok(await originalProfile.evaluate(el => el === document.querySelector('.account-profile')));
        assert.equal((await globalUser(page)).balance, 45000);
        assert.equal(await items(page).first().getAttribute('href'), href(trackingId));
        assert.equal(await section(page).getByRole('status').innerText(), '1 مورد در پاسخ فعلی');
        assert.deepEqual(await storage(page), initialStorage);
        assert.deepEqual(trace, [get(info), get(pending), get(pending), get(pending)]);
    });
}

async function staleRetry(browser, origin) {
    const late = gate();
    const current = gate();
    let calls = 0;
    let userCalls = 0;
    await fixture(browser, origin, ({ query }) => {
        if (query.actions === info) return ok(accountInfo(++userCalls * 10000));
        assert.equal(query.actions, pending);
        return [failure, late.response, failure, current.response][calls++];
    }, async ({ page, trace, go }) => {
        await state(page, 'unavailable');
        await retry(page).press('Enter');
        await waitForCalls(trace, 3);
        await page.evaluate(() => {
            window.originalPending = document.querySelector('.account-pending-section');
            window.originalMutations = 0;
            new MutationObserver(records => { window.originalMutations += records.length; })
                .observe(window.originalPending, { subtree: true, attributes: true, childList: true, characterData: true });
        });
        await go('#/pending-fixture-exit');
        await page.getByRole('heading', { name: 'صفحه پیدا نشد' }).waitFor();
        await go(accountRoute);
        await state(page, 'unavailable');
        await retry(page).press('Enter');
        await waitForCalls(trace, 6);
        current.release(list([payment('latest-order', 'waiting')]));
        await state(page, 'ready');
        const finished = page.waitForEvent('requestfinished', request => request.url().includes('actions=pending_payments'));
        late.release(list([payment('late-detached-order', 'Unpaid')]));
        await finished;
        await page.clock.runFor(1);
        assert.deepEqual(await items(page).evaluateAll(anchors => anchors.map(el => el.getAttribute('href'))), [href('latest-order')]);
        assert.deepEqual(await page.evaluate(() => [window.originalPending.isConnected, window.originalMutations]), [false, 0]);
        assert.equal((await globalUser(page)).balance, 20000);
        assert.equal(await wallet(page).locator('.wallet-hero-amount').innerText(), '20,000 تومان');
        assert.deepEqual(trace, [get(info), get(pending), get(pending), get(info), get(pending), get(pending)]);
    });
}

async function replacedSession(browser, origin) {
    const late = gate();
    await fixture(browser, origin, ({ query }, trace) => {
        if (query.actions === info) return ok(accountInfo(45000));
        return trace.length === 2 ? failure : late.response;
    }, async ({ page, trace }) => {
        await state(page, 'unavailable');
        await retry(page).press('Enter');
        await waitForCalls(trace, 3);
        await page.evaluate(async () => {
            const { setToken } = await import('/v1.3.5/state.js?v=0.0.52');
            setToken('replacement-fixture-token');
        });
        late.release(list([payment('previous-session', 'Unpaid')]));
        await section(page).locator('button:not([aria-disabled])').waitFor();
        assert.equal(await items(page).count(), 0);
        assert.equal((await globalUser(page)).balance, 45000);
        await retry(page).press('Enter');
        assert.deepEqual(trace, [get(info), get(pending), get(pending)]);
    });
}

async function initialSessionReplacement(browser, origin, held) {
    const late = gate();
    const replacement = accountInfo(20000);
    let moduleRequest;
    await fixture(browser, origin, ({ query }) => {
        if (query.actions === info) return ok(accountInfo(45000));
        return held === 'read' ? late.response : list([first]);
    }, async ({ page, trace }) => {
        await waitForCalls(trace, 2);
        if (held === 'module') await moduleRequest;
        await page.waitForFunction(actions => actions.every(action => window.accountFixtureBodies.includes(action)),
            held === 'read' ? [info] : [info, pending], { polling: 20 });
        await page.evaluate(async ({ replacement, token }) => {
            const { getUser, setToken, setUser } = await import('/v1.3.5/state.js?v=0.0.52');
            window.accountFixtureOriginalUser = getUser();
            setToken(token);
            setUser(replacement);
        }, { replacement, token: held === 'read' ? 'replacement-fixture-token' : 'buyer' });
        late.release(list([first]));
        await page.locator('#account-body[aria-busy="false"]').waitFor();
        assert.deepEqual(await globalUser(page), replacement, `late ${held} must preserve the new session's user`);
        assert.equal(await page.evaluate(() => window.accountFixtureOriginalUser), null, `held ${held} must prevent initial publication`);
        assert.equal(await wallet(page).count(), 0);
        assert.equal(await section(page).count(), 0);
        assert.ok(await page.getByRole('status').getByText(/نشست تغییر کرده است/).isVisible());
        await page.clock.runFor(60000);
        assert.deepEqual(trace, [get(info), get(pending)]);
    }, {
        async prepare(page) {
            await page.addInitScript(() => {
                window.accountFixtureBodies = [];
                const fetchOriginal = window.fetch;
                window.fetch = async (...args) => {
                    const response = await fetchOriginal(...args);
                    const action = new URL(response.url).searchParams.get('actions');
                    if (action === 'user_info' || action === 'pending_payments') {
                        const readBody = response.text.bind(response);
                        response.text = async () => {
                            const body = await readBody();
                            window.accountFixtureBodies.push(action);
                            return body;
                        };
                    }
                    return response;
                };
            });
            if (held === 'module') {
                moduleRequest = page.waitForRequest('**/v1.3.5/pending-payment-view.js?*');
                await page.route('**/v1.3.5/pending-payment-view.js?*', async route => {
                    await late.response;
                    await route.continue();
                });
            }
        },
    });
}

async function initialAuthentication(browser, origin) {
    const verifications = [];
    await fixture(browser, origin, ({ query }) => query.actions === info ? ok(accountInfo(45000)) : list([first]),
        async ({ page, trace }) => {
            await waitForCalls(verifications, 2);
            verifications[0].release();
            await waitForCalls(trace, 1);
            assert.deepEqual(trace, [get(info)]);
            verifications[1].release();
            await state(page, 'unavailable');
            assert.equal((await globalUser(page)).balance, 45000);
            assert.equal(await wallet(page).locator('.wallet-hero-amount').innerText(), '45,000 تومان');
            await page.clock.runFor(60000);
            assert.deepEqual(trace, [get(info)]);
            await retry(page).press('Enter');
            await state(page, 'ready');
            assert.equal(await items(page).first().getAttribute('href'), href(trackingId));
            assert.deepEqual(trace, [get(info), get(pending)]);
            assert.equal(verifications.length, 2);
            assert.deepEqual(await Promise.all(verifications.map(verification => verification.status.response)), [200, 200]);
        }, {
            scenario: 'pending-authentication',
            async prepare(page) {
                await page.route('**/api/verify.php', async route => {
                    const verification = { ...gate(), status: gate() };
                    verifications.push(verification);
                    await verification.response;
                    const response = await route.fetch();
                    verification.status.release(response.status());
                    await route.fulfill({ response });
                });
            },
        });
}

async function invalidAndEmpty(browser, origin) {
    for (const [response, expected] of [[list([]), 'empty'], [ok({ pending: 'not-an-array' }), 'unavailable'],
        [list([first, { amount: 10 }]), 'unavailable'], [list([...thirty, first]), 'unavailable'],
        [{ status: 200, contentType: 'application/json', body: '{broken' }, 'unavailable'],
        [disconnected, 'unavailable']]) {
        await fixture(browser, origin, ({ query }) => query.actions === info ? ok(accountInfo(45000)) : response,
            async ({ page, trace }) => {
                await state(page, expected);
                assert.equal(await items(page).count(), 0);
                assert.equal(await retry(page).isVisible(), expected === 'unavailable');
                assert.ok(await section(page).getByText(/تا سقف ۳۰ مورد/).isVisible());
                if (expected === 'empty') {
                    assert.ok(await section(page).getByRole('status').getByText(/در پاسخ فعلی ۰ مورد/).isVisible());
                    await capture(page, 'empty');
                }
                await page.clock.runFor(60000);
                assert.deepEqual(trace, [get(info), get(pending)]);
            });
    }
}

async function canceledPaymentEvidence(browser, origin) {
    const canceled = payment('cancelled-fixture', 'cancelled');
    await fixture(browser, origin, ({ query }) => query.actions === info ? ok(accountInfo(45000)) : list([canceled]),
        async ({ page, trace }) => {
            await state(page, 'ready');
            const row = items(page).first();
            assert.equal(await row.getAttribute('data-payment-group'), 'canceled');
            assert.equal(await row.getByText('لغو شده', { exact: true }).count(), 1);
            assert.equal(await row.getAttribute('href'), href(canceled.order_id));
            const history = section(page).getByRole('link', { name: 'مشاهدهٔ تاریخچهٔ تراکنش‌ها' });
            assert.equal(await history.getAttribute('href'), '#/history');
            await page.clock.runFor(60000);
            assert.deepEqual(trace, [get(info), get(pending)]);
        });
}

async function layouts(browser, origin, baseline) {
    const measurements = [];
    for (const [width, height, dir, theme] of [[320, 650, 'rtl', 'dark'], [390, 844, 'ltr', 'light'], [1280, 900, 'rtl', 'light'], [1280, 900, 'ltr', 'dark']]) {
        const value = await fixture(browser, origin, ({ query }) => query.actions === info ? ok(accountInfo(45000)) : list(thirty),
            async ({ page, trace, assets }) => {
                await items(page).nth(29).waitFor();
                await page.evaluate(() => document.fonts.ready);
                assert.deepEqual(trace, [get(info), get(pending)]);
                assert.deepEqual(await items(page).evaluateAll(anchors => anchors.map(a => a.getAttribute('href'))), thirty.map(row => href(row.order_id)));
                assert.deepEqual(await page.locator('html').evaluate(el => [el.dir, el.dataset.theme]), [dir, theme]);
                if (!baseline) {
                    await state(page, 'ready');
                    assert.equal(await section(page).getByRole('status').innerText(), '30 مورد در پاسخ فعلی');
                    assert.deepEqual(await section(page).locator('[data-payment-count]').evaluateAll(nodes => nodes.map(el => [el.dataset.paymentCount, el.querySelector('bdi').textContent])),
                        [['waiting', '10'], ['review', '11'], ['tracking', '7'], ['expired', '1'], ['unknown', '1']]);
                    assert.match(await items(page).nth(2).innerText(), /در انتظار پرداخت.*فقط مشاهدهٔ وضعیت/s);
                    assert.match(await items(page).nth(3).innerText(), /وضعیت نامشخص/);
                    assert.ok(await items(page).nth(3).getByText(hostile, { exact: true }).isVisible());
                    assert.equal(await items(page).nth(3).locator('img').count(), 0);
                    assert.equal(await items(page).nth(4).getByText('—', { exact: true }).count(), 1);
                    assert.doesNotMatch(await items(page).nth(4).innerText(), /object Object|0 تومان/);
                    assert.ok(await page.locator('html').evaluate(el => el.scrollWidth <= el.clientWidth + 1));
                    assert.ok(await section(page).evaluate(el => el.scrollWidth <= el.clientWidth));
                    const firstLink = items(page).first();
                    await page.locator('#account-pending-title').press('Tab');
                    assert.ok(await firstLink.evaluate(el => el === document.activeElement && getComputedStyle(el).outlineStyle !== 'none'));
                }
                if (width === 320 || width === 1280 && dir === 'rtl') {
                    await page.evaluate(() => window.scrollTo(0, 0));
                    await capture(page, `${baseline ? 'baseline' : 'candidate'}-${width}-${dir}-${theme}`);
                }
                return { width, dir, theme, totalRequests: assets.length, apiReads: trace.length };
            }, { width, height, dir, theme });
        measurements.push(value);
    }
    return measurements;
}

async function renderCost(browser, origin) {
    return fixture(browser, origin, ({ query }) => query.actions === info ? ok(accountInfo(45000)) : list(thirty),
        async ({ page, trace }) => {
            await state(page, 'ready');
            const samples = await page.evaluate(async data => {
                const { mountPendingPayments } = await import('/v1.3.5/pending-payment-view.js?v=1');
                const source = document.querySelector('.account-pending-section');
                const shell = source.cloneNode(true);
                shell.querySelector('.account-pending-results').replaceChildren();
                const times = [];
                for (let index = 0; index < 27; index++) {
                    const clone = shell.cloneNode(true);
                    source.after(clone);
                    const start = performance.now();
                    mountPendingPayments(clone, data);
                    clone.getBoundingClientRect();
                    if (index >= 2) times.push(performance.now() - start);
                    clone.remove();
                }
                return times.sort((a, b) => a - b);
            }, { obj: { pending: thirty } });
            assert.deepEqual(trace, [get(info), get(pending)]);
            return { median: samples[12], p95: samples[23] };
        }, { width: 390, freeze: false });
}

async function sizes(baseline) {
    const root = process.env.MINIAPP_TEST_APP_ROOT || join(__dirname, '../..');
    const paths = ['v1.3.5/pages/account.js', 'css/app.css'];
    if (!baseline) paths.push('v1.3.5/pending-payment-view.js');
    return Promise.all(paths.map(async path => {
        const data = await readFile(join(root, 'app/assets', path));
        return { path, bytes: data.length, gzip: gzipSync(data).length };
    }));
}

async function testPendingPayments(browser, origin, baseline = false) {
    if (process.env.EXP033_PENDING_SESSION_ONLY) {
        await initialSessionReplacement(browser, origin, process.env.EXP033_PENDING_SESSION_ONLY);
        return;
    }
    if (process.env.EXP033_PENDING_RETRY_ONLY) {
        await retryEvidence(browser, origin);
        return;
    }
    const actions = await actionParity(browser, origin, baseline);
    const requests = await layouts(browser, origin, baseline);
    let cost;
    if (!baseline) {
        await invalidAndEmpty(browser, origin);
        await canceledPaymentEvidence(browser, origin);
        await retryEvidence(browser, origin);
        await staleRetry(browser, origin);
        await replacedSession(browser, origin);
        await initialSessionReplacement(browser, origin, 'read');
        await initialSessionReplacement(browser, origin, 'module');
        await initialAuthentication(browser, origin);
        cost = await renderCost(browser, origin);
    }
    const files = await sizes(baseline);
    if (process.env.EXP033_PENDING_TRACE) await writeFile(process.env.EXP033_PENDING_TRACE, JSON.stringify({ actions, requests, files, cost }, null, 2));
    console.log(`EXP-033 ${baseline ? 'base' : 'candidate'}: ${actions.trace.length} exact payment-follow-up requests, ${requests.length} layouts, ${JSON.stringify(files)}.`);
    console.log(`EXP-033 requests: ${JSON.stringify(requests)}${cost ? `; 30-row render + layout median ${cost.median.toFixed(2)} ms / p95 ${cost.p95.toFixed(2)} ms` : ''}.`);
}

module.exports = { testPendingPayments };
