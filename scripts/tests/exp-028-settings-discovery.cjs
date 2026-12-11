'use strict';

const assert = require('node:assert/strict');
const { mkdir, writeFile } = require('node:fs/promises');
const { join } = require('node:path');
const { gzipSync } = require('node:zlib');

const input = page => page.locator('#hdrSearchInput');
const links = page => page.locator('#hdrSearchResults .hdr-search__res--setting');
const status = page => page.locator('#hdrSearchStatus');
const index = page => page.locator('#panelSettingsFieldIndex');
const editor = page => page.locator('#main-content .aw-editor');
const screenshots = process.env.FAOXIMA_SETTINGS_SCREENSHOTS;
const messageLimit = 'settings.php?section=bot#settings-field-bot-message-limit';
const messageWindow = 'settings.php?section=bot#settings-field-bot-message-window';
const financeLimit = 'finance.php?section=limits#settings-field-limits-zarinpal';
const financeMaximum = 'finance.php?section=limits#settings-field-limits-zarinpal-maximum';
const financeSection = 'finance.php?section=limits#settings-section-limits';

async function screenshot(page, name) {
    if (!screenshots) return;
    await mkdir(screenshots, {recursive: true});
    await page.evaluate(() => document.fonts.ready);
    await page.screenshot({path: join(screenshots, `exp028-${name}.png`), animations: 'disabled'});
}

async function openSearch(page) {
    if (await page.locator('#hdrSearchMob').isVisible()) {
        if (!(await input(page).isVisible())) await page.locator('#hdrSearchMob').click();
    } else await input(page).focus();
}

async function search(page, expression, href) {
    await openSearch(page);
    await input(page).fill(expression);
    if (!href) return;
    const result = links(page).and(page.locator(`[href="${href}"]`));
    await result.waitFor();
    return result;
}

async function expectFocus(control) {
    await control.waitFor();
    const page = control.page();
    const handle = await control.elementHandle();
    try {
        await page.waitForFunction(node => document.activeElement === node, handle, {timeout: 7500});
    } catch (error) {
        const active = await page.evaluate(() => `${document.activeElement?.tagName}#${document.activeElement?.id}`);
        throw new Error(`Expected focus at ${page.url()}, active: ${active}`, {cause: error});
    } finally {
        await handle.dispose();
    }
}

async function checkJump(page, href, field, expectedValue) {
    const target = editor(page).locator('#' + href.split('#')[1]);
    const control = target.locator(`input:not([type="hidden"])[name="settings[${field}]"]`);
    await expectFocus(control);
    assert.equal(await control.inputValue(), expectedValue);
    assert.ok(await target.evaluate(node => node.closest('details').open));
    assert.ok(await control.evaluate(node => {
        const rect = node.getBoundingClientRect();
        return rect.top >= document.querySelector('.app-header').getBoundingClientRect().bottom && rect.bottom <= innerHeight;
    }));
}

