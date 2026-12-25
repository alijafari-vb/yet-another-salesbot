const assert = require('node:assert/strict');
const { createServer } = require('node:http');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { chromium } = require('playwright');
const { accessibilitySuite, themes, widths } = require('./fixtures/accessibility.cjs');

const assets = join(__dirname, '../../app/assets');
const primaryNav = readFileSync(join(__dirname, 'fixtures/legacy-miniapp.php'), 'utf8').match(/<nav class="tabbar"[^>]*>[\s\S]+?<\/nav>/)[0];
const secret = 'https://panel.example.test/sub/test-key';
const paymentFailureReason = '<strong>توضیح آزمایشی درگاه</strong>';
const name = 'customer-with-a-long-username-1234567890';
const subscription = { username: name, id_invoice: 'my-order', panel_user_id: '11', name_product: 'Stored plan', plan_label: 'دلخواه (10گ - 30ر)', Service_location: 'پنل اصلی',
    source: 'panel', observed_at: 1780000000, used_bytes: 2147483648,
    Status: 'active', days_remaining: 4, remaining_bytes: 524288000, expires_at: 2000000000, has_queued_renewal: true };
const expired = { ...subscription, username: 'expired-fixture', id_invoice: 'expired-order', Status: 'end_of_time', days_remaining: 0 };
const foreign = { ...subscription, username: 'somebody-else', id_invoice: 'other-order' };
const transferUser = 73421;
const calls = [];
let releaseHistory;
const accessibility = accessibilitySuite('miniapp');
const server = createServer(async (request, response) => {
    const url = new URL(request.url, 'http://localhost');
    if (url.pathname === '/') {
        response.setHeader('Content-Type', 'text/html; charset=utf-8');
        response.end(`<!doctype html><html lang="fa" dir="rtl"><meta name="viewport" content="width=device-width,initial-scale=1">
            <title>فاکسیما — Faoxima</title><link rel="stylesheet" href="/css/app.css"><div id="app" class="app-shell">
            <main id="view" class="view" aria-live="polite"></main>${primaryNav}<div id="toast-host" class="toast-host" aria-live="polite" aria-atomic="true"></div></div>
            <script type="module">import {start} from '/v1.3.5/router.js';
            import {applyColor, applyMode} from '/v1.3.5/theme.js';
            window.Telegram = { WebApp: { initDataUnsafe: { user: { id: ${transferUser} } } } };
            applyColor('purple'); applyMode(matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
            sessionStorage.setItem('faoxima.token', location.search.includes('admin') ? 'admin' : 'buyer'); start();</script>`);
        return;
    }
    if (url.pathname === '/api/miniapp.php') {
        const action = url.searchParams.get('actions');
        const admin = request.headers.authorization === 'Bearer admin';
        let raw = '';
        for await (const chunk of request) raw += chunk;
        const data = raw ? JSON.parse(raw) : Object.fromEntries(url.searchParams);
        calls.push({ action, method: request.method, search: url.search, data });
        let payload = {};
        if (action === 'invoices') {
            const items = data.scope === 'all' && admin ? [foreign]
                : data.status_filter === 'expired' ? [expired] : [subscription];
            payload = { items, page: 1, total: items.length, total_pages: 1, can_search_all: admin };
        } else if (action === 'transactions') {
            await new Promise(resolve => { releaseHistory = resolve; });
            payload = { items: [], total: 0, page: 1 };
        } else if (action === 'wallet_transfer_quote') {
            payload = { min_amount: 1000, recipient_username: '@fixture-recipient' };
        } else if (action === 'wallet_transfer_confirm') {
            if (calls.filter(call => call.action === action).length === 1) {
                response.writeHead(503, { 'Content-Type': 'application/json' });
                response.end(JSON.stringify({ status: false, msg: 'نتیجهٔ آزمایشی نامشخص' }));
                return;
            }
            payload = { operation_id: data.operation_id, new_balance: 2000 };
        } else if (action === 'ticket_departments') {
            payload = { items: [{ id: 1, name: 'پشتیبانی' }] };
        } else if (action === 'service') {
            payload = { ...subscription, display_username: name, status: 'active', product_name: 'Stored plan',
                panel_type: 'rebecca', total_traffic_gb: 1, remaining_traffic_gb: 0.5, order_id: 'my-order',
                ambiguous_username: true, warning_days: 3, warning_gb: 2 };
        } else if (action === 'service_simple_action' && data.action === 'toggle_status') {
            payload = { kind: 'done', message: 'اشتراک غیرفعال شد', status: data.desired_status };
        } else if (action === 'pending_payments') {
            payload = { pending: [{ order_id: 'tracking-order', status: 'manual_review', amount: 10000, method_label: 'درگاه آزمایشی' }] };
        } else if (action === 'payment_status') {
            if (data.order_id === 'failed-gateway-order') {
                const statusChecks = calls.filter(call => call.action === 'payment_status' && call.data.order_id === data.order_id).length;
                payload = { payment_status: statusChecks === 1 ? 'pending' : 'reject', order_id: data.order_id,
                    method: 'plisio', reason: paymentFailureReason };
            } else {
                payload = { payment_status: 'manual_review', operation_status: 'manual_review', order_id: data.order_id, method: 'plisio' };
            }
        } else if (action === 'countries') {
            payload = [{ id: 'rb', name: 'ربکا', is_username: true, is_username_required: true, is_custom: true }];
        } else if (action === 'custom_price') {
            payload = { price: Number(data.traffic_gb) * 10000, price_per_gb: 10000, traffic_min: 1, traffic_max: 20,
                time_min: 7, time_max: 30, duration_pricing: false, ip_limit: 2 };
        } else if (action === 'categories' || action === 'time_ranges') {
            payload = [];
        } else if (action === 'services') {
            payload = [
                { id: 'offer', name: 'پیش‌فرض تست', traffic_gb: 20, time_days: 60, price: 50000, symbolic_limit_enabled: true, symbolic_limit_users: 2 },
                { id: 'unlimited', name: 'پلن داخلی', traffic_gb: 0, time_days: 0, price: 80000 },
            ];
        }
        if (action === 'service_action' && data.action === 'refund') {
            if (calls.filter(call => call.action === 'service_action').length === 1) {
                response.writeHead(503, { 'Content-Type': 'application/json' });
                response.end(JSON.stringify({ status: false, msg: 'ارسال اعلان ناموفق بود' }));
                return;
            }
            payload = { kind: 'request_sent', message: 'درخواست بازگشت وجه ثبت شد' };
        }
        if (action === 'purchase') {
            payload = { order_id: 'new-order', service: { ...subscription, panel_type: 'rebecca',
                product_name: '40 گیگ nn', plan_label: 'پیش‌فرض (پلن اقتصادی)', total_traffic_gb: 20, subscription_url: secret } };
            response.setHeader('Content-Type', 'application/json');
            response.end(JSON.stringify({ status: true, ...payload }));
            return;
        }
        response.setHeader('Content-Type', 'application/json');
        response.end(JSON.stringify({ status: true, obj: payload }));
        return;
    }
    try {
        response.setHeader('Content-Type', url.pathname.endsWith('.js') ? 'text/javascript' : 'text/css');
        response.end(readFileSync(join(assets, url.pathname)));
    } catch {
        response.writeHead(404).end();
    }
});

