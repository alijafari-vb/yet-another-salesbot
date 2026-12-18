const assert = require('node:assert/strict');
const { createHmac } = require('node:crypto');
const { once } = require('node:events');
const { readFileSync } = require('node:fs');
const { createServer } = require('node:https');
const { chromium, expect } = require('playwright/test');

const origin = process.env.YASB_IDENTITY_ORIGIN;
const password = process.env.YASB_IDENTITY_WEB_PASSWORD;
const certPin = process.env.YASB_IDENTITY_SPKI;
const botKey = process.env.YASB_IDENTITY_BOT_KEY;
const telegramId = 710000000001;
const browserRoute = '/protected/customer-api';
const hostIp = '127.0.0.2';
const hostTheme = '#233445';
const hostViewport = 701;
assert.match(origin ?? '', /^https:\/\/127\.0\.0\.1:[0-9]+$/);
assert.match(password ?? '', /^[0-9a-f]{40}$/);
assert.match(botKey ?? '', /^[0-9a-f]{64}$/);
assert.match(certPin ?? '', /^[A-Za-z0-9+/]{43}=$/);

const hostPage = `<!doctype html>
<meta name="viewport" content="width=device-width, initial-scale=1">
<iframe name="miniapp" title="Mini App fixture" sandbox="allow-scripts allow-same-origin allow-forms"
    style="width:100%;height:100vh;border:0"></iframe>
<script>
const frame = document.querySelector('iframe');
const appOrigin = ${JSON.stringify(origin)};
window.fixtureBridgeEvents = [];
window.addEventListener('message', event => {
    if (event.origin !== appOrigin || event.source !== frame.contentWindow || typeof event.data !== 'string') return;
    const { eventType } = JSON.parse(event.data);
    window.fixtureBridgeEvents.push(eventType);
    const reply = (type, data) => frame.contentWindow.postMessage(JSON.stringify({ eventType: type, eventData: data }), appOrigin);
    if (eventType === 'web_app_request_theme') {
        reply('theme_changed', { theme_params: { bg_color: '${hostTheme}' } });
    } else if (eventType === 'web_app_request_viewport') {
        reply('viewport_changed', { height: ${hostViewport}, is_state_stable: true, is_expanded: true });
    }
});
</script>`;

function webViewUrl(startParam, id, ageSeconds = 0) {
    const data = {
        auth_date: String(Math.floor(Date.now() / 1000) - ageSeconds),
        chat_instance: '-568774290561',
        chat_type: 'sender',
        start_param: startParam,
        user: JSON.stringify({ id, first_name: 'آزمایشی', language_code: 'fa' }),
    };
    const check = Object.entries(data).map(([key, value]) => `${key}=${value}`).join('\n');
    const key = createHmac('sha256', 'WebAppData').update(botKey).digest();
    data.hash = createHmac('sha256', key).update(check).digest('hex');
    const fragment = new URLSearchParams({ tgWebAppData: new URLSearchParams(data).toString(), tgWebAppVersion: '8.0',
        tgWebAppPlatform: 'weba' });
    return `${origin}/app/index.php#${fragment}`;
}

async function openPage(browser, hostOrigin, authenticate = false) {
    const context = await browser.newContext({ viewport: { width: 390, height: 800 },
        httpCredentials: authenticate ? { username: 'identity-customer', password } : undefined });
    await context.route('**/*', route => {
        const url = new URL(route.request().url());
        return [origin, hostOrigin].includes(url.origin) ? route.continue() : route.abort();
    });
    return context.newPage();
}

