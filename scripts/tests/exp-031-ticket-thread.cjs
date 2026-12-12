'use strict';

const assert = require('node:assert/strict');
const { EventEmitter, once } = require('node:events');
const { mkdir, readFile, writeFile } = require('node:fs/promises');
const { join } = require('node:path');
const { gzipSync } = require('node:zlib');

const threadAction = new Set(['ticket_thread', 'ticket_media', 'ticket_react', 'ticket_reply', 'ticket_close']);
const openId = 'Thread+123/نمونه';
const closedId = 'Closed-42';
const subject = 'گفتگوی آزمایشی / Connection';
const longText = `درود، پیام آزمایشی\n${'LongTrackingString1234567890'.repeat(12)}\n<strong>نمونه</strong>`;
const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZsAAAAASUVORK5CYII=', 'base64');
const webm = Buffer.from('GkXfo59ChoEBQveBAULygQRC84EIQoKEd2VibUKHgQJChYECGFOAZwEAAAAAAAHlEU2bdLpNu4tTq4QVSalmU6yBoU27i1OrhBZUrmtTrIHWTbuMU6uEElTDZ1OsggEjTbuMU6uEHFO7a1OsggHP7AEAAAAAAABZAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAVSalmsCrXsYMPQkBNgIxMYXZmNjEuNy4xMDNXQYxMYXZmNjEuNy4xMDNEiYhARAAAAAAAABZUrmvIrgEAAAAAAAA/14EBc8WIR/VjBfi0vgWcgQAitZyDdW5kiIEAhoVWX1ZQOYOBASPjg4QCYloA4JCwgRC6gRCagQJVsIRVuYEBElTDZ0B/c3OfY8CAZ8iZRaOHRU5DT0RFUkSHjExhdmY2MS43LjEwM3Nz2mPAi2PFiEf1YwX4tL4FZ8ilRaOHRU5DT0RFUkSHmExhdmM2MS4xOS4xMDEgbGlidnB4LXZwOWfIoUWjiERVUkFUSU9ORIeTMDA6MDA6MDAuMDQwMDAwMDAwAB9DtnWi54EAo52BAACAgkmDQgAA8AD2ADgkHBhKAAAwYAAAMGoAABxTu2uRu4+zgQC3iveBAfGCAajwgQM=', 'base64');
const uploads = ['keep-1.png', 'keep-2.png', 'keep-3.png', 'keep-4.png', 'keep-5.png'];
const trackingRoute = t => `#/tickets/${encodeURIComponent(t)}`;
const row = (page, id) => page.locator(`.tk-bubble-row[data-msg-id="${id}"]`);
const action = (page, id, type) => row(page, id).locator(`[data-act="${type}"]`);
const read = t => ({ method: 'GET', query: { actions: 'ticket_thread', t }, body: null });
const mediaRead = i => ({ method: 'GET', query: { actions: 'ticket_media', id: '2', i }, body: null });
const post = (name, body) => ({
    method: 'POST', query: { actions: name },
    body: Array.isArray(body) ? [['actions', name], ...body] : { actions: name, ...body },
});
const ok = obj => ({ status: 200, json: { status: true, obj } });
const error = status => ({ status, json: { status: false, msg: 'synthetic-private-upstream-detail' } });

function thread(tracking, { open = true, seen = false, reactions = [], media = [], empty = false } = {}) {
    return {
        tracking, department: 'پشتیبانی آزمایشی', subject: tracking === openId ? subject : `تیکت ${tracking}`,
        status: open ? 'Answered' : 'close', open, messages: empty ? [] : [
            { id: 1, sender: 'user', body: 'پیام اول', time: '1405/09/20 12:30', seen, media: [], reactions: [] },
            { id: 2, sender: 'admin', body: longText, time: '1405/09/20 12:31', media, reply_to: { id: 1, body: 'پیام اول' }, reactions },
        ],
    };
}

function gate() {
    let release;
    const response = new Promise(resolve => { release = resolve; });
    return { response, release };
}

function waitUntil(predicate) {
    return new Promise((resolve, reject) => {
        const deadline = Date.now() + 5000;
        function check() {
            if (predicate()) resolve();
            else if (Date.now() >= deadline) reject(new Error('Timed out waiting for fixture request'));
            else setTimeout(check, 15);
        }
        check();
    });
}