function checkIndex(entries) {
    assert.ok(entries.length > 40);
    const hrefs = new Set(entries.map(entry => entry.url));
    assert.equal(hrefs.size, entries.length);
    for (const {url, title, section, aliases, ...rest} of entries) {
        assert.match(url, /^(settings|finance)\.php\?section=[a-z]+#settings-(field|section)-[a-z][a-z0-9-]*$/);
        assert.ok(title.length && section.length);
        if (aliases !== undefined) assert.ok(Array.isArray(aliases) && aliases.every(alias => typeof alias === 'string' && alias.length));
        assert.deepEqual(rest, {});
    }
    for (const href of [messageLimit, messageWindow, financeLimit, financeMaximum, financeSection]) assert.ok(hrefs.has(href));
    const methods = entries.filter(entry => entry.url.includes('#settings-field-limits-') && !entry.url.includes('limits-wallet-'));
    assert.equal(methods.length, 30, 'Both bounds of all 15 existing payment methods have a destination');
    assert.doesNotMatch(JSON.stringify(entries), /fixture-private|api_plisio|کلید Plisio|شناسهٔ پذیرنده|شناسهٔ عددی|NamePay|antispam_msg_count|section=(?:keys|topics)/i);
}

async function takeFormTrace(page) {
    const trace = [];
    for (const route of ['settings.php?section=bot', 'settings.php?section=app', 'finance.php?section=limits', 'finance.php?section=keys']) {
        assert.equal((await page.goto(route)).status(), 200);
        trace.push(await editor(page).locator('form.aw-sheet').evaluate(form => ({
            action: form.getAttribute('action'), method: form.method,
            fields: [...new FormData(form)].filter(([name]) => name.startsWith('settings[')),
        })));
    }
    return trace;
}

async function measure(page) {
    await openSearch(page);
    const timing = await page.evaluate(() => {
        const input = document.getElementById('hdrSearchInput');
        const expressions = ['سقف پیام ضد هرزنامه', 'حداقل مبلغ زرين پال', 'تنظیمات پرداخت', 'عبارت ناموجود'];
        const samples = [];
        for (let run = 0; run < 30; run++) {
            const start = performance.now();
            input.value = expressions[run % expressions.length];
            input.dispatchEvent(new Event('input', {bubbles: true}));
            document.getElementById('hdrSearchResults').getBoundingClientRect();
            if (run >= 5) samples.push(performance.now() - start);
        }
        return samples.sort((a, b) => a - b);
    });
    assert.ok(timing[12] <= 25, `settings search median ${timing[12]} ms`);
    return {median: timing[12], p95: timing[23]};
}

async function checkNativeControls(page) {
    const cardMode = 'finance.php?section=cards#settings-field-cards-display';
    const card = await search(page, 'انتخاب کارت', cardMode);
    await card.press('Enter');
    await page.waitForURL('**/' + cardMode);
    const select = editor(page).locator('#settings-field-cards-display select[name="settings[card_display_mode]"]');
    await expectFocus(select);
    assert.equal(await select.inputValue(), 'random');

    const autoConfirm = 'finance.php?section=cards#settings-field-cards-auto-confirm';
    const toggle = await search(page, 'تایید خودکار رسید پس از مهلت', autoConfirm);
    await toggle.press('Enter');
    await page.waitForURL('**/' + autoConfirm);
    const check = editor(page).locator('#settings-field-cards-auto-confirm input[type="checkbox"]');
    await expectFocus(check);
    assert.ok(await check.isChecked());

    const wallet = 'finance.php?section=limits#settings-field-limits-wallet-minimum';
    const group = await search(page, 'حداقل شارژ کیف پول', wallet);
    await group.press('Enter');
    await page.waitForURL('**/' + wallet);
    const firstAmount = editor(page).locator('#settings-field-limits-wallet-minimum fieldset input[name="settings[minbalance][f]"]');
    await expectFocus(firstAmount);
    assert.equal(await firstAmount.inputValue(), '1000');

    await page.goto('finance.php?section=crypto#settings-field-crypto-visibility');
    const disabledMethod = editor(page).locator('#settings-field-crypto-visibility input[type="checkbox"]');
    await expectFocus(disabledMethod);
    assert.equal(await disabledMethod.isChecked(), false);

    await page.goto('settings.php?section=schedule#settings-field-schedule-volume-warning');
    await expectFocus(editor(page).locator('h2#settings-section-schedule'));
    assert.equal(await editor(page).locator('form.aw-sheet').count(), 0);
}

async function checkExpandedDestinations(page, entries, requireRendered = false) {
    const routes = new Map();
    for (const item of entries) {
        const [route, fragment] = item.url.split('#');
        if (!routes.has(route)) routes.set(route, []);
        routes.get(route).push(fragment);
    }
    for (const [route, fragments] of routes) {
        assert.equal((await page.goto(route)).status(), 200);
        const checked = await page.evaluate(async ({fragments, requireRendered}) => {
            const main = document.querySelector('#main-content .aw-editor');
            const heading = main.querySelector('h2[data-settings-anchor]');
            const status = main.querySelector('[data-settings-destination-status]');
            const checks = [];
            for (const fragment of fragments) {
                const changed = new Promise((resolve, reject) => {
                    const timer = setTimeout(() => reject(new Error(`Missing hashchange for ${fragment}`)), 2500);
                    window.addEventListener('hashchange', () => { clearTimeout(timer); resolve(); }, {once: true});
                });
                location.hash = fragment;
                await changed;
                const anchor = document.getElementById(fragment);
                const expected = anchor?.querySelector('input:not([type="hidden"]):not([type="password"]):enabled, select:enabled') || anchor || heading;
                checks.push([fragment, document.activeElement === expected, status.hidden === Boolean(anchor), !requireRendered || Boolean(anchor)]);
            }
            return checks;
        }, {fragments, requireRendered});
        assert.deepEqual(checked, fragments.map(fragment => [fragment, true, true, true]), route);
    }
}

async function checkDiscovery(page, width, dir, theme) {
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    assert.deepEqual(await page.locator('html').evaluate(node => [node.dir, node.dataset.theme]), [dir, theme]);
    assert.equal(await index(page).count(), 1, 'The header publishes its filtered settings destinations');
    const raw = await index(page).textContent();
    const entries = JSON.parse(raw);
    checkIndex(entries);
    const bytes = gzipSync(raw, {level: 9}).length;
    assert.ok(bytes <= 4096, `settings display index gzip budget: ${bytes}`);
    await page.waitForLoadState('networkidle');

    const lookups = [];
    const record = request => lookups.push(request.method() + ' ' + request.url());
    page.on('request', record);
    const timing = await measure(page);
    const first = await search(page, 'سَقف پيام ضدّ هرزنامه', messageLimit);
    assert.equal(await first.locator('strong').textContent(), 'سقف پیام ضد هرزنامه');
    assert.equal(await first.locator('small').textContent(), 'ربات و ثبت‌نام');
    assert.match(await status(page).textContent(), /مقصد تنظیمات پیدا شد/);
    assert.ok(await page.locator('#hdrSearchPopup').evaluate(node => {
        const rect = node.getBoundingClientRect();
        return rect.left >= 0 && rect.right <= innerWidth && document.documentElement.scrollWidth <= innerWidth;
    }));
    assert.ok((await first.boundingBox()).height >= 44);
    await input(page).press('ArrowDown');
    await expectFocus(first);
    if (width === 390 || width === 1440) await screenshot(page, `${width}-${dir}-${theme}-results`);
    assert.deepEqual(lookups, [], 'Local filtering and keyboard selection require no requests');
    page.off('request', record);

    const writes = [];
    page.on('request', request => { if (request.method() !== 'GET') writes.push(request.url()); });
    const navigation = page.waitForRequest(request => request.isNavigationRequest() && new URL(request.url()).pathname.endsWith('/settings.php'));
    await first.press('Enter');
    const get = await navigation;
    assert.equal(get.method(), 'GET');
    assert.equal(new URL(get.url()).search, '?section=bot');
    await page.waitForURL('**/' + messageLimit);
    await checkJump(page, messageLimit, 'antispam_msg_count', '42');
    if (width === 390 || width === 1440) await screenshot(page, `${width}-${dir}-${theme}-destination`);
    assert.equal(await page.locator('#hdrSearchPopup').isVisible(), false);

    const second = await search(page, 'بازه شمارش پيام', messageWindow);
    const samePage = [];
    const documentRequest = request => { if (request.isNavigationRequest()) samePage.push(request.url()); };
    page.on('request', documentRequest);
    await second.press('Enter');
    await page.waitForURL('**/' + messageWindow);
    await checkJump(page, messageWindow, 'antispam_seconds', '63');
    await editor(page).locator('details.aw-sheet__group--advanced').evaluate(details => { details.open = false; });
    const repeat = await search(page, 'بازه شمارش پيام', messageWindow);
    await repeat.press('Enter');
    await checkJump(page, messageWindow, 'antispam_seconds', '63');
    page.off('request', documentRequest);
    assert.deepEqual(samePage, [], 'Same-section fragment links do not reload the document');

    const limit = await search(page, 'حداقل مبلغ زرين پال', financeLimit);
    await limit.press('Enter');
    await page.waitForURL('**/' + financeLimit);
    await checkJump(page, financeLimit, 'minbalancezarinpal', '12000');
    const section = await search(page, 'سقف و کف مبلغ', financeSection);
    await section.press('Enter');
    await page.waitForURL('**/' + financeSection);
    await expectFocus(editor(page).locator('h2#settings-section-limits'));

    const missing = await search(page, 'ایموجی‌های پرمیوم', 'settings.php?section=app#settings-field-app-premium-emoji');
    await missing.press('Enter');
    await page.waitForURL('**/settings.php?section=app#settings-field-app-premium-emoji');
    await expectFocus(editor(page).locator('h2#settings-section-app'));
    assert.equal(await editor(page).locator('#settings-field-app-premium-emoji').count(), 0);
    assert.equal(await editor(page).locator('[data-settings-destination-status]').innerText(), 'این گزینه در تنظیمات فعلی در دسترس نیست.');

    await search(page, 'Maximum ZarinPal', financeMaximum);
    await input(page).press('Enter');
    await page.waitForURL('**/' + financeMaximum);
    await expectFocus(editor(page).locator('h2#settings-section-limits'));
    assert.ok(await editor(page).locator('[data-settings-destination-status]').isVisible());

    await search(page, 'Minimum ZarinPal', financeLimit);
    await input(page).press('Enter');
    await page.waitForURL('**/' + financeLimit);
    await checkJump(page, financeLimit, 'minbalancezarinpal', '12000');
    assert.equal(await editor(page).locator('[data-settings-destination-status]').isVisible(), false);

    const gateway = await search(page, 'درگاه‌ها زرین پال', 'finance.php?section=payments#settings-field-payment-zarinpal');
    assert.equal(await gateway.locator('small').textContent(), 'درگاه‌ها');
    await search(page, 'زرین‌پال');
    assert.ok(await links(page).count() > 1, 'Ambiguous method names retain related controls with section context');

    for (const phrase of ['no-match-028', 'کلید Plisio', 'fixture-private-contact', 'fixture-private-token', 'شناسه عددی گروه گزارش']) {
        await search(page, phrase);
        assert.equal(await links(page).count(), 0);
    }
    assert.match(await status(page).textContent(), /ابزاری با این عبارت پیدا نشد/);
    await input(page).press('Escape');
    assert.equal(await page.locator('#hdrSearchPopup').isVisible(), false);
    await page.goto('settings.php?section=bot#settings-field-unknown');
    assert.equal(await page.evaluate(() => document.activeElement === document.body), true);
    assert.equal(await editor(page).locator('details.aw-sheet__group--advanced').evaluate(details => details.open), false);
    if (width === 1440) {
        await checkNativeControls(page);
        await checkExpandedDestinations(page, entries);
    } else if (width === 390) {
        await checkExpandedDestinations(page, entries.filter(entry => entry.url.includes('?section=limits#')));
    }
    assert.deepEqual(writes, [], 'Deep links neither submit settings forms nor perform search POSTs');
    assert.deepEqual(errors, []);
    return {count: entries.length, raw: Buffer.byteLength(raw), bytes, ...timing};
}

async function checkRestricted(page) {
    await index(page).waitFor({state: 'attached'});
    assert.equal(await index(page).textContent(), '[]');
    await search(page, 'سقف پیام ضد هرزنامه');
    assert.equal(await links(page).count(), 0);
    assert.equal((await page.goto(messageLimit)).status(), 403);
    assert.equal((await page.goto(financeLimit)).status(), 403);
}

async function testSettingsDiscovery(fixturePage) {
    if (process.env.FAOXIMA_SETTINGS_TRACE) {
        const page = await fixturePage('owner', 1024, 'rtl', 'dark');
        try {
            const snapshot = await takeFormTrace(page);
            await writeFile(process.env.FAOXIMA_SETTINGS_TRACE, JSON.stringify(snapshot, null, 2));
        } finally { await page.close(); }
    }
    if (process.env.FAOXIMA_SETTINGS_BASELINE) return;

    let evidence;
    for (const [role, width, dir, theme] of [
        ['owner', 320, 'rtl', 'dark'], ['owner', 390, 'rtl', 'light'],
        ['administrator', 1024, 'ltr', 'dark'], ['owner', 1440, 'rtl', 'light'],
    ]) {
        const page = await fixturePage(role, width, dir, theme);
        try {
            const result = await checkDiscovery(page, width, dir, theme);
            if (width === 390) evidence = result;
        } finally { await page.close(); }
    }
    for (const [role, width] of [['support', 390], ['seller', 1024]]) {
        const page = await fixturePage(role, width, 'rtl', 'dark');
        try { await checkRestricted(page); } finally { await page.close(); }
    }
    console.log(`EXP-028 settings discovery passed four authorized layouts and two denied staff roles. ${evidence.count} destinations, ${evidence.raw} raw / ${evidence.bytes} gzip JSON bytes.`);
    console.log(`EXP-028 25 local filter and layout samples at 390px: median ${evidence.median.toFixed(2)} ms, p95 ${evidence.p95.toFixed(2)} ms. Zero lookup requests.`);
}

module.exports = {testSettingsDiscovery, checkExpandedDestinations};
