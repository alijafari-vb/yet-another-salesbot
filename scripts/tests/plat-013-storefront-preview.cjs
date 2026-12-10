'use strict';

const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { mkdir, readFile, writeFile } = require('node:fs/promises');
const { dirname, join } = require('node:path');

const fixture = join(__dirname, 'fixtures', 'plat-013-storefront-preview.html');
const brands = [
    { key: 'amber', button: 'کهربا', name: 'فروشگاه کهربا', lang: 'fa', dir: 'rtl', initialTheme: 'dark',
        plan: 'آغاز کهربا', selected: 'گام کهربا', loading: 'در حال بارگذاری فروشگاه', close: 'بازگشت به طرح‌ها', term: 'دورهٔ سپیده' },
    { key: 'jade', button: 'Jade', name: 'Jade Store', lang: 'en', dir: 'ltr', initialTheme: 'light',
        plan: 'Jade Starter', selected: 'Jade Trail', loading: 'Loading storefront', close: 'Back to plans', term: 'Grove interval' },
    { key: 'amber-updated', button: 'کهربای تازه', name: 'فروشگاه کهربای تازه', lang: 'fa', dir: 'rtl', initialTheme: 'dark',
        plan: 'آغاز کهربا', selected: 'سپیدهٔ کهربا', loading: 'در حال بارگذاری فروشگاه', close: 'بازگشت به طرح‌ها', term: 'دورهٔ نو' },
];
const screenshots = process.env.PLAT013_SCREENSHOTS;

