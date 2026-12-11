'use strict';

const assert = require('node:assert/strict');
const { spawn } = require('node:child_process');
const { existsSync, mkdtempSync, readFileSync, rmSync, mkdirSync, writeFileSync } = require('node:fs');
const { tmpdir } = require('node:os');
const { join } = require('node:path');

const [origin, mode, baseline] = process.argv.slice(2);
const executable = process.env.CHROMIUM_BIN || ['/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser'].find(existsSync);
assert.ok(executable, 'Install Chromium or set CHROMIUM_BIN for the admin browser regression');
assert.ok(origin && ['normal', 'unavailable'].includes(mode), 'Expected the disposable PHP fixture URL and mode');
assert.equal(typeof WebSocket, 'function', 'Use Node 22 or later for the native Chromium regression');

// Let Chrome choose its own loopback port and publish it when DevTools is ready.
function chromium() {
    const profile = mkdtempSync(join(tmpdir(), 'faoxima-exp032-chrome-'));
    const env = { ...process.env, XDG_CONFIG_HOME: join(profile, 'config'), XDG_DATA_HOME: join(profile, 'data') };
    const proc = spawn(executable, ['--headless', '--no-sandbox', '--disable-dev-shm-usage', '--disable-background-networking',
        '--disable-component-update', '--disable-default-apps', '--disable-extensions', '--password-store=basic',
        '--no-first-run', '--no-default-browser-check', '--no-proxy-server', '--disable-background-timer-throttling',
        '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1',
        `--user-data-dir=${profile}`, '--remote-debugging-address=127.0.0.1', '--remote-debugging-port=0', 'about:blank'],
    { detached: true, stdio: ['ignore', 'ignore', 'pipe'], env });
    const pending = new Map();
    const listeners = new Set();
    let nextId = 0;
    let failure;
    let stderr = '';
    let socket;
    let closing = false;

    function diagnostic(message) {
        return new Error(`${executable} (${process.version}): ${message}\nChrome stderr: ${stderr.trim() || '(empty)'}`);
    }
    function failed(error) {
        failure ??= error;
        for (const { reject } of pending.values()) reject(failure);
    }
    proc.stderr.setEncoding('utf8');
    proc.stderr.on('data', chunk => { stderr = (stderr + chunk).slice(-6000); });
    proc.on('error', error => failed(diagnostic(`Chrome failed to launch (${error.message})`)));
    proc.on('exit', (code, signal) => {
        if (!closing) failed(diagnostic(`Chrome exited (${code ?? signal})`));
    });

    async function send(method, params = {}, sessionId, timeout = 12000) {
        if (failure) throw failure;
        const id = ++nextId;
        let timer;
        try {
            return await new Promise((resolve, reject) => {
                pending.set(id, { resolve, reject });
                timer = setTimeout(() => reject(diagnostic(`DevTools timed out at ${method}`)), timeout);
                socket.send(JSON.stringify({ id, method, params, sessionId }));
            });
        } finally {
            pending.delete(id);
            clearTimeout(timer);
        }
    }

    async function start() {
        const startedAt = Date.now();
        const until = startedAt + 24000;
        async function waitFor(value, label) {
            while (Date.now() < until) {
                if (failure) throw failure;
                const result = value();
                if (result) return result;
                await new Promise(resolve => setTimeout(resolve, 25));
            }
            throw Object.assign(diagnostic(`Chrome startup timed out waiting for ${label}`), { code: 'CHROME_STARTUP_TIMEOUT' });
        }
        const endpoint = await waitFor(() => {
            try {
                const details = readFileSync(join(profile, 'DevToolsActivePort'), 'utf8');
                return /^(\d+)\r?\n(\/devtools\/browser\/[a-f0-9-]+)\s*$/i.exec(details);
            } catch (error) {
                if (error.code !== 'ENOENT') throw error;
                return null;
            }
        }, 'DevToolsActivePort');
        const [, port, path] = endpoint;
        socket = new WebSocket(`ws://127.0.0.1:${port}${path}`);
        socket.addEventListener('error', event => failed(diagnostic(`DevTools WebSocket error (${event.message ?? 'connection failed'})`)));
        socket.addEventListener('close', event => {
            if (!closing) failed(diagnostic(`DevTools WebSocket closed (${event.code})`));
        });
        socket.addEventListener('message', event => {
            let message;
            try { message = JSON.parse(event.data); }
            catch (error) {
                failed(diagnostic(`Invalid DevTools message (${error.message})`));
                return;
            }
            if (message.id !== undefined) {
                const waiter = pending.get(message.id);
                if (message.error) waiter?.reject(diagnostic(message.error.message));
                else waiter?.resolve(message.result);
            } else {
                for (const listener of listeners) listener(message);
            }
        });
        await waitFor(() => socket.readyState === WebSocket.OPEN, 'DevTools WebSocket');
        const version = await send('Browser.getVersion', {}, undefined, Math.max(until - Date.now(), 1));
        assert.ok(version.product, 'Chrome must identify itself before creating the first browser context');
        console.log(`EXP-032 DevTools ready on ${version.product} with Node ${process.version} in ${Date.now() - startedAt}ms.`);
    }

    async function tab() {
        const { browserContextId } = await send('Target.createBrowserContext');
        const { targetId } = await send('Target.createTarget', { url: 'about:blank', browserContextId });
        const { sessionId } = await send('Target.attachToTarget', { targetId, flatten: true });
        const call = (method, params) => send(method, params, sessionId);
        const requests = [];
        const responses = [];
        const errors = [];
        const onEvent = event => {
            if (event.sessionId !== sessionId) return;
            if (event.method === 'Network.requestWillBeSent') requests.push(event.params);
            if (event.method === 'Network.responseReceived') responses.push(event.params);
            if (event.method === 'Runtime.exceptionThrown') errors.push(event.params.exceptionDetails.text);
        };
        listeners.add(onEvent);
        await Promise.all(['Page.enable', 'Network.enable', 'Runtime.enable'].map(method => call(method)));
        await call('Page.bringToFront');
        async function evaluate(fn, value) {
            const result = await call('Runtime.evaluate', { expression: `(${fn})(${JSON.stringify(value)})`, returnByValue: true, awaitPromise: true });
            assert.equal(result.exceptionDetails, undefined, result.exceptionDetails?.exception?.description);
            return result.result.value;
        }
        async function navigate(url) {
            const start = responses.length;
            const { errorText } = await call('Page.navigate', { url });
            assert.equal(errorText, undefined);
            const expires = Date.now() + 12000;
            while (Date.now() < expires) {
                const document = responses.slice(start).findLast(entry => entry.type === 'Document');
                if (document && await evaluate(url => location.href === url && document.readyState === 'complete', document.response.url)) {
                    return document.response;
                }
                await new Promise(resolve => setTimeout(resolve, 25));
            }
            throw new Error(`Navigation timed out at ${url}`);
        }
        return { call, evaluate, navigate, requests, errors, close: async () => {
            listeners.delete(onEvent);
            await send('Target.disposeBrowserContext', { browserContextId });
        } };
    }
    function exited() {
        return !proc.pid || proc.exitCode !== null || proc.signalCode !== null;
    }

    async function waitForExit() {
        if (exited()) return true;
        return new Promise(resolve => {
            function done() {
                clearTimeout(timer);
                proc.off('exit', done);
                resolve(exited());
            }
            const timer = setTimeout(done, 1000);
            proc.once('exit', done);
        });
    }

    function stopGroup(signal) {
        if (!proc.pid) return;
        try { process.kill(-proc.pid, signal); }
        catch (error) { if (error.code !== 'ESRCH') throw error; }
    }

    return { start, tab, close: async () => {
        closing = true;
        try {
            if (socket?.readyState === WebSocket.OPEN) {
                try { socket.send(JSON.stringify({ id: ++nextId, method: 'Browser.close' })); } catch (_) { /* use process cleanup */ }
                await waitForExit();
            }
            stopGroup('SIGTERM');
            await waitForExit();
            stopGroup('SIGKILL');
            if (!await waitForExit()) throw diagnostic('Chrome did not exit after SIGKILL');
        } finally {
            socket?.close();
            rmSync(profile, { recursive: true, force: true, maxRetries: 2 });
        }
    } };
}