async function capture(page, name) {
    const dir = process.env.EXP031_THREAD_SCREENSHOTS;
    if (!dir) return;
    await mkdir(dir, { recursive: true });
    await page.evaluate(() => document.fonts.ready);
    await page.screenshot({ path: join(dir, `exp031-${name}.png`), fullPage: true, animations: 'disabled' });
}

async function fixture(browser, origin, respond, exercise, layout = {}) {
    const { width = 390, height = 900, dir = 'rtl', theme = 'dark' } = layout;
    const page = await browser.newPage({ viewport: { width, height }, reducedMotion: 'reduce' });
    const trace = [];
    const recorded = new EventEmitter();
    const failures = [];
    const external = [];
    const resources = [];
    page.on('request', request => resources.push(new URL(request.url()).pathname));
    page.setDefaultTimeout(7500);
    page.on('pageerror', err => failures.push(err.message));
    await page.clock.install({ time: new Date('2026-01-01T00:00:00Z') });
    await page.clock.pauseAt(new Date('2026-01-01T00:00:01Z'));
    await page.addInitScript(dir => {
        document.addEventListener('DOMContentLoaded', () => { document.documentElement.dir = dir; });
        Object.defineProperty(navigator, 'clipboard', { value: {
            writeText: async text => { window.fixtureClipboard = text; },
        } });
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
        if (!threadAction.has(query.actions)) {
            // Permit only fixture shell reads unrelated to the thread.
            if (request.method() === 'GET') return route.fallback();
            failures.push(`Unexpected API request: ${request.method()} ${request.url()}`);
            return route.abort();
        }
        try {
            assert.equal(request.headers().authorization, 'Bearer buyer');
            const method = request.method();
            let body = request.postDataBuffer();
            if (body && request.headers()['content-type'].startsWith('multipart/form-data;')) {
                const form = await new Response(body, { headers: request.headers() }).formData();
                body = await Promise.all([...form].map(async ([name, value]) => [name, typeof value === 'string'
                    ? value : { name: value.name, type: value.type, bytes: Buffer.from(await value.arrayBuffer()).toString('base64') }]));
            } else if (body) {
                body = JSON.parse(body);
            }
            const entry = { method, query, body };
            trace.push(entry);
            recorded.emit(String(trace.length));
            await route.fulfill(await respond(entry, trace));
        } catch (err) {
            failures.push(err.message);
            await route.abort().catch(() => {});
        }
    });
    const open = async t => {
        await page.goto(`${origin}/?experience-package=ticket-thread${trackingRoute(t)}`);
        await page.evaluate(async mode => {
            const theme = await import('/v1.3.5/theme.js?v=0.0.52');
            theme.applyMode(mode);
        }, theme);
    };
    const go = t => page.evaluate(hash => { location.hash = hash; }, trackingRoute(t));
    const waitForReads = async count => {
        if (trace.length < count) await once(recorded, String(count), { signal: AbortSignal.timeout(7500) });
    };
    try {
        const result = await exercise({ page, trace, open, go, resources, waitForReads });
        assert.deepEqual(failures, []);
        assert.deepEqual(external, []);
        return result;
    } finally {
        await page.close();
    }
}

async function chooseFile(page, name) {
    const file = page.waitForEvent('filechooser');
    await page.locator('#tk-reply-add-file').click();
    await (await file).setFiles({ name, mimeType: 'image/png', buffer: png });
    await page.getByText(name, { exact: true }).waitFor();
}