(async () => {
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const origin = `http://127.0.0.1:${server.address().port}`;
    const browser = await chromium.launch(process.env.CHROMIUM_BIN ? { executablePath: process.env.CHROMIUM_BIN } : {});
    try {
        const page = await browser.newPage({ viewport: { width: 320, height: 750 } });
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.goto(`${origin}/#/`);
        const tabbar = page.getByRole('navigation', { name: 'ناوبری اصلی' });
        assert.equal(await tabbar.locator('[aria-current="page"]').getAttribute('data-route'), '/');
        for (const tab of await tabbar.getByRole('link').all()) {
            assert.ok((await tab.boundingBox()).height >= 44);
            assert.equal(await tab.evaluate(link => getComputedStyle(link).textDecorationLine), 'none');
        }
        const recent = page.locator('#home-services-list .list-item').first();
        await recent.locator('.li-title').getByText(name).waitFor();
        assert.equal(await recent.locator('.li-sub').innerText(), 'پنل اصلی');
        assert.doesNotMatch(await recent.innerText(), /دلخواه/);
        assert.doesNotMatch(await recent.innerText(), /Stored plan/);
        assert.ok(calls.some(call => call.action === 'invoices' && call.data.limit === '3'));
        await recent.click();
        await page.locator('#service-body').getByText('شناسهٔ اشتراک').waitFor();
        await page.locator('#service-body').getByText('دلخواه (10گ - 30ر)', { exact: false }).waitFor();
        assert.doesNotMatch(await page.locator('#service-body').innerText(), /یادآوری/);
        assert.ok(calls.some(call => call.action === 'service' && call.data.order_id === 'my-order'));

        await page.goto(`${origin}/?view=services`);
        assert.equal(await tabbar.locator('[aria-current="page"]').getAttribute('data-route'), '/services');
        const card = page.locator('.service-preview').first();
        await card.getByText(name).waitFor();
        if (process.env.YASB_PRIMARY_PROOF) {
            for (const width of [390, 1440]) {
                await page.setViewportSize({ width, height: 1000 });
                await page.screenshot({ animations: 'disabled', path: join(process.env.YASB_PRIMARY_PROOF, 'primary-' + width + '.png') });
            }
        }
        assert.match(await card.innerText(), /2 GB/);
        assert.match(await card.innerText(), /پنل سرویس/);
        assert.equal(await page.locator('#subscriptions-scope').isVisible(), false);
        assert.match(await card.innerText(), /شناسهٔ اشتراک\s*11/);
        await card.getByText('رزرو اشتراک').waitFor();
        await card.getByText('دلخواه (10گ - 30ر)', { exact: false }).waitFor();
        for (const width of [320, 360, 390, 430]) {
            await page.setViewportSize({ width, height: 750 });
            assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
            assert.ok(await card.evaluate(el => el.scrollWidth <= el.clientWidth));
        }
        await page.getByRole('combobox', { name: 'مرتب‌سازی' }).selectOption('remaining_bytes');
        await card.getByText(name).waitFor();
        assert.ok(calls.some(call => call.data.sort === 'remaining_bytes'));
        await page.getByRole('button', { name: 'منقضی', exact: true }).click();
        await page.getByText('expired-fixture').waitFor();
        assert.ok(calls.some(call => call.action === 'invoices' && call.data.status_filter === 'expired' && call.data.page === '1'));
        await page.getByRole('button', { name: 'همه', exact: true }).click();
        await card.getByText(name).waitFor();

        const field = page.getByRole('searchbox', { name: 'جستجوی اشتراک' });
        await field.fill(secret);
        await field.press('Enter');
        await card.getByText(name).waitFor();
        const lookup = calls.find(call => call.data.q === secret);
        assert.equal(lookup.method, 'POST');
        assert.equal(new URLSearchParams(lookup.search).has('q'), false);
        await card.click();
        await page.locator('#service-body').getByText('شناسهٔ اشتراک').waitFor();
        assert.ok(calls.some(call => call.action === 'service' && call.data.order_id === 'my-order'));

        await page.locator('[data-action="note"]').click();
        await page.locator('#note-input').fill('یادداشت آزمایشی');
        await Promise.all([
            page.waitForResponse(response => new URL(response.url()).searchParams.get('actions') === 'service' && response.request().method() === 'GET'),
            page.locator('#note-save').click(),
        ]);
        const note = calls.find(call => call.action === 'service_simple_action' && call.data.action === 'note');
        assert.equal(note.data.order_id, 'my-order');
        assert.equal(note.data.text, 'یادداشت آزمایشی');

        await page.locator('.sd-sensitive summary').click();
        await page.locator('[data-action="refund"]').click();
        await page.locator('#sd-field-reason').fill('توضیح آزمایشی');
        await page.locator('#ar-submit').click();
        await page.getByText('ارسال اعلان ناموفق بود').waitFor();
        await page.locator('#ar-submit').click();
        await page.getByRole('heading', { name: 'درخواست ارسال شد' }).waitFor();
        const refundCalls = calls.filter(call => call.action === 'service_action');
        assert.deepEqual(refundCalls.map(call => call.data.order_id), ['my-order', 'my-order']);
        assert.equal(refundCalls[1].data.payload.reason, 'توضیح آزمایشی');

        await page.locator('.sd-action-toggle').click();
        await page.locator('#toggle-confirm').click();
        await page.getByText('اشتراک غیرفعال شد').waitFor();
        const toggle = calls.find(call => call.action === 'service_simple_action' && call.data.action === 'toggle_status');
        assert.equal(toggle.data.order_id, 'my-order');
        assert.equal(toggle.data.desired_status, 'disabled');

        await page.goto(`${origin}/#/account`);
        const paymentLink = page.getByRole('link', { name: /نیازمند بررسی پشتیبانی/ });
        await paymentLink.waitFor();
        assert.equal(await page.locator('a[href="#/tracking"]').count(), 0);
        await paymentLink.click();
        await page.getByRole('heading', { name: 'نیازمند بررسی' }).waitFor();
        assert.match(await page.locator('#view').innerText(), /tracking-order/);
        await Promise.all([
            page.waitForResponse(response => new URL(response.url()).searchParams.get('actions') === 'payment_status'),
            page.getByRole('button', { name: 'بررسی دوباره' }).click(),
        ]);
        await page.getByRole('heading', { name: 'نیازمند بررسی' }).waitFor();
        assert.equal(calls.filter(call => call.action === 'payment_status' && call.data.order_id === 'tracking-order').length, 2);

        await page.goto(`${origin}/?admin=1#/services`);
        await page.getByRole('checkbox', { name: 'جستجو در همهٔ اشتراک‌ها' }).check();
        await page.getByRole('searchbox').fill('11');
        await page.getByRole('searchbox').press('Enter');
        await page.getByText('somebody-else').waitFor();
        assert.ok(calls.some(call => call.data.q === '11' && call.data.scope === 'all'));

        await page.goto(`${origin}/#/buy`);
        const offer = page.locator('[data-id="offer"]');
        await offer.waitFor();
        assert.doesNotMatch(await page.locator('#view').innerText(), /مقایسه/);
        assert.equal(await page.locator('#panel-list').count(), 0);
        assert.match(await page.locator('.buy-step-count').innerText(), /از\s+۴/);
        assert.equal(await offer.locator('.plan-title').innerText(), '۲۰ گیگ، ۶۰ روز');
        assert.equal(await offer.locator('.plan-name').innerText(), 'تست');
        assert.equal(await offer.locator('.plan-title').getAttribute('dir'), 'rtl');
        assert.equal(await offer.locator('.plan-meta > span').count(), 3);
        assert.match(await offer.locator('.plan-meta').innerText(), /۲۰ گیگ/);
        assert.doesNotMatch(await offer.innerText(), /GB|پیش‌فرض/);
        assert.equal(await page.locator('[data-id="unlimited"] .plan-title').innerText(), 'حجم و مدت نامحدود');
        assert.equal(await page.locator('[data-id="unlimited"] .plan-name').innerText(), 'پلن داخلی');
        await offer.click();
        await page.getByRole('heading', { name: 'خلاصهٔ سفارش' }).waitFor();
        assert.match(await page.locator('#view').innerText(), /۲۰ گیگ/);
        assert.doesNotMatch(await page.locator('#view').innerText(), /GB|پیش‌فرض تست/);
        await page.locator('#custom-username').fill('new-fixture-user');
        page.once('dialog', dialog => dialog.accept());
        await page.locator('#do-purchase').click();
        await page.getByRole('heading', { name: 'پیش‌فرض (پلن اقتصادی)' }).waitFor({ timeout: 5000 });
        assert.doesNotMatch(await page.locator('#view').innerText(), /40 گیگ nn/);
        assert.equal(await page.locator('#ss-connection').inputValue(), secret);
        assert.ok(calls.some(call => call.action === 'purchase' && call.data.custom_username === 'new-fixture-user'));
        await page.reload();
        await page.locator('[data-mode="custom"]').click();
        if (process.env.YASB_A11Y_OBSERVE !== '1') {
            const traffic = page.getByRole('slider', { name: 'حجم (گیگابایت)' });
            const duration = page.getByRole('slider', { name: 'مدت زمان (روز)' });
            await traffic.focus();
            await traffic.press('End');
            assert.equal(await traffic.inputValue(), '20');
            await traffic.press('Home');
            assert.equal(await traffic.inputValue(), '1');
            await page.keyboard.press('Tab');
            assert.ok(await duration.evaluate(slider => slider === document.activeElement));
            await duration.press('End');
            assert.equal(await duration.inputValue(), '30');
            await duration.press('Home');
            assert.equal(await duration.inputValue(), '7');
        }
        await page.locator('#pick-custom').click();
        await page.getByRole('heading', { name: 'خلاصهٔ سفارش' }).waitFor();
        const customLimit = page.locator('.buy-order-card .kv').filter({ hasText: 'سقف IP هم‌زمان' });
        assert.equal(await customLimit.locator('.kv-value').innerText(), '۲');
        assert.deepEqual(errors, []);
        await page.goto(`${origin}/#/transfer`);
        await page.locator('#transfer-recipient').fill('۱۲۳۴۵۶۷۸۹');
        await page.locator('#transfer-amount').fill('۵۰۰۰');
        await page.locator('#transfer-submit').click();
        await page.getByText('@fixture-recipient').waitFor();
        assert.ok(calls.some(call => call.action === 'wallet_transfer_quote' && call.data.recipient_id === '123456789'));
        await page.locator('#confirm-submit').click();
        await page.getByText(/نتیجهٔ انتقال هنوز تأیید نشده است/).waitFor();
        await page.reload();
        const retry = page.getByRole('button', { name: 'بررسی و تلاش مجدد' });
        await page.getByText(/کد مرجع برای پشتیبانی/).waitFor();
        await retry.click();
        await page.getByRole('heading', { name: 'موجودی با موفقیت منتقل شد' }).waitFor();
        const transfers = calls.filter(call => call.action === 'wallet_transfer_confirm');
        assert.equal(transfers.length, 2);
        assert.ok(transfers[0].data.operation_id.length >= 8);
        assert.deepEqual(transfers[0].data, transfers[1].data);
        assert.equal(await page.evaluate(id => localStorage.getItem(`faoxima.wallet-transfer.${id}`), transferUser), null);
        await page.goto(`${origin}/#/tickets/new/my-order`);
        await page.getByText('my-order', {exact: true}).waitFor();
        assert.equal(await page.locator('#tk-subj').inputValue(), 'مشکل در اشتراک');

        await page.goto(`${origin}/#/watch/failed-gateway-order`);
        const failure = page.locator('.payment-outcome[data-outcome="danger"] p.muted');
        await failure.waitFor();
        assert.equal(await failure.textContent(), paymentFailureReason);
        assert.equal(await failure.locator('strong').count(), 0);

        const request = page.waitForRequest(req => req.url().includes('actions=transactions'));
        const response = page.waitForResponse(res => res.url().includes('actions=transactions'));
        await page.evaluate(() => { location.hash = '#/history'; });
        await request;
        await page.evaluate(() => { location.hash = '#/tracking'; });
        await page.getByRole('heading', {name: 'صفحه پیدا نشد'}).waitFor();
        assert.ok(releaseHistory);
        releaseHistory();
        await response;
        await page.getByRole('heading', {name: 'صفحه پیدا نشد'}).waitFor();
        assert.equal(await page.getByRole('heading', {name: 'خطا در بارگذاری صفحه'}).count(), 0);
        if (accessibility) {
            const auditPage = await browser.newPage();
            for (const theme of themes) {
                await auditPage.emulateMedia({ colorScheme: theme, reducedMotion: 'reduce' });
                for (const width of widths) {
                    await auditPage.setViewportSize({ width, height: 900 });
                    await auditPage.goto(`${origin}/?a11y=subscriptions-${theme}-${width}#/services`);
                    await auditPage.locator('.service-preview').getByText(name).waitFor();
                    const nav = auditPage.getByRole('navigation', { name: 'ناوبری اصلی' });
                    await nav.getByRole('link', { name: 'خانه' }).focus();
                    await auditPage.keyboard.press('Tab');
                    const focused = await nav.locator(':focus-visible').evaluate(tab => ({
                        route: tab.dataset.route, outline: getComputedStyle(tab).outlineStyle,
                        height: tab.getBoundingClientRect().height,
                    }));
                    assert.equal(focused.route, '/services');
                    assert.ok(focused.height >= 44);
                    if (process.env.YASB_A11Y_OBSERVE !== '1') assert.equal(focused.outline, 'solid');
                    await accessibility.scan(auditPage, 'subscriptions', theme);
                    await auditPage.goto(`${origin}/?a11y=purchase-${theme}-${width}#/buy`);
                    await auditPage.locator('[data-id="offer"]').waitFor();
                    await accessibility.scan(auditPage, 'purchase', theme);
                    await auditPage.locator('[data-mode="custom"]').click();
                    await auditPage.locator('#pick-custom:enabled').waitFor();
                    await accessibility.scan(auditPage, 'custom-plan', theme, { screenshot: false });
                }
            }
            await auditPage.context().close();
            accessibility.finish();
        }
        console.log('Mobile subscriptions, exact-order actions, retired customer controls, payment recovery, transfer retry after reload, and checkout passed.');
    } finally {
        await browser.close();
        await new Promise(resolve => server.close(resolve));
    }
})().catch(error => { console.error(error); server.close(); process.exitCode = 1; });
