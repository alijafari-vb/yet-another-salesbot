const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { createServer } = require('node:http');
const { mkdirSync, readFileSync } = require('node:fs');
const { resolve, extname, sep } = require('node:path');
const { chromium, expect } = require('playwright/test');

const root = resolve(__dirname, '../..');
const app = resolve(root, 'app');
const origin = 'https://storefront.example.test';
const output = process.env.YASB_IDENTITY_SCREENSHOTS;
const challenge = 'identity_' + '0'.repeat(42) + 'ab12ef';
const ordinary = 'plisiopaid_fixture';
const proof = start => new URLSearchParams({ start_param: start, user: JSON.stringify({ id: 710000000001 }),
    auth_date: '1700000000', hash: 'synthetic-browser-transport-proof' }).toString();
const launch = (start, mode = 'dark') => '#' + new URLSearchParams({ tgWebAppData: proof(start), tgWebAppVersion: '8.0',
    tgWebAppPlatform: 'android', tgWebAppThemeParams: JSON.stringify({ bg_color: mode === 'light' ? '#f5f6fa' : '#1b1b1d' }) });
const php = process.env.FAOXIMA_TEST_PHP || 'php';
const shell = new Map(['0', '1'].map(enabled => [enabled, execFileSync(php, [
    '-r', `putenv('FAOXIMA_CUSTOMER_IDENTITY_STAGING=${enabled}'); putenv('FAOXIMA_TEST_LEGACY_MINIAPP=1'); $_SERVER['SCRIPT_NAME'] = '/fixture/app/index.php'; require 'app/index.php';`,
], { cwd: root, encoding: 'utf8' })]));

const mime = { '.js': 'text/javascript', '.css': 'text/css', '.woff2': 'font/woff2' };
const server = createServer((request, response) => {
    const url = new URL(request.url, origin);
    if (url.pathname === '/fixture/app/') {
        response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(shell.get(url.searchParams.get('enabled') ?? '1'));
        return;
    }
    const file = resolve(app, '.' + url.pathname.replace(/^\/fixture\/app\//, '/'));
    if (!file.startsWith(app + sep)) return response.writeHead(404).end();
    try {
        const content = readFileSync(file);
        response.writeHead(200, { 'Content-Type': mime[extname(file)] || 'application/octet-stream' }).end(content);
    } catch {
        response.writeHead(404).end();
    }
});

async function screenshot(page, file) {
    if (!output) return;
    mkdirSync(output, { recursive: true });
    await page.evaluate(() => document.fonts.ready);
    await page.screenshot({ path: resolve(output, file), animations: 'disabled', fullPage: true });
}

async function setup(browser, base, mode, width, behavior = {}) {
    const context = await browser.newContext({ viewport: { width, height: 800 }, reducedMotion: 'reduce', colorScheme: mode });
    const calls = [];
    const errors = [];
    let confirmed = false;
    await context.addCookies([{ name: 'yasb_customer_web', value: 'other-surface-fixture-cookie', url: origin, secure: true }]);
    await context.addInitScript(({ mode, stored }) => {
        localStorage.setItem('faoxima.theme.mode', mode);
        localStorage.setItem('faoxima.initData', stored);
        sessionStorage.setItem('__telegram__initParams', JSON.stringify({ tgWebAppData: stored, tgWebAppVersion: '8.0' }));
    }, { mode, stored: proof(challenge) });
    await context.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== origin) return route.abort();
        if (url.pathname === '/fixture/api/customer-identity.php') {
            const data = request.postDataJSON();
            const headers = await request.allHeaders();
            assert.equal(request.method(), 'POST');
            assert.equal(headers.cookie, undefined);
            assert.equal(headers.authorization, undefined);
            assert.equal(headers.referer, undefined);
            assert.equal(data.initData, proof(challenge));
            calls.push(data.action);
            if (data.action === 'review') {
                if (behavior.expired) return route.fulfill({ status: 403, json: {} });
                return route.fulfill({ status: 200, json: { matchCode: 'AB12EF', confirmed } });
            }
            assert.equal(data.action, 'confirm');
            assert.equal(data.approved, true);
            confirmed = true;
            if (behavior.lostResponse) return route.abort();
            return route.fulfill({ status: 204 });
        }
        if (url.pathname === '/fixture/api/verify.php') {
            calls.push('normal-verify');
            return route.fulfill({ status: 403, json: { status: false, msg: 'ورود آزمایشی' } });
        }
        if (url.pathname === '/fixture/api/clientlog.php') return route.fulfill({ status: 204 });
        const response = await route.fetch({ url: base + url.pathname + url.search });
        return route.fulfill({ response });
    });
    const page = await context.newPage();
    page.on('pageerror', error => errors.push(error.message));
    return { page, context, calls, errors };
}

