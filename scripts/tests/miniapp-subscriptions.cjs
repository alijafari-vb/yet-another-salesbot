const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { createServer } = require('node:http');
const { mkdirSync, readFileSync } = require('node:fs');
const { join } = require('node:path');
const { chromium } = require('playwright');
const { testCatalogCompare } = require('./exp-017-catalog-compare.cjs');
const { testCatalogDiscovery } = require('./exp-018-catalog-discovery.cjs');
const { testSubscriptionContext } = require('./exp-019-subscription-context.cjs');
const { testTicketListContext } = require('./exp-022-ticket-list-context.cjs');
const { testHistoryReadContext } = require('./exp-023-history-read-context.cjs');
const { testTrialReadContext } = require('./exp-024-trial-read-context.cjs');
const { testPendingPayments } = require('./exp-033-pending-payments.cjs');
const { testCustomerPwa } = require('./exp-035-pwa.cjs');
const { testTicketThread } = require('./exp-031-ticket-thread.cjs');
const { testPurchaseReview } = require('./exp-027-purchase-review.cjs');
const { testServiceDetailEvidence } = require('./exp-038-service-detail-evidence.cjs');
const { testSubscriptionTimeEvidence } = require('./exp-040-subscription-time-evidence.cjs');
const { testCustomerJourney } = require('./exp-043-customer-journey.cjs');
const { testResumedPaymentJourney } = require('./exp-044-resumed-payment-journey.cjs');
const { testVerifiedCardRecovery } = require('./exp-045-verified-card-recovery.cjs');
const { testSpecializedGatewayRecovery } = require('./exp-046-specialized-gateway-recovery.cjs');
const { testOfflineCryptoResume } = require('./exp-047-crypto-resume-contract.cjs');
const { testV1Acceptance } = require('./exp-051-v1-acceptance.cjs');

// Keep the admitted detail/action suite's fixed Rebecca time vector positive when it
// intercepts the HTTP response itself. EXP-040 exercises the real absence contract separately.
function installExp038TimeFixture() {
    const readBody = Response.prototype.text;
    Response.prototype.text = async function (...args) {
        const body = await readBody.apply(this, args);
        const url = new URL(this.url, location.href);
        if (url.pathname !== '/api/miniapp.php' || url.searchParams.get('actions') !== 'service') return body;
        const envelope = JSON.parse(body);
        const info = envelope.obj;
        if (info?.panel_type !== 'rebecca' || info.expiration_time !== '۱۴۰۵/۰۹/۲۲' || info.online_at !== 'آفلاین') return body;
        info.subscription_time_evidence_v1 = {
            expiry: { state: 'known', unix_seconds: '1797148800' },
            online: { state: 'known', value: 'offline' },
        };
        return JSON.stringify(envelope);
    };
}

const assets = join(process.env.MINIAPP_TEST_APP_ROOT || join(__dirname, '../..'), 'app/assets');
const secret = 'https://panel.example.test/sub/test-key';
const paymentFailureReason = '<strong>توضیح آزمایشی درگاه</strong>';
const name = 'customer-with-a-long-username-1234567890';
const subscription = { username: name, id_invoice: 'my-order', panel_user_id: '11', name_product: 'Stored plan', plan_label: 'دلخواه (10گ - 30ر)', Service_location: 'پنل اصلی',
    Status: 'active', days_remaining: 4, remaining_bytes: 524288000, expires_at: 2000000000, has_queued_renewal: true };
const expired = { ...subscription, username: 'expired-fixture', id_invoice: 'expired-order', Status: 'end_of_time', days_remaining: 0 };
const foreign = { ...subscription, username: 'somebody-else', id_invoice: 'other-order' };
const transferUser = 73421;
const calls = [];
const historyReference = 'fixture-private-reference';
const historyDescription = 'شرح آزمایشی خصوصی';
const transactionPages = [
    [
        { direction: 'credit', category: 'transfer_in', category_label: 'انتقال موجودی', amount: 12500,
            created_at: '2026-03-15 12:34:56', description: historyDescription, order_id: historyReference },
        { direction: 'debit', category: 'purchase', category_label: 'خرید اشتراک', amount: 7500,
            created_at: '2026-03-15 10:34:56' },
        { direction: 'debit', category: 'transfer_out', category_label: 'انتقال موجودی', amount: 3200,
            created_at: '2026-03-14 08:34:56' },
    ],
    [{ direction: 'credit', category: 'giftcode', category_label: 'هدیه', amount: 2000, created_at: '2026-03-13 13:34:56' }],
];
const appShell = readFileSync(join(assets, '../index.php'), 'utf8');
const tabBar = appShell.match(/<nav class="tabbar">[\s\S]*?<\/nav>/)?.[0];
assert.ok(tabBar, 'Expected the Mini App tab bar in the PHP shell');
const legacyKeys = ['faoxima.initData', 'faoxima.initDataUnsafe'];
function launchData(id, startParam = '') {
    return new URLSearchParams({ user: JSON.stringify({ id }), start_param: startParam, hash: 'synthetic-proof' }).toString();
}
const liveProof = launchData(transferUser, 'plisiopaid_tracking-order');
const verifyCalls = [];
const experienceFailures = new Set();
const subscriptionFailures = new Set();
const ticketFailures = new Set();
const historyReadFailures = new Set();
const trialFailures = new Set();
const trialPanels = [
    { id: 'ir-first', name: 'تهران ویژه', available: true, limit_left: 1 },
    { id: 'ir+second', name: 'تهران ویژه', available: true, limit_left: null },
    { id: 'kr-24', name: 'کِرمان‌ ۲۴', available: true, limit_left: 0 },
    { id: 'frankfurt', name: 'فرانکفورت' },
    { id: 'skip-fixture', name: 'موقعیت خارج از دسترس', available: false, limit_left: 9 },
    null,
];
let historyFixtureShrank = false;
let ticketFixtureShrank = false;
const ticketPages = [[
    { tracking: 'fixture-first', subject: 'موضوع یکسان', status: 'Unseen', open: true },
    { tracking: 'fixture-second+return', subject: 'موضوع یکسان', status: 'Answered', open: true },
    { tracking: 'fixture-customer-response', subject: 'پیگیری آخر', status: 'Customerresponse', open: true },
    { tracking: 'fixture-explicit-close', subject: '<strong>گفتگوی بسته</strong>', status: 'close', open: true },
], [
    { tracking: 'fixture-open', subject: 'تیکت صفحهٔ دوم', status: 'fixture-unknown-status', open: true },
    { tracking: 'fixture-not-open', subject: '', status: 'Answered', open: false },
]];
const repeatedOrders = ['fixture-order-first', 'fixture-order-second'].map(id_invoice => ({
    ...subscription, id_invoice, username: 'fixture-same', display_username: 'نام یکسان',
}));
const catalogPlans = [
    { id: 'offer', name: 'پلن نمونه', traffic_gb: 20, time_days: 60, price: 50000, fx_quote: 'fixture-first',
        ip_limit_guard_active: true, ip_limit: 9, symbolic_limit_enabled: true, symbolic_limit_users: 2 },
    { id: 'second', name: 'پلن نمونه', traffic_gb: 40.5, time_days: 30, price: 73500, fx_quote: 'fixture-second',
        ip_limit_guard_active: true, ip_limit: 0, hwid_limit_supported: true, hwid_limit: 3 },
    { id: 'unlimited', name: 'نامحدود <em>ویژه</em>', traffic_gb: 0, time_days: 0, price: 80000,
        hwid_limit_supported: false, hwid_limit: 96, ip_limit: 97 },
    { id: 'partial', name: 'شرایط ثبت‌نشده', traffic_gb: null, time_days: null, price: 0 },
    { id: 'duplicate', name: 'کد تکراری اول', traffic_gb: 70, time_days: 60, price: 70000 },
    { id: 'DUPLICATE', name: 'کد تکراری دوم', traffic_gb: 90, time_days: 60, price: 90000 },
    { id: '', name: 'بدون کد', traffic_gb: 12, time_days: 30, price: 12000 },
];
const discoveryPlans = [
    { ...catalogPlans[0], description: 'fixture-hidden-description' },
    catalogPlans[1],
    { id: 'unlimited', name: 'اشتراک ویژه‌سرو ۲۴', traffic_gb: 0, time_days: 0, price: 80000 },
    { id: 'unknown', name: 'شرایط ثبت‌نشده', traffic_gb: null, time_days: null, price: null },
    { id: 'equal', name: 'آرمان کلاسیک', traffic_gb: 20, time_days: 60, price: 50000 },
    { ...catalogPlans[4], traffic_gb: 12, time_days: 30, price: 60000 },
    { ...catalogPlans[5], traffic_gb: 12, time_days: 30, price: 60000 },
    { id: 'zero', name: 'نمونهٔ رایگان', traffic_gb: 5, time_days: 7, price: 0 },
];
const brandLogo = 'iVBORw0KGgoAAAANSUhEUgAAACgAAAAoCAIAAAADnC86AAAAwUlEQVR42u2Xuw2AMAxEyS3BLHTMwADUjETNAMxIQRM+MvbFKCDZZYT9cvinpLbvmhqGppIFOMABPtiyzhXAO5Vm/+1X50I50XBJLcGGV0FZ2T/JsSzLJDrp9/Ep7jhM8rmP4tvo++GJpNT97RwLcmnRKCwo2gtW/1xu/s21pmT2J3OskUuLfujjko0r9zRozxKqYXKZpGuuC8dYr4xMZUT9/eCYNlNBJO61yG0khwGSk7jKR2G30P2W4mEe4AB72QZuRF3rJYB2qwAAAABJRU5ErkJggg==';
const fixtureBrands = new Map();

function fixtureBrand(key) {
    if (!fixtureBrands.has(key)) {
        const [logo, mode] = key.split(':');
        const hasLogo = logo === 'custom' || logo === 'default';
        fixtureBrands.set(key, {
            is_admin: true, name: 'نمونهٔ سرو', mark: 'س', title: 'فروشگاه سرو', accent: '#7550bb', mode,
            avatar_state: ['custom', 'missing', 'broken', 'remote'].includes(logo) ? 'custom' : logo,
            is_default_logo: logo === 'default', has_custom_logo: logo === 'custom',
            logo_url: hasLogo ? 'data:image/png;base64,' + brandLogo
                : logo === 'broken' ? 'data:image/png;base64,Zml4dHVyZQ=='
                : logo === 'remote' ? 'https://images.example.test/fixture.png' : '',
        });
    }
    return fixtureBrands.get(key);
}