async function buildPreview() {
    const php = process.env.PHP_BIN || 'php';
    const json = execFileSync(php, [join(__dirname, 'plat-017-store-directory.php'), '--emit-preview'], { encoding: 'utf8' }).trim();
    const models = JSON.parse(json);
    assert.deepEqual(Object.keys(models), ['amber', 'jade', 'amber-updated', 'draft', 'unknown', 'unavailable', 'stale']);
    for (const key of ['draft', 'unknown', 'unavailable', 'stale']) assert.equal(models[key], null);
    assert.equal(models['amber-updated'].store.store_id, models.amber.store.store_id);
    assert.notEqual(models['amber-updated'].store.brand_revision, models.amber.store.brand_revision);
    assert.notEqual(models['amber-updated'].catalog.offers[1].name, models.amber.catalog.offers[1].name);
    assert.ok(!json.includes('<'), 'the emitter must encode HTML delimiters before embedding');
    for (const { store, catalog } of [models.amber, models.jade, models['amber-updated']]) {
        assert.deepEqual(Object.keys(store), ['schema_version', 'store_id', 'brand_revision', 'locale', 'direction', 'name',
            'short_label', 'theme', 'logo', 'support']);
        assert.deepEqual(Object.keys(store.logo), ['kind', 'mark']);
        assert.deepEqual(Object.keys(store.theme), ['mode', 'accent']);
        assert.equal(store.support, null);
        assert.deepEqual(Object.keys(catalog), ['title', 'intro', 'offers']);
        for (const offer of catalog.offers) assert.deepEqual(Object.keys(offer), ['name', 'label', 'description', 'term', 'allowance']);
    }

    const template = await readFile(fixture, 'utf8');
    const slot = '<script id="storefront-data" type="application/json">{}</script>';
    assert.equal(template.split(slot).length, 2, 'expected exactly one PHP projection slot');
    return { html: template.replace(slot, () => slot.replace('{}', () => json)), models };
}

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
    const { html, models } = await buildPreview();
    const output = process.env.PLAT017_HTML || process.env.PLAT016_HTML;
    if (output) {
        await mkdir(dirname(output), { recursive: true });
        await writeFile(output, html);
    }
    if (process.argv.includes('--render-only')) {
        if (!output) throw new Error('Set PLAT017_HTML to the generated HTML path.');
        return;
    }
    const { chromium } = require('playwright');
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
                    const projection = models[brand.key];
                    if (brand.key === 'amber-updated') {
                        await firstButton.click();
                        await page.clock.runFor(250);
                        assert.equal(await page.locator('main').getAttribute('data-store-id'), projection.store.store_id);
                        assert.equal(await page.locator('main').getAttribute('data-brand-revision'), models.amber.store.brand_revision);
                        assert.equal(await page.getByRole('article', { name: brands[0].selected, exact: true }).count(), 1);
                    }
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
                    assert.equal(await page.locator('#store-intro').textContent(), projection.catalog.intro);
                    assert.deepEqual(await page.locator('article h3').allTextContents(), projection.catalog.offers.map(offer => offer.name));
                    assert.equal(await page.getByRole('article').first().getAttribute('aria-labelledby'), 'offer-0-title');
                    assert.equal(await page.getByRole('heading', { level: 3, name: brand.plan, exact: true }).count(), 1);
                    assert.equal(await page.getByRole('list').getByRole('listitem').count(), 3);
                    assert.equal(await page.locator('main').getAttribute('data-store-id'), projection.store.store_id);
                    assert.equal(await page.locator('main').getAttribute('data-brand-revision'), projection.store.brand_revision);
                    assert.equal(await page.locator('html').evaluate(node => node.style.getPropertyValue('--brand-accent')), projection.store.theme.accent);
                    const other = brands.find(profile => models[profile.key].store.store_id !== projection.store.store_id);
                    assert.equal(await page.getByRole('heading', { name: other.plan, exact: true }).count(), 0);
                    if (brand.key === 'amber-updated') {
                        assert.equal(await page.getByRole('article', { name: brands[0].selected, exact: true }).count(), 0);
                    }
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

                    for (const reason of ['Draft', 'Unknown', 'Unavailable', 'Stale']) {
                        const neutral = page.getByRole('button', { name: `${reason} preview`, exact: true });
                        // Cancel a pending store or an earlier generation of the same store.
                        const pending = reason === 'Stale' && brand.key === 'amber-updated'
                            ? firstButton : page.getByRole('button', { name: other.button, exact: true });
                        await pending.click();
                        assert.equal(await page.locator('.hero').getAttribute('aria-busy'), 'true');
                        await neutral.focus();
                        await page.keyboard.press('Space');
                        await page.clock.runFor(250);
                        assert.equal(await neutral.getAttribute('aria-pressed'), 'true');
                        assert.ok(await neutral.evaluate(element => document.activeElement === element), 'switching keeps control focus');
                        assert.equal(await page.getByRole('heading', { level: 1, name: 'Storefront unavailable', exact: true }).count(), 1);
                        assert.equal(await page.locator('#store-intro').textContent(), 'No storefront information is available for this example.');
                        assert.equal(await page.locator('main article').count(), 0);
                        assert.equal(await page.locator('#store-mark').textContent(), '');
                        assert.equal((await page.locator('#plan-details').textContent()).trim(), '');
                        assert.equal(await page.locator('main').getAttribute('data-store-id'), null);
                        assert.equal(await page.locator('main').getAttribute('data-brand-revision'), null);
                        assert.equal(await page.locator('html').getAttribute('data-brand'), 'neutral');
                        assert.equal(await page.locator('html').getAttribute('data-theme'), 'light');
                        await checkLayout(page, width, 'ltr');
                        minContrast = Math.min(minContrast, await checkContrast(page));
                        if (screenshots && brand.key === 'jade') {
                            await page.screenshot({ path: join(screenshots, `${reason.toLowerCase()}-${width}.png`), fullPage: true });
                        }
                    }
                }
                assert.deepEqual(errors, [], 'no browser or CSP errors');
                assert.deepEqual(requests, [], 'an offline fixture issues no resource requests');
            } finally {
                await context.close();
            }
        }
    } finally {
        await browser.close();
    }
    console.log(`PLAT-017 passed 18 directory-to-browser catalog journeys and 36 neutral transitions at 3 widths. Minimum sampled text contrast ${minContrast.toFixed(2)}:1.`);
}

run().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