(async () => {
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const base = `http://127.0.0.1:${server.address().port}`;
    const browser = await chromium.launch(process.env.CHROMIUM_BIN ? { executablePath: process.env.CHROMIUM_BIN } : {});
    try {
        for (const mode of ['light', 'dark']) {
            for (const width of [320, 390, 768, 1440]) {
                const { page, context, calls, errors } = await setup(browser, base, mode, width);
                await page.goto(`${origin}/fixture/app/${launch(challenge, mode)}`);
                const approve = page.getByRole('button', { name: 'تأیید اتصال', exact: true });
                const cancel = page.getByRole('button', { name: 'انصراف', exact: true });
                await expect(approve).toBeVisible();
                await expect(page.getByText('AB12EF', { exact: true })).toBeVisible();
                await expect(page.getByText('storefront.example.test', { exact: true })).toBeVisible();
                await expect(page.locator('html')).toHaveAttribute('data-theme', mode);
                await expect(page.getByRole('navigation', { name: 'ناوبری اصلی' })).toBeHidden();
                assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);
                for (const button of [approve, cancel]) assert.ok((await button.boundingBox()).height >= 44);
                const contrast = await approve.evaluate(button => {
                    const canvas = document.createElement('canvas').getContext('2d');
                    const luminance = color => {
                        canvas.fillStyle = color;
                        canvas.fillRect(0, 0, 1, 1);
                        const channels = [...canvas.getImageData(0, 0, 1, 1).data.slice(0, 3)].map(value => value / 255)
                            .map(value => value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4);
                        return 0.2126 * channels[0] + 0.7152 * channels[1] + 0.0722 * channels[2];
                    };
                    const style = getComputedStyle(button);
                    const levels = [luminance(style.color), luminance(style.backgroundColor)];
                    return (Math.max(...levels) + 0.05) / (Math.min(...levels) + 0.05);
                });
                assert.ok(contrast >= 4.5, `Approval button contrast at ${width}px in ${mode}: ${contrast}`);
                assert.deepEqual(calls, ['review']);
                if (width === 390) await screenshot(page, `approval-${mode}-390.png`);

                await page.keyboard.press('Tab');
                await expect(approve).toBeFocused();
                await page.keyboard.press('Tab');
                await expect(cancel).toBeFocused();
                if (mode === 'light' && width === 390) {
                    await approve.evaluate(button => { button.click(); button.click(); });
                    await expect(page.getByRole('heading', { name: 'اتصال تأیید شد' })).toBeVisible();
                    assert.deepEqual(calls, ['review', 'confirm']);
                    await screenshot(page, 'approved-light-390.png');
                } else {
                    await page.keyboard.press('Enter');
                    await expect(page.getByRole('heading', { name: 'از درخواست خارج شدید' })).toBeVisible();
                    assert.deepEqual(calls, ['review']);
                }
                assert.deepEqual(errors, []);
                await context.close();
            }
        }

        const expired = await setup(browser, base, 'dark', 320, { expired: true });
        await expired.page.goto(`${origin}/fixture/app/${launch(challenge)}`);
        await expect(expired.page.getByRole('heading', { name: 'درخواست در دسترس نیست' })).toBeVisible();
        await screenshot(expired.page, 'unavailable-dark-320.png');
        assert.deepEqual(expired.calls, ['review']);
        await expired.context.close();

        const lost = await setup(browser, base, 'light', 390, { lostResponse: true });
        await lost.page.goto(`${origin}/fixture/app/${launch(challenge)}`);
        await lost.page.getByRole('button', { name: 'تأیید اتصال', exact: true }).click();
        await lost.page.getByRole('button', { name: 'بررسی دوباره', exact: true }).click();
        await expect(lost.page.getByRole('heading', { name: 'اتصال تأیید شد' })).toBeVisible();
        assert.deepEqual(lost.calls, ['review', 'confirm', 'review']);
        await lost.context.close();

        const cached = await setup(browser, base, 'dark', 320);
        await cached.page.goto(`${origin}/fixture/app/?tgWebAppStartParam=${challenge}`);
        await expect(cached.page.getByRole('heading', { name: 'در تلگرام باز کنید' })).toBeVisible();
        assert.deepEqual(cached.calls, []);
        await cached.context.close();

        for (const url of [`?enabled=0${launch(challenge)}`, launch(ordinary)]) {
            const fallback = await setup(browser, base, 'dark', 390);
            await fallback.page.goto(`${origin}/fixture/app/${url}`);
            await expect(fallback.page.getByRole('heading', { name: 'احراز هویت ناموفق' })).toBeVisible();
            assert.deepEqual(fallback.calls, ['normal-verify']);
            if (url === launch(ordinary)) assert.equal(new URL(fallback.page.url()).hash, '#/watch/fixture');
            await fallback.context.close();
        }
        console.log(`Chromium ${browser.version()}: identity launch, approval and cancellation passed at four widths and in both themes.`);
    } finally {
        await browser.close();
        server.close();
    }
})().catch(error => { console.error(error); server.close(); process.exitCode = 1; });