const server = createServer(async (request, response) => {
    const url = new URL(request.url, 'http://localhost');
    if (url.pathname === '/telegram-auth-fixture') {
        response.setHeader('Content-Type', 'text/html; charset=utf-8');
        response.end(`<!doctype html><html lang="fa" dir="rtl"><meta name="viewport" content="width=device-width,initial-scale=1">
            <main id="view"></main><div id="toast-host"></div>
            ${url.searchParams.has('sdk') ? '<script src="/fixture-telegram-sdk.js"></script>' : ''}
            <script type="module">
                import * as telegram from '/v1.3.5/telegram.js?v=0.0.52';
                import {verify} from '/v1.3.5/api.js?v=0.0.53';
                window.authFixture = {telegram, verify, startupKeys: null};
                try { window.authFixture.startupKeys = ${JSON.stringify(legacyKeys)}.map(key => localStorage.getItem(key)); } catch (_) {}
                if (new URLSearchParams(location.search).has('boot')) await import('/v1.3.5/app.js');
            </script>`);
        return;
    }
    if (url.pathname === '/fixture-telegram-sdk.js') {
        response.setHeader('Content-Type', 'text/javascript');
        response.end(readFileSync(join(assets, '../js/telegram-web-app.js')));
        return;
    }
    if (/^\/fonts\/Vazirmatn-(Regular|Medium|Bold)\.woff2$/.test(url.pathname)) {
        response.setHeader('Content-Type', 'font/woff2');
        response.end(readFileSync(join(assets, '..', url.pathname)));
        return;
    }
    if (url.pathname === '/api/verify.php') {
        let raw = '';
        for await (const chunk of request) raw += chunk;
        const { initData } = JSON.parse(raw);
        const accepted = request.method === 'POST' && initData === liveProof
            && request.headers['x-telegram-init-data'] === liveProof;
        verifyCalls.push({ accepted });
        response.writeHead(accepted ? 200 : 401, { 'Content-Type': 'application/json' });
        response.end(JSON.stringify(accepted ? { status: true, token: 'buyer' } : { status: false }));
        return;
    }
    if (url.pathname === '/') {
        const showTabBar = url.searchParams.has('navigation-focus') || url.searchParams.has('experience-package');
        const coldAccount = url.searchParams.get('experience-package') === 'pending-authentication';
        const existingDetail = url.searchParams.get('experience-package') === 'service-detail-evidence';
        response.setHeader('Content-Type', 'text/html; charset=utf-8');
        response.end(`<!doctype html><html lang="fa" dir="rtl"><meta name="viewport" content="width=device-width,initial-scale=1">
            <link rel="stylesheet" href="/css/app.css"><div class="app-shell"${showTabBar ? ' id="app"' : ''}>
            <main id="view"${showTabBar ? ' class="view"' : ''}></main>${showTabBar ? tabBar : ''}</div><div id="toast-host"></div>
            <script type="module">import {start} from '/v1.3.5/router.js';
            ${showTabBar || url.searchParams.has('brand-preview') ? 'window.__APP_CONFIG__ = { qrEnabled: false, apiUrl: "/api" };' : ''}
            window.Telegram = { WebApp: { initDataUnsafe: { user: { id: ${transferUser} } } } };
            ${coldAccount ? `window.Telegram.WebApp.initData = ${JSON.stringify(liveProof)};`
                : "sessionStorage.setItem('faoxima.token', location.search.includes('admin') ? 'admin' : 'buyer');"}
            ${existingDetail ? `(${installExp038TimeFixture.toString()})();` : ''}
            start();</script>`);
        return;
    }
    if (url.pathname === '/api/miniapp.php') {
        const action = url.searchParams.get('actions');
        const admin = request.headers.authorization === 'Bearer admin';
        let raw = '';
        for await (const chunk of request) raw += chunk;
        const scenario = new URL(request.headers.referer || url.href).searchParams;
        const brandCase = scenario.get('brand-preview');
        const discoveryCase = scenario.get('catalog-discovery');
        const catalogCase = scenario.get('catalog-compare') || discoveryCase;
        let data;
        if (action === 'brand_upload_logo') {
            data = { clear: raw.includes('name="clear"'), logo: raw.includes('name="logo"; filename="fixture.png"') };
        } else if (action === 'payment_reset' && request.headers['content-type']?.startsWith('multipart/form-data')) {
            const form = await new Request(url, { method: 'POST', headers: { 'content-type': request.headers['content-type'] }, body: raw }).formData();
            data = Object.fromEntries(form);
        } else {
            data = raw ? JSON.parse(raw) : Object.fromEntries(url.searchParams);
        }
        calls.push({ action, method: request.method, search: url.search, data });
        const requestedFailure = scenario.get('experience-failure');
        const failureKey = `${scenario.get('experience-package')}:${requestedFailure}`;
        if (requestedFailure && requestedFailure === action && !experienceFailures.has(failureKey)) {
            experienceFailures.add(failureKey);
            response.writeHead(503, { 'Content-Type': 'application/json' });
            response.end(JSON.stringify({ status: false, msg: 'خطای آزمایشی دریافت اطلاعات' }));
            return;
        }
        let payload = {};
        if (action === 'user_info' && scenario.has('experience-package')) {
            payload = { is_admin: admin, balance: 45000, count_order: 2, count_payment: 3, group_type: 'کاربر', time_join: '۱۴۰۵/۰۱/۱۲' };
        } else if (action === 'invoices' && scenario.has('subscription-context')) {
            const page = Number(data.page) || 1;
            if (data.scope === 'all' && !admin) {
                response.writeHead(403, { 'Content-Type': 'application/json' });
                response.end(JSON.stringify({ status: false }));
                return;
            }
            if (data.q?.endsWith('/retry-fixture') && !subscriptionFailures.has(data.q)) {
                subscriptionFailures.add(data.q);
                response.writeHead(503, { 'Content-Type': 'application/json' });
                response.end(JSON.stringify({ status: false, msg: `Synthetic upstream error ${data.q}` }));
                return;
            }
            if (data.scope === 'all') {
                payload = { items: [foreign, { username: 'fixture-panel-only', panel_only: true, panel_user_id: 43 }],
                    page: 1, total: 2, total_pages: 1, can_search_all: true };
            } else {
                const firstPage = [subscription, expired, ...Array.from({ length: 8 }, (_, i) => ({
                    ...subscription, username: `fixture-subscriber-${i}`, id_invoice: `fixture-list-${i}`,
                }))];
                const filtered = Boolean(data.q) || data.status_filter !== 'all';
                const items = data.q === 'fixture-no-match' ? []
                    : data.q === 'fixture-same' ? repeatedOrders
                    : data.q ? [subscription]
                    : data.status_filter === 'expired' ? [expired]
                    : page === 2 ? repeatedOrders : firstPage;
                payload = { items, page, total: filtered ? items.length : 12, total_pages: filtered ? Number(items.length > 0) : 2,
                    can_search_all: admin, cached_usage: true };
            }
        } else if (action === 'invoices') {
            const items = scenario.has('experience-empty') || (scenario.has('experience-package') && data.q === 'no-matches') ? []
                : data.scope === 'all' && admin ? [foreign]
                : scenario.get('experience-package') === 'capture' && Number(data.limit) === 10 ? [subscription, expired]
                : data.status_filter === 'expired' ? [expired] : [subscription];
            payload = { items, page: 1, total: items.length, total_pages: 1, can_search_all: admin };
        } else if (action === 'transactions' && scenario.has('history-context')) {
            const mode = scenario.get('history-context');
            const requestedPage = Number(data.page) || 1;
            if (mode === 'retry' && requestedPage === 2 && data.days === '17' && !historyReadFailures.has(mode)) {
                historyReadFailures.add(mode);
                response.writeHead(503, { 'Content-Type': 'application/json' });
                response.end(JSON.stringify({ status: false, msg: 'synthetic-private-upstream-wallet-error' }));
                return;
            }
            if (mode === 'shrink' && requestedPage === 2) historyFixtureShrank = true;
            const clamped = mode === 'clamp' && requestedPage === 2;
            const page = clamped ? 1 : requestedPage;
            const empty = data.days === '1' || (mode === 'shrink' && page > 1);
            const items = (empty ? [] : transactionPages[page - 1] || []).map((item, index) => ({
                id: 100 - ((page - 1) * 10 + index), balance_after: page === 1 && index === 0 ? 237005 : null, ...item,
            }));
            const shrank = mode === 'shrink' && historyFixtureShrank;
            payload = { items, page, total: data.days === '3' ? '' : data.days === '1' ? 0 : (clamped || shrank ? 3 : 4),
                total_pages: data.days === '1' ? 0 : (clamped || shrank ? 1 : 2), limit: 10, days: Number(data.days) };
        } else if (action === 'transactions') {
            await new Promise(resolve => setTimeout(resolve, 450));
            const page = Number(data.page) || 1;
            payload = request.headers.referer?.includes('history-page-filter=') && data.days !== '1'
                ? { items: transactionPages[page - 1] || [], total: 4, page, total_pages: 2 }
                : { items: [], total: 0, page: 1 };
        } else if (action === 'wallet_transfer_quote') {
            payload = { min_amount: 1000, recipient_username: '@fixture-recipient' };
        } else if (action === 'wallet_transfer_confirm') {
            if (calls.filter(call => call.action === action).length === 1) {
                response.writeHead(503, { 'Content-Type': 'application/json' });
                response.end(JSON.stringify({ status: false, msg: 'نتیجهٔ آزمایشی نامشخص' }));
                return;
            }
            payload = { operation_id: data.operation_id, new_balance: 2000 };
        } else if (action === 'tickets' && scenario.has('ticket-context')) {
            const mode = scenario.get('ticket-context');
            const page = Number(data.page) || 1;
            if (mode === 'retry' && page === 2 && !ticketFailures.has(mode)) {
                ticketFailures.add(mode);
                response.writeHead(503, { 'Content-Type': 'application/json' });
                response.end(JSON.stringify({ status: false, msg: 'synthetic-private-upstream-detail' }));
                return;
            }
            if (mode === 'shrink' && page === 2) ticketFixtureShrank = true;
            const shrank = mode === 'shrink' && ticketFixtureShrank;
            const empty = mode === 'empty';
            const items = (empty || (shrank && page > 1) ? [] : ticketPages[page - 1] || []).map(ticket => ({
                department: 'پشتیبانی آزمایشی', last_time: '1405/09/20 12:30', count: 1, ...ticket,
            }));
            payload = { items, page, total: empty ? 0 : shrank ? 4 : 6, total_pages: empty ? 0 : shrank ? 1 : 2, limit: 4 };
        } else if (action === 'ticket_thread' && scenario.has('ticket-context')) {
            const ticket = ticketPages.flat().find(ticket => ticket.tracking === data.t);
            payload = ticket && { department: 'پشتیبانی آزمایشی', ...ticket, messages: [] };
        } else if (action === 'test_account_info' && scenario.has('trial-context')) {
            const mode = scenario.get('trial-context');
            if (mode === 'retry' && !trialFailures.has(mode)) {
                trialFailures.add(mode);
                response.writeHead(503, { 'Content-Type': 'application/json' });
                response.end(JSON.stringify({ status: false, msg: 'synthetic-private-upstream-trial-error' }));
                return;
            }
            if (mode === 'unavailable' || mode === 'spent' || mode === 'phone') {
                payload = { available: false, panels: trialPanels, limit_left: 0,
                    reason: mode === 'spent' ? 'limit_reached' : mode === 'phone' ? 'verify_phone' : 'audience_restricted',
                    reason_message: mode === 'unavailable' ? 'شرط آزمایشی <strong>عضویت</strong>' : '' };
            } else {
                const panels = mode === 'one' ? [trialPanels[4], trialPanels[1], null]
                    : mode === 'fallback' ? [trialPanels[4], null] : trialPanels;
                payload = { available: true, panels, limit_left: 6 };
            }
        } else if (action === 'test_account_create' && scenario.has('trial-context')) {
            payload = { service: { username: 'synthetic-trial-only' } };
        } else if (action === 'ticket_departments') {
            payload = { items: [{ id: 1, name: 'پشتیبانی' }] };
        } else if (action === 'brand_info' && admin) {
            payload = brandCase ? fixtureBrand(brandCase) : { is_admin: true, accent: 'purple' };
        } else if (brandCase && admin && action === 'brand_save') {
            if (data.title === 'رد آزمایشی') {
                response.writeHead(422, { 'Content-Type': 'application/json' });
                response.end(JSON.stringify({ status: false, msg: 'عنوان آزمایشی رد شد' }));
                return;
            }
            const brand = fixtureBrand(brandCase);
            if (Object.hasOwn(data, 'accent')) brand.accent = data.accent;
            if (Object.hasOwn(data, 'mark')) brand.mark = data.mark || 'M';
            if (Object.hasOwn(data, 'title')) brand.title = data.title.replace(/\s+/g, ' ');
            payload = brand;
        } else if (brandCase && admin && action === 'brand_upload_logo') {
            const brand = fixtureBrand(brandCase);
            Object.assign(brand, {
                avatar_state: data.clear ? 'initials' : 'custom',
                logo_url: data.clear ? '' : 'data:image/png;base64,' + brandLogo,
                is_default_logo: false, has_custom_logo: !data.clear,
            });
            payload = brand;
        } else if (action === 'service') {
            payload = { ...subscription, display_username: name, status: 'active', product_name: 'Stored plan',
                panel_type: 'rebecca', is_stock: false, total_traffic_gb: 1, used_traffic_gb: 0.5, remaining_traffic_gb: 0.5,
                traffic_evidence_v1: {
                    usage: { state: 'known', bytes: '536870912' },
                    quota: { state: 'known', bytes: '1073741824' },
                    remaining: { state: 'known', bytes: '536870912' },
                },
                order_id: data.order_id ?? 'my-order', disabled_actions: [], ambiguous_username: true, warning_days: 3, warning_gb: 2 };
            if (scenario.has('experience-restricted')) payload.disabled_actions = ['config', 'subscription', 'refund'];
        } else if (action === 'service_simple_action' && data.action === 'toggle_status') {
            payload = { kind: 'done', message: 'اشتراک غیرفعال شد', status: data.desired_status };
        } else if (action === 'pending_payments') {
            payload = { pending: [{ order_id: 'tracking-order', status: 'manual_review', amount: 10000, method_label: 'درگاه آزمایشی' }] };
        } else if (action === 'payment_status') {
            if (data.order_id === 'focus-pending') {
                payload = { payment_status: 'pending', order_id: data.order_id, method: 'plisio', flow: 'recharge' };
            } else if (data.order_id === 'focus-outcome') {
                payload = { payment_status: 'reject', order_id: data.order_id, method: 'plisio', flow: 'recharge' };
            } else if (data.order_id === 'failed-gateway-order') {
                const statusChecks = calls.filter(call => call.action === 'payment_status' && call.data.order_id === data.order_id).length;
                payload = { payment_status: statusChecks === 1 ? 'pending' : 'reject', order_id: data.order_id,
                    method: 'plisio', flow: 'recharge', reason: paymentFailureReason };
            } else {
                payload = { payment_status: 'manual_review', operation_status: 'manual_review', order_id: data.order_id, method: 'plisio' };
            }
        } else if (action === 'payment_methods') {
            payload = { methods: [{ id: 'carttocart', label: 'کارت‌به‌کارت آزمایشی' }], limits: { min: 1000, max: 100000 } };
            if (request.headers.referer?.includes('navigation-focus=')) {
                payload.methods.push({ id: 'crypto_offline', kind: 'crypto_offline', label: 'ارز آزمایشی' });
            }
        } else if (action === 'payment_init' && data.method === 'carttocart') {
            payload = { kind: 'carttocart', amount: data.amount, card_number_last4: '0000', order_id: 'focus-card' };
        } else if (action === 'payment_reset') {
            payload = { order_id: data.order_id };
        } else if (action === 'crypto_currencies') {
            payload = { currencies: [{ code: 'fixture-coin', name: 'ارز آزمایشی', network: 'Fixture' }] };
        } else if (action === 'crypto_invoice_init') {
            payload = { order_id: 'fixture-crypto-invoice', network: 'Fixture', wallet_to: 'fixture-wallet', crypto_amount: '1' };
        } else if (action === 'countries') {
            payload = [{ id: 'rb', name: 'ربکا', is_username: true, is_username_required: true, is_custom: true }];
            if (catalogCase === 'context') payload.push({ id: 'alternate', name: 'موقعیت دوم' });
        } else if (action === 'custom_price') {
            if (scenario.has('experience-race') && data.traffic_gb === '0') await new Promise(resolve => setTimeout(resolve, 600));
            payload = { price: Number(data.traffic_gb) * 10000, price_per_gb: 10000, traffic_min: 1, traffic_max: 20,
                time_min: 7, time_max: 30, duration_pricing: false, ip_limit: 2 };
            if (catalogCase) payload.fx_quote = 'fixture-custom-quote';
        } else if (action === 'categories' || action === 'time_ranges') {
            payload = [];
            if (catalogCase === 'context') payload = action === 'categories'
                ? [{ id: 'cat', name: 'دستهٔ منتخب' }] : [{ day: 30, name: 'دورهٔ کوتاه' }];
        } else if (action === 'services') {
            if (discoveryCase === 'large') payload = Array.from({ length: 500 }, (_, i) => ({
                id: `bulk-${i}`, name: `نمونه ${i % 5 === 0 ? 'دارای فیلتر' : 'کاتالوگ'} ${i}`,
                traffic_gb: i % 23, time_days: 7 + i % 60, price: (499 - i) * 100,
            }));
            else if (discoveryCase) payload = discoveryCase === 'empty' ? [] : discoveryPlans;
            else if (catalogCase) payload = catalogCase === 'empty' ? [] : catalogPlans;
            else payload = [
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
            payload = data.custom_username === 'focus-fixture'
                ? { requires_payment: true, username: data.custom_username, amount_due: 45000, balance: 5000, price: 50000 }
                : { order_id: 'new-order', service: { ...subscription, panel_type: 'rebecca',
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

async function testTelegramLaunch(browser, origin) {
    const page = await browser.newPage();
    const stale = launchData(48102);
    await page.addInitScript(({ keys, stale, liveProof }) => {
        const mode = new URLSearchParams(location.search);
        if (mode.has('deny')) {
            Object.defineProperty(window, 'localStorage', {
                get() { throw new DOMException('Fixture storage disabled', 'SecurityError'); },
            });
        } else if (!sessionStorage.getItem('fixture-seeded')) {
            localStorage.setItem(keys[0], stale);
            localStorage.setItem(keys[1], JSON.stringify({ user: { id: 48102 } }));
            sessionStorage.setItem('fixture-seeded', '1');
        }
        if (mode.has('sdk') || mode.has('delay')) return;
        window.Telegram = { WebApp: mode.has('live') ? { initData: liveProof } : {} };
    }, { keys: legacyKeys, stale, liveProof });
    const fixture = `${origin}/telegram-auth-fixture`;
    const noProof = async () => {
        await page.locator('#retry-btn').waitFor();
        const diagnostic = await page.locator('#view pre').textContent();
        assert.match(diagnostic, /NO_INIT_DATA/);
        assert.doesNotMatch(diagnostic, /48102|synthetic-proof|unsafeUserId|hasPersistedInitData/);
        assert.equal(await page.evaluate(() => authFixture.telegram.getInitDataUnsafe()), null);
    };

    await page.goto(`${fixture}?boot`);
    await noProof();
    assert.deepEqual(verifyCalls, []);
    assert.deepEqual(await page.evaluate(() => authFixture.startupKeys), [null, null]);
    await page.reload();
    await noProof();
    assert.deepEqual(verifyCalls, []);

    // Simulate legacy data written after startup, then let the live SDK arrive.
    await page.goto(`${fixture}?delay`);
    const delayed = await page.evaluate(async ({ keys, stale, liveProof }) => {
        localStorage.setItem(keys[0], stale);
        localStorage.setItem(keys[1], JSON.stringify({ user: { id: 48102 } }));
        const { telegram, verify } = authFixture;
        const identityBeforeLaunch = telegram.getInitDataUnsafe();
        const result = verify();
        setTimeout(() => {
            window.Telegram = { WebApp: {
                downloadFile: ({ file_name }, callback) => callback(file_name === 'fixture.conf'),
            } };
        }, 75);
        setTimeout(() => { window.Telegram.WebApp.initData = liveProof; }, 175);
        return {
            identityBeforeLaunch, token: await result,
            user: telegram.getInitDataUnsafe()?.user.id,
            diagnostics: telegram.diagnostics(),
            keys: keys.map(key => localStorage.getItem(key)),
            download: await telegram.downloadFileNative('/fixture.conf', 'fixture.conf'),
        };
    }, { keys: legacyKeys, stale, liveProof });
    assert.equal(delayed.identityBeforeLaunch, null);
    assert.equal(delayed.user, transferUser);
    assert.equal(delayed.token, 'buyer');
    assert.equal(delayed.diagnostics.hasInitData, true);
    assert.doesNotMatch(JSON.stringify(delayed.diagnostics), /73421|synthetic-proof|unsafeUserId|hasPersistedInitData/);
    assert.deepEqual(delayed.keys, [null, null]);
    assert.deepEqual(delayed.download, { ok: true, reason: 'accepted' });
    assert.deepEqual(verifyCalls, [{ accepted: true }]);

    await page.goto(`${fixture}?deny&boot`);
    await noProof();
    assert.equal(verifyCalls.length, 1);
    await page.goto(`${fixture}?deny&live`);
    assert.equal(await page.evaluate(() => authFixture.verify()), 'buyer');

    // Real vendored SDK supplies the launch on first entry and on ordinary reload in the same tab.
    await page.goto(`${fixture}?live`);
    await page.evaluate(({ keys, stale }) => {
        localStorage.setItem(keys[0], stale);
        localStorage.setItem(keys[1], JSON.stringify({ user: { id: 48102 } }));
    }, { keys: legacyKeys, stale });
    await page.goto(`${fixture}?sdk&boot#tgWebAppData=${encodeURIComponent(liveProof)}`);
    await page.getByRole('heading', { name: 'نیازمند بررسی' }).waitFor();
    assert.match(new URL(page.url()).hash, /^#\/watch\/tracking-order$/);
    assert.deepEqual(await page.evaluate(() => authFixture.startupKeys), [null, null]);
    await page.reload();
    await page.getByRole('heading', { name: 'نیازمند بررسی' }).waitFor();
    assert.equal(await page.evaluate(() => authFixture.telegram.getInitDataUnsafe()?.user.id), transferUser);
    assert.deepEqual(await page.evaluate(keys => keys.map(key => localStorage.getItem(key)), legacyKeys), [null, null]);
    assert.deepEqual(verifyCalls, Array.from({ length: 4 }, () => ({ accepted: true })));
    await page.close();
    console.log('Telegram launch, credential cleanup, late SDK, denied storage, and signed SDK reload passed.');
}

function contrastRatio(foreground, background) {
    function luminance(rgb) {
        const channels = /^rgb\((\d+), (\d+), (\d+)\)$/.exec(rgb)?.slice(1).map(Number);
        assert.ok(channels, `Expected an opaque computed color, received ${rgb}`);
        const [r, g, b] = channels.map(value => {
            const s = value / 255;
            return s <= 0.04045 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
        });
        return 0.2126 * r + 0.7152 * g + 0.0722 * b;
    }
    const [a, b] = [luminance(foreground), luminance(background)];
    return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
}

async function testUiFoundation(browser, origin) {
    const page = await browser.newPage({ reducedMotion: 'reduce' });
    const results = [];
    for (const width of [320, 425, 1024]) {
        await page.setViewportSize({ width, height: 760 });
        await page.goto(`${origin}/?width=${width}#/services`);
        const link = page.getByRole('link', { name: 'اشتراک جدید' });
        await page.locator('.service-preview').getByText(name).waitFor();
        await page.evaluate(() => document.fonts.ready);
        await page.keyboard.press('Tab');
        assert.equal(await link.evaluate(el => el === document.activeElement && el.matches(':focus-visible')), true, `${width}px Tab target`);
        for (const [mode, accent] of [['dark', 'purple'], ['light', 'purple'], ['dark', '#171717'], ['light', '#f6f7fa']]) {
            const metrics = await link.evaluate(async (el, { mode, accent }) => {
                const theme = await import('/v1.3.5/theme.js?v=0.0.52');
                theme.applyMode(mode);
                theme.applyColor(accent);
                const themeStyle = getComputedStyle(document.documentElement);
                const token = name => themeStyle.getPropertyValue(name).trim().toLowerCase();
                const style = getComputedStyle(el);
                const canvas = getComputedStyle(document.body).backgroundColor;
                const outlineReach = parseFloat(style.outlineWidth) + parseFloat(style.outlineOffset);
                const rect = el.getBoundingClientRect();
                const pageRect = el.closest('.services-page').getBoundingClientRect();
                return {
                    matchesAliases: [
                        ['--ui-canvas', '--bg'], ['--ui-surface', '--surface'], ['--ui-text', '--text'],
                        ['--ui-status-success', '--green'], ['--ui-status-warning', '--yellow'], ['--ui-status-danger', '--red'],
                        ['--ui-accent', '--accent'], ['--ui-radius-control', '--r-sm'], ['--ui-focus-color', '--text'],
                    ].every(([semantic, legacy]) => token(semantic) && token(semantic) === token(legacy)),
                    tokens: [token('--ui-space-sm'), token('--ui-space-md'), token('--ui-focus-width'), token('--ui-focus-offset')],
                    canvasToken: token('--ui-canvas'), surfaceToken: token('--ui-surface'), textToken: token('--ui-text'),
                    successToken: token('--ui-status-success'), accentToken: token('--ui-accent'),
                    outline: [style.outlineWidth, style.outlineStyle, style.outlineOffset],
                    focusColor: style.outlineColor, canvas, direction: style.direction,
                    inlineEnd: Math.abs(rect.left - el.parentElement.getBoundingClientRect().left) < 1,
                    ringInsideViewport: rect.left - outlineReach >= 0 && rect.right + outlineReach <= innerWidth
                        && rect.top - outlineReach >= 0 && rect.bottom + outlineReach <= innerHeight,
                    fits: document.documentElement.scrollWidth <= innerWidth
                        && el.closest('.services-page').scrollWidth <= Math.ceil(pageRect.width),
                };
            }, { mode, accent });
            results.push({ width, mode, accent, ratio: contrastRatio(metrics.focusColor, metrics.canvas), metrics });
            const screenshotDir = process.env.MINIAPP_TEST_SCREENSHOTS;
            if (screenshotDir && accent.startsWith('#')) {
                await page.screenshot({ path: join(screenshotDir, `exp006-${width}-${mode}.png`) });
            }
        }
        await page.keyboard.press('Tab');
        assert.equal(await page.getByRole('searchbox').evaluate(el => el === document.activeElement), true);
        // The same layout mirrors when inline direction changes.
        assert.equal(await link.evaluate(el => {
            document.documentElement.dir = 'ltr';
            return Math.abs(el.getBoundingClientRect().right - el.parentElement.getBoundingClientRect().right) < 1;
        }), true);
    }
    const least = results.reduce((min, result) => result.ratio < min.ratio ? result : min);
    assert.ok(least.ratio >= 3, `${least.width}px, ${least.mode}, ${least.accent}: focus contrast ${least.ratio.toFixed(2)}:1`);
    for (const { width, mode, accent, metrics } of results) {
        const label = `${width}px, ${mode}, ${accent}`;
        assert.deepEqual(metrics.outline, ['2px', 'solid', '3px'], label);
        assert.equal(metrics.matchesAliases, true, label);
        assert.deepEqual(metrics.tokens, ['8px', '16px', '2px', '3px'], label);
        assert.equal(metrics.direction, 'rtl', label);
        assert.ok(metrics.inlineEnd && metrics.ringInsideViewport && metrics.fits, label);
        if (accent.startsWith('#')) assert.equal(metrics.accentToken, accent, label);
    }
    const [, light, darkCustom, lightCustom] = results.map(result => result.metrics);
    for (const key of ['canvasToken', 'surfaceToken', 'textToken', 'successToken']) {
        assert.notEqual(darkCustom[key], lightCustom[key], key);
        assert.equal(lightCustom[key], light[key], key);
    }
    const tokenSheetRequests = await page.evaluate(() => performance.getEntriesByName(
        new URL('/css/foundation-tokens.css', location.origin).href,
    ).length);
    assert.equal(tokenSheetRequests, 1);
    await page.close();
    console.log(`UI foundation passed at 320/425/1024px with dark, light and custom branding. Minimum focus contrast ${least.ratio.toFixed(2)}:1.`);
}

async function tabTo(page, control, label) {
    await control.waitFor();
    if (await control.evaluate(el => el === document.activeElement)) await page.keyboard.press('Shift+Tab');
    for (let step = 0; step < 24; step++) {
        await page.keyboard.press('Tab');
        if (await control.evaluate(el => el === document.activeElement && el.matches(':focus-visible'))) return;
    }
    assert.fail(`${label}: control was unreachable by Tab`);
}

async function paintedFocusContrast(page, control, { container, dir, offset, label }) {
    const metrics = await control.evaluate((el, container) => {
        el.scrollIntoView({ block: 'center', inline: 'nearest', behavior: 'instant' });
        const style = getComputedStyle(el);
        const rect = el.getBoundingClientRect();
        const width = parseFloat(style.outlineWidth);
        const offset = parseFloat(style.outlineOffset);
        const reach = width + offset;
        const surface = el.closest(container);
        const bounds = surface.getBoundingClientRect();
        const surfaceStyle = getComputedStyle(surface);
        const fitsSurface = surfaceStyle.overflowX === 'visible'
            ? surface.scrollWidth <= Math.ceil(bounds.width)
            // Payment outcomes clip a decorative pseudo-element beyond their border.
            : rect.left - reach >= bounds.left && rect.right + reach <= bounds.right;
        return {
            geometry: [width, style.outlineStyle, offset], color: style.outlineColor, direction: style.direction,
            visible: rect.left - reach >= 0 && rect.right + reach <= innerWidth
                && rect.top - reach >= 0 && rect.bottom + reach <= innerHeight,
            fits: document.documentElement.scrollWidth <= innerWidth && bounds.left >= 0 && bounds.right <= innerWidth
                && fitsSurface && (surfaceStyle.overflowY === 'visible' || (rect.top - reach >= bounds.top && rect.bottom + reach <= bounds.bottom)),
            clip: { x: Math.floor((rect.left + rect.right) / 2), y: Math.floor(rect.top - reach) - 1, width: 1, height: width + 4 },
        };
    }, container);
    assert.deepEqual(metrics.geometry, [2, 'solid', offset], label);
    assert.equal(metrics.direction, dir, label);
    assert.ok(metrics.visible && metrics.fits, `${label}: outline or layout overflow`);
    // Sample the painted outline and adjacent pixels after gradients and alpha are composited.
    const capture = await page.screenshot({ clip: metrics.clip, animations: 'disabled', scale: 'css' });
    const pixels = await page.evaluate(async png => {
        const snapshot = new Image();
        snapshot.src = 'data:image/png;base64,' + png;
        await snapshot.decode();
        const canvas = document.createElement('canvas');
        canvas.width = 1;
        canvas.height = snapshot.height;
        const ctx = canvas.getContext('2d');
        ctx.drawImage(snapshot, 0, 0);
        const rgba = ctx.getImageData(0, 0, 1, canvas.height).data;
        return Array.from({ length: canvas.height }, (_, row) => `rgb(${rgba.slice(row * 4, row * 4 + 3).join(', ')})`);
    }, capture.toString('base64'));
    assert.ok(pixels.slice(1, -1).includes(metrics.color), `${label}: outline did not paint (${pixels.join(' / ')})`);
    return Math.min(contrastRatio(metrics.color, pixels[0]), contrastRatio(metrics.color, pixels.at(-1)));
}

async function checkFocusModes(page, selector, { stage, width, container, screenshotPrefix, offset = 3 }) {
    const control = page.locator(selector);
    await control.waitFor();
    await page.evaluate(() => document.fonts.ready);
    let minContrast = Infinity;
    for (const dir of ['rtl', 'ltr']) {
        await page.evaluate(dir => { document.documentElement.dir = dir; }, dir);
        await tabTo(page, control, `${stage} ${width}px ${dir}`);
        for (const [mode, accent] of [['dark', '#171717'], ['light', '#f6f7fa']]) {
            await page.evaluate(async ({ mode, accent }) => {
                const theme = await import('/v1.3.5/theme.js?v=0.0.52');
                theme.applyMode(mode);
                theme.applyColor(accent);
            }, { mode, accent });
            const label = `${stage} ${width}px ${dir} ${mode}`;
            const ratio = await paintedFocusContrast(page, control, { container, dir, offset, label });
            assert.ok(ratio >= 3, `${label}: painted focus contrast ${ratio.toFixed(2)}:1`);
            minContrast = Math.min(minContrast, ratio);
            const screenshotDir = process.env.MINIAPP_TEST_SCREENSHOTS;
            if (screenshotDir && (width === 425 ? dir === 'ltr' && mode === 'dark' : dir === 'rtl' && mode === 'light')) {
                await page.screenshot({
                    path: join(screenshotDir, `${screenshotPrefix}-${stage}-${width}-${dir}-${mode}.png`),
                    animations: 'disabled',
                });
            }
        }
    }
    return minContrast;
}

async function testPaymentFocus(browser, origin) {
    let minContrast = Infinity;
    for (const width of [320, 425, 1024]) {
        const page = await browser.newPage({ viewport: { width, height: 760 }, reducedMotion: 'reduce' });
        const url = `${origin}/?payment-focus=${width}#`;
        const check = async (stage, selector, offset = 3) => {
            const ratio = await checkFocusModes(page, selector, {
                stage, width, offset, screenshotPrefix: 'exp008',
                container: '.direct-checkout, .payment-outcome, .payment-flow, .payment-detail, .recharge-page, .buy-shell',
            });
            minContrast = Math.min(minContrast, ratio);
        };

        await page.goto(`${url}/buy`);
        await page.locator('[data-id="offer"]').click();
        await check('buy', '.buy-shell #do-purchase', 4);
        await page.locator('#custom-username').fill('focus-fixture');
        page.once('dialog', dialog => dialog.accept());
        await page.locator('#do-purchase').click();
        await check('direct', '.direct-checkout-details summary');

        await page.goto(`${url}/recharge`);
        await check('recharge', '#pay-list [data-method="carttocart"]');
        await page.locator('#pay-list [data-method="carttocart"]').click();
        await page.locator('#pay-amount').fill('50000');
        await page.locator('#pay-submit').click();
        await check('detail', '.payment-detail #receipt-pick');

        await page.goto(`${url}/watch/focus-pending`);
        await check('gateway', '.payment-flow #watch-cancel');
        await page.goto(`${url}/watch/focus-outcome`);
        await check('outcome', '.payment-outcome a[href="#/recharge"]');

        assert.deepEqual(await page.evaluate(() => performance.getEntriesByType('resource')
            .map(entry => new URL(entry.name).pathname).filter(path => path.startsWith('/css/')).sort()),
        ['/css/app.css', '/css/foundation-tokens.css']);
        await page.close();
    }
    console.log(`Checkout and payment focus passed in RTL/LTR at 320/425/1024px. Minimum painted contrast ${minContrast.toFixed(2)}:1.`);
}

async function testAccountFocus(browser, origin) {
    let minContrast = Infinity;
    for (const width of [320, 425, 1024]) {
        const page = await browser.newPage({ viewport: { width, height: 760 }, reducedMotion: 'reduce' });
        const url = `${origin}/?account-focus=${width}#`;
        const check = async (stage, selector, container) => {
            const ratio = await checkFocusModes(page, selector, { stage, width, container, screenshotPrefix: 'exp009' });
            minContrast = Math.min(minContrast, ratio);
        };

        await page.goto(`${url}/account`);
        await check('account', '.account-shortcut-support', '.account-content');
        await page.keyboard.press('Enter');
        await check('support-link', '.tk-list-heading a[href="#/tickets/new"]', '.support-page');
        await page.keyboard.press('Enter');
        await page.locator('#tk-dep option[value="1"]').waitFor({ state: 'attached' });
        await check('support-message', '#tk-text', '.support-page');

        await page.goto(`${url}/history`);
        await page.locator('#history-host[aria-busy="false"]').waitFor();
        await check('history-toggle', '#history-custom-toggle', '.history-page');
        await page.keyboard.press('Enter');
        await check('history-days', '#history-custom-days', '.history-page');
        assert.equal(await page.locator('#history-custom-toggle').getAttribute('aria-expanded'), 'true');

        await page.goto(`${origin}/?admin=1&account-focus=${width}#/settings`);
        await check('settings', '.settings-accordion:has(#admin-brand-host) > summary', '.settings-page');
        assert.deepEqual(await page.evaluate(() => performance.getEntriesByType('resource')
            .map(entry => new URL(entry.name).pathname).filter(path => path.startsWith('/css/')).sort()),
        ['/css/app.css', '/css/foundation-tokens.css']);
        await page.close();
    }
    console.log(`Account, support, history, and settings focus passed in RTL/LTR at 320/425/1024px. Minimum painted contrast ${minContrast.toFixed(2)}:1.`);
}

async function testBrandPreview(browser, origin) {
    const screenshots = process.env.PLAT015_SCREENSHOTS;
    if (screenshots) mkdirSync(screenshots, { recursive: true });

    const page = await browser.newPage({ reducedMotion: 'reduce' });
    const outside = [];
    await page.route('**/*', route => {
        if (route.request().url().startsWith(origin + '/')) return route.continue();
        outside.push(route.request().url());
        return route.abort();
    });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.goto(`${origin}/?brand-preview=default:dark#/settings`);
    await page.getByRole('heading', { name: 'این بخش مخصوص ادمین است' }).waitFor();
    assert.equal(await page.locator('.brand-preview-panel').count(), 0);

    const editor = page.locator('#admin-brand-host');
    const panel = editor.locator('.brand-preview-panel');
    const canvas = panel.locator('.brand-preview-canvas');
    const mark = page.locator('#brand-mark-input');
    const title = page.locator('#brand-title-input');
    const accent = page.locator('#accent-hex');
    const previewMark = panel.locator('[data-preview-mark]');
    const previewTitle = panel.locator('[data-preview-title]');
    const previewImage = panel.locator('img');
    const reset = panel.getByRole('button', { name: 'بازنشانی پیش‌نویس' });
    const heading = panel.getByRole('heading', { name: 'پیش‌نمایش برند' });
    const status = panel.getByRole('status');
    const scope = () => page.evaluate(() => ({
        accent: document.documentElement.style.getPropertyValue('--accent'),
        mode: document.documentElement.dataset.theme,
        saved: localStorage.getItem('faoxima.brand'),
    }));
    const previewAccent = () => canvas.evaluate(el => el.style.getPropertyValue('--brand-preview-accent'));
    const brandCalls = start => calls.slice(start).filter(call => call.action.startsWith('brand_'));
    let minContrast = Infinity;

    for (const [width, dir, logo] of [
        [320, 'rtl', 'default'], [320, 'ltr', 'broken'], [425, 'rtl', 'missing'],
        [425, 'ltr', 'remote'], [1024, 'rtl', 'initials'], [1024, 'ltr', 'custom'],
    ]) {
        const start = calls.length;
        const mode = dir === 'rtl' ? 'dark' : 'light';
        await page.setViewportSize({ width, height: 800 });
        await page.goto(`${origin}/?admin=1&brand-preview=${logo}:${mode}#/settings`);
        await page.evaluate(dir => { document.documentElement.dir = dir; }, dir);
        await page.locator('.settings-accordion:has(#admin-brand-host) > summary').click();
        await mark.waitFor();
        await page.evaluate(() => document.fonts.ready);
        if (screenshots) await editor.screenshot({ path: join(screenshots, `editor-${width}-${dir}.png`) });
        await heading.waitFor({ timeout: 5000 });
        const saved = await scope();
        assert.equal(await status.textContent(), 'برند ذخیره‌شده');
        assert.equal(await previewTitle.textContent(), 'فروشگاه سرو');
        assert.equal(await canvas.getAttribute('data-preview-mode'), mode);
        if (logo === 'custom') {
            await previewImage.waitFor();
            assert.equal(await previewImage.evaluate(el => el.naturalWidth), 40);
        } else {
            assert.equal(await previewImage.isVisible(), false, logo);
            assert.equal(await previewMark.textContent(), 'س');
            if (logo !== 'broken') assert.equal(await previewImage.getAttribute('src'), null, logo);
        }

        await mark.fill(dir === 'rtl' ? 'آ' : 'D');
        await title.fill(dir === 'rtl' ? 'سرو آزمایش' : 'Jade & Co');
        await accent.fill('#no');
        assert.equal(await accent.getAttribute('aria-invalid'), 'true');
        assert.equal(await previewAccent(), '#7550bb');
        await page.locator('#accent-native').evaluate(el => {
            el.value = '#16765c';
            el.dispatchEvent(new Event('input', { bubbles: true }));
        });
        assert.equal(await accent.inputValue(), '#16765c');
        await page.locator('#accent-grid [data-accent]').first().click();
        assert.equal(await page.locator('#accent-grid [aria-pressed="true"]').count(), 1);
        await accent.fill(dir === 'rtl' ? '#ffd78c' : '#16765c');
        assert.equal(await previewAccent(), dir === 'rtl' ? '#ffd78c' : '#16765c');
        assert.equal(await previewTitle.textContent(), dir === 'rtl' ? 'سرو آزمایش' : 'Jade & Co');
        assert.equal(await previewMark.textContent(), dir === 'rtl' ? 'آ' : 'D');
        if (logo === 'custom') assert.equal(await panel.locator('.brand-preview-fallback bdi').textContent(), 'D');
        assert.equal(await status.textContent(), 'پیش‌نویس ذخیره‌نشده');

        if (width === 320) await page.getByRole('searchbox').fill('رنگ');
        await page.locator('#open-brand-preview').press('Enter');
        assert.equal(await heading.evaluate(el => el === document.activeElement), true);
        if (width === 320) assert.equal(await page.getByRole('searchbox').inputValue(), '');

        for (const [choice, label] of [['light', 'روشن'], ['dark', 'تاریک']]) {
            const button = panel.getByRole('button', { name: label });
            await button.press('Enter');
            assert.equal(await button.getAttribute('aria-pressed'), 'true');
            assert.equal(await button.evaluate(el => el.matches(':focus-visible')), true);
            const colors = await canvas.evaluate(el => {
                const catalog = el.querySelector('.brand-preview-catalog');
                const sample = el.querySelector('.brand-preview-sample-action');
                const style = getComputedStyle(sample);
                return { choice: el.dataset.previewMode, dir: getComputedStyle(el).direction,
                    noOverflow: el.scrollWidth <= el.clientWidth && document.documentElement.scrollWidth <= innerWidth,
                    pairs: [[style.color, style.backgroundColor],
                        [getComputedStyle(catalog.querySelector('small')).color, getComputedStyle(catalog).backgroundColor]] };
            });
            assert.deepEqual([colors.choice, colors.dir, colors.noOverflow], [choice, dir, true]);
            for (const pair of colors.pairs) {
                const contrast = contrastRatio(...pair);
                minContrast = Math.min(minContrast, contrast);
                assert.ok(contrast >= 4.5, `${width} ${dir} ${choice} contrast ${contrast}`);
            }
            if (screenshots) await panel.screenshot({ path: join(screenshots, `draft-${width}-${dir}-${choice}.png`) });
        }
        assert.deepEqual(await scope(), saved, 'draft must not alter document theme or storage');
        await reset.press('Enter');
        assert.equal(await heading.evaluate(el => el === document.activeElement), true);
        assert.equal(await reset.isDisabled(), true);
        assert.equal(await canvas.getAttribute('data-preview-mode'), mode);
        assert.deepEqual([await mark.inputValue(), await title.inputValue(), await accent.inputValue()], ['س', 'فروشگاه سرو', '#7550bb']);
        assert.deepEqual(brandCalls(start).map(call => call.action), ['brand_info']);
    }

    const start = calls.length;
    await page.goto(`${origin}/?admin=1&brand-preview=initials:dark#/settings`);
    await page.locator('.settings-accordion:has(#admin-notification-host) > summary').click();
    await page.locator('#notif-message').fill('اعلان ذخیره‌نشده');
    await page.locator('#open-brand-preview').click();
    const before = await scope();
    const save = page.locator('#brand-save-btn');
    await title.fill('رد آزمایشی');
    await save.click();
    await page.getByText('عنوان آزمایشی رد شد', { exact: true }).waitFor();
    assert.equal(await status.textContent(), 'پیش‌نویس ذخیره‌نشده');
    assert.deepEqual(await scope(), before);

    await title.fill('سرو  نو');
    await mark.fill('ن');
    await accent.fill('#7351a9');
    await save.click();
    await page.getByText('نشان ذخیره شد', { exact: true }).waitFor();
    assert.equal(await title.inputValue(), 'سرو نو');
    assert.equal(await status.textContent(), 'پیش‌نویس ذخیره‌نشده');
    assert.equal(await accent.inputValue(), '#7351a9');
    assert.equal(await page.locator('#notif-message').inputValue(), 'اعلان ذخیره‌نشده');
    assert.equal((await scope()).accent, '#7550bb');

    // Keep an edit made while the explicit save is still in flight.
    let resumeSave;
    const paused = new Promise(resolve => { resumeSave = resolve; });
    const delaySave = async route => {
        await paused;
        await route.continue();
    };
    const saveUrl = url => url.pathname === '/api/miniapp.php' && url.searchParams.get('actions') === 'brand_save';
    await page.route(saveUrl, delaySave);
    try {
        await Promise.all([
            page.waitForRequest(request => saveUrl(new URL(request.url())), { timeout: 5000 }),
            page.locator('#accent-save').click(),
        ]);
        await accent.fill('#235731');
    } finally {
        resumeSave();
        await page.unroute(saveUrl, delaySave);
    }
    await page.getByText('رنگ برای همهٔ کاربران ذخیره شد', { exact: true }).waitFor();
    assert.equal((await scope()).accent, '#7351a9');
    assert.equal(await previewAccent(), '#235731');

    await title.fill('نشان دیگر');
    const logoFile = page.locator('#brand-logo-file');
    await logoFile.setInputFiles({ name: 'fixture.png', mimeType: 'image/png', buffer: Buffer.from(brandLogo, 'base64') });
    await previewImage.waitFor();
    assert.equal(await title.inputValue(), 'نشان دیگر');
    assert.equal(await accent.inputValue(), '#235731');
    await page.locator('#brand-logo-clear').press('Enter');
    await previewImage.waitFor({ state: 'hidden' });
    assert.equal(await page.locator('#brand-logo-pick').evaluate(el => el === document.activeElement), true);
    assert.equal(await previewTitle.textContent(), 'نشان دیگر');
    assert.equal(await page.locator('#notif-message').inputValue(), 'اعلان ذخیره‌نشده');
    assert.equal(await status.textContent(), 'پیش‌نویس ذخیره‌نشده');
    await reset.click();
    assert.equal(await status.textContent(), 'برند ذخیره‌شده');
    assert.deepEqual([await title.inputValue(), await accent.inputValue()], ['سرو نو', '#7351a9']);
    assert.deepEqual(brandCalls(start).map(({ action, method, data }) => [action, method, data]), [
        ['brand_info', 'GET', { actions: 'brand_info' }],
        ['brand_save', 'POST', { actions: 'brand_save', mark: 'س', title: 'رد آزمایشی' }],
        ['brand_save', 'POST', { actions: 'brand_save', mark: 'ن', title: 'سرو  نو' }],
        ['brand_save', 'POST', { actions: 'brand_save', accent: '#7351a9' }],
        ['brand_upload_logo', 'POST', { clear: false, logo: true }],
        ['brand_upload_logo', 'POST', { clear: true, logo: false }],
    ]);

    await page.reload();
    await page.locator('#open-brand-preview').click();
    assert.equal(await previewTitle.textContent(), 'سرو نو');
    assert.equal(await previewAccent(), '#7351a9');
    assert.equal(await previewMark.textContent(), 'ن');
    assert.equal(await previewImage.isVisible(), false);
    assert.deepEqual(outside, []);
    assert.deepEqual(errors, []);
    await page.close();
    console.log(`PLAT-015: draft/reset and confirmed saves, upload/clear, and 12 rendered layouts passed; minimum sampled contrast ${minContrast.toFixed(2)}:1.`);
}

async function testSettingsSearch(browser, origin) {
    const buyer = await browser.newPage();
    const buyerCalls = calls.length;
    await buyer.goto(`${origin}/?settings-search=buyer#/settings`);
    await buyer.getByRole('heading', { name: 'این بخش مخصوص ادمین است' }).waitFor();
    assert.equal(await buyer.getByRole('searchbox').count(), 0);
    assert.equal(await buyer.locator('#accent-hex, #notif-message, #brand-title-input').count(), 0);
    assert.deepEqual(calls.slice(buyerCalls).map(call => call.action), ['brand_info']);
    await buyer.close();

    for (const width of [320, 425, 1024]) {
        for (const dir of ['rtl', 'ltr']) {
            const page = await browser.newPage({ viewport: { width, height: 760 }, reducedMotion: 'reduce' });
            await page.goto(`${origin}/?admin=1&settings-search=${width}#/settings`);
            await page.evaluate(dir => { document.documentElement.dir = dir; }, dir);
            const search = page.getByRole('searchbox', { name: 'جست‌وجو در تنظیمات' });
            await search.waitFor({ timeout: 5000 });
            const clear = page.getByRole('button', { name: 'پاک کردن جست‌وجو' });
            const searchStatus = page.locator('.settings-search [role="status"]');
            const color = page.locator('.settings-color-card');
            const notifications = page.locator('.settings-accordion:has(#admin-notification-host)');
            const brand = page.locator('.settings-accordion:has(#admin-brand-host)');
            const expectCategories = async (...visible) => {
                for (const category of [color, notifications, brand]) {
                    assert.equal(await category.isVisible(), visible.includes(category));
                }
            };
            const expectFocus = async (control, name) =>
                assert.equal(await control.evaluate(el => el === document.activeElement && el.matches(':focus-visible')), true, name);

            await notifications.locator('summary').click();
            await brand.locator('summary').click();
            await page.locator('#accent-hex').fill('#528064');
            await page.locator('#notif-message').fill('پیش‌نویس آزمایشی');
            await page.locator('#notif-duration-seg [data-duration="custom"]').click();
            await page.locator('#notif-custom-minutes').fill('75');
            await page.locator('#brand-title-input').fill('نسخهٔ تست');
            await brand.locator('summary').click();
            await page.locator('#notif-manage-list .muted').waitFor();
            await page.evaluate(() => document.fonts.ready);
            await page.waitForLoadState('networkidle');
            const requests = [];
            page.on('request', request => requests.push(`${request.method()} ${new URL(request.url()).pathname}`));
            const callsBefore = calls.length;

            await tabTo(page, search, `settings search ${width}px ${dir}`);
            await expectCategories(color, notifications, brand);
            assert.equal(await clear.isDisabled(), true);
            assert.equal(await searchStatus.textContent(), '');

            await search.fill('  رَنگِ   اصلي  ');
            await expectCategories(color);
            assert.equal(await searchStatus.textContent(), '۱ دسته پیدا شد.');
            await expectFocus(search, 'typing keeps focus in the search field');
            assert.equal(await page.locator('#accent-hex').inputValue(), '#528064');
            await page.keyboard.press('Tab');
            await expectFocus(clear, 'clear is next in the tab order');

            await search.fill('كُد hex');
            await expectCategories(color);
            await search.fill('پيام هاي  عمومي');
            await expectCategories(notifications);
            assert.equal(await notifications.getAttribute('open'), '');
            assert.equal(await page.locator('#notif-message').inputValue(), 'پیش‌نویس آزمایشی');
            assert.equal(await page.locator('#notif-custom-minutes').inputValue(), '75');
            await page.keyboard.press('Tab');
            await expectFocus(clear, 'clear remains in the tab order');
            await page.keyboard.press('Tab');
            await expectFocus(notifications.locator('summary'), 'hidden categories are skipped by Tab');

            await search.fill('لوگو');
            await expectCategories(brand);
            assert.equal(await brand.getAttribute('open'), null);
            const fits = await search.evaluate(el => {
                const controls = el.parentElement;
                const rect = controls.getBoundingClientRect();
                return getComputedStyle(controls).direction === document.documentElement.dir
                    && document.documentElement.scrollWidth <= innerWidth && rect.left >= 0
                    && rect.right <= innerWidth && controls.scrollWidth <= controls.clientWidth;
            });
            assert.equal(fits, true, `search layout ${width}px ${dir}`);
            const screenshots = process.env.MINIAPP_TEST_SCREENSHOTS;
            if (screenshots) await page.screenshot({ path: join(screenshots, `exp012-${width}-${dir}-matches.png`) });

            await search.fill('پیش‌نویس آزمایشی');
            await expectCategories();
            assert.equal(await searchStatus.textContent(), 'دسته‌ای با این جست‌وجو پیدا نشد.');
            if (screenshots && width === 320 && dir === 'rtl') {
                await page.screenshot({ path: join(screenshots, 'exp012-320-rtl-empty.png') });
            }
            await page.keyboard.press('Escape');
            assert.equal(await search.inputValue(), '');
            await expectFocus(search, 'Escape clears the query and retains focus');
            await expectCategories(color, notifications, brand);

            await search.fill('   ');
            await expectCategories(color, notifications, brand);
            assert.equal(await searchStatus.textContent(), '');
            await search.fill('ا');
            await expectCategories(color, notifications, brand);
            assert.equal(await searchStatus.textContent(), '۳ دسته پیدا شد.');
            await search.fill('نام    نشان ميني اپ');
            await expectCategories(brand);
            await page.keyboard.press('Tab');
            await expectFocus(clear, 'clear is reachable with the keyboard');
            await page.keyboard.press('Enter');
            await expectFocus(search, 'clear button restores search focus');
            assert.equal(await search.inputValue(), '');
            await expectCategories(color, notifications, brand);
            assert.equal(await clear.isDisabled(), true);
            assert.equal(await notifications.getAttribute('open'), '');
            assert.equal(await brand.getAttribute('open'), null);
            assert.equal(await page.locator('#brand-title-input').inputValue(), 'نسخهٔ تست');
            assert.equal(await page.locator('#accent-hex').inputValue(), '#528064');
            assert.equal(await page.locator('#notif-message').inputValue(), 'پیش‌نویس آزمایشی');
            assert.equal(calls.length, callsBefore);
            assert.deepEqual(requests, []);
            await page.close();
        }
    }
    console.log('Settings search passed 6 admin layouts and the non-admin gate, with no requests during filtering or clearing.');
}

async function testHistoryPageFilter(browser, origin) {
    for (const width of [320, 425, 1024]) {
        for (const dir of ['rtl', 'ltr']) {
            const page = await browser.newPage({ viewport: { width, height: 760 }, reducedMotion: 'reduce' });
            await page.context().grantPermissions(['clipboard-read', 'clipboard-write'], { origin });
            const historyCalls = () => calls.filter(call => call.action === 'transactions');
            const initialCalls = historyCalls().length;
            await page.goto(`${origin}/?history-page-filter=${width}#/history`);
            await page.evaluate(dir => { document.documentElement.dir = dir; }, dir);
            const panel = page.getByRole('group', { name: 'فیلتر تراکنش‌های این صفحه' });
            await panel.waitFor({ timeout: 5000 });
            const direction = panel.getByRole('combobox', { name: 'جهت تراکنش' });
            const category = panel.getByRole('combobox', { name: 'دستهٔ تراکنش' });
            const clear = panel.getByRole('button', { name: 'پاک کردن فیلتر' });
            const status = panel.getByRole('status');
            const rows = page.locator('.history-entry');
            const visibleRows = page.locator('.history-entry:visible .history-entry-copy b');
            const visibleDates = page.locator('.history-date:visible');
            const draft = page.locator('#history-custom-days');
            const total = page.locator('#history-count');
            const pager = page.locator('#history-pager-info');
            const labels = () => category.locator('option').allTextContents();
            const assertFocus = async (control, label) =>
                assert.equal(await control.evaluate(el => el === document.activeElement && el.matches(':focus-visible')), true, label);
            assert.deepEqual(await labels(), ['همهٔ دسته‌ها', 'انتقال موجودی', 'خرید اشتراک']);
            assert.equal(await total.textContent(), '۴');
            assert.equal(await pager.textContent(), '۱ از ۲');
            assert.equal(await clear.isDisabled(), true);

            await page.locator('#history-custom-toggle').click();
            await draft.fill('۱۷');
            await rows.first().locator('summary').click();
            assert.equal(await rows.first().getAttribute('open'), '');
            const amounts = await page.locator('.history-entry-amount strong').allTextContents();
            const dates = await visibleDates.allTextContents();
            assert.deepEqual(amounts, ['+۱۲٬۵۰۰', '−۷٬۵۰۰', '−۳٬۲۰۰']);
            assert.equal(dates.length, 2);
            await page.evaluate(() => document.fonts.ready);
            await page.waitForLoadState('networkidle');
            const requests = [];
            const track = request => requests.push(`${request.method()} ${new URL(request.url()).pathname}`);
            page.on('request', track);

            await tabTo(page, direction, `history filter ${width}px ${dir}`);
            await page.keyboard.press('ArrowDown');
            assert.equal(await direction.inputValue(), 'credit');
            assert.deepEqual(await visibleRows.allTextContents(), ['انتقال موجودی']);
            assert.deepEqual(await visibleDates.allTextContents(), [dates[0]]);
            assert.equal(await rows.first().getAttribute('open'), '');
            await page.keyboard.press('Tab');
            await assertFocus(category, 'category follows direction by Tab');
            await category.selectOption({ label: 'خرید اشتراک' });
            assert.equal(await visibleRows.count(), 0);
            assert.equal(await visibleDates.count(), 0);
            assert.equal(await status.textContent(), 'در این صفحه تراکنش مطابق فیلتر پیدا نشد.');
            assert.equal(await total.textContent(), '۴');
            assert.equal(await pager.textContent(), '۱ از ۲');
            assert.equal(await draft.inputValue(), '۱۷');
            assert.equal(await page.locator('#history-custom-toggle').getAttribute('aria-expanded'), 'true');
            await page.keyboard.press('Tab');
            await assertFocus(clear, 'clear follows category by Tab');
            await page.keyboard.press('Tab');
            await assertFocus(page.locator('#history-next'), 'hidden rows are skipped by Tab');

            const screenshots = process.env.MINIAPP_TEST_SCREENSHOTS;
            await panel.scrollIntoViewIfNeeded();
            if (screenshots && width === 320 && dir === 'rtl') {
                await page.screenshot({ path: join(screenshots, 'exp013-320-rtl-no-match.png') });
            }
            await clear.press('Enter');
            await assertFocus(direction, 'reset returns focus to direction');
            assert.equal(await direction.inputValue(), '');
            assert.equal(await category.inputValue(), '');
            assert.equal(await status.textContent(), '');
            assert.equal(await visibleDates.count(), 2);
            assert.equal(await visibleRows.count(), 3);
            assert.equal(await rows.first().getAttribute('open'), '');
            await rows.first().getByRole('button', { name: 'کپی کد پیگیری' }).press('Enter');
            assert.equal(await page.evaluate(() => navigator.clipboard.readText()), historyReference);

            await category.selectOption({ label: 'انتقال موجودی' });
            assert.equal(await visibleDates.count(), 2);
            assert.equal(await visibleRows.count(), 2);
            assert.equal(await status.textContent(), '۲ تراکنش منطبق در این صفحه.');
            await direction.selectOption('debit');
            assert.deepEqual(await visibleRows.allTextContents(), ['انتقال موجودی']);
            assert.deepEqual(await visibleDates.allTextContents(), [dates[1]]);
            assert.deepEqual(await page.locator('.history-entry-amount strong').allTextContents(), amounts);
            const fits = await panel.evaluate(el => {
                const bounds = el.getBoundingClientRect();
                return getComputedStyle(el).direction === document.documentElement.dir
                    && document.documentElement.scrollWidth <= innerWidth && el.scrollWidth <= el.clientWidth
                    && bounds.left >= 0 && bounds.right <= innerWidth;
            });
            assert.equal(fits, true, `history filter fits ${width}px ${dir}`);
            if (screenshots) await page.screenshot({ path: join(screenshots, `exp013-${width}-${dir}-matches.png`) });
            assert.deepEqual(requests, []);
            page.off('request', track);

            await page.locator('#history-next').click();
            await visibleRows.filter({ hasText: /^هدیه$/ }).waitFor();
            assert.deepEqual(await labels(), ['همهٔ دسته‌ها', 'هدیه']);
            assert.equal(await category.inputValue(), '');
            assert.equal(await direction.inputValue(), '');
            assert.equal(await total.textContent(), '۴');
            assert.equal(await pager.textContent(), '۲ از ۲');
            assert.equal(await draft.inputValue(), '۱۷');
            await draft.press('Enter');
            await visibleRows.first().waitFor();
            await page.getByText('۱۷ روز', { exact: false }).first().waitFor();
            assert.equal(await pager.textContent(), '۱ از ۲');
            await page.locator('[data-history-days="1"]').click();
            await page.getByRole('heading', { name: 'هنوز تراکنشی ثبت نشده' }).waitFor();
            assert.equal(await panel.isVisible(), false);
            assert.deepEqual(historyCalls().slice(initialCalls).map(call => call.data), [
                { actions: 'transactions', page: '1', limit: '10', days: '30' },
                { actions: 'transactions', page: '2', limit: '10', days: '30' },
                { actions: 'transactions', page: '1', limit: '10', days: '17' },
                { actions: 'transactions', page: '1', limit: '10', days: '1' },
            ]);
            await page.close();
        }
    }
    console.log('History current-page filter passed 6 layouts with no requests while filtering, unchanged totals, and preserved date range, paging, disclosure and copy.');
}

async function sectionTextContrast(page, label) {
    await label.scrollIntoViewIfNeeded();
    await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
    const text = await label.evaluate(el => {
        el.scrollIntoView({ block: 'center', inline: 'nearest', behavior: 'instant' });
        const range = document.createRange();
        const node = Array.from(el.childNodes).find(node => node.nodeType === Node.TEXT_NODE && node.textContent.trim());
        range.selectNodeContents(node);
        const rect = range.getBoundingClientRect();
        const style = getComputedStyle(el);
        const bounds = el.getBoundingClientRect();
        return {
            color: style.color, direction: style.direction,
            large: parseFloat(style.fontSize) >= (Number(style.fontWeight) >= 700 ? 18.67 : 24),
            fits: document.documentElement.scrollWidth <= innerWidth && rect.left >= 0 && rect.right <= innerWidth
                && rect.top >= 0 && rect.bottom <= innerHeight && rect.width <= Math.ceil(bounds.width),
            clip: { x: Math.floor(rect.left), y: Math.floor(rect.top), width: Math.ceil(rect.width), height: Math.ceil(rect.height) },
        };
    });
    assert.ok(text.fits && text.clip.width > 0 && text.clip.height > 0, 'Contrast sample must fit inside the viewport');
    await label.evaluate(el => { el.dataset.contrastSample = ''; });
    let capture;
    try {
        capture = await page.screenshot({
            animations: 'disabled', scale: 'css', clip: text.clip,
            style: '[data-contrast-sample] { -webkit-text-fill-color: transparent !important; text-decoration-color: transparent !important; }',
        });
    } finally {
        await label.evaluate(el => { delete el.dataset.contrastSample; });
    }
    const palette = await page.evaluate(async png => {
        const image = new Image();
        image.src = 'data:image/png;base64,' + png;
        await image.decode();
        const canvas = document.createElement('canvas');
        canvas.width = image.width;
        canvas.height = image.height;
        const ctx = canvas.getContext('2d');
        ctx.drawImage(image, 0, 0);
        const data = ctx.getImageData(0, 0, image.width, image.height).data;
        const colors = new Set();
        for (let i = 0; i < data.length; i += 4) colors.add(`rgb(${data[i]}, ${data[i + 1]}, ${data[i + 2]})`);
        return [...colors];
    }, capture.toString('base64'));
    return { ...text, ratio: Math.min(...palette.map(background => contrastRatio(text.color, background))) };
}

async function testNavigationText(browser, origin) {
    const results = [];
    for (const width of [320, 425, 1024]) {
        const page = await browser.newPage({ viewport: { width, height: 760 }, reducedMotion: 'reduce' });
        const url = `${origin}/?navigation-focus=${width}#`;
        const check = async (stage, selector, dir) => {
            const label = page.locator(selector);
            await label.waitFor();
            await page.evaluate(() => document.fonts.ready);
            for (const [mode, accent] of [['dark', '#171717'], ['light', '#f6f7fa'], ['dark', '#888888'], ['light', '#888888']]) {
                await page.evaluate(async ({ mode, accent }) => {
                    const theme = await import('/v1.3.5/theme.js?v=0.0.52');
                    theme.applyMode(mode);
                    theme.applyColor(accent);
                }, { mode, accent });
                const metrics = await sectionTextContrast(page, label);
                const description = `${stage} ${width}px ${dir} ${mode} ${accent}`;
                assert.equal(metrics.direction, dir, description);
                assert.ok(metrics.fits, `${description}: text overflow`);
                results.push({ stage, description, ratio: metrics.ratio, minimum: metrics.large ? 3 : 4.5 });
                const screenshotDir = process.env.MINIAPP_TEST_SCREENSHOTS;
                if (screenshotDir && (width === 425 ? dir === 'ltr' && accent === '#888888' && mode === 'dark'
                    : dir === 'rtl' && accent === '#f6f7fa')) {
                    await page.screenshot({ path: join(screenshotDir, `exp011-${stage}-${width}-${dir}-${mode}.png`), animations: 'disabled' });
                }
            }
        };

        for (const dir of ['rtl', 'ltr']) {
            await page.goto(`${url}/`);
            await page.evaluate(dir => { document.documentElement.dir = dir; }, dir);
            const home = page.locator('.tab[data-route="/"]');
            const buy = page.locator('.tab-cta[data-route="/buy"]');
            await page.locator('.tab.is-active[aria-current="page"][data-route="/"]').waitFor();
            await tabTo(page, home, `home tab ${width}px ${dir}`);
            await check('home-tab', '.tab.is-active[aria-current="page"][data-route="/"] > span', dir);
            await check('home-heading', '.section-header-row > .section-title', dir);
            const firstAtRight = await page.locator('.tabbar').evaluate(nav => {
                const first = nav.firstElementChild.getBoundingClientRect();
                const last = nav.lastElementChild.getBoundingClientRect();
                return first.left > last.left;
            });
            assert.equal(firstAtRight, dir === 'rtl');

            await tabTo(page, buy, `buy tab ${width}px ${dir}`);
            await page.keyboard.press('Enter');
            await page.locator('[data-id="offer"]').waitFor();
            assert.equal(await home.getAttribute('aria-current'), null);
            assert.equal(await buy.getAttribute('aria-current'), 'page');
            assert.equal(await buy.evaluate(el => el === document.activeElement && el.matches(':focus-visible')), true);
            await check('buy-tab', '.tab-cta.is-active[aria-current="page"] > span', dir);
            assert.equal(await page.locator('.tabbar [aria-current="page"]').count(), 1);

            await page.goto(`${url}/recharge`);
            await page.locator('#pay-list [data-method="carttocart"]').click();
            await check('recharge-heading', '#pay-form-host .section-title', dir);
            await page.locator('#pay-list [data-method="crypto_offline"]').click();
            await page.locator('#crypto-amount').fill('50000');
            await page.locator('#crypto-start').click();
            await page.locator('[data-code="fixture-coin"]').click();
            await check('crypto-heading', '.crypto-page .section-title', dir);
        }
        assert.deepEqual(await page.evaluate(() => performance.getEntriesByType('resource')
            .map(entry => new URL(entry.name).pathname).filter(path => path.startsWith('/css/')).sort()),
        ['/css/app.css', '/css/foundation-tokens.css']);
        await page.close();
    }
    const failures = results.filter(({ ratio, minimum }) => ratio < minimum);
    const minima = ['home-tab', 'home-heading', 'buy-tab', 'recharge-heading', 'crypto-heading'].map(stage =>
        `${stage} ${Math.min(...results.filter(result => result.stage === stage).map(result => result.ratio)).toFixed(2)}:1`);
    console.log(`Rendered navigation and heading text across ${results.length} cases: ${minima.join(', ')}.`);
    assert.deepEqual(failures.map(({ description, ratio }) => `${description}: ${ratio.toFixed(2)}:1`), []);
}

async function testExperiencePackage(browser, origin) {
    const active = locator => locator.evaluate(el => el === document.activeElement && el.matches(':focus-visible'));
    for (const [width, dir, mode] of [[320, 'rtl', 'dark'], [425, 'ltr', 'light'], [1024, 'rtl', 'light'], [1024, 'ltr', 'dark']]) {
        const page = await browser.newPage({ viewport: { width, height: 800 }, reducedMotion: 'reduce', colorScheme: mode });
        const errors = [];
        page.on('pageerror', err => errors.push(err.message));
        const tab = route => page.locator(`.tabbar [data-route="${route}"]`);
        const start = calls.length;
        await page.goto(`${origin}/?experience-package=${width}-${dir}&admin#/`);
        await page.evaluate(async ({ dir, mode }) => {
            document.documentElement.dir = dir;
            const theme = await import('/v1.3.5/theme.js?v=0.0.52');
            theme.applyMode(mode);
        }, { dir, mode });
        const fits = async selector => {
            const region = page.locator(selector);
            await region.waitFor();
            assert.equal(await region.evaluate(el => {
                const { left, right } = el.getBoundingClientRect();
                return left >= 0 && right <= innerWidth && el.scrollWidth <= el.clientWidth + 1
                    && document.documentElement.scrollWidth <= innerWidth;
            }), true, `${selector} ${width}px ${dir} ${mode}`);
        };
        await page.locator('#home-services-list .list-item').waitFor();
        await fits('.home-action-grid');
        await page.locator('.home-shortcut-buy').press('Enter');
        const offer = page.locator('#prod-host [data-id="offer"]');
        await offer.waitFor();
        await fits('.buy-shell');
        assert.equal(await page.locator('[data-mode="catalog"]').getAttribute('aria-pressed'), 'true');
        await offer.press('Enter');
        assert.equal(await active(page.getByRole('heading', { name: 'بررسی سفارش' })), true);
        await page.locator('#custom-username').fill('journey-fixture');
        page.once('dialog', dialog => dialog.accept());
        await page.locator('#do-purchase').press('Enter');
        await page.locator('#ss-connection').waitFor();
        assert.equal(await page.locator('#ss-connection').inputValue(), secret);
        const purchases = calls.slice(start).filter(call => call.action === 'purchase');
        assert.equal(purchases.length, 1);
        assert.equal(purchases[0].data.custom_username, 'journey-fixture');

        await tab('/services').press('Enter');
        const card = page.locator('#services-list .service-preview');
        await card.waitFor();
        await fits('.services-controls');
        const sinceSearch = calls.length;
        const search = page.getByRole('searchbox', { name: 'جستجوی اشتراک' });
        await search.fill('no-matches');
        await search.press('Enter');
        await page.getByRole('heading', { name: 'نتیجه‌ای پیدا نشد' }).waitFor();
        await search.press('Escape');
        await card.waitFor();
        assert.equal(await active(search), true);
        const searchCalls = calls.slice(sinceSearch).filter(call => call.action === 'invoices');
        assert.deepEqual(searchCalls.map(call => call.method), ['POST', 'GET']);
        assert.equal(searchCalls[0].data.scope, 'mine');
        assert.equal(searchCalls[0].data.q, 'no-matches');
        assert.equal(new URLSearchParams(searchCalls[0].search).has('q'), false);

        const expiredFilter = page.getByRole('button', { name: 'منقضی', exact: true });
        await expiredFilter.press('Enter');
        await card.getByText('expired-fixture').waitFor();
        assert.equal(await active(expiredFilter), true);
        await page.getByRole('button', { name: 'همه', exact: true }).press('Enter');
        await card.getByText(name).waitFor();
        await card.press('Enter');
        const connection = page.locator('.sd-connection-actions [data-action]');
        await connection.first().waitFor();
        assert.deepEqual(await connection.evaluateAll(buttons => buttons.map(button => button.dataset.action)), ['config', 'subscription', 'update_info']);
        await fits('.sd-management');
        assert.equal(await page.locator('.sd-sensitive [data-action="refund"]').isVisible(), false);
        const sincePanel = calls.length;
        const note = page.locator('[data-action="note"]');
        await note.press('Enter');
        const panel = page.getByRole('region', { name: 'تغییر یادداشت' });
        assert.equal(await active(panel), true);
        await panel.getByLabel(/متن یادداشت/).fill('پیش‌نویس اشتراک');
        await panel.getByRole('button', { name: 'بستن فرم' }).press('Enter');
        assert.equal(await active(note), true);
        await note.press('Enter');
        assert.equal(await panel.getByLabel(/متن یادداشت/).inputValue(), 'پیش‌نویس اشتراک');
        await panel.getByRole('button', { name: 'بستن فرم' }).press('Enter');
        assert.deepEqual(calls.slice(sincePanel), []);
        const detail = calls.slice(start).filter(call => call.action === 'service');
        assert.deepEqual(detail.map(call => call.data.order_id), ['my-order']);

        await tab('/account').press('Enter');
        await page.locator('.account-pending-section').waitFor();
        await fits('.account-page');
        assert.equal(await page.locator('.wallet-hero-amount').innerText(), '45,000 تومان');
        await page.locator('.account-pending').press('Enter');
        await page.getByRole('heading', { name: 'نیازمند بررسی' }).waitFor();
        assert.equal(calls.slice(start).find(call => call.action === 'payment_status').data.order_id, 'tracking-order');

        await tab('/').press('Enter');
        await page.locator('#admin-settings-btn').press('Enter');
        const filter = page.getByRole('searchbox', { name: 'جست‌وجو در تنظیمات' });
        await filter.waitFor();
        await fits('.settings-search');
        await page.locator('#accent-hex').fill('#528064');
        const brand = page.locator('.settings-accordion:has(#admin-brand-host)');
        await brand.locator('summary').press('Enter');
        await page.locator('#brand-title-input').fill('نسخهٔ تست');
        await brand.locator('summary').press('Enter');
        assert.equal(await brand.getAttribute('open'), null);
        await page.locator('#notif-manage-list .muted').waitFor({ state: 'attached' });
        await page.waitForLoadState('networkidle');
        const sinceSettings = calls.length;
        await filter.fill('لوگو');
        await filter.press('Enter');
        assert.equal(await active(brand.locator('summary')), true);
        assert.equal(await brand.getAttribute('open'), null);
        await brand.locator('summary').press('Enter');
        assert.equal(await page.locator('#brand-title-input').inputValue(), 'نسخهٔ تست');
        await filter.press('Escape');
        assert.equal(await page.locator('#accent-hex').inputValue(), '#528064');
        assert.deepEqual(calls.slice(sinceSettings), []);
        assert.deepEqual(errors, []);
        await page.close();
    }

    const page = await browser.newPage({ viewport: { width: 390, height: 844 }, reducedMotion: 'reduce' });
    for (const { route, action, retryArea, ready } of [
        { route: '/', action: 'invoices', retryArea: '#home-services-list', ready: '.home-recent .list-item' },
        { route: '/services', action: 'invoices', retryArea: '#services-list', ready: '.service-preview' },
        { route: '/buy', action: 'services', retryArea: '#prod-host', ready: '#prod-host [data-id="offer"]' },
        { route: `/services/${name}/my-order`, action: 'service', retryArea: '#service-body', ready: '.sd-management' },
        { route: '/account', action: 'user_info', retryArea: '#account-body', ready: '.account-wallet' },
        { route: '/settings', action: 'brand_info', retryArea: '#settings-body', ready: '#settings-search-input' },
    ]) {
        const start = calls.length;
        await page.goto(`${origin}/?admin&experience-package=${encodeURIComponent(route)}&experience-failure=${action}#${route}`);
        await page.locator(retryArea).getByRole('button', { name: 'تلاش مجدد' }).press('Enter');
        await page.locator(ready).first().waitFor();
        assert.deepEqual(calls.slice(start).filter(call => call.action === action).map(call => call.method), ['GET', 'GET']);
    }
    await page.goto(`${origin}/?experience-package=empty&experience-empty#/services`);
    await page.getByRole('heading', { name: 'اولین اشتراک را بسازید' }).waitFor();
    await page.goto(`${origin}/?experience-package=gate#/settings`);
    await page.getByRole('heading', { name: 'این بخش مخصوص ادمین است' }).waitFor();
    assert.equal(await page.locator('#settings-search-input').count(), 0);

    await page.goto(`${origin}/?experience-package=restricted&experience-restricted#/services/${name}/my-order`);
    await page.locator('[data-action="update_info"]').waitFor();
    assert.equal(await page.locator('[data-action="config"], [data-action="subscription"], [data-action="refund"]').count(), 0);

    await page.goto(`${origin}/?experience-package=race&experience-race#/buy`);
    await page.locator('#prod-host [data-id="offer"]').waitFor();
    const pending = page.waitForResponse(response => {
        const query = new URL(response.url()).searchParams;
        return query.get('actions') === 'custom_price' && query.get('traffic_gb') === '0';
    });
    await page.locator('[data-mode="custom"]').press('Enter');
    await page.locator('[data-mode="catalog"]').press('Enter');
    await (await pending).finished();
    await page.waitForLoadState('networkidle');
    await page.locator('#prod-host[aria-busy="false"] [data-id="offer"]').waitFor();
    assert.equal(await page.locator('#t-range').count(), 0);
    await page.close();
    console.log('Mini App package passed 4 journeys, 6 read recoveries, a catalog race, permission gates and the empty subscription state.');
}

async function captureExperience(browser, origin, folder) {
    const destinations = [
        ['home', '/', '#home-services-list .list-item'],
        ['catalog', '/buy', '#prod-host [data-id="offer"]'],
        ['subscriptions', '/services', '#services-list .service-preview'],
        ['subscription', `/services/${name}/my-order`, '#service-body .sd-management'],
        ['account', '/account', '.account-wallet'],
        ['settings', '/settings', '#settings-search-input'],
    ];
    for (const [width, height, dir, mode] of [[390, 844, 'rtl', 'dark'], [1280, 960, 'ltr', 'light']]) {
        const page = await browser.newPage({ viewport: { width, height }, reducedMotion: 'reduce', colorScheme: mode });
        for (const [label, route, ready] of destinations) {
            const start = calls.length;
            await page.goto(`${origin}/?experience-package=capture&admin#${route}`);
            await page.locator(ready).first().waitFor();
            await page.evaluate(async ({ dir, mode }) => {
                document.documentElement.dir = dir;
                const theme = await import('/v1.3.5/theme.js?v=0.0.52');
                theme.applyMode(mode);
                await document.fonts.ready;
            }, { dir, mode });
            await page.waitForLoadState('networkidle');
            await page.screenshot({ path: join(folder, `exp014-${label}-${width}-${dir}-${mode}.png`), animations: 'disabled', fullPage: true });
            console.log(`Experience ${label} ${width}px: ${calls.slice(start).length} API calls (${calls.slice(start).map(({ action }) => action).join(', ')}).`);
        }
        await page.close();
    }
}

(async () => {
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const origin = `http://127.0.0.1:${server.address().port}`;
    const browser = await chromium.launch(process.env.CHROMIUM_BIN ? { executablePath: process.env.CHROMIUM_BIN } : {});
    try {
        if (process.env.EXP051_ACCEPTANCE_ONLY === '1') {
            await testV1Acceptance(browser, origin);
            return;
        }
        if (process.env.EXP047_CRYPTO_ONLY) {
            await testOfflineCryptoResume(browser, origin, process.env.EXP047_CRYPTO_ONLY === 'baseline');
            return;
        }
        if (process.env.EXP046_GATEWAY_ONLY) {
            await testSpecializedGatewayRecovery(browser, origin, process.env.EXP046_GATEWAY_ONLY === 'baseline');
            return;
        }
        if (process.env.EXP045_CARD_ONLY) {
            await testVerifiedCardRecovery(browser, origin, process.env.EXP045_CARD_ONLY === 'baseline');
            return;
        }
        if (process.env.EXP044_RESUME_ONLY) {
            await testResumedPaymentJourney(browser, origin, process.env.EXP044_RESUME_ONLY === 'baseline');
            return;
        }
        if (process.env.EXP043_JOURNEY_ONLY) {
            await testCustomerJourney(browser, origin, process.env.EXP043_JOURNEY_ONLY === 'baseline');
            return;
        }
        if (process.env.EXP040_DETAIL_ONLY) {
            await testSubscriptionTimeEvidence(browser, origin, process.env.EXP040_DETAIL_ONLY);
            return;
        }
        const detailMode = process.env.EXP039_DETAIL_ONLY || process.env.EXP038_DETAIL_ONLY;
        if (detailMode) {
            await testServiceDetailEvidence(browser, origin, detailMode);
            return;
        }
        if (process.env.EXP035_PWA_ONLY === '1') {
            await testCustomerPwa(browser, join(assets, '../..'), launchData(transferUser));
            return;
        }
        if (process.env.PLAT015_PREVIEW_ONLY === '1') {
            await testBrandPreview(browser, origin);
            return;
        }
        if (process.env.EXP017_COMPARE_ONLY) {
            await testCatalogCompare(browser, origin, calls, process.env.EXP017_COMPARE_ONLY === 'baseline');
            return;
        }
        if (process.env.EXP018_DISCOVERY_ONLY) {
            await testCatalogDiscovery(browser, origin, calls, process.env.EXP018_DISCOVERY_ONLY === 'baseline');
            return;
        }
        if (process.env.EXP019_CONTEXT_ONLY) {
            await testSubscriptionContext(browser, origin, calls, process.env.EXP019_CONTEXT_ONLY === 'baseline');
            return;
        }
        if (process.env.EXP033_PENDING_ONLY) {
            await testPendingPayments(browser, origin, process.env.EXP033_PENDING_ONLY === 'baseline');
            return;
        }
        if (process.env.EXP031_THREAD_ONLY) {
            await testTicketThread(browser, origin, process.env.EXP031_THREAD_ONLY === 'baseline');
            return;
        }
        if (process.env.EXP022_TICKETS_ONLY) {
            await testTicketListContext(browser, origin, calls, process.env.EXP022_TICKETS_ONLY === 'baseline');
            return;
        }
        if (process.env.EXP023_HISTORY_ONLY) {
            await testHistoryReadContext(browser, origin, calls, process.env.EXP023_HISTORY_ONLY === 'baseline');
            return;
        }
        if (process.env.EXP024_TRIAL_ONLY) {
            await testTrialReadContext(browser, origin, calls, process.env.EXP024_TRIAL_ONLY === 'baseline');
            return;
        }
        if (process.env.EXP027_PURCHASE_ONLY) {
            await testPurchaseReview(browser, origin, process.env.EXP027_PURCHASE_ONLY === 'baseline');
            return;
        }
        const page = await browser.newPage({ viewport: { width: 320, height: 750 } });
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.goto(`${origin}/#/`);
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
        const card = page.locator('.service-preview').first();
        await card.getByText(name).waitFor();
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
        const preview = page.getByRole('region', { name: 'مقایسهٔ پلن‌ها' })
            .getByRole('button', { name: 'نمایش مقایسه', exact: true });
        await preview.waitFor();
        assert.ok(await preview.isDisabled());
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
        await page.evaluate(() => { location.hash = '#/history'; });
        await request;
        await page.evaluate(() => { location.hash = '#/tracking'; });
        await page.getByRole('heading', {name: 'صفحه پیدا نشد'}).waitFor();
        await page.waitForResponse(res => res.url().includes('actions=transactions'));
        await page.getByRole('heading', {name: 'صفحه پیدا نشد'}).waitFor();
        assert.equal(await page.getByRole('heading', {name: 'خطا در بارگذاری صفحه'}).count(), 0);
        console.log('Mobile subscriptions, exact-order actions, retired customer controls, payment recovery, transfer retry after reload, and checkout passed.');
        await testTelegramLaunch(browser, origin);
        await testCustomerPwa(browser, join(assets, '../..'), launchData(transferUser));
        await testUiFoundation(browser, origin);
        await testSettingsSearch(browser, origin);
        await testBrandPreview(browser, origin);
        await testHistoryPageFilter(browser, origin);
        await testNavigationText(browser, origin);
        await testAccountFocus(browser, origin);
        await testPaymentFocus(browser, origin);
        await testExperiencePackage(browser, origin);
        await testServiceDetailEvidence(browser, origin);
        await testSubscriptionTimeEvidence(browser, origin);
        await testCatalogCompare(browser, origin, calls);
        await testCatalogDiscovery(browser, origin, calls);
        await testSubscriptionContext(browser, origin, calls);
        await testTicketListContext(browser, origin, calls);
        await testTicketThread(browser, origin);
        await testPendingPayments(browser, origin);
        await testHistoryReadContext(browser, origin, calls);
        await testTrialReadContext(browser, origin, calls);
        await testPurchaseReview(browser, origin);
        await testCustomerJourney(browser, origin);
        await testResumedPaymentJourney(browser, origin);
        await testVerifiedCardRecovery(browser, origin);
        await testSpecializedGatewayRecovery(browser, origin);
        await testOfflineCryptoResume(browser, origin);
        await testV1Acceptance(browser, origin);
        if (process.env.MINIAPP_TEST_SCREENSHOTS) await captureExperience(browser, origin, process.env.MINIAPP_TEST_SCREENSHOTS);
    } finally {
        await browser.close();
        await new Promise(resolve => server.close(resolve));
    }
    for (const test of ['exp-025-storefront.cjs', 'exp-026-storefront-read.cjs', 'exp-027-purchase-review.cjs', 'exp-036-standalone-storefront.cjs']) {
        execFileSync(process.execPath, [join(__dirname, test)], { stdio: 'inherit' });
    }
})().catch(error => { console.error(error); server.close(); process.exitCode = 1; });
