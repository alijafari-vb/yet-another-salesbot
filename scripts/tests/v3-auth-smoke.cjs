// YASB_TEST_DESIGN=1 node scripts/tests/storefront-p0.cjs (disposable MariaDB fixture)
const assert = require('node:assert/strict');
const path = require('node:path');
const { expect } = require('playwright/test');

module.exports = async function designAuthSmoke({ browser, origin, root, mini }) {
    const page = await browser.newPage({ viewport: { width: 385, height: 810 } });
    const errors = [];
    page.on('pageerror', error => { console.error(error.message); errors.push(error.message); });
    page.setDefaultTimeout(7500);
    const shop = name => origin + '/app/storefront.php?channel=' + name;
    const go = action => page.locator('main [data-go="' + action + '"]').first().click();
    const crop = async () => {
        // The extracted production shell has no prototype toolbar.
        await page.locator('.lab').evaluateAll(nodes => nodes.forEach(node => node.remove()));
        return page.locator('#auth').screenshot({ animations: 'disabled' });
    };
    const submit = () => page.click('#auth button:not([data-go])');
    const fill = async password => {
        await page.fill('#user', 'snow_1');
        await page.fill('#pass', password);
        await submit();
    };

    // Serve only the reference through Playwright. All application requests hit PHP.
    await page.route('**/app/reference.html', route => route.fulfill({
        path: path.join(root, 'docs/recovery/UI-UX/YASB-Design-v3.html'), contentType: 'text/html',
    }));
    await page.goto(origin + '/app/reference.html#web/login');
    const loginShot = await crop();
    await page.goto(origin + '/app/reference.html#web/signup');
    await page.reload();
    const signupShot = await crop();
    await page.goto(shop('alpha'));
    assert(loginShot.equals(await crop()), 'Login form differs from design');
    await page.waitForFunction(() => !!navigator.serviceWorker.controller);
    for (const action of ['tglogin', 'reset']) {
        await go(action);
        await page.waitForSelector('main .center bdi');
        await go('back');
        await page.waitForSelector('#auth');
    }
    await go('signup');
    assert(signupShot.equals(await crop()), 'Sign-up form differs from design');
    await page.fill('#user', 'a');
    await expect(page.locator('#userErr')).toContainText('حداقل');
    await go('eye:pass');
    await expect(page.locator('#pass')).toHaveAttribute('type', 'text');
    await fill('Test_12345');
    await go('later');
    const asset = page.waitForResponse(response => response.url().includes('/design-auth.js?'));
    await page.goto(shop('beta'));
    assert((await asset).fromServiceWorker(), 'Warm PWA load must reuse the public auth asset');
    await page.waitForSelector('#auth');
    await page.goto(shop('alpha'));
    await page.click('button.avatar');
    await expect(page.locator('main')).toContainText('snow_1');
    await go('security');
    await go('connect');
    await page.check('#consent');
    await page.click('[data-go=mergeOK]');
    await page.waitForSelector('main .center bdi');
    await go('back');
    await go('security');
    await go('change');
    await page.fill('#old', 'Test_12345');
    await page.fill('#pass', 'Test_23456');
    await submit();
    await fill('Test_12345');
    await expect(page.locator('#passErr')).not.toBeEmpty();
    await fill('Test_23456');
    await page.click('button.avatar');
    await go('logout3');
    await page.waitForSelector('#auth');
    await page.goto(mini);
    await page.waitForSelector('button.avatar');
    assert.deepEqual(errors, []);
    console.log('Design auth passed: two form screenshots, PWA warm load, Telegram login/reset challenge cancellation, registration, seller isolation, Telegram consent and cancellation, password rotation, login, logout and signed Mini App.');
};