async function startBrowser() {
    for (let attempt = 1; ; attempt++) {
        const browser = chromium();
        try {
            await browser.start();
            return browser;
        } catch (error) {
            await browser.close();
            if (error.code !== 'CHROME_STARTUP_TIMEOUT' || attempt === 2) throw error;
            console.warn(`EXP-032 restarting Chrome once before running assertions. ${error.message}`);
        }
    }
}

const query = (url, tab, from, to, extra = {}) => `${url}/panel/reports.php?` + new URLSearchParams({ tab, period: 'custom', from, to, ...extra });
const repeat = (url, dates, extra) => query(url, 'repeat_purchases', dates.from, dates.to, extra);
const login = (page, url, role = 'owner') => page.navigate(`${url}/panel/fixture-login.php?role=${role}`);
const header = page => page.evaluate(() => {
    const bell = document.getElementById('hdrBellWrap');
    const notice = document.getElementById('hdrNotifWrap');
    return {
        orders: notice.querySelector('a[href="invoice.php"] span')?.textContent.trim(),
        tickets: notice.querySelector('a[href="tickets.php?status=unanswered"] span')?.textContent.trim(),
        latest: bell.dataset.notifLatest,
        tools: Array.from(document.querySelectorAll('.panel-nav-extra a'), el => el.getAttribute('href')),
    };
});
const result = page => page.evaluate(() => {
    const main = document.querySelector('main');
    const text = selector => main.querySelector(selector)?.textContent.trim();
    return {
        there: main.querySelector('#repeat-title') !== null,
        current: main.querySelector('.aw-tabs [aria-current=page]')?.textContent.trim(),
        buyers: text('[data-repeat=buyers]'), share: text('[data-repeat=share]'), denominator: text('.aw-repeat__denominator'),
        counts: [1, 2, 3].map(key => text(`[data-repeat-group="${key}"] bdi`)),
        quality: main.querySelector('[data-repeat-state=invalid]')?.innerText,
        forbidden: main.querySelector('a[href*="download="],a[href*="view=records"],select[name=kind],select[name=dimension]') !== null,
        leaks: /PrivateBuyer|PrivateArchiveBuyer|snapshot-duplicate/.test(document.documentElement.outerHTML),
    };
});

