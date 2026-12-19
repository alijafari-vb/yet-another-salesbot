const assert = require('node:assert/strict');
const { chromium, expect } = require('playwright/test');
const { accessibilitySuite, themes, widths } = require('./fixtures/accessibility.cjs');

async function run() {
    const suite = accessibilitySuite('panel');
    const { FAOXIMA_TEST_PANEL_URL: baseURL, FAOXIMA_TEST_PANEL_STATE: stateFile,
        YASB_PANEL_TEST_PASSWORD: password } = process.env;
    assert.ok(suite && baseURL && stateFile && password, 'Use a disposable panel and set the test URLs, credentials and output.');
    assert.match(baseURL, /^https?:\/\/127\.0\.0\.1:\d+\/panel\/$/);
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN || undefined });
    const pageErrors = [];
    try {
        for (const theme of themes) {
            const context = await browser.newContext({ baseURL, colorScheme: theme, reducedMotion: 'reduce', ignoreHTTPSErrors: true });
            await context.addInitScript(value => localStorage.setItem('faoxima_theme', value), theme);
            await context.route('**/*', route => new URL(route.request().url()).origin === new URL(baseURL).origin
                ? route.continue() : route.abort());
            const page = await context.newPage();
            page.on('pageerror', error => pageErrors.push(error.message));
            for (const width of widths) {
                await page.setViewportSize({ width, height: 900 });
                await page.goto('login.php');
                await expect(page.getByRole('textbox', { name: 'نام کاربری' })).toBeVisible();
                if (process.env.YASB_A11Y_OBSERVE !== '1') {
                    await expect(page.getByRole('main').getByRole('heading', { level: 1 })).toHaveText('پنل مدیریت فاکسیما');
                }
                await suite.scan(page, 'login', theme);
            }
            await page.setViewportSize({ width: 390, height: 900 });
            const username = page.getByRole('textbox', { name: 'نام کاربری' });
            const secret = page.getByLabel('رمز عبور', { exact: true });
            const submit = page.getByRole('button', { name: 'ورود به پنل', exact: true });
            await expect(username).toBeFocused();
            await page.keyboard.press('Tab');
            await expect(secret).toBeFocused();
            await page.keyboard.press('Tab');
            await expect(page.getByRole('button', { name: 'نمایش رمز' })).toBeFocused();
            await page.keyboard.press('Tab');
            await expect(submit).toBeFocused();
            await username.fill('fixture-admin');
            await secret.fill('incorrect-fixture-password');
            await submit.press('Enter');
            await expect(page.getByText('نام کاربری یا رمز عبور درست نیست.')).toBeVisible();
            if (process.env.YASB_A11Y_OBSERVE !== '1') {
                await expect(page.getByRole('alert')).toBeFocused();
                await page.keyboard.press('Tab');
                await expect(username).toBeFocused();
                await page.getByRole('alert').focus();
            }
            await suite.scan(page, 'login-error', theme);
            await page.goto('login.php');
            await username.fill('fixture-admin');
            await secret.fill(password);
            await Promise.all([page.waitForURL('**/panel/index.php'), submit.press('Enter')]);
            if (theme === 'light') await context.storageState({ path: stateFile });
            for (const width of widths) {
                await page.setViewportSize({ width, height: 900 });
                await page.goto('index.php');
                await expect(page.getByRole('heading', { name: 'نمای کلی مدیریت' })).toBeVisible();
                await suite.scan(page, 'dashboard', theme, { screenshot: width !== 320 });
            }
            await context.close();
        }
        assert.deepEqual(pageErrors, []);
        suite.finish();
    } finally {
        await browser.close();
    }
}

run().catch(error => { console.error(error); process.exitCode = 1; });
