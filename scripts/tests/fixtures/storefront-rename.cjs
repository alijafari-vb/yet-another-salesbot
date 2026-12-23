const assert = require('node:assert/strict');
const { expect } = require('playwright/test');

async function storefrontNoticeFixture({ origin, shops, peer, request }) {
    const [{ createEdge }, { seal }] = await Promise.all([
        import('../../../gateway/edge.mjs'),
        import('../../../gateway/protocol.mjs'),
    ]);
    const sent = [];
    const edge = createEdge({
        peer, channels: shops,
        callCore: async envelope => {
            const response = await request.post(origin + '/api/checkout-gateway.php', { data: envelope });
            return new Response(await response.body(), { status: response.status(), headers: response.headers() });
        },
        sendBot: async (channel, chatId, text, kind) => {
            sent.push({ channel, chatId, kind });
            return true;
        },
    });
    const post = (path, data, headers = {}) => edge(new Request(origin + path, {
        method: 'POST', headers: { 'Content-Type': 'application/json', ...headers }, body: JSON.stringify(data),
    }));
    return {
        sent,
        issue: (channel, proof, draftId) => post('/api/checkout-draft.php?channel=' + channel,
            { draftId }, { 'X-Telegram-Init-Data': proof }),
        notify: async (channel, id) => post('/notify', await seal(peer, 'edge', 'notice', channel, { id })),
    };
}