async function screenshot(page, name) {
    const folder = process.env.FAOXIMA_REPEAT_SCREENSHOTS;
    if (!folder) return;
    mkdirSync(folder, { recursive: true });
    await page.evaluate(async () => { await document.fonts.ready; });
    const { cssContentSize: { width, height } } = await page.call('Page.getLayoutMetrics');
    const { data } = await page.call('Page.captureScreenshot', {
        format: 'png', captureBeyondViewport: true, clip: { x: 0, y: 0, width, height, scale: 1 },
    });
    writeFileSync(join(folder, `${name}.png`), Buffer.from(data, 'base64'));
}

async function layout(page, dates, initialHeader) {
    for (const [width, dir, theme] of [[320, 'rtl', 'dark'], [390, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1280, 'rtl', 'light']]) {
        await page.call('Emulation.setDeviceMetricsOverride', { width, height: 900, mobile: false, deviceScaleFactor: 1 });
        await page.evaluate(theme => localStorage.setItem('faoxima_theme', theme), theme);
        const start = page.requests.length;
        const response = await page.navigate(repeat(origin, dates, { dimension: 'ignored', kind: 'ignored' }));
        assert.equal(response.status, 200);
        const model = await result(page);
        assert.deepEqual([model.there, model.current, model.buyers, model.share, model.counts],
            [true, 'خرید تکراری', '۱۰', '۳۰٫۰٪', ['۷', '۲', '۱']]);
        assert.match(model.denominator, /۳ از ۱۰ خریدار/);
        assert.match(model.quality, /۳ ردیف در بازه/);
        assert.match(model.quality, /۵ ردیف به‌دلیل تاریخ نامعتبر/);
        assert.equal(model.forbidden, false);
        assert.equal(model.leaks, false);
        assert.deepEqual(await header(page), initialHeader);
        const geometry = await page.evaluate(direction => {
            document.documentElement.dir = direction;
            document.getElementById('main-content').dir = direction;
            const main = document.querySelector('.aw-repeat');
            const cards = main.querySelectorAll('.aw-repeat__groups > div');
            return { theme: document.documentElement.dataset.theme, actual: getComputedStyle(main).direction,
                noOverflow: main.scrollWidth <= main.clientWidth && document.documentElement.scrollWidth <= innerWidth,
                order: Array.from(cards, rect => [rect.offsetLeft, rect.offsetTop]) };
        }, dir);
        assert.equal(geometry.noOverflow, true, `Report fits ${width}px`);
        assert.deepEqual([geometry.theme, geometry.actual], [theme, dir]);
        assert.ok(geometry.order[0][1] < geometry.order[1][1] ||
            (dir === 'rtl' ? geometry.order[0][0] > geometry.order[1][0] : geometry.order[0][0] < geometry.order[1][0]));
        const serviceCalls = () => page.requests.slice(start).filter(event => ['Fetch', 'XHR'].includes(event.type)
            || new URL(event.request.url).pathname === '/panel/ad_api.php')
            .map(event => new URL(event.request.url).pathname);
        for (let attempt = 0; attempt < 120 && !serviceCalls().length; attempt++) await new Promise(resolve => setTimeout(resolve, 25));
        assert.deepEqual(serviceCalls(), ['/panel/ad_api.php'], JSON.stringify({
            requests: page.requests.slice(start).map(event => [event.type, new URL(event.request.url).pathname]),
            ad: await page.evaluate(() => [document.getElementById('fxAdModalHost')?.dataset.endpoint, window.__fxAdModalState]),
            errors: page.errors,
        }));
        await screenshot(page, `exp032-${width}-${dir}-${theme}`);
    }
}