async function keyboardReactionScroll(browser, origin) {
    await fixture(browser, origin, ({ query }) => {
        const data = thread(query.t);
        const [customer, support] = data.messages;
        data.messages = [{ ...support, body: 'پاسخ اول' },
            ...Array.from({ length: 10 }, (_, index) => ({ ...customer, id: index + 10 }))];
        return ok(data);
    }, async ({ page, trace, open }) => {
        await open(openId);
        const react = action(page, 2, 'react');
        const messages = page.locator('#tk-msgs');
        const firstOption = page.locator('.tk-reaction-opt').first();
        await react.waitFor({ state: 'attached' });
        const offscreen = await react.evaluate(el => {
            const thread = document.getElementById('tk-msgs');
            thread.scrollTop = thread.scrollHeight;
            el.focus({ preventScroll: true });
            const start = thread.scrollTop;
            // Reveal the offscreen trigger inside the real Enter gesture. Chromium reports
            // the scroll asynchronously, after the click can already have opened the picker.
            el.addEventListener('keydown', () => {
                el.scrollIntoView({ block: 'nearest', behavior: 'instant' });
            }, { once: true });
            thread.addEventListener('scroll', event => {
                if (event.isTrusted && thread.scrollTop < start) thread.dataset.activationScroll = 'delivered';
            });
            return el.getBoundingClientRect().bottom < thread.getBoundingClientRect().top;
        });
        assert.ok(offscreen, 'Keyboard activation starts with the trigger outside the message viewport');
        await page.keyboard.press('Enter');
        await page.waitForFunction(() => document.getElementById('tk-msgs').dataset.activationScroll === 'delivered');
        assert.equal(await react.getAttribute('aria-expanded'), 'true', 'The delayed reveal notification must leave the picker open');
        assert.ok(await firstOption.evaluate(el => el === document.activeElement));
        await page.keyboard.press('Escape');
        assert.equal(await react.getAttribute('aria-expanded'), 'false');
        assert.ok(await react.evaluate(el => el === document.activeElement));

        await page.keyboard.press('Enter');
        assert.equal(await react.getAttribute('aria-expanded'), 'true');
        await messages.evaluate(el => { el.scrollTop = el.scrollHeight; });
        await firstOption.waitFor({ state: 'detached' });
        assert.equal(await react.getAttribute('aria-expanded'), 'false');
        assert.ok(await react.evaluate(el => el === document.activeElement));
        assert.deepEqual(trace, [read(openId)]);
    }, { width: 320, height: 650 });
}

