'use strict';

const assert = require('node:assert/strict');
const { mkdir, readFile } = require('node:fs/promises');
const { join } = require('node:path');
const { chromium } = require('playwright');

const fixture = join(__dirname, 'fixtures', 'plat-013-storefront-preview.html');
const brands = [
    { key: 'amber', button: 'کهربا', name: 'فروشگاه کهربا', lang: 'fa', dir: 'rtl', initialTheme: 'dark',
        plan: 'آغاز کهربا', selected: 'گام کهربا', loading: 'در حال بارگذاری فروشگاه', close: 'بازگشت به طرح‌ها', term: 'دورهٔ سپیده' },
    { key: 'jade', button: 'Jade', name: 'Jade Store', lang: 'en', dir: 'ltr', initialTheme: 'light',
        plan: 'Jade Starter', selected: 'Jade Trail', loading: 'Loading storefront', close: 'Back to plans', term: 'Grove interval' },
];
const screenshots = process.env.PLAT013_SCREENSHOTS;

async function checkLayout(page, width, direction) {
    const layout = await page.evaluate(() => {
        const main = document.querySelector('main');
        const catalog = document.querySelector('#catalog');
        const cards = [...catalog.querySelectorAll('article')].map(card => {
            const rect = card.getBoundingClientRect();
            return { left: rect.left, right: rect.right, top: rect.top };
        });
        return {
            viewport: window.innerWidth,
            scrollWidth: document.documentElement.scrollWidth,
            direction: getComputedStyle(main).direction,
            cards,
        };
    });
    assert.equal(layout.viewport, width);
    assert.ok(layout.scrollWidth <= width, `horizontal overflow at ${width}px`);
    assert.equal(layout.direction, direction);
    for (const card of layout.cards) {
        assert.ok(card.left >= 0 && card.right <= width, `card clipped at ${width}px`);
    }
    if (layout.cards.length === 0) return;

    const [first, second] = layout.cards;
    if (width === 1024) {
        assert.equal(first.top, second.top, 'catalog uses columns at desktop width');
        assert.equal(first.left > second.left, direction === 'rtl', 'first card is at inline start');
    } else {
        assert.ok(first.top < second.top, 'catalog stacks on small screens');
    }
}

async function checkContrast(page) {
    const ratios = await page.evaluate(() => {
        function luminance(css) {
            const components = css.match(/\d+(?:\.\d+)?/g).slice(0, 3).map(Number);
            return components.map(component => component / 255)
                .map(channel => channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4)
                .reduce((sum, channel, index) => sum + channel * [0.2126, 0.7152, 0.0722][index], 0);
        }
        function contrast(first, second) {
            const a = luminance(first);
            const b = luminance(second);
            return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
        }
        const pairs = [
            ['.preview-note', '.controls'],
            ['.intro', '.hero'],
            ['.offer-description', '.offer'],
            ['.offer dd', '.offer'],
            ['.offer-tag', '.offer-tag'],
            ['.offer-action', '.offer-action'],
            ['.plan-dialog p', '.plan-dialog'],
            ['.plan-dialog dl', '.plan-dialog dl'],
        ];
        return pairs.filter(([foreground]) => document.querySelector(foreground)?.getClientRects().length)
            .map(([foreground, background]) => contrast(
                getComputedStyle(document.querySelector(foreground)).color,
                getComputedStyle(document.querySelector(background)).backgroundColor,
            ));
    });
    assert.ok(ratios.length > 0);
    assert.ok(ratios.every(ratio => ratio >= 4.5), `sampled text contrast: ${ratios.join(', ')}`);
    return Math.min(...ratios);
}

