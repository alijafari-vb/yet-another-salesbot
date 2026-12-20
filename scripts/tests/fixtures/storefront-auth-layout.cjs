const assert = require('node:assert/strict');
const { expect } = require('playwright/test');
const path = require('node:path');

async function eyes(page) {
    const fields = page.locator('.secret-field:visible');
    assert.ok(await fields.count());
    for (const field of await fields.all()) {
        const input = field.locator('input');
        const eye = field.locator('[data-reveal]');
        await expect(eye.locator('svg')).toBeVisible();
        const atLeft = () => field.evaluate(node => {
            const input = node.querySelector('input');
            const box = input.getBoundingClientRect();
            const eye = node.querySelector('[data-reveal]').getBoundingClientRect();
            return eye.left >= box.left && eye.right <= box.left + parseFloat(getComputedStyle(input).paddingLeft) + 1
                && eye.top >= box.top - 1 && eye.bottom <= box.bottom + 1;
        });
        assert.ok(await atLeft(), 'Password visibility button must fit inside the left input padding');
        const width = (await input.boundingBox()).width;
        await eye.click();
        await expect(input).toHaveAttribute('type', 'text');
        assert.equal((await input.boundingBox()).width, width);
        await eye.click();
        await expect(input).toHaveAttribute('type', 'password');
    }
}

async function matrix(page) {
    const original = page.viewportSize();
    const user = page.locator('input[name=username]');
    await expect(user).toHaveAttribute('autocomplete', 'username');
    await expect(page.locator('input[name=password]')).toHaveAttribute('autocomplete', 'current-password');
    for (const colorScheme of ['light', 'dark']) {
        await page.emulateMedia({ colorScheme });
        await page.reload();
        await expect(page.locator('html')).toHaveAttribute('data-theme', colorScheme);
        for (const width of [320, 390, 1440]) {
            await page.setViewportSize({ width, height: width === 1440 ? 900 : 780 });
            await user.fill('long_customer_'.padEnd(32, 'x'));
            await eyes(page);
            const check = async step => {
                assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
                if (process.env.YASB_LINK_PROOF) await page.screenshot({ animations: 'disabled',
                    path: path.join(process.env.YASB_LINK_PROOF, step + '-' + width + '-' + colorScheme + '.png') });
            };
            await check('login');
            if (width < 1440) {
                // Approximate the visual space available above a software keyboard.
                await page.setViewportSize({ width, height: 360 });
                await page.locator('input[name=password]').focus();
                await check('keyboard');
            }
        }
    }
    await user.fill('');
    await page.emulateMedia({ colorScheme: null });
    await page.setViewportSize(original);
}
module.exports = { eyes, matrix };