async function actionParity(browser, origin, baseline) {
    let closed = false;
    let failed = false;
    let reactions = [];
    const media = [{ type: 'photo' }, { type: 'video' }, { type: 'photo' }];
    return fixture(browser, origin, entry => {
        switch (entry.query.actions) {
        case 'ticket_thread': return ok(thread(entry.query.t, { open: !closed, seen: true, reactions, media }));
        case 'ticket_media':
            if (entry.query.i === '0') return { status: 200, contentType: 'image/png', body: png };
            if (entry.query.i === '1') return { status: 200, contentType: 'video/webm', body: webm };
            return error(404);
        case 'ticket_react':
            reactions = entry.body.emoji ? [{ emoji: entry.body.emoji, mine: true }] : [];
            return ok({ reactions });
        case 'ticket_reply':
            if (!failed) { failed = true; return error(503); }
            return ok({ message: 'پاسخ آزمایشی ثبت شد' });
        case 'ticket_close': closed = true; return ok({ message: 'گفتگو بسته شد' });
        }
    }, async ({ page, trace, open }) => {
        await open(openId);
        await row(page, 2).locator('.tk-thumb img').waitFor();
        await row(page, 2).locator('.tk-thumb video').waitFor();
        await waitUntil(() => trace.length === 4);
        const photo = row(page, 2).locator('.tk-thumb').first();
        const video = row(page, 2).locator('.tk-thumb').nth(1);
        if (baseline) {
            await photo.click();
            await page.locator('#tk-lb-x').click();
            await video.click();
            await page.locator('#tk-lb video[controls]').waitFor();
            await page.locator('#tk-lb-x').click();
        } else {
            await photo.press('Enter');
            await page.getByRole('dialog', { name: 'نمایش پیوست' }).waitFor();
            await page.keyboard.press('Escape');
            assert.ok(await photo.evaluate(el => el === document.activeElement));
            const unavailable = row(page, 2).getByRole('button', { name: 'پیوست در دسترس نیست' });
            await unavailable.waitFor();
            assert.equal(await unavailable.getAttribute('aria-busy'), null);
            await video.press('Enter');
            await page.locator('#tk-lb video[controls]').waitFor();
            await page.getByRole('button', { name: 'بستن پیوست' }).press('Enter');
            assert.ok(await video.evaluate(el => el === document.activeElement));
        }
        await action(page, 2, 'copy').click();
        await page.waitForFunction(value => window.fixtureClipboard === value, longText, { polling: 'raf' });
        assert.equal(await action(page, 1, 'react').count(), 0);
        const react = action(page, 2, 'react');
        if (!baseline) {
            await react.press('Enter');
            assert.equal(await react.getAttribute('aria-expanded'), 'true');
            await page.keyboard.press('Escape');
            assert.ok(await react.evaluate(el => el === document.activeElement));
        }
        // Scroll the anchor into view before opening. The existing picker dismisses on scroll.
        await react.scrollIntoViewIfNeeded();
        await react.click();
        const firstOption = page.locator('.tk-reaction-opt').first();
        if (!baseline) assert.ok(await firstOption.evaluate(el => el === document.activeElement));
        await firstOption.click();
        await row(page, 2).locator('.tk-reaction-chip.is-mine').waitFor();
        await waitUntil(() => trace.length === 8);
        await react.scrollIntoViewIfNeeded();
        await react.click();
        await firstOption.click();
        await row(page, 2).locator('.tk-reactions').waitFor({ state: 'detached' });
        await waitUntil(() => trace.length === 12);
        await action(page, 2, 'reply').click();
        const reply = page.locator('#tk-reply');
        assert.ok(await reply.evaluate(el => el === document.activeElement));
        await page.locator('#tk-reply-cancel').click();
        assert.equal(await page.locator('#tk-reply-preview').isVisible(), false);
        const send = page.locator('#tk-reply-send');
        await send.click();
        assert.equal(trace.length, 12);
        await action(page, 2, 'reply').click();
        await reply.fill('  پاسخ آزمایشی  ');
        await chooseFile(page, 'remove.png');
        await page.getByRole('button', { name: 'حذف فایل' }).click();
        for (const file of uploads) await chooseFile(page, file);
        assert.equal(await page.locator('#tk-reply-add-file').isVisible(), false);
        await send.click();
        await page.getByText('synthetic-private-upstream-detail', { exact: true }).waitFor();
        assert.equal(await reply.inputValue(), '  پاسخ آزمایشی  ');
        assert.equal(await page.locator('.tk-file-input').count(), 5);
        await page.clock.runFor(1000);
        assert.equal(trace.length, 13, 'A failed command should wait for an explicit new click');
        await send.click();
        await page.getByText('پاسخ آزمایشی ثبت شد', { exact: true }).waitFor();
        await page.locator('#tk-close').waitFor();
        await waitUntil(() => trace.length === 18);
        await page.locator('#tk-close').click();
        await page.locator('.tk-closed-note').waitFor();
        assert.equal(await reply.count(), 0);
        assert.equal(await send.count(), 0);
        assert.equal(await page.locator('#tk-close').count(), 0);
        assert.equal(await action(page, 2, 'react').count(), 1);
        assert.equal(await action(page, 1, 'reply').count(), 1);
        assert.equal(await action(page, 1, 'copy').count(), 1);
        await waitUntil(() => trace.length === 23);
        const multipart = [['t', openId], ['text', 'پاسخ آزمایشی'], ['reply_to_id', '2'],
            ...uploads.map(name => ['media[]', { name, type: 'image/png', bytes: png.toString('base64') }])];
        const detail = [read(openId), mediaRead('0'), mediaRead('1'), mediaRead('2')];
        assert.deepEqual(trace, [...detail,
            post('ticket_react', { message_id: '2', emoji: '👍' }), ...detail.slice(1),
            post('ticket_react', { message_id: '2', emoji: '' }), ...detail.slice(1),
            post('ticket_reply', multipart), post('ticket_reply', multipart), ...detail,
            post('ticket_close', [['t', openId]]), ...detail]);
        return trace;
    });
}