async function exerciseBotRename({ page, context, origin, shops, customer, initData, sales, tgOrder, webUrl,
    miniAppUrl, cacheInventory, withCatalog, notices, launchInstalled }) {
    const channels = ['alpha', 'beta'];
    const order = (channel, id) => context.request.get(origin + '/api/storefront.php?' + new URLSearchParams({
        channel, invoiceId: id,
    }));
    const link = (channel, action, data = {}, headers = {}) => context.request.post(
        origin + '/api/storefront-identity.php?channel=' + channel, {
            headers: { Origin: origin, ...headers }, data: { action, ...data },
        });
    const alphaView = await context.request.get(origin + '/api/storefront.php?channel=alpha&view=brand');
    assert.equal(alphaView.status(), 200);
    const view = { 'X-Store-View': alphaView.headers()['x-store-view'] };
    const start = async () => {
        const response = await link('alpha', 'begin', { direct: true }, view);
        assert.equal(response.status(), 201);
        assert.match(response.headers()['cache-control'], /no-store/);
        return new URL((await response.json()).obj.telegramUrl);
    };
    const manifests = () => Promise.all(channels.map(async channel => {
        const response = await context.request.get(origin + '/app/storefront-manifest.php?channel=' + channel);
        assert.equal(response.status(), 200);
        assert.match(response.headers()['cache-control'], /no-store/);
        const { id, name, start_url: start } = await response.json();
        return { id, name, start };
    }));
    const orders = () => Promise.all(channels.map(async (channel, i) => {
        const response = await order(channel, sales[i]);
        assert.equal(response.status(), 200);
        assert.match(response.headers()['cache-control'], /no-store/);
        const { invoiceId, status, subscriptionUrl } = (await response.json()).obj;
        assert.equal(invoiceId, sales[i]);
        assert.equal(status, 'delivered');
        assert.ok(subscriptionUrl);
        return { invoiceId, subscriptionUrl };
    }));
    const betaStatus = async () => {
        const response = await link('beta', 'status');
        assert.equal(response.status(), 200);
        const { obj } = await response.json();
        return obj;
    };
    const [beforeManifests, beforeOrders, beforeCache, beforeBeta] = await Promise.all([
        manifests(), orders(), cacheInventory(page), betaStatus(),
    ]);
    assert.equal(beforeBeta.state, 'linked');
    const oldLink = await start();
    assert.equal(oldLink.pathname, '/alpha_fixture_bot');
    const startParam = oldLink.searchParams.get('start');
    const renamed = { ...shops, alpha: { ...shops.alpha, identityApp: 'alpha_renamed_fixture_bot/shop' } };
    await withCatalog(renamed, async () => {
        const pending = await link('alpha', 'resume', {}, view);
        assert.equal(pending.status(), 200);
        const { obj } = await pending.json();
        assert.equal(obj.state, 'pending');
        const resumedLink = new URL(obj.telegramUrl);
        assert.equal(resumedLink.pathname, '/alpha_renamed_fixture_bot');
        assert.equal(resumedLink.searchParams.get('start'), startParam);
        const review = channel => link(channel, 'review', { initData: initData(shops[channel].botToken, startParam, customer + 99) });
        assert.equal((await review('alpha')).status(), 200, 'The same bot retains the pending storefront link');
        assert.equal((await review('beta')).status(), 409, 'The other bot cannot adopt the pending link');
        const freshLink = await start();
        assert.equal(freshLink.pathname, '/alpha_renamed_fixture_bot');
        assert.equal((await review('alpha')).status(), 409, 'A new link supersedes the earlier request');
        const cancelled = await link('alpha', 'cancel', { challenge: freshLink.searchParams.get('start').slice('seller_'.length) });
        assert.equal(cancelled.status(), 200);
        assert.deepEqual(await betaStatus(), beforeBeta);

        assert.deepEqual(await manifests(), beforeManifests);
        assert.deepEqual(await orders(), beforeOrders);
        await launchInstalled();
        assert.equal((await order('alpha', sales[1])).status(), 404);
        assert.equal((await order('beta', sales[0])).status(), 404);

        for (const [channel, other] of [['alpha', 'beta'], ['beta', 'alpha']]) {
            assert.equal((await notices.notify(other, tgOrder[channel])).status, 409);
            const delivered = await notices.notify(channel, tgOrder[channel]);
            assert.equal(delivered.status, 200);
            assert.equal((await delivered.json()).obj.outcome, 'sent');
            assert.equal((await notices.notify(channel, tgOrder[channel])).status, 409);
        }
        assert.deepEqual(notices.sent, channels.map(channel => ({ channel, chatId: customer, kind: 'purchase' })));

        const mini = await context.newPage();
        const alpha = await context.newPage();
        const alphaOther = await context.newPage();
        try {
            const miniOrder = (channel, invoice) => {
                const url = new URL(miniAppUrl(origin, channel, initData(shops[channel].botToken)));
                url.searchParams.set('section', 'orders');
                url.searchParams.set('invoice', invoice);
                return url.href;
            };
            for (const [channel, other] of [['alpha', 'beta'], ['beta', 'alpha']]) {
                await mini.goto(miniOrder(channel, tgOrder[channel]));
                await expect(mini.getByRole('button', { name: 'کپی لینک اشتراک' })).toBeVisible();
                await expect(mini.locator('[data-invoice-id]')).toHaveAttribute('data-invoice-id', tgOrder[channel]);
                await mini.goto(miniOrder(channel, tgOrder[other]));
                await expect(mini.getByRole('heading', { name: 'سفارش در دسترس نیست' })).toBeVisible();
                await expect(mini.locator('input[readonly]')).toHaveCount(0);
            }

            const alphaOrders = webUrl('alpha') + '&section=orders';
            await Promise.all([alpha.goto(alphaOrders), alphaOther.goto(alphaOrders), page.goto(webUrl('beta') + '&section=orders')]);
            for (const tab of [alpha, alphaOther]) {
                await expect(tab.locator('[data-invoice="' + sales[0] + '"]')).toBeVisible();
                await expect(tab.locator('[data-invoice="' + sales[1] + '"]')).toHaveCount(0);
            }
            await expect(page.locator('[data-invoice="' + sales[1] + '"]')).toBeVisible();
            await expect(page.locator('[data-invoice="' + sales[0] + '"]')).toHaveCount(0);
            await alpha.getByRole('button', { name: 'حساب', exact: true }).click();
            await alpha.getByRole('button', { name: 'خروج', exact: true }).click();
            for (const tab of [alpha, alphaOther]) {
                await expect(tab.getByRole('button', { name: 'ورود به فروشگاه' })).toBeVisible();
                await expect(tab.locator('[data-invoice="' + sales[0] + '"]')).toHaveCount(0);
            }
            await alpha.goto(alphaOrders);
            await expect(alpha.getByRole('button', { name: 'ورود به فروشگاه' })).toBeVisible();
            assert.equal((await order('alpha', sales[0])).status(), 401);
            assert.equal((await order('beta', sales[1])).status(), 200);
            await expect(page.locator('[data-invoice="' + sales[1] + '"]')).toBeVisible();
            assert.deepEqual(await cacheInventory(page), beforeCache, 'A bot username and private orders must not change the public cache graph');
            const includesPrivateData = await page.evaluate(async ({ names, sensitive }) => {
                for (const name of names) {
                    const cache = await caches.open(name);
                    for (const request of await cache.keys()) {
                        const body = await (await cache.match(request)).text();
                        if (sensitive.some(value => body.includes(value))) return true;
                    }
                }
                return false;
            }, {
                names: beforeCache.map(cache => cache.name),
                sensitive: [...sales, ...Object.values(tgOrder), ...beforeOrders.map(invoice => invoice.subscriptionUrl),
                    'alpha_fixture_bot', 'alpha_renamed_fixture_bot'],
            });
            assert.equal(includesPrivateData, false, 'The public cache must not contain account data or bot links');
        } finally {
            await Promise.all([mini.close(), alpha.close(), alphaOther.close()]);
        }
    });
    console.log('Bot username change passed: stable PWA identities and orders, correct account links, isolated logout and one purchase notice per seller.');
}

module.exports = { storefrontNoticeFixture, exerciseBotRename };
