'use strict';

const assert = require('node:assert/strict');
const {chromium, expect} = require('@playwright/test');

const [, , origin, phase] = process.argv;
const overview = '/panel/commercial_overview.php';
const report = '/panel/reports.php?tab=wallet_accounting&period=30';
const layouts = [[320, 'rtl', 'dark'], [390, 'ltr', 'light'], [1024, 'ltr', 'dark'], [1280, 'rtl', 'light']];

assert.match(origin ?? '', /^http:\/\/127\.0\.0\.1:[0-9]+$/);
assert(['empty', 'populated', 'unavailable'].includes(phase));

async function open(page) {
    await page.goto(origin + overview);
    const main = page.getByRole('main');
    await expect(main.getByRole('heading', {name: 'نمای مالی مدیریت', level: 1})).toBeVisible();
    await expect(main.locator('form')).toHaveCount(0);
    return main;
}

async function checkPopulated(browser, width, direction, theme) {
    const context = await browser.newContext({viewport: {width, height: 900}});
    try {
        const page = await context.newPage();
        const overviewRequests = [];
        page.on('request', request => {
            if (page.url() === origin + overview || request.url() === origin + overview) {
                overviewRequests.push([request.method(), request.url()]);
            }
        });
        await context.route('**/*', route =>
            route.request().url().startsWith(origin + '/') ? route.continue() : route.abort());
        await page.addInitScript(({theme, direction}) => {
            localStorage.setItem('faoxima_theme', theme);
            document.addEventListener('DOMContentLoaded', () => { document.documentElement.dir = direction; });
        }, {theme, direction});
        assert.equal((await context.request.get(origin + '/fixture-login?role=admin&reports=1')).status(), 204);

        await page.goto(origin + report);
        const entry = page.getByRole('link', {name: 'نمای مالی مدیریت', exact: true});
        await expect(entry).toHaveAttribute('href', 'commercial_overview.php');
        await entry.focus();
        await page.keyboard.press('Enter');
        await expect(page).toHaveURL(origin + overview);
        const main = page.getByRole('main');
        await expect(main.getByRole('heading', {level: 1})).toHaveText('نمای مالی مدیریت');
        await expect(main.locator('[data-wallet-state]')).toHaveAttribute('data-wallet-state', 'partial');
        await expect(main.getByText('شواهد ناقص است.', {exact: false})).toBeVisible();
        await expect(main.locator('[data-metric="active-outstanding"]')).toHaveText('۹٬۰۰۷٬۱۹۹٬۲۵۴٬۷۴۱٬۰۱۰');
        await expect(main.locator('[data-metric="retained-outstanding"]')).toHaveText('۹٬۰۰۷٬۱۹۹٬۲۵۴٬۷۴۱٬۰۵۰');
        await expect(main.locator('[data-metric="unassigned-outstanding"]')).toHaveText('۱۷');
        await expect(main.locator('[data-metric="wallet-net"]')).toHaveText('۹٬۰۰۷٬۱۹۹٬۲۵۴٬۷۴۰٬۹۹۳');
        await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
        await expect(page.locator('html')).toHaveAttribute('dir', direction);
        assert(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth),
            `Horizontal overflow at ${width}px ${theme} ${direction}`);

        const alternative = theme === 'dark' ? 'light' : 'dark';
        const themeButton = main.getByRole('button', {name: alternative === 'light' ? 'روشن' : 'تاریک', exact: true});
        await themeButton.focus();
        await page.keyboard.press('Space');
        await expect(themeButton).toHaveAttribute('aria-pressed', 'true');
        await expect(page.locator('html')).toHaveAttribute('data-theme', alternative);
        await expect(main.getByRole('link', {name: 'محاسبهٔ سناریوی هزینه و قیمت'})).toHaveAttribute('href', 'product.php');
        await expect(main.getByRole('link', {name: 'درخواست‌های استرداد اشتراک'})).toHaveAttribute('href', 'cancelService.php?type=refund');
        await expect(main.getByRole('link', {name: 'پرداخت‌های در انتظار بررسی تحویل'})).toHaveAttribute('href', 'payment.php?delivery=open');
        await expect(main.getByRole('link', {name: 'انتساب بدون مرجع سفارش ۱'})).toHaveAttribute('href', 'manual_sales_people.php?review=missing');
        await expect(main.getByRole('link', {name: 'تحویل نامشخص ۱'})).toHaveAttribute('href', 'manual_sales_people.php?review=uncertain');
        await expect(main.locator('form')).toHaveCount(0);
        const debtor = main.getByRole('link', {name: 'پروندهٔ بدهکاران و سابقه'});
        await debtor.focus();
        await page.keyboard.press('Enter');
        await expect(page).toHaveURL(origin + '/panel/manual_sales_people.php?ledger=retained&status=debtor');
        await expect(page.getByRole('link', {name: /Synthetic debtor EXP052/})).toBeVisible();
        assert(overviewRequests.every(([method, url]) => method === 'GET' && url.startsWith(origin + '/')),
            JSON.stringify(overviewRequests));
    } finally {
        await context.close();
    }
}

async function main() {
    const browser = await chromium.launch(process.env.CHROMIUM_BIN ? {executablePath: process.env.CHROMIUM_BIN} : {});
    try {
        if (phase === 'populated') {
            for (const [width, direction, theme] of layouts) await checkPopulated(browser, width, direction, theme);
            console.log('EXP-052 Chromium: four layouts, theme and keyboard controls, exact metrics and debtor navigation passed.');
            return;
        }

        const page = await browser.newPage({viewport: {width: 320, height: 900}});
        await page.route('**/*', route => route.request().url().startsWith(origin + '/') ? route.continue() : route.abort());
        if (phase === 'empty') {
            await page.goto(origin + overview);
            await expect(page).toHaveURL(/\/panel\/login\.php\?next=commercial_overview\.php$/);
            for (const role of ['support', 'seller']) {
                assert.equal((await page.request.get(origin + '/fixture-login?role=' + role)).status(), 204);
                assert.equal((await page.goto(origin + overview)).status(), 403);
                await expect(page.locator('[data-manual-state]')).toHaveCount(0);
            }
        }
        assert.equal((await page.request.get(origin + '/fixture-login?role=owner')).status(), 204);
        const view = await open(page);
        await expect(view.locator('[data-manual-state]')).toHaveAttribute('data-manual-state', phase === 'empty' ? 'empty' : 'available');
        await expect(view.locator('[data-wallet-state]')).toHaveAttribute('data-wallet-state', phase);
        await expect(view.locator('[data-wallet-state] [data-metric]')).toHaveCount(0);
        await expect(view.locator('[data-wallet-state]').getByRole('status')).toContainText(
            phase === 'empty' ? 'گردش کیف پول ثبت نشده' : 'مبلغی قابل تأیید نیست');
        await expect(view.getByRole('link', {name: 'آرشیو پرداخت‌ها'})).toHaveAttribute('href', 'payment.php');
        console.log('EXP-052 Chromium: ' + phase + ' state and authorized navigation passed.');
    } finally {
        await browser.close();
    }
}
main().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