async function readStates(browser, origin) {
    const first = gate();
    const retry = gate();
    let attempts = 0;
    await fixture(browser, origin, ({ query }) => {
        switch (query.t) {
        case 'Retry': return ++attempts === 1 ? first.response : retry.response;
        case 'Missing': return error(404);
        case 'Empty': return ok(thread(query.t, { empty: true }));
        default: throw new Error(`Unexpected tracking ID ${query.t}`);
        }
    }, async ({ page, trace, open, go }) => {
        const title = page.locator('#tk-thread-title');
        await open('Retry');
        await page.getByRole('status').getByText('در حال بارگذاری گفتگو').waitFor();
        assert.equal(await page.locator('#tk-thread-retry').count(), 0);
        await capture(page, 'loading-390-rtl-dark');
        first.release(error(503));
        await page.getByRole('alert').getByText('گفتگو بارگذاری نشد').waitFor();
        assert.equal(await page.getByText('synthetic-private-upstream-detail').count(), 0);
        await page.clock.runFor(8000);
        assert.deepEqual(trace, [read('Retry')], 'Initial read error never polls or retries on its own');
        await capture(page, 'error-390-rtl-dark');
        await page.getByRole('button', { name: 'تلاش مجدد' }).press('Enter');
        await page.getByRole('status').getByText('در حال بارگذاری گفتگو').waitFor();
        assert.ok(await title.evaluate(el => el === document.activeElement));
        retry.release(ok(thread('Retry')));
        await page.getByRole('heading', { name: 'تیکت Retry' }).waitFor();
        assert.ok(await title.evaluate(el => el === document.activeElement));
        await go('Missing');
        await page.getByRole('status').getByText('تیکت در دسترس نیست').waitFor();
        assert.equal(await page.getByRole('link', { name: 'فهرست تیکت‌ها' }).getAttribute('href'), '#/tickets');
        assert.equal(await page.locator('#tk-thread-retry').count(), 0);
        await capture(page, 'unavailable-390-rtl-dark');
        await go('Empty');
        await page.getByRole('status').getByText('هنوز پیامی در این گفتگو نیست.').waitFor();
        assert.equal(await page.locator('#tk-reply').isVisible(), true);
        assert.deepEqual(trace, [read('Retry'), read('Retry'), read('Missing'), read('Empty')]);
        await capture(page, 'empty-390-rtl-dark');
    });
}

async function observeReceiptPolls(page) {
    const events = new Map();
    const observed = new EventEmitter();
    await page.exposeFunction('ticketPollObserved', (event, at) => {
        events.set(event, at);
        observed.emit(event, at);
    });
    await page.evaluate(() => {
        const startInterval = window.setInterval;
        const clearInterval = window.clearInterval;
        const timers = new Map();
        let sequence = 0;
        window.setInterval = (callback, period, ...args) => {
            if (callback.name !== 'refreshReceipts') return startInterval(callback, period, ...args);
            const poll = ++sequence;
            let calls = 0;
            const timer = startInterval(async (...params) => {
                const call = ++calls;
                void window.ticketPollObserved(`run:${poll}:${call}`, Date.now());
                try {
                    await callback(...params);
                } finally {
                    void window.ticketPollObserved(`settled:${poll}:${call}`, Date.now());
                }
            }, period, ...args);
            timers.set(timer, poll);
            void window.ticketPollObserved(`scheduled:${poll}`, { at: Date.now(), period });
            return timer;
        };
        window.clearInterval = timer => {
            clearInterval(timer);
            if (timers.has(timer)) {
                void window.ticketPollObserved(`cleared:${timers.get(timer)}`, Date.now());
                timers.delete(timer);
            }
        };

        // The initial load isn't an interval callback. Let the application's response
        // continuations drain after reading the held body, without moving the fake clock.
        const readText = Response.prototype.text;
        Response.prototype.text = async function (...args) {
            const body = await readText.apply(this, args);
            const query = new URL(this.url).searchParams;
            if (query.get('actions') === 'ticket_thread' && query.get('t') === 'Slow') {
                const { port1, port2 } = new MessageChannel();
                port1.onmessage = () => {
                    void window.ticketPollObserved('initial-settled', Date.now());
                    port1.close();
                    port2.close();
                };
                port2.postMessage(null);
            }
            return body;
        };
    });
    return async event => {
        if (events.has(event)) return events.get(event);
        const [at] = await once(observed, event, { signal: AbortSignal.timeout(7500) });
        return at;
    };
}

