const { chromium } = require('playwright'),
    assert = require('node:assert/strict');
(async () => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH });
    try {
        const p = await browser.newPage();
        await p.route('https://shop.example.test/**', async (r) => {
            const path = new URL(r.request().url()).pathname;
            if (path === '/app/storefront.php')
                return r.fulfill({
                    contentType: 'text/html',
                    body: '<!doctype html><html dir="rtl" lang="fa" data-theme="dark"><meta charset="UTF-8"><link rel="stylesheet" href="assets/css/app.css"><link rel="stylesheet" href="assets/css/seller-store.css"><main class="seller-store app-shell"><section id="seller-content"></section></main></html>',
                });
            if (path.startsWith('/app/assets/') || path.startsWith('/app/fonts/'))
                return r.fulfill({ path: process.cwd() + path });
            return r.abort();
        });
        await p.goto('https://shop.example.test/app/storefront.php');
        await p.evaluate(async () => {
            const { sellerSetup } = await import('./assets/v1.3.5/seller-setup.js?v=4');
            sellerSetup(
                {
                    content: document.querySelector('section'),
                    request: async (_, data) => ({ revision: '2' }),
                    lock() {},
                    focusHeading() {},
                    membership: () => '',
                    back: '',
                },
                {
                    brand: 'فروشگاه دریا',
                    reference: 'test',
                    revision: 1,
                    setup: { slug: 's-123456abcdef', step: 'brand', offer: '', price: '', renewal: '' },
                },
            );
        });
        await p.getByLabel('پیام خوشامد').fill('به دریا خوش آمدید');
        await p.getByLabel('راهنمای خرید').fill('پلن را انتخاب کنید و مبلغ را بررسی کنید.');
        for (const width of [320, 390, 768]) {
            await p.setViewportSize({ width, height: 900 });
            for (const theme of ['classic', 'sea', 'plum', 'forest']) {
                await p.getByLabel('قالب فروشگاه').selectOption(theme);
                const ratio = await p.locator('.shop-intro').evaluate((el) => {
                    const color = getComputedStyle(el.querySelector('p')).color;
                    if (color !== 'rgb(255, 255, 255)') throw Error(color);
                    const [r, g, b] = getComputedStyle(el)
                        .backgroundColor.match(/\d+/g)
                        .map((x) => Number(x) / 255)
                        .map((v) => (v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4));
                    return 1.05 / (r * 0.2126 + g * 0.7152 + b * 0.0722 + 0.05);
                });
                assert(ratio >= 4.5);
                assert(await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
                console.log(width, theme, ratio.toFixed(2));
            }
            if (width === 390 && process.env.YASB_BRAND_IMAGE)
                await p.screenshot({
                    path: process.env.YASB_BRAND_IMAGE,
                    clip: { x: 0, y: 0, width, height: 790 },
                });
        }
    } finally {
        await browser.close();
    }
})();