async function legacyParity(page, older, dates) {
    for (const tab of ['sales', 'manual_sales', 'payments', 'wallet', 'users', 'activity', 'cohorts']) {
        const body = target => target.evaluate(() => {
            const main = document.querySelector('main').cloneNode(true);
            main.querySelector('.aw-tabs a[href*="tab=repeat_purchases"]')?.remove();
            const clock = main.querySelector('.aw-cohorts__head > p bdi');
            if (clock) clock.textContent = 'observation-clock';
            return main.innerHTML.replace(/>\s+</g, '><');
        });
        await Promise.all([page.navigate(query(origin, tab, dates.from, dates.to)), older.navigate(query(baseline, tab, dates.from, dates.to))]);
        assert.deepEqual(await header(page), await header(older), `${tab} header parity`);
        assert.equal(await body(page), await body(older), `${tab} markup parity aside from the tab and observation clock`);
    }
    for (const download of ['csv', 'records']) {
        const output = (page, url) => page.evaluate(async path => {
            const response = await fetch(path);
            return [response.status, response.headers.get('Content-Disposition'), Array.from(new Uint8Array(await response.arrayBuffer()))];
        }, query(url, 'payments', dates.from, dates.to, { download }));
        const after = await output(page, origin);
        assert.equal(after[0], 200);
        assert.match(after[1], /attachment/);
        assert.deepEqual(after, await output(older, baseline));
    }
    console.log('EXP-032 baseline browser parity passed for seven prior tabs, shared headers and both payment CSV paths.');
}