async function staleReads(browser, origin) {
    const slowRoute = gate();
    const oldPoll = gate();
    const newPoll = gate();
    const detachedPoll = gate();
    let pollCount = 0;
    await fixture(browser, origin, ({ query }) => {
        if (query.t === 'Slow') return slowRoute.response;
        if (query.t === closedId) return ok(thread(closedId, { open: false, seen: true }));
        switch (++pollCount) {
        case 1: return ok(thread(openId));
        case 2: return oldPoll.response;
        case 3: return newPoll.response;
        case 4: return detachedPoll.response;
        default: return error(503);
        }
    }, async ({ page, trace, open, go, waitForReads }) => {
        const observeOldBody = () => page.evaluate(() => {
            window.oldThreadBody = document.getElementById('tk-body');
            window.oldThreadWrites = 0;
            new MutationObserver(records => { window.oldThreadWrites += records.length; })
                .observe(window.oldThreadBody, { attributes: true, childList: true, subtree: true, characterData: true });
        });
        await open('Slow');
        await waitForReads(1);
        const observe = await observeReceiptPolls(page);
        const assertBoundary = async (sequence, schedule, number, before) => {
            assert.equal(schedule.period, 4000);
            const due = schedule.at + 4000 * number;
            const now = await page.evaluate(() => Date.now());
            assert.ok(now < due, 'The fixture must exercise the pre-poll boundary');
            await page.clock.runFor(due - now - 1);
            assert.equal(trace.length, before, 'No additional read before the scheduled poll');
            await page.clock.runFor(1);
            assert.equal(await observe(`run:${sequence}:${number}`), due, 'Poll starts at its exact scheduled time');
            await waitForReads(before + 1);
        };
        await observeOldBody();
        await go(openId);
        const openSchedule = await observe('scheduled:1');
        await row(page, 1).waitFor();
        slowRoute.release(ok(thread('Slow')));
        await observe('initial-settled');
        assert.equal(await page.evaluate(() => window.oldThreadBody.isConnected), false);
        assert.equal(await page.evaluate(() => window.oldThreadWrites), 0, 'Late initial read must leave the detached thread untouched');
        assert.equal(await page.getByRole('heading', { name: subject }).count(), 1);
        const reply = page.getByRole('textbox', { name: 'متن پاسخ' });
        await reply.fill('پیش‌نویس');
        assert.deepEqual(trace, [read('Slow'), read(openId)]);
        await assertBoundary(1, openSchedule, 1, 2);
        await assertBoundary(1, openSchedule, 2, 3);
        newPoll.release(ok(thread(openId, { seen: true, reactions: [{ emoji: '👍', mine: true }] })));
        await observe('settled:1:2');
        await row(page, 1).getByText('دیده‌شده توسط پشتیبانی').waitFor();
        oldPoll.release(ok(thread(openId, { seen: false, reactions: [{ emoji: '😢', mine: true }] })));
        await observe('settled:1:1');
        assert.equal(await row(page, 1).locator('.tk-receipt.is-seen').count(), 1);
        assert.equal(await row(page, 2).locator('.tk-reaction-chip').getAttribute('data-emoji'), '👍');
        assert.equal(await reply.inputValue(), 'پیش‌نویس');
        assert.ok(await reply.evaluate(el => el === document.activeElement));
        await observeOldBody();
        await assertBoundary(1, openSchedule, 3, 4);
        await go(closedId);
        const closedSchedule = await observe('scheduled:2');
        assert.ok(await observe('cleared:1') <= closedSchedule.at, 'Navigation clears the previous thread poll');
        await page.locator('.tk-closed-note').waitFor();
        detachedPoll.release(ok(thread(openId, { seen: false, reactions: [] })));
        await observe('settled:1:3');
        assert.equal(await page.evaluate(() => window.oldThreadWrites), 0, 'Late polling result must leave the detached thread untouched');
        await assertBoundary(2, closedSchedule, 1, 6);
        await observe('settled:2:1');
        assert.deepEqual(trace, [read('Slow'), read(openId), read(openId), read(openId), read(openId), read(closedId), read(closedId)]);
        await capture(page, 'closed-390-rtl-dark');
    });
}

