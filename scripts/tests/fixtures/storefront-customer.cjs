const assert = require('node:assert/strict');
const { expect } = require('playwright/test');
const { randomUUID } = require('node:crypto');
const path = require('node:path');

async function newCustomer({ browser, origin, alternateOrigin, shops, key, snapshot, settle, addImport, setUsage, deliverPublished }) {
    const admin = await browser.newPage({ ignoreHTTPSErrors: true });
    await admin.route('**/*', route => {
        if (new URL(route.request().url()).origin !== origin) return route.abort();
        return route.continue({ headers: { ...route.request().headers(), 'X-Fixture-Admin': key } });
    });
    await admin.goto(origin + '/panel/shopsettings.php');
    for (const width of [390, 1440]) {
        await admin.setViewportSize({ width, height: 900 });
        if (process.env.YASB_WEB_PROOF) await admin.screenshot({ fullPage: true, path: path.join(process.env.YASB_WEB_PROOF, 'settings-' + width + '.png') });
    }
    const uploadPhoto = async page => {
        await page.locator('[name=photo]').setInputFiles({ name: 'receipt.png', mimeType: 'image/png',
            buffer: await page.screenshot({ clip: { x: 0, y: 0, width: 10, height: 10 } }) });
        await page.getByRole('button', { name: 'ارسال رسید', exact: true }).click();
        await expect(page.locator('.seller-payment')).toContainText('در انتظار تأیید');
    };
    const registry = admin.locator('#seller-bots');
    const bot = shops.alpha;
    const botOwner = bot.registrationOwner;
    const proof = async (text, sender, update, type = 'private') => {
        const response = await admin.request.post(origin + '/api/seller-bot.php?channel=alpha', {
            headers: { 'X-Telegram-Bot-Api-Secret-Token': bot.webhookSecret },
            data: { update_id: update, message: { from: { id: sender }, chat: { id: sender, type }, text } },
        });
        assert.equal(response.status(), 200);
    };
    await expect(registry.locator('form')).toHaveCount(1);
    assert(!(await admin.content()).includes(bot.botToken));
    await registry.getByRole('button', { name: 'درخواست ثبت ربات' }).click();
    const command = registry.getByLabel('دستور تأیید');
    const first = await command.inputValue();
    await registry.getByRole('button', { name: 'جایگزینی دستور' }).click();
    await expect(command).not.toHaveValue(first);
    const second = await command.inputValue();
    assert.match(second, /^\/start bind_[a-f0-9]{32}$/);
    await proof(first, botOwner, 7001);
    await proof(second, botOwner + 1, 7002);
    await proof(second, botOwner, 7003, 'group');
    await admin.reload();
    await expect(registry.getByRole('button', { name: 'درخواست ثبت ربات' })).toBeVisible();
    await proof(second, botOwner, 7004);
    await proof(second, botOwner, 7004);
    await admin.reload();
    await expect(registry.getByRole('status')).toHaveText('ثبت و تأیید شد');
    await expect(command).toHaveCount(0);
    await settle('alpha', null);
    console.log('Seller bot registry: owner confirmed, old challenge, wrong sender, group and replay handled.');
    const disabled = await admin.request.post(origin + '/api/storefront.php?channel=alpha&session=register',
        { headers: { Origin: origin }, data: { username: 'disabled', password: randomUUID() } });
    assert.equal(disabled.status(), 404);
    for (const name of [...Object.keys(shops), 'slot']) {
        await admin.getByText(new RegExp('ورود وب.*' + name)).click();
    }
    await admin.getByRole('button', { name: 'ذخیره' }).click();
    await expect(admin.locator('[name^="f_web_password_"]:checked')).toHaveCount(3);
    assert.equal((await admin.request.get(origin + '/app/storefront.php?channel=slot')).status(), 404);
    assert.equal((await admin.request.get(origin + '/api/storefront.php?channel=slot&view=brand')).status(), 404);
    const shared = await admin.request.post(origin + '/api/storefront.php?channel=alpha&session=start',
        { headers: { Origin: origin, 'X-Fixture-Web-Login': 'alpha:' + key } });
    assert.equal(shared.status(), 401);
    // Two independent PHP servers race for one platform name, without sharing a session lock.
    const register = (host, username) => admin.request.post(host + '/api/storefront.php?channel=alpha&session=register',
        { headers: { Origin: host }, data: { username, password: randomUUID() } });
    const raced = await Promise.all([register(origin, 'Parallel'), register(alternateOrigin, 'PARALLEL')]);
    assert.deepEqual(raced.map(response => response.status()).sort(), [200, 409]);
    for (const invalid of ['ab', 'white space', 'نام', 'a'.repeat(33)]) {
        assert.equal((await register(origin, invalid)).status(), 400);
    }
    await admin.close();
    const context = await browser.newContext({ ignoreHTTPSErrors: true });
    await context.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
    const page = await context.newPage();
    const capture = async (name, mask = []) => {
        if (!process.env.YASB_WEB_PROOF) return;
        const size = page.viewportSize();
        const height = await page.evaluate(() => document.documentElement.scrollHeight);
        // Keep the fixed tab bar below the last action in tall evidence captures.
        if (height > size.height) await page.setViewportSize({ width: size.width, height });
        await page.screenshot({ animations: 'disabled', mask, path: path.join(process.env.YASB_WEB_PROOF, name + '.png') });
        if (height > size.height) await page.setViewportSize(size);
    };
    let publishedLink;
    for (const [name, shop] of Object.entries(shops)) {
        const width = name === 'alpha' ? 390 : 1440;
        await page.setViewportSize({ width, height: 900 });
        await page.goto(origin + '/shop/' + name);
        await expect(page.locator('input:visible')).toHaveCount(2);
        const user = page.getByLabel('نام کاربری');
        const pass = page.getByLabel('رمز عبور');
        const click = title => page.getByRole('button', { name: title, exact: true }).click();
        const username = 'Customer_' + name;
        const password = name === 'alpha' ? '730519' : randomUUID();
        if (process.env.YASB_LINK_PROOF) await page.screenshot({ animations: "disabled", path: path.join(process.env.YASB_LINK_PROOF, "login-" + width + ".png") });
        const post = (session, data, seller = name, client = context.request) =>
            client.post(origin + '/api/storefront.php?channel=' + seller + '&session=' + session,
                { headers: { Origin: origin }, data });
        const { eyes, matrix } = require('./storefront-auth-layout.cjs');
        await expect(page.locator('[data-tg-start]')).toHaveCount(shop.identityApp ? 2 : 0);
        await expect(page.locator('[data-auth=recover]')).toHaveCount(0);
        if (shop.identityApp) await matrix(page);
        await click('ساخت حساب');
        await eyes(page);
        await expect(page.locator('input:visible')).toHaveCount(2);
        await expect(pass).toHaveAttribute('type', 'password');
        await capture('signup-' + width);
        const proof = async step => {
            assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), step);
            if (process.env.YASB_LINK_PROOF) await page.screenshot({ animations: 'disabled',
                path: path.join(process.env.YASB_LINK_PROOF, step + '-' + width + '.png') });
        };
        await expect(user).toHaveValue('');
        await expect(page.locator('.auth-field small:visible')).toHaveCount(0);
        await proof('signup');
        await user.fill('ab');
        await pass.fill('12345');
        await click('ساخت حساب');
        await expect(page.locator('.auth-field small:visible')).toHaveCount(2);
        await proof('validation');
        await user.fill('bad name');
        await expect(page.locator('#error-username')).toContainText('انگلیسی');
        await click('نمایش رمز');
        await expect(pass).toHaveAttribute('type', 'text');
        await click('پنهان کردن رمز');
        await expect(pass).toHaveAttribute('type', 'password');
        assert.equal((await post('register', { username, password: '12345' })).status(), 400);
        await user.fill(username);
        await pass.fill(password);
        await click('ساخت حساب');
        await expect(page.locator('.home-action-grid')).toBeVisible();
        if (shop.identityApp) {
            await expect(page.locator('.telegram-offer [data-connect]')).toBeVisible();
            await proof('offer');
            await click('بعداً');
            await expect(page.locator('.telegram-offer')).toHaveCount(0);
            await click('حساب');
            await page.evaluate(() => { window.open = () => null; });
            await click('اتصال به تلگرام');
            await expect(page.locator('.seller-match')).toBeVisible();
            await expect(page.locator('[name=telegramId]')).toHaveCount(0);
            await click('لغو');
            await expect(page.locator('.profile-panel')).toBeVisible();
        } else {
            await click('حساب');
        }
        await expect(page.locator('.profile-panel')).toBeVisible();
        if (name === 'alpha') {
            await expect(page.getByRole('button', { name: 'شروع فروشندگی' })).toBeVisible();
            await click('شروع فروشندگی');
            await expect(page.getByText(/۵۴٬۰۰۰/)).toBeVisible();
            await capture('seller-terms');
            const view = (await context.request.get(origin + '/api/storefront.php?channel=alpha&view=brand')).headers()['x-store-view'];
            const apply = (data, token = view) => context.request.post(origin + '/api/storefront.php?channel=alpha&session=seller-apply',
                { headers: { Origin: origin, 'X-Store-View': token }, data });
            const beforeEnrollment = await context.request.post(origin + '/api/storefront.php?channel=alpha&session=seller-credit',
                { headers: { Origin: origin, 'X-Store-View': view }, data: {} });
            assert.equal(beforeEnrollment.status(), 409);
            const terms = { terms: 'free-prepaid-v1', sample: '54000', password };
            assert.equal((await post('seller-apply', terms)).status(), 403);
            assert.equal((await apply(terms, 'old-view')).status(), 401);
            assert.equal((await apply({ ...terms, seller: 22 })).status(), 400);
            assert.equal((await apply({ ...terms, sample: '1' })).status(), 409);
            assert.equal((await apply({ ...terms, password: randomUUID() })).status(), 401);
            await page.getByLabel('رمز عبور').fill(password);
            await click('ثبت درخواست');
            await expect(page.getByText('درخواست تأیید شد')).toBeVisible();
            await click('راه‌اندازی فروشگاه');
            await page.getByLabel('نام فروشگاه').fill('فروشگاه آزمایشی');
            await click('ذخیره پیش‌نویس');
            await expect(page.getByText('پیش‌نویس ذخیره شد')).toBeVisible();
            await click('حساب شخصی');
            await click('فروشگاه من');
            await expect(page.getByLabel('نام فروشگاه')).toHaveValue('فروشگاه آزمایشی');
            await page.getByLabel('نام فروشگاه').fill('فروشگاه دریا');
            await click('حساب شخصی');
            await click('فروشگاه من');
            await expect(page.getByLabel('نام فروشگاه')).toHaveValue('فروشگاه دریا');
            await page.getByLabel('قالب فروشگاه').selectOption('forest');
            await page.getByLabel('پیام خوشامد').fill('به دریا خوش آمدید');
            await page.getByLabel('راهنمای خرید').fill('پلن را انتخاب کنید و مبلغ را بررسی کنید.');
            await expect(page.locator('[data-intro-preview]')).toContainText('به دریا خوش آمدید');
            await capture('seller-draft');
            await expect(page.locator('[data-setup-url]')).toBeVisible();
            const link = await page.locator('[data-setup-url]').inputValue();
            assert.equal(new URL(link).origin, origin);
            assert.match(link.slice(origin.length), /^\/s\/[a-f0-9]{12}$/);
            const started = Date.now();
            const beforeTrial = snapshot();
            await click('انتخاب محصول');
            await page.locator('select[name=offer]').selectOption('standard');
            await page.locator('[name=price]').fill('۹۱۰۰۰');
            await page.locator('[name=renewal]').fill('47000');
            await expect(page.locator('[data-save-status]')).toHaveText('پیش‌نویس ذخیره شد');
            await capture('setup-product');
            const desktop = await browser.newPage({ ignoreHTTPSErrors: true, viewport: { width: 1440, height: 1100 } });
            await desktop.goto(origin + '/app/storefront.php?channel=alpha#shop/s-' + link.split('/').pop());
            await expect(desktop).toHaveURL(link);
            await expect(desktop.locator('[data-setup-step]')).toHaveCount(0);
            await desktop.getByLabel('نام کاربری').fill(username);
            await desktop.getByLabel('رمز عبور').fill(password);
            const press = title => desktop.getByRole('button', { name: title, exact: true }).click({ timeout: 8000 });
            await press('ورود');
            await expect(desktop.locator('[name=price]')).toHaveValue('91000');
            await expect(desktop.locator('[name=renewal]')).toHaveValue('47000');
            await expect(desktop.locator('[data-setup-url]')).toHaveValue(link);
            await press('پیش‌نمایش فروشگاه');
            await expect(desktop.locator('.seller-setup .shop-intro')).toContainText('به دریا خوش آمدید');
            await press('خرید آزمایشی');
            await expect(desktop.locator('[data-trial-receipt]')).toHaveCount(0);
            await press('تأیید خرید آزمایشی');
            const receipt = desktop.locator('[data-trial-receipt]');
            await expect(receipt).toContainText('خرید آزمایشی موفق بود');
            const number = await receipt.locator('bdi').innerText();
            if (process.env.YASB_WEB_PROOF) await desktop.screenshot({ fullPage: true,
                path: path.join(process.env.YASB_WEB_PROOF, 'setup-desktop.png') });
            await desktop.goto(link.slice(0, -1) + (link.endsWith('a') ? 'b' : 'a'));
            await expect(desktop.getByText('این پیش‌نویس در دسترس نیست')).toBeVisible();
            await expect(desktop.locator('[data-setup-step]')).toHaveCount(0);
            await desktop.close();
            await page.locator('[name=price]').fill('92000');
            await expect(page.locator('[data-save-status]')).toContainText('نسخه یا شرایط');
            await click('دریافت نسخهٔ تازه');
            await expect(page.locator('[data-trial-receipt] bdi')).toHaveText(number);
            await capture('setup-receipt');
            assert.deepEqual(snapshot(), beforeTrial);
            const publish = body => context.request.post(origin + '/api/storefront.php?channel=alpha&session=seller-publish',
                { headers: { Origin: origin, 'X-Store-View': view }, data: body });
            const slug = 's-' + link.split('/').pop();
            const read = await context.request.post(origin + '/api/storefront.php?channel=alpha&session=seller',
                { headers: { Origin: origin, 'X-Store-View': view }, data: {} });
            const { revision } = (await read.json()).obj;
            const payload = { revision, slug, receipt: number };
            assert.equal((await publish({ ...payload, revision: '1' })).status(), 409);
            assert.equal((await publish({ ...payload, receipt: 'wrong' })).status(), 409);
            await click('انتشار فروشگاه');
            assert.equal((await context.request.get(origin + '/shop/slot')).status(), 404);
            await click('تأیید انتشار');
            await expect(page.locator('[data-published]')).toBeVisible();
            console.log('Product step through publication (ms)', Date.now() - started);
            assert.equal((await publish(payload)).status(), 200);
            await capture('published');
            await click('تأیید واریز');
            await page.locator('[name=card]').fill('4111111111111111');
            await page.locator('[name=password]').fill(password);
            await click('ثبت کارت');
            await expect(page.getByText('کارت ثبت شد.')).toBeVisible();
            await click('فروشگاه من');
            await click('صورتحساب عمده');
            await expect(page.getByRole('heading', { name: 'صورتحساب عمده' })).toBeVisible();
            await expect(page.locator('dd').first()).toContainText('۲۵۰٬۰۰۰');
            const statementUrl = origin + '/api/storefront.php?channel=alpha&session=seller-credit';
            const statement = data => context.request.post(statementUrl, {
                headers: { Origin: origin, 'X-Store-View': view }, data,
            });
            assert.deepEqual((await (await statement({})).json()).obj,
                { availableToman: 250000, reservedToman: 0, outstandingToman: 0, suspended: false });
            assert.equal((await statement({ tenant: 21 })).status(), 400);
            const adminPanel = origin + '/panel/shopsettings.php';
            assert.equal((await context.request.get(adminPanel)).status(), 403);
            const operator = await browser.newContext({ ignoreHTTPSErrors: true });
            try {
                assert.equal((await operator.request.get(adminPanel, { headers: { 'X-Fixture-Admin': key } })).status(), 200);
                assert.equal((await operator.request.post(statementUrl, {
                    headers: { Origin: origin, 'X-Fixture-Admin': key }, data: {},
                })).status(), 401);
            } finally {
                await operator.close();
            }
            await capture('wholesale-statement');
            await click('حساب شخصی');
            await expect(page.locator('.profile-panel')).toBeVisible();
            await expect(page.getByText('ماندهٔ اعتبار عمده')).toHaveCount(0);
            await click('فروشگاه من');
            publishedLink = link;
            await click('ویرایش محصول و قیمت');
            await page.locator('[name=price]').fill('99000');
            await expect(page.locator('[data-save-status]')).toHaveText('پیش‌نویس ذخیره شد');
            assert.equal((await publish(payload)).status(), 409);
            assert.deepEqual(snapshot(), beforeTrial);
            await click('حساب شخصی');
        } else {
            await expect(page.locator('[data-seller-space]')).toHaveCount(0);
            assert.equal((await post('seller', {})).status(), 404);
        }
        await expect(page.locator('[data-auth=codes]')).toHaveCount(0);
        await click('تغییر رمز');
        await eyes(page);
        await page.locator('[data-reveal=replacement]').click();
        await expect(page.locator('[name=replacement]')).toHaveAttribute('type', 'text');
        await expect(page.locator('[name=password]')).toHaveAttribute('type', 'password');
        await click('بازگشت');
        assert.ok([400, 404].includes((await post('codes', { password })).status()));
        assert.ok([400, 404].includes((await post('recover', { username, password, code: randomUUID() })).status()));
        await page.locator('.seller-nav [data-section=home]').click();
        const other = name === 'alpha' ? 'beta' : 'alpha';
        assert.equal((await post('register', { username: username.toLowerCase(), password }, other)).status(), 409);
        assert.equal((await post('register', { username, password, email: '' })).status(), 400);
        assert.equal((await post('login', { username, password: randomUUID() })).status(), 401);
        await expect(page.getByRole('heading', { name: shop.brand.name })).toBeVisible();
        await expect(page.locator('.seller-nav')).toBeVisible();
        await expect(page.locator('.home-action-grid a')).toHaveCount(4);
        await capture('home-' + width);
        await page.getByRole('link', { name: /خرید اشتراک/ }).click();
        await expect(page.getByRole('button', { name: /اشتراک ۳۰ روزه/ })).toBeVisible();
        await capture('shop-' + width);
        const pick = page.getByRole('button', { name: /اشتراک ۳۰ روزه/ });
        await pick.click();
        await expect(page.getByRole('heading', { name: 'مرور سفارش' })).toBeVisible();
        await capture('review-' + width);
        await page.getByRole('button', { name: 'بازگشت به پلن‌ها' }).click();
        await expect(pick).toBeVisible();
        const count = name === 'alpha' ? 0 : 2;
        assert.equal(snapshot().invoices.length, count);
        await pick.click();
        const confirm = page.getByRole('button', { name: 'تأیید و صدور فاکتور' });
        if (!count) {
            await page.route('**/api/storefront.php?*', async route => {
                if (route.request().postDataJSON()?.draftId) {
                    const result = await route.fetch();
                    assert.ok(result.ok());
                    return route.abort();
                }
                return route.continue();
            });
            await confirm.click();
            await expect(page.getByText(/ارتباط با فروشگاه برقرار نشد/)).toBeVisible();
            await page.unroute('**/api/storefront.php?*');
            assert.equal(snapshot().invoices.length, 1);
        }
        await confirm.click();
        await expect(page.getByRole('heading', { name: 'سفارش ثبت شد' })).toBeVisible();
        const invoice = await page.locator('[data-invoice-id]').getAttribute('data-invoice-id');
        const state = snapshot();
        assert.equal(state.invoices.length, count + 1);
        assert.equal(state.payments, count);
        assert.equal(state.invoices[count].invoiceId, invoice);
        await page.getByRole('button', { name: 'حساب', exact: true }).click();
        await page.getByRole('button', { name: 'خروج', exact: true }).click();
        await expect(user).toBeVisible();
        await page.reload();
        await user.fill(username.toUpperCase());
        await pass.fill(password);
        await click('ورود');
        if (shop.identityApp) {
            await expect(page.locator('.telegram-offer')).toHaveCount(1);
            await proof('reminder');
            await click('بعداً');
            await expect(page.locator('.telegram-offer')).toHaveCount(0);
        }
        await page.locator('button[data-section="orders"], .home-action-grid a[href="#/orders"]').click();
        await expect(page.locator('[data-invoice]')).toHaveCount(1);
        await page.locator('[data-invoice]').click();
        await expect(page.locator('[data-invoice-id]')).toHaveAttribute('data-invoice-id', invoice);
        if (name === 'alpha') {
            await click('حساب');
            await click('فروشگاه من');
            await click('صورتحساب عمده');
            await expect(page.locator('dd').first()).toHaveText('۲۵۰٬۰۰۰ تومان');
            await expect(page.locator('[data-invoice-id]')).toHaveCount(0);
            await click('حساب شخصی');
            await page.locator('button[data-section="orders"], .home-action-grid a[href="#/orders"]').click();
            await page.locator('[data-invoice]').click();
            await expect(page.locator('[data-invoice-id]')).toHaveAttribute('data-invoice-id', invoice);
            await expect(page.getByText('ماندهٔ اعتبار عمده')).toHaveCount(0);
        }
        await capture('invoice-' + width);
        const transfer = page.getByText('واریز بانکی', { exact: true });
        if (name === 'alpha') await uploadPhoto(page);
        else {
            await transfer.click({ timeout: 5000 });
            await expect(page.locator('.seller-payment')).toContainText('TEST-' + name);
            await expect(page.getByText('89,000 تومان', { exact: true }).first()).toBeVisible();
            await expect(page.locator('.seller-transfer')).toContainText('890,000 ریال');
        }
        await capture('transfer-' + width);
        await settle(name, invoice);
        await page.getByRole('button', { name: 'بررسی وضعیت سفارش' }).click();
        await expect(page.getByRole('button', { name: 'کپی لینک اشتراک' })).toBeVisible();
        await expect(page.getByRole('button', { name: /تمدید ۳۰ روزه/ })).toBeVisible();
        await expect(transfer).toHaveCount(0);
        const delivered = snapshot();
        assert.equal(delivered.payments, count + 1);
        assert.equal(delivered.forapp.filter(row => row.invoiceId === invoice).length, name === 'alpha' ? 0 : 1);
        assert.equal(delivered.invoices[count].state, 'delivered');
        await page.getByText('راهنمای اتصال', { exact: true }).click();
        await expect(page.getByText(/در برنامهٔ اتصال/)).toBeVisible();
        await capture('guide-' + width, [page.locator('input[readonly]')]);
        await expect(page.getByRole('button', { name: 'پشتیبانی این سفارش' })).toBeVisible();
        const renew = page.getByRole('button', { name: /تمدید ۳۰ روزه/ });
        await renew.click();
        await expect(page.getByRole('heading', { name: 'مرور تمدید' })).toBeVisible();
        await capture('renew-' + width);
        await page.getByRole('button', { name: 'بازگشت به سفارش' }).click();
        await expect(renew).toBeVisible();
        assert.equal(snapshot().invoices.length, count + 1);
        await renew.click();
        await confirm.click();
        await expect(page.getByRole('heading', { name: 'سفارش ثبت شد' })).toBeVisible();
        const renewal = await page.locator('[data-invoice-id]').getAttribute('data-invoice-id');
        assert.notEqual(renewal, invoice);
        if (name === 'alpha') await uploadPhoto(page);
        else {
            await transfer.click();
            await expect(page.locator('.seller-transfer')).toContainText('450,000 ریال');
        }
        await settle(name, renewal, true);
        await page.getByRole('button', { name: 'بررسی وضعیت سفارش' }).click();
        await expect(page.getByText('تمدید انجام شد', { exact: true })).toBeVisible();
        const renewed = snapshot();
        assert.equal(renewed.payments, count + 2);
        assert.equal(renewed.invoices.length, count + 2);
        await page.getByRole('button', { name: 'خانه' }).click();
        await expect(page.locator('.home-action-grid')).toBeVisible();
        await capture('active-home-' + width);
        if (width === 1440) {
            const size = page.viewportSize();
            await page.setViewportSize({ width: 390, height: 844 });
            await capture('representative-mobile');
            await page.setViewportSize(size);
        }
        await page.getByRole('link', { name: /اشتراک‌های من/ }).click();
        await expect(page.locator('[data-invoice]')).toHaveCount(1);
        const bought = page.locator('.service-preview[data-invoice]');
        await expect(bought).toContainText('ربکا');
        await expect(bought).toContainText('2 GB');
        await expect(bought).toContainText('8 GB');
        await expect(bought).not.toContainText('زمان نامشخص');
        addImport(shop.sellerId, renewed.invoices[count].customer_id);
        await page.getByRole('button', { name: 'اشتراک‌ها', exact: true }).click();
        const imported = page.locator('article.service-preview');
        await expect(imported).toHaveCount(1);
        await expect(imported).toContainText('اشتراک وارداتی');
        await expect(imported).toContainText('وضعیت نامشخص');
        await expect(imported).toContainText('زمان نامشخص');
        await expect(imported).not.toContainText(/0 B|فعال/);
        await expect(page.locator('[data-invoice]')).toHaveCount(1);
        setUsage(name, invoice);
        await bought.click();
        await page.getByRole('button', { name: 'به‌روزرسانی مصرف و وضعیت' }).click();
        await expect(bought).toContainText('3 GB');
        await expect(bought).toContainText('7 GB');
        await capture('services-' + width);
        await page.locator('[data-invoice]').click();
        await page.getByRole('button', { name: 'پشتیبانی این سفارش' }).click();
        await page.getByLabel('موضوع').fill('اتصال به سرویس ' + name);
        await page.getByLabel('متن پیام').fill('برای اتصال راهنمایی می‌خواهم.');
        const file = page.locator('input[type=file]');
        await file.setInputFiles({ name: 'sample.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\nSynthetic attachment\n') });
        const send = page.getByRole('button', { name: 'ارسال تیکت' });
        const lost = async route => {
            const result = await route.fetch();
            assert.equal(result.status(), 200);
            return route.abort();
        };
        await page.route('**/api/storefront.php?*tickets=customer*', lost, { times: 1 });
        await send.click();
        await expect(page.getByText(/پاسخ دریافت نشد/)).toBeVisible();
        await send.click();
        await expect(page.getByRole('link', { name: 'دریافت پیوست' })).toBeVisible();
        const attachment = page.getByRole('link', { name: 'دریافت پیوست' });
        const received = page.waitForEvent('download');
        await attachment.click();
        const download = await received;
        assert.equal(download.suggestedFilename(), 'ticket-attachment.pdf');
        assert.equal(require('node:fs').readFileSync(await download.path(), 'utf8'), '%PDF-1.4\nSynthetic attachment\n');
        const id = await attachment.getAttribute('data-for');
        const url = new URL(origin + '/api/storefront.php?tickets=customer&ticketId=' + id + '&attachmentId=' + await attachment.getAttribute('data-file'));
        url.searchParams.set('channel', other);
        assert.equal((await context.request.get(url.href)).status(), name === 'alpha' ? 401 : 404);
        const staff = origin + '/api/checkout-draft.php?channel=' + name + '&tickets=seller';
        const auth = { Authorization: 'Bearer ' + shop.supportKey };
        assert.equal((await (await context.request.get(staff, { headers: auth })).json()).obj.items.length, 1);
        assert.equal((await context.request.post(staff + '&ticketId=' + id, { headers: auth,
            data: { id: randomUUID().replaceAll('-', ''), body: 'اشتراک را به‌روز کنید.' } })).status(), 200);
        await page.reload();
        await page.getByRole('link', { name: /پشتیبانی/ }).click();
        await expect(page.getByText('اتصال به سرویس ' + other)).toHaveCount(0);
        await page.getByText('اتصال به سرویس ' + name).click();
        await expect(page.getByText('اشتراک را به‌روز کنید.')).toBeVisible();
        await page.getByLabel('متن پیام').fill('اتصال برقرار شد.');
        await page.getByRole('button', { name: 'ارسال پاسخ' }).click();
        await expect(page.getByText('اتصال برقرار شد.')).toBeVisible();
        await capture('thread-' + width);
        await page.getByText('بستن تیکت', { exact: true }).click();
        await page.getByRole('button', { name: 'تأیید بستن' }).click();
        await expect(page.getByText('تیکت بسته شده است.')).toBeVisible();
        await expect(page.getByLabel('متن پیام')).toHaveCount(0);
        await page.getByRole('button', { name: 'حساب', exact: true }).click();
        await expect(page.getByText('18 امتیاز', { exact: true })).toBeVisible();
        await expect(page.locator('.profile-heading h2')).toHaveText(username.toLowerCase());
        await expect(page.locator('#seller-brand .header-actions [data-section=account]')).toBeHidden();
        await capture('account-' + width);
        await proof('account');
        await page.getByRole('button', { name: 'تاریخچهٔ امتیازها' }).click();
        await expect(page.locator('[data-invoice]')).toHaveCount(2);
        await expect(page.locator('[data-invoice="' + invoice + '"]')).toBeVisible();
        await expect(page.locator('[data-invoice="' + renewal + '"]')).toBeVisible();
        await capture('points-' + width);
        assert.deepEqual(snapshot(), renewed);
        const api = origin + '/api/storefront.php?channel=' + name;
        const previous = await context.request.get(api + '&view=subscriptions');
        assert.equal((await previous.json()).obj.items.length, 2);
        const oldView = previous.headers()['x-store-view'];
        assert.ok(oldView);
        if (shop.webOnly) {
            assert.equal((await context.request.get(origin + '/app/seller.php?channel=' + name)).status(), 404);
            assert.equal((await context.request.get(origin + '/api/checkout-draft.php?channel=' + name + '&view=subscriptions')).status(), 404);
            assert.equal(await page.evaluate(() => typeof window.Telegram), 'undefined');
        }
        const sibling = await context.newPage();
        await sibling.goto(origin + '/' + name + '/');
        await expect(sibling.locator('.service-preview')).toHaveCount(2);
        await page.getByRole('button', { name: 'حساب', exact: true }).click();
        await page.getByRole('button', { name: 'خروج', exact: true }).click();
        await expect(sibling.getByLabel('نام کاربری')).toBeVisible();
        await expect(sibling.locator('.service-preview')).toHaveCount(0);
        const device = await browser.newContext({ ignoreHTTPSErrors: true });
        assert.equal((await post('login', { username, password }, name, device.request)).status(), 200);
        const remote = (action, data) => post(action, data, name, device.request);
        assert.equal((await device.request.get(api + '&invoiceId=' + invoice)).status(), 200);
        const replacement = '831095';
        assert.equal((await remote('change', { password, replacement })).status(), 200);
        assert.equal((await remote('login', { username, password })).status(), 401);
        assert.equal((await remote('login', { username, password: replacement })).status(), 200);
        assert.equal((await post('login', { username, password: replacement }, other, device.request)).status(), 401);
        assert.equal((await post('login', { username, password }, other, device.request)).status(), 200);
        const otherApi = origin + '/api/storefront.php?channel=' + other;
        assert.equal((await device.request.get(otherApi + '&invoiceId=' + invoice)).status(), 404);
        const before = snapshot();
        const headers = { Origin: origin };
        for (const data of [{ refreshSubscription: invoice },
            { requestReference: 'foreign-renewal', offer: 'standard', renewalOf: invoice }]) {
            assert.equal((await device.request.post(otherApi, { headers, data })).status(), 404);
        }
        assert.equal((await device.request.get(otherApi + '&invoiceId=' + renewal)).status(), 404);
        assert.equal((await device.request.get(url.href)).status(), 404);
        assert.deepEqual((await (await device.request.get(otherApi + '&view=subscriptions')).json()).obj.items, []);
        assert.deepEqual(snapshot(), before);
        assert.equal((await remote('end-all', {})).status(), 200);
        assert.equal((await device.request.get(otherApi + '&view=subscriptions')).status(), 401);
        await device.close();
        await click('ساخت حساب');
        await user.fill('other_' + name);
        await pass.fill(randomUUID());
        await click('ساخت حساب');
        if (shop.identityApp) {
            await click('بعداً');
            await expect(page.locator('.telegram-offer')).toHaveCount(0);
        } else await expect(page.locator('[data-connect]')).toHaveCount(0);
        await expect(page.locator('.empty')).toBeVisible();
        await expect(sibling.locator('.empty')).toBeVisible();
        await sibling.close();
        await capture('switched-' + width);
        assert.equal((await context.request.get(api + '&view=subscriptions', { headers: { 'X-Store-View': oldView } })).status(), 401);
        assert.equal((await context.request.get(api + '&invoiceId=' + invoice)).status(), 404);
        assert.equal((await context.request.post(api, { headers: { Origin: origin }, data: { refreshSubscription: invoice } })).status(), 404);
        url.searchParams.set('channel', name);
        assert.equal((await context.request.get(url.href)).status(), 404);
        assert.deepEqual((await (await context.request.get(api + '&view=subscriptions')).json()).obj.items, []);
        assert.deepEqual(snapshot(), renewed);
    }

    const buyer = await browser.newPage({ ignoreHTTPSErrors: true, viewport: { width: 390, height: 980 } });
    const before = snapshot();
    await buyer.goto(publishedLink);
    assert.equal(buyer.url(), publishedLink);
    const clickBuyer = name => buyer.getByRole('button', { name, exact: true }).click({ timeout: 8000 });
    await clickBuyer('ساخت حساب');
    await buyer.getByLabel('نام کاربری').fill('sea_customer');
    await buyer.getByLabel('رمز عبور').fill(randomUUID());
    await clickBuyer('ساخت حساب');
    await expect(buyer.getByRole('heading', { name: 'فروشگاه دریا' })).toBeVisible();
    await expect(buyer.locator('.shop-intro[data-theme-name="forest"]')).toContainText('پلن را انتخاب کنید');
    await expect(buyer.locator('[data-setup-step]')).toHaveCount(0);
    await buyer.getByRole('link', { name: /خرید اشتراک/ }).click();
    await buyer.getByRole('button', { name: /اشتراک ۳۰ روزه/ }).click();
    await expect(buyer.getByRole('heading', { name: 'مرور سفارش' })).toBeVisible();
    if (process.env.YASB_WEB_PROOF) await buyer.screenshot({ path: path.join(process.env.YASB_WEB_PROOF, 'public-review.png') });
    await clickBuyer('تأیید و صدور فاکتور');
    await expect(buyer.getByRole('heading', { name: 'سفارش ثبت شد' })).toBeVisible();
    await expect(buyer.locator('.seller-payment')).toContainText('کارت‌به‌کارت');
    await expect(buyer.locator('.seller-payment')).toContainText('1111');
    await expect(buyer.locator('.seller-transfer')).toHaveCount(0);
    const id = await buyer.locator('[data-invoice-id]').getAttribute('data-invoice-id');
    await uploadPhoto(buyer);
    const after = snapshot();
    assert.equal(after.invoices.length, before.invoices.length + 1);
    const order = after.invoices.find(row => row.invoiceId === id);
    assert.equal(Number(order.tenant_id), 23);
    assert.equal(Number(order.final_price), 91000);
    assert.equal(after.payments, before.payments);
    assert.equal(after.botUpdates, before.botUpdates);
    const manifest = await (await buyer.request.get(origin + '/app/storefront-manifest.php?channel=slot')).json();
    assert.equal(manifest.start_url, new URL(publishedLink).pathname);
    assert.equal(manifest.name, 'فروشگاه دریا');
    assert.equal((await buyer.request.post(origin + '/api/storefront.php?channel=slot&session=seller',
        { headers: { Origin: origin }, data: {} })).status(), 404);
    await expect.poll(() => buyer.evaluate(() => navigator.serviceWorker.controller?.scriptURL)).toBe(origin + '/s/worker.js');
    const scope = await buyer.evaluate(async () => (await navigator.serviceWorker.ready).scope);
    assert.equal(scope, origin + '/s/');
    // Publish a second price and brand while the first invoice is still open.
    const owner = await browser.newPage({ ignoreHTTPSErrors: true, viewport: { width: 390, height: 900 } });
    const ownerApi = origin + '/api/storefront.php?channel=alpha';
    const buyerApi = origin + '/api/storefront.php?channel=slot';
    const otherManifest = origin + '/app/storefront-manifest.php?channel=beta';
    const otherBefore = await (await buyer.request.get(otherManifest)).json();
    const ownerClick = title => owner.getByRole('button', { name: title, exact: true }).click({ timeout: 8000 });
    const login = { username: 'Customer_alpha', password: '831095' };
    assert.equal((await owner.request.post(ownerApi + '&session=login', {
        headers: { Origin: origin }, data: login,
    })).status(), 200);
    await require('./owner-policy.cjs')({ browser, owner, buyer, origin, alternateOrigin, key, snapshot, id, login });
    await owner.goto(origin + '/shop/alpha');
    await ownerClick('حساب');
    await ownerClick('فروشگاه من');
    await expect(owner.locator('[name=price]')).toHaveValue('99000');
    await ownerClick('ویرایش نام فروشگاه');
    await owner.getByLabel('نام فروشگاه').fill('فروشگاه باران');
    await owner.getByLabel('قالب فروشگاه').selectOption('plum');
    await owner.getByLabel('پیام خوشامد').fill('به باران خوش آمدید');
    await ownerClick('انتخاب محصول');
    await ownerClick('پیش‌نمایش فروشگاه');
    await ownerClick('خرید آزمایشی');
    await ownerClick('تأیید خرید آزمایشی');
    await ownerClick('انتشار تغییرات');
    await ownerClick('تأیید انتشار');
    await expect(owner.locator('[data-published]')).toBeVisible();
    await buyer.reload();
    await expect(buyer.getByRole('heading', { name: 'فروشگاه باران' })).toBeVisible();
    await expect(buyer.locator('.shop-intro[data-theme-name="plum"]')).toContainText('به باران خوش آمدید');
    const view = (await owner.request.get(ownerApi + '&view=brand')).headers()['x-store-view'];
    const headers = { Origin: origin, 'X-Store-View': view };
    const state = (await (await owner.request.post(ownerApi + '&session=seller', { headers, data: {} })).json()).obj;
    const restore = { revision: state.revision, generation: state.setup.history.generation };
    await owner.locator('[data-brand-history] summary').click();
    await expect(owner.locator('[data-brand-history]')).toContainText('فروشگاه دریا');
    await ownerClick('تأیید بازگردانی ظاهر');
    await expect(owner.locator('[data-save-status]')).toHaveText('ظاهر فروشگاه بازگردانده شد');
    assert.equal((await owner.request.post(ownerApi + '&session=seller-restore', { headers, data: restore })).status(), 409);
    await buyer.reload();
    await expect(buyer.getByRole('heading', { name: 'فروشگاه دریا' })).toBeVisible();
    await expect(buyer.locator('.shop-intro[data-theme-name="forest"]')).toContainText('به دریا خوش آمدید');
    const offers = await (await buyer.request.get(buyerApi + '&view=offers')).json();
    assert.equal(offers.obj[0].finalPrice, 99000);
    assert.equal((await buyer.request.get(buyerApi + '&invoiceId=' + id)).status(), 200);
    assert.deepEqual(snapshot().invoices.find(row => row.invoiceId === id), order);
    assert.deepEqual(await (await buyer.request.get(otherManifest)).json(), otherBefore);
    const cached = await buyer.evaluate(async () => (await Promise.all((await caches.keys()).map(async key =>
        (await (await caches.open(key)).keys()).map(request => new URL(request.url).pathname)))).flat());
    assert(!cached.some(path => path.startsWith('/api/') || path === new URL(publishedLink).pathname || path.endsWith('manifest.php')));
    const approve = data => owner.request.post(ownerApi + '&session=seller-approve-card', { headers, data });
    const list = await owner.request.post(ownerApi + '&session=seller-inbox-card', { headers, data: {} });
    const data = { receipt: (await list.json()).obj.items[0].receipt, amount: '91000', tracking: '31000412' };
    assert.equal((await approve({ ...data, amount: '99000' })).status(), 409);
    assert.equal(snapshot().payments, before.payments);
    await ownerClick('تأیید واریز');
    await owner.locator('[data-receipt]').click();
    await expect.poll(() => owner.locator('.transfer-photo').evaluate(el => el.naturalWidth)).toBeGreaterThan(0);
    await owner.locator('[name=amount]').fill('۹۱٬۰۰۰');
    await owner.locator('[name=tracking]').fill(data.tracking);
    await ownerClick('واریز را بررسی و تأیید کردم');
    await expect(owner.getByText('واریز این سفارش تأیید شد.')).toBeVisible();
    assert.equal((await approve(data)).status(), 200);
    assert.equal(snapshot().payments, before.payments + 1);
    deliverPublished(id);
    const readDelivered = async () => {
        const response = await buyer.request.get(buyerApi + '&invoiceId=' + id);
        assert.equal(response.status(), 200);
        assert.match(response.headers()['cache-control'], /no-store/);
        return (await response.json()).obj;
    };
    const delivered = await readDelivered();
    assert.equal(delivered.status, 'delivered');
    assert.match(delivered.subscriptionUrl, /\/gamma\/sub\//);
    const charged = snapshot();
    const latest = (await (await owner.request.post(ownerApi + '&session=seller', { headers, data: {} })).json()).obj;
    const switchBack = await owner.request.post(ownerApi + '&session=seller-restore', { headers,
        data: { revision: latest.revision, generation: latest.setup.history.generation } });
    assert.equal(switchBack.status(), 200);
    await buyer.reload();
    await expect(buyer.getByRole('heading', { name: 'فروشگاه باران' })).toBeVisible();
    assert.deepEqual(await readDelivered(), delivered);
    assert.deepEqual(snapshot().invoices.find(row => row.invoiceId === id), charged.invoices.find(row => row.invoiceId === id));
    assert.equal(snapshot().payments, charged.payments);
    assert.deepEqual(await (await buyer.request.get(otherManifest)).json(), otherBefore);
    console.log('Published store owner manually confirmed one transfer at the original price.');
    await owner.close();
    console.log('Brand restored, open invoice and delivered link retained across rollback, distinct manifest and cache verified.');
    await buyer.context().setOffline(true);
    const offline = await buyer.reload();
    assert.equal(offline.status(), 503);
    await expect(buyer.locator('[data-invoice-id]')).toHaveCount(0);
    await buyer.close();
    console.log('Private draft published, second account ordered under its assigned tenant.');
    await context.close();
}
module.exports = { newCustomer };
