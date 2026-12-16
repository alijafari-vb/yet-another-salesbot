const assert = require('node:assert/strict');
const { createHmac } = require('node:crypto');
const { chromium, expect } = require('playwright/test');

const origin = process.env.YASB_IDENTITY_ORIGIN;
const password = process.env.YASB_IDENTITY_WEB_PASSWORD;
const certPin = process.env.YASB_IDENTITY_SPKI;
const botKey = process.env.YASB_IDENTITY_BOT_KEY;
const telegramId = 710000000001;
const browserRoute = '/protected/customer-api';
assert.match(origin ?? '', /^https:\/\/127\.0\.0\.1:[0-9]+$/);
assert.match(password ?? '', /^[0-9a-f]{40}$/);
assert.match(botKey ?? '', /^[0-9a-f]{64}$/);
assert.match(certPin ?? '', /^[A-Za-z0-9+/]{43}=$/);

function webViewUrl(startParam, id) {
    const data = {
        auth_date: String(Math.floor(Date.now() / 1000)),
        start_param: startParam,
        user: JSON.stringify({ id }),
    };
    const check = Object.entries(data).map(([key, value]) => `${key}=${value}`).join('\n');
    const key = createHmac('sha256', 'WebAppData').update(botKey).digest();
    data.hash = createHmac('sha256', key).update(check).digest('hex');
    const fragment = new URLSearchParams({ tgWebAppData: new URLSearchParams(data).toString(), tgWebAppVersion: '8.0',
        tgWebAppPlatform: 'android' });
    return `${origin}/app/index.php#${fragment}`;
}

async function openPage(browser, authenticate = false) {
    const context = await browser.newContext({ viewport: { width: 390, height: 800 },
        httpCredentials: authenticate ? { username: 'identity-customer', password } : undefined });
    await context.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
    return context.newPage();
}

function post(page, path, body, extraHeaders = {}) {
    return page.evaluate(async ({ path, body, extraHeaders }) => {
        const response = await fetch(path, { method: 'POST', headers: { 'Content-Type': 'application/json', ...extraHeaders },
            body: JSON.stringify(body) });
        return { status: response.status, body: response.status === 200 ? await response.json() : null };
    }, { path, body, extraHeaders });
}

(async () => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN || undefined,
        args: ['--no-proxy-server', `--ignore-certificate-errors-spki-list=${certPin}`] });
    try {
        const first = await openPage(browser, true);
        const second = await openPage(browser, true);
        const webView = await openPage(browser);
        const errors = [];
        for (const page of [first, second, webView]) page.on('pageerror', error => errors.push(error.message));

        const pageResponse = await first.goto(`${origin}/customer/index.php`);
        assert.equal(pageResponse.status(), 200);
        assert.equal(pageResponse.headers()['cache-control'], 'no-store');
        await first.getByRole('textbox', { name: 'شناسهٔ عددی تلگرام' }).fill('۷۱۰۰۰۰۰۰۰۰۰۱');
        await first.getByRole('button', { name: 'ساخت پیوند اتصال' }).click();
        const launch = first.getByRole('link', { name: 'باز کردن تلگرام' });
        await expect(launch).toBeVisible();
        const url = new URL(await launch.getAttribute('href'));
        assert.equal(url.origin + url.pathname, 'https://t.me/FaoximaFixtureBot/customer_fixture');
        const startParam = url.searchParams.get('startapp');
        assert.match(startParam, /^identity_[0-9a-f]{48}$/);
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

        await webView.goto(webViewUrl(startParam, telegramId + 1));
        await expect(webView.getByRole('heading', { name: 'درخواست در دسترس نیست' })).toBeVisible();
        assert.equal((await post(webView, '/api/customer-identity.php', { action: 'begin', telegramId },
            { 'Faoxima-Authenticated-Subject': 'identity-customer', 'Remote-User': 'identity-customer' })).status, 401);

        await webView.goto(webViewUrl(startParam, telegramId));
        await webView.reload();
        await expect(webView.getByText(code, { exact: true })).toBeVisible();
        await webView.getByRole('button', { name: 'تأیید اتصال', exact: true }).click();
        await expect(webView.getByRole('heading', { name: 'اتصال تأیید شد' })).toBeVisible();
        assert.ok(!(await webView.context().cookies()).some(({ name }) => name === 'yasb_customer_web'));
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
        console.log(`Chromium ${browser.version()} over TLS: gateway authentication, signed approval, browser isolation, redemption and logout passed.`);
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