async function layouts(browser, origin, baseline) {
    const output = [];
    for (const [width, height, dir, theme] of [[320, 650, 'rtl', 'dark'], [390, 844, 'ltr', 'light'], [1280, 900, 'rtl', 'light'], [1280, 900, 'ltr', 'dark']]) {
        const measurement = await fixture(browser, origin, ({ query }) => ok(thread(query.t)), async ({ page, trace, open, resources }) => {
            await open(openId);
            await row(page, 2).waitFor();
            await page.evaluate(() => document.fonts.ready);
            assert.deepEqual(trace, [read(openId)]);
            assert.deepEqual(await page.locator('html').evaluate(el => [el.dir, el.dataset.theme]), [dir, theme]);
            assert.equal(await row(page, 2).locator('strong').count(), 0);
            await capture(page, `${baseline ? 'baseline' : 'candidate'}-${width}-${dir}-${theme}`);
            if (!baseline) {
                assert.equal(await page.getByRole('heading', { level: 1, name: subject }).count(), 1);
                assert.equal(await page.getByRole('listitem').count(), 2);
                assert.equal(await page.getByRole('textbox', { name: 'متن پاسخ' }).getAttribute('maxlength'), '2000');
                assert.equal(await row(page, 2).locator('.tk-message-text').textContent(), longText);
                assert.ok(await page.locator('html').evaluate(el => el.scrollWidth <= el.clientWidth + 1));
                assert.ok(await page.locator('#tk-msgs').evaluate(el => el.scrollWidth <= el.clientWidth + 1));
                assert.ok(await page.locator('#tk-reply-send').evaluate(el => el.getBoundingClientRect().height >= 44));
                await page.getByRole('region', { name: 'پیام‌ها' }).press('Tab');
                const focusedAction = action(page, 1, 'reply');
                assert.ok(await focusedAction.evaluate(el => el === document.activeElement && getComputedStyle(el).outlineStyle !== 'none'));
                const x = await page.locator('.tk-bubble-wrap').evaluateAll(elements => elements.map(el => el.getBoundingClientRect().x));
                assert.ok(dir === 'rtl' ? x[0] > x[1] : x[0] < x[1]);
                const send = page.locator('#tk-reply-send');
                await send.evaluate(el => el.scrollIntoView({ block: 'center' }));
                assert.ok(await send.evaluate(el => {
                    const rect = el.getBoundingClientRect();
                    return el.contains(document.elementFromPoint(rect.x + rect.width / 2, rect.y + rect.height / 2));
                }));
                if (width === 320) await capture(page, 'composer-320-rtl-dark');
            }
            const moduleLoads = resources.filter(path => path.endsWith('/ticket-thread-view.js')).length;
            assert.equal(moduleLoads, baseline ? 0 : 1);
            return { width, dir, theme, totalRequests: resources.length, apiReads: trace.length, moduleLoads };
        }, { width, height, dir, theme });
        output.push(measurement);
    }
    return output;
}

async function payloadSizes(baseline) {
    const root = process.env.MINIAPP_TEST_APP_ROOT || join(__dirname, '../..');
    const paths = ['v1.3.5/pages/tickets.js', 'css/app.css'];
    if (!baseline) paths.push('v1.3.5/ticket-thread-view.js');
    const files = await Promise.all(paths.map(async path => {
        const buffer = await readFile(join(root, 'app/assets', path));
        return { path, bytes: buffer.length, gzip: gzipSync(buffer).length };
    }));
    return files;
}

async function testTicketThread(browser, origin, baseline = false) {
    if (process.env.EXP031_THREAD_STALE_ONLY) {
        await staleReads(browser, origin);
        return;
    }
    if (!baseline) await keyboardReactionScroll(browser, origin);
    const wire = await actionParity(browser, origin, baseline);
    const measurements = await layouts(browser, origin, baseline);
    await fixture(browser, origin, entry => {
        throw new Error(`Ticket list should leave detail idle: ${entry.query.actions}`);
    }, async ({ page, resources }) => {
        await page.goto(`${origin}/?experience-package=ticket-context&ticket-context=standard#/tickets`);
        await page.locator('#tk-list .tk-ticket-row').first().waitFor();
        assert.equal(resources.filter(path => path.endsWith('/ticket-thread-view.js')).length, 0);
    });
    if (!baseline) {
        await readStates(browser, origin);
        await staleReads(browser, origin);
    }
    const result = { wire, measurements, files: await payloadSizes(baseline) };
    if (process.env.EXP031_THREAD_TRACE) await writeFile(process.env.EXP031_THREAD_TRACE, JSON.stringify(result, null, 2) + '\n');
    console.log(`EXP-031 ${baseline ? 'base' : 'candidate'}: ${wire.length} exact action and media requests, ${measurements.length} layout fixtures${baseline ? '' : ', 4 read states and deferred route/poll checks'}.`);
    console.log(`EXP-031 measured resources: ${JSON.stringify(measurements)}; payload: ${JSON.stringify(result.files)}.`);
}

module.exports = { testTicketThread };