async function main() {
    const dates = await (await fetch(`${origin}/fixture-dates.json`, { signal: AbortSignal.timeout(12000) })).json();
    const browser = await startBrowser();
    try {
        const page = await browser.tab();
        assert.equal((await login(page, origin)).status, 200);
        const initialHeader = await header(page);
        assert.match(initialHeader.tickets, /2/);
        assert.ok(Number(initialHeader.latest) > 0);
        assert.ok(initialHeader.tools.includes('inbound.php'));
        if (mode === 'unavailable') {
            assert.equal((await page.navigate(repeat(origin, dates))).status, 200);
            assert.ok(await page.evaluate(() => document.querySelector('[data-repeat-state=unavailable]') !== null && !document.querySelector('[data-repeat=buyers]')));
            assert.deepEqual(await header(page), initialHeader);
            assert.deepEqual(page.errors, []);
            await screenshot(page, 'exp032-unavailable');
            console.log('EXP-032 unavailable source browser state passed.');
            return;
        }
        await layout(page, dates, initialHeader);
        await page.navigate(query(origin, 'repeat_purchases', dates.empty, dates.empty));
        assert.ok(await page.evaluate(() => document.querySelector('[data-repeat-state=empty]') !== null));
        assert.deepEqual([(await result(page)).buyers, (await result(page)).share], ['۰', '—']);
        await screenshot(page, 'exp032-empty');
        await page.navigate(query(origin, 'repeat_purchases', dates.from, dates.from));
        assert.deepEqual([(await result(page)).buyers, (await result(page)).share], ['۱', '۰٫۰٪']);

        // Submit the real period form using the native Enter activation.
        assert.ok(await page.evaluate(date => {
            const form = document.querySelector('form.aw-filter');
            form.elements.from.value = date;
            form.elements.to.value = date;
            const submit = form.querySelector('button[type=submit]');
            submit.focus();
            return document.activeElement === submit;
        }, dates.jalali));
        await page.call('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13, text: '\r' });
        await page.call('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13 });
        const submitted = async () => page.evaluate(date => new URLSearchParams(location.search).get('from') === date && document.readyState === 'complete', dates.jalali);
        for (let attempt = 0; attempt < 160 && !await submitted(); attempt++) await new Promise(resolve => setTimeout(resolve, 25));
        assert.ok(await submitted(), await page.evaluate(() => location.href));
        assert.deepEqual([(await result(page)).buyers, (await result(page)).share], ['۱', '۰٫۰٪']);
        for (const extra of [{ view: 'records' }, { download: 'csv' }, { download: 'records' }, { download: 'other' }]) {
            const response = await page.navigate(repeat(origin, dates, extra));
            assert.equal(response.status, 400);
            assert.equal(Object.keys(response.headers).some(key => key.toLowerCase() === 'content-disposition'), false);
            assert.ok(await page.evaluate(() => document.querySelector('[role=alert]').textContent.includes('فقط به‌صورت خلاصه')));
        }
        await page.navigate(query(origin, 'repeat_purchases', '2025-02-31', dates.to));
        assert.ok(await page.evaluate(() => document.querySelector('[role=alert]') !== null && !document.querySelector('.aw-repeat')));
        for (const role of ['anonymous', 'support', 'seller']) {
            const guest = await browser.tab();
            await guest.navigate(`${origin}/fixture-dates.json`);
            const response = await guest.evaluate(async ({ role, path }) => {
                if (role !== 'anonymous') await fetch(`/panel/fixture-login.php?role=${role}`, { redirect: 'manual' });
                const denied = await fetch(path, { redirect: 'manual' });
                return { status: denied.status, redirected: denied.type === 'opaqueredirect', body: await denied.text() };
            }, { role, path: repeat(origin, dates) });
            if (role === 'anonymous') assert.equal(response.redirected, true);
            else assert.equal(response.status, 403);
            assert.doesNotMatch(response.body, /repeat-title|PrivateBuyer|data-repeat-group/);
            await guest.close();
        }
        assert.deepEqual(page.errors, []);
        if (baseline) {
            const older = await browser.tab();
            await login(older, baseline);
            await legacyParity(page, older, dates);
        }
        console.log('EXP-032 browser passed 4 layouts, keyboard date submission, empty/zero/invalid states, role and export gates, and actual report headers.');
    } finally {
        await browser.close();
    }
}

main().catch(error => { console.error(error); process.exitCode = 1; });