async function openMiniApp(host, hostOrigin, startParam, customerId, ageSeconds = 0) {
    assert.equal((await host.goto(hostOrigin)).status(), 200);
    await host.locator('iframe').evaluate((element, url) => { element.src = url; },
        webViewUrl(startParam, customerId, ageSeconds));
    const frame = host.frame({ name: 'miniapp' });
    assert.ok(frame);
    await frame.waitForURL(/\/app\/index\.php#/);
    return frame;
}

async function beginLink(page) {
    await page.getByRole('textbox', { name: 'شناسهٔ عددی تلگرام' }).fill('۷۱۰۰۰۰۰۰۰۰۰۱');
    await page.getByRole('button', { name: 'ساخت پیوند اتصال' }).click();
    const launch = page.getByRole('link', { name: 'باز کردن تلگرام' });
    await expect(launch).toBeVisible();
    const url = new URL(await launch.getAttribute('href'));
    assert.equal(url.origin + url.pathname, 'https://t.me/FaoximaFixtureBot/customer_fixture');
    const startParam = url.searchParams.get('startapp');
    assert.match(startParam, /^identity_[0-9a-f]{48}$/);
    return startParam;
}

function post(page, path, body, extraHeaders = {}) {
    return page.evaluate(async ({ path, body, extraHeaders }) => {
        const response = await fetch(path, { method: 'POST', headers: { 'Content-Type': 'application/json', ...extraHeaders },
            body: JSON.stringify(body) });
        return { status: response.status, body: response.status === 200 ? await response.json() : null };
    }, { path, body, extraHeaders });
}

(async () => {
    const bridgeHost = createServer({
        cert: readFileSync(process.env.YASB_IDENTITY_TLS_CERT),
        key: readFileSync(process.env.YASB_IDENTITY_TLS_KEY),
    }, (request, response) => {
        if (request.url !== '/') {
            response.writeHead(404).end();
            return;
        }
        response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(hostPage);
    });
    bridgeHost.listen(0, hostIp);
    await once(bridgeHost, 'listening');
    const hostOrigin = `https://${hostIp}:${bridgeHost.address().port}`;
    let browser;
    try {
        browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN || undefined,
            args: ['--no-proxy-server', `--ignore-certificate-errors-spki-list=${certPin}`] });
        const first = await openPage(browser, hostOrigin, true);
        const second = await openPage(browser, hostOrigin, true);
        const negativeHost = await openPage(browser, hostOrigin);
        const host = await openPage(browser, hostOrigin);
        const errors = [];
        for (const page of [first, second, host, negativeHost]) page.on('pageerror', error => errors.push(error.message));

        const pageResponse = await first.goto(`${origin}/customer/index.php`);
        assert.equal(pageResponse.status(), 200);
        assert.equal(pageResponse.headers()['cache-control'], 'no-store');
        const cancelledParam = await beginLink(first);
        await first.getByRole('button', { name: 'لغو درخواست' }).click();
        await expect(first.getByRole('status')).toHaveText('درخواست لغو شد.');
        const cancelledMiniApp = await openMiniApp(negativeHost, hostOrigin, cancelledParam, telegramId);
        await expect(cancelledMiniApp.getByRole('heading', { name: 'درخواست در دسترس نیست' })).toBeVisible();

        const startParam = await beginLink(first);
        const challenge = startParam.slice('identity_'.length);
        const code = challenge.slice(-6).toUpperCase();
        const firstCookie = (await first.context().cookies()).find(({ name }) => name === 'yasb_customer_web');
        assert.ok(firstCookie?.secure && firstCookie.httpOnly && firstCookie.sameSite === 'Strict');

        await first.reload();
        await expect(first.getByText(code, { exact: true })).toBeVisible();
        await first.getByRole('button', { name: 'بررسی تأیید تلگرام' }).click();
        await expect(first.getByRole('status')).toContainText('تأیید تلگرام هنوز ثبت نشده است');

        await second.goto(`${origin}/customer/index.php`);
        await expect(second.getByRole('textbox', { name: 'شناسهٔ عددی تلگرام' })).toBeVisible();
        assert.deepEqual(await post(second, browserRoute, { action: 'browser-status' }), { status: 200, body: { state: 'new' } });
        const secondCookie = (await second.context().cookies()).find(({ name }) => name === 'yasb_customer_web');
        assert.ok(secondCookie && secondCookie.value !== firstCookie.value);

        const wrongAccount = await openMiniApp(negativeHost, hostOrigin, startParam, telegramId + 1);
        await expect(wrongAccount.getByRole('heading', { name: 'درخواست در دسترس نیست' })).toBeVisible();
        assert.equal((await post(wrongAccount, '/api/customer-identity.php', { action: 'begin', telegramId },
            { 'Faoxima-Authenticated-Subject': 'identity-customer', 'Remote-User': 'identity-customer' })).status, 401);

        const expiredProof = await openMiniApp(negativeHost, hostOrigin, startParam, telegramId, 3700);
        await expect(expiredProof.getByRole('heading', { name: 'درخواست در دسترس نیست' })).toBeVisible();

        const webView = await openMiniApp(host, hostOrigin, startParam, telegramId);
        await expect(webView.getByText(code, { exact: true })).toBeVisible();
        assert.ok(await webView.evaluate(() => window.parent !== window), 'Mini App must run inside the Telegram host frame');
        await expect.poll(() => host.evaluate(() => window.fixtureBridgeEvents)).toEqual(expect.arrayContaining([
            'iframe_ready', 'web_app_ready', 'web_app_request_theme', 'web_app_request_viewport',
        ]));
        assert.notEqual(await webView.evaluate(() => window.innerHeight), hostViewport);
        await expect.poll(() => webView.evaluate(() => ({
            theme: window.Telegram?.WebApp?.themeParams?.bg_color,
            height: window.Telegram?.WebApp?.viewportHeight,
            platform: window.Telegram?.WebApp?.platform,
        }))).toEqual({ theme: hostTheme, height: hostViewport, platform: 'weba' });
        await expect(host.getByText(code, { exact: true })).toBeHidden();
        await webView.getByRole('button', { name: 'تأیید اتصال', exact: true }).click();
        await expect(webView.getByRole('heading', { name: 'اتصال تأیید شد' })).toBeVisible();
        assert.ok(!(await host.context().cookies()).some(({ name }) => name === 'yasb_customer_web'));
        assert.equal((await post(second, browserRoute, { action: 'redeem', challenge })).status, 403);
        assert.equal((await post(second, browserRoute, { action: 'cancel', challenge })).status, 204);

        await first.getByRole('button', { name: 'بررسی تأیید تلگرام' }).click();
        await expect(first.getByRole('heading', { name: 'به حساب وب وارد شدید' })).toBeVisible();
        await expect(first.locator('#connected-id')).toHaveText(String(telegramId));
        assert.equal((await post(first, browserRoute, { action: 'redeem', challenge })).status, 403);
        await first.getByRole('button', { name: 'خروج از حساب وب' }).click();
        await expect(first.getByRole('heading', { name: 'ورود به حساب مشتری' })).toBeVisible();
        await first.reload();
        await expect(first.getByRole('heading', { name: 'ورود به حساب مشتری' })).toBeVisible();
        assert.equal((await post(first, browserRoute, { action: 'customer' })).status, 401);
        assert.deepEqual(errors, []);
        console.log(`Chromium ${browser.version()} over TLS: cross-origin Telegram SDK bridge, signed approval, browser isolation, cancellation, expiry, redemption and logout passed.`);
    } finally {
        bridgeHost.close();
        await browser?.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