async function run() {
    const html = await readFile(fixture, 'utf8');
    if (screenshots) await mkdir(screenshots, { recursive: true });
    const launchOptions = process.env.CHROMIUM_BIN ? { executablePath: process.env.CHROMIUM_BIN } : {};
    const browser = await chromium.launch(launchOptions);
    let minContrast = Infinity;
    try {
        for (const width of [320, 425, 1024]) {
            const context = await browser.newContext({
                offline: true,
                serviceWorkers: 'block',
                viewport: { width, height: 800 },
                reducedMotion: 'reduce',
            });
            try {
                const requests = [];
                const errors = [];
                context.on('request', request => requests.push(request.url()));
                const page = await context.newPage();
                page.on('pageerror', error => errors.push(error.message));
                page.on('console', message => {
                    if (message.type() === 'error') errors.push(message.text());
                });
                const start = new Date('2026-01-01T00:00:00Z');
                await page.clock.install({ time: start });
                await page.clock.pauseAt(start.getTime() + 1000);
                await page.setContent(html);
                assert.equal(await page.getByText('Offline storefront preview', { exact: true }).count(), 1);
                assert.equal(await page.getByText('Synthetic data. Visual choices are non-binding.', { exact: true }).count(), 1);

                await page.keyboard.press('Tab');
                const firstButton = page.getByRole('button', { name: 'کهربا', exact: true });
                assert.ok(await firstButton.evaluate(element => {
                    const style = getComputedStyle(element);
                    return document.activeElement === element && element.matches(':focus-visible')
                        && style.outlineStyle === 'solid' && parseFloat(style.outlineWidth) >= 2;
                }), 'first preview control has a keyboard focus indicator');
                await page.keyboard.press('Tab');
                await page.keyboard.press('Enter');
                await page.getByRole('heading', { name: 'Loading storefront', exact: true }).waitFor();
                await page.clock.runFor(250);
                assert.equal(await page.getByRole('heading', { name: 'Jade Store', exact: true }).count(), 1);
                assert.equal(await page.getByRole('button', { name: 'Jade', exact: true }).getAttribute('aria-pressed'), 'true');

                for (const brand of brands) {
                    const button = page.getByRole('button', { name: brand.button, exact: true });
                    await button.click();
                    await page.getByRole('heading', { level: 1, name: brand.loading, exact: true }).waitFor();
                    assert.equal(await page.locator('.hero').getAttribute('aria-busy'), 'true');
                    assert.equal(await page.locator('main article').count(), 0);
                    assert.equal(await page.locator('main').getAttribute('data-store-id'), null);
                    if (screenshots && brand.key === 'amber') {
                        await page.screenshot({ path: join(screenshots, `loading-${width}.png`), fullPage: true });
                    }
                    await page.clock.runFor(250);
                    assert.equal(await button.getAttribute('aria-pressed'), 'true');
                    assert.equal(await page.locator('html').getAttribute('lang'), brand.lang);
                    assert.equal(await page.locator('html').getAttribute('dir'), brand.dir);
                    assert.equal(await page.locator('html').getAttribute('data-theme'), brand.initialTheme);
                    assert.equal(await page.getByRole('heading', { level: 1, name: brand.name, exact: true }).count(), 1);
                    assert.equal(await page.getByRole('article').count(), 3);
                    assert.equal(await page.getByRole('article').first().getAttribute('aria-labelledby'), 'offer-0-title');
                    assert.equal(await page.getByRole('heading', { level: 3, name: brand.plan, exact: true }).count(), 1);
                    assert.equal(await page.getByRole('list').getByRole('listitem').count(), 3);
                    assert.equal(await page.locator('main').getAttribute('data-store-id'), `store-fixture-${brand.key}`);
                    const other = brands.find(profile => profile.key !== brand.key);
                    assert.equal(await page.getByRole('heading', { name: other.plan, exact: true }).count(), 0);
                    assert.equal(await page.locator('.hero').getAttribute('aria-busy'), 'false');
                    for (const theme of ['light', 'dark']) {
                        const themeButton = page.getByRole('button', { name: theme === 'light' ? 'Light' : 'Dark', exact: true });
                        await themeButton.click();
                        assert.equal(await themeButton.getAttribute('aria-pressed'), 'true');
                        assert.equal(await page.locator('html').getAttribute('data-theme'), theme);
                        await checkLayout(page, width, brand.dir);
                        minContrast = Math.min(minContrast, await checkContrast(page));
                        if (screenshots) {
                            await page.screenshot({ path: join(screenshots, `${brand.key}-${theme}-${width}.png`), fullPage: true });
                        }

                        const planCard = page.getByRole('article', { name: brand.selected, exact: true });
                        const openDetails = planCard.getByRole('button');
                        await openDetails.focus();
                        await page.keyboard.press('Enter');
                        const dialog = page.getByRole('dialog', { name: brand.selected, exact: true });
                        await dialog.waitFor();
                        assert.equal(await dialog.getByText(brand.term, { exact: true }).count(), 1);
                        const back = dialog.getByRole('button', { name: brand.close, exact: true });
                        assert.ok(await back.evaluate(element => document.activeElement === element), 'focus moves into details');
                        assert.ok(await dialog.evaluate(element => {
                            const rect = element.getBoundingClientRect();
                            return rect.left >= 0 && rect.right <= innerWidth && rect.top >= 0 && rect.bottom <= innerHeight;
                        }), 'details fit in the viewport');
                        minContrast = Math.min(minContrast, await checkContrast(page));
                        if (screenshots) {
                            await page.screenshot({ path: join(screenshots, `${brand.key}-${theme}-details-${width}.png`), fullPage: true });
                        }
                        await page.keyboard.press(theme === 'light' ? 'Escape' : 'Enter');
                        await dialog.waitFor({ state: 'hidden' });
                        assert.ok(await openDetails.evaluate(element => document.activeElement === element), 'return restores plan focus');
                    }

                    const unavailable = page.getByRole('button', { name: 'Unavailable preview', exact: true });
                    await page.getByRole('button', { name: other.button, exact: true }).click();
                    assert.equal(await page.locator('.hero').getAttribute('aria-busy'), 'true');
                    await unavailable.focus();
                    await page.keyboard.press('Space');
                    await page.clock.runFor(250);
                    assert.equal(await unavailable.getAttribute('aria-pressed'), 'true');
                    assert.ok(await unavailable.evaluate(element => document.activeElement === element), 'switching keeps control focus');
                    assert.equal(await page.getByRole('heading', { level: 1, name: 'Storefront unavailable', exact: true }).count(), 1);
                    assert.equal(await page.locator('main article').count(), 0);
                    assert.equal(await page.locator('#store-mark').textContent(), '');
                    assert.equal(await page.locator('main').getAttribute('data-store-id'), null);
                    assert.equal(await page.locator('main').getAttribute('data-brand-revision'), null);
                    assert.equal(await page.locator('html').getAttribute('data-brand'), 'neutral');
                    assert.equal(await page.locator('html').getAttribute('data-theme'), 'light');
                    await checkLayout(page, width, 'ltr');
                    minContrast = Math.min(minContrast, await checkContrast(page));
                }
                assert.deepEqual(errors, [], 'no browser or CSP errors');
                assert.deepEqual(requests, [], 'an offline fixture issues no resource requests');
                if (screenshots) {
                    await page.screenshot({ path: join(screenshots, `unavailable-${width}.png`), fullPage: true });
                }
            } finally {
                await context.close();
            }
        }
    } finally {
        await browser.close();
    }
    console.log(`PLAT-014 passed 12 catalog-to-details journeys and loading/unavailable transitions at 3 widths. Minimum sampled text contrast ${minContrast.toFixed(2)}:1.`);
}

run().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
