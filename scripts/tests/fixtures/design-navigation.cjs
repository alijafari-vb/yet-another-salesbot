const assert = require('node:assert/strict');
const path = require('node:path');
const { expect } = require('playwright/test');

async function geometry(nav) {
    return nav.evaluate(async node => {
        await document.fonts.ready;
        const origin = node.getBoundingClientRect();
        return [node, ...node.querySelectorAll('button,svg')].map(element => {
            const rect = element.getBoundingClientRect();
            const style = getComputedStyle(element);
            return {
                box: [rect.x - origin.x, rect.y - origin.y, rect.width, rect.height],
                text: element === node ? null : element.textContent.trim(), color: element === node ? null : style.color,
                background: style.backgroundColor, radius: style.borderRadius,
                type: element.matches('button') ? [style.fontSize, style.fontWeight, style.lineHeight] : null,
            };
        });
    });
}

module.exports = async function compareNavigation(page, setHostTheme, screens) {
    const reference = await page.context().newPage();
    const viewport = page.viewportSize();
    const actual = page.locator('.seller-nav');
    const design = reference.locator('.nav');
    try {
        await reference.route('**/*', route => route.request().url() === 'http://localhost/'
            ? route.fulfill({ path: path.resolve(__dirname, '../../../docs/recovery/UI-UX/YASB-Design-v3.html'),
                contentType: 'text/html' }) : route.abort());
        await reference.goto('http://localhost/#web/home');
        await expect(actual.getByRole('button')).toHaveCount(4);
        await expect(actual.getByRole('button', { name: 'خانه' })).toHaveAttribute('aria-current', 'page');
        for (const light of [true, false]) {
            await setHostTheme(page, light);
            await reference.evaluate(dark => document.body.classList.toggle('dark', dark), !light);
            for (const width of [320, 390, 760, 761, 1440]) {
                const size = { width, height: 844 };
                await Promise.all([page.setViewportSize(size), reference.setViewportSize(size)]);
                await expect(actual).toBeInViewport({ ratio: 1 });
                const options = { animations: 'disabled', scale: 'css' };
                // Locator screenshots round fractional mobile viewports outwards,
                // sometimes including one pixel of the page behind the fixed bar.
                const capture = async (target, nav, suffix) => {
                    const file = screens && path.join(screens, width + (light ? '-light-' : '-dark-') + suffix + '.png');
                    if (width > 760) return nav.screenshot({ ...options, path: file });
                    const box = await nav.boundingBox();
                    return target.screenshot({ ...options, path: file,
                        clip: { x: 0, y: Math.round(box.y), width, height: box.height } });
                };
                const expected = await capture(reference, design, 'design');
                const observed = await capture(page, actual, 'actual');
                if (screens) {
                    const name = width + (light ? '-light' : '-dark');
                    await page.screenshot({ ...options, path: path.join(screens, name + '.png') });
                }
                assert.deepEqual(await geometry(actual), await geometry(design));
                if (width <= 760) {
                    assert.equal((await actual.boundingBox()).y, (await design.boundingBox()).y);
                    assert.ok(expected.equals(observed), 'Navigation pixels differ at ' + width + (light ? ' light' : ' dark'));
                }
            }
        }
        const account = actual.getByRole('button', { name: 'حساب', exact: true });
        await actual.getByRole('button', { name: 'خانه' }).focus();
        for (const name of ['اشتراک‌ها', 'خرید اشتراک', 'حساب']) {
            await page.keyboard.press('Tab');
            await expect(actual.getByRole('button', { name, exact: true })).toBeFocused();
        }
        await page.setViewportSize(viewport);
        await expect(account).toBeFocused();
        await page.keyboard.press('Enter');
        await expect(account).toHaveAttribute('aria-current', 'page');
        await expect(page.getByRole('button', { name: 'سفارش‌های من' })).toBeVisible();
        await actual.getByRole('button', { name: 'خانه' }).click();
        await expect(page.locator('.home-action-grid')).toBeVisible();
    } finally {
        await reference.close();
        await page.setViewportSize(viewport);
        await setHostTheme(page, true);
    }
};
