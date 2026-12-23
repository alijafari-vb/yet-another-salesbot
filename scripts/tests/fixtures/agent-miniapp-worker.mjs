import assert from 'node:assert/strict';
import { createInterface } from 'node:readline';
import { createRequire } from 'node:module';
import worker from '../../../gateway/worker.staging.mjs';

const { chromium, expect } = createRequire(import.meta.url)('playwright/test');

async function run() {
    const input = createInterface({ input: process.stdin });
    const commands = input[Symbol.asyncIterator]();
    const read = async () => JSON.parse((await commands.next()).value);
    const { base, relay, racePort, proof, key } = await read();
    const root = new URL(base);
    const telegramFixture = new URL('/?method=sendMessage', relay);
    for (const url of [root, telegramFixture]) assert(['127.0.0.1', 'localhost'].includes(url.hostname));
    assert(Number.isInteger(racePort) && racePort > 0 && racePort < 65536);

    const env = {
        GATEWAY_CHANNELS: JSON.stringify({ primary: { botToken: '123:fixture' }, seller: {} }),
        GATEWAY_PEER: 'stage-peer', GATEWAY_KEY: key, CORE_GATEWAY_PASSWORD: 'b'.repeat(64),
        CORE_GATEWAY_URL: 'https://core.fixture.invalid/api/checkout-gateway.php',
        STAGING_TESTER_IDS: '[420001,9100]',
    };
    const transport = globalThis.fetch;
    const sends = [];
    let race = false;
    let racedSubmission;
    globalThis.fetch = (url, options) => {
        if (url === 'https://api.telegram.org/bot123:fixture/sendMessage') {
            assert.equal(options.method, 'POST');
            const message = JSON.parse(options.body);
            sends.push(message);
            return transport(telegramFixture, { method: 'POST', body: new URLSearchParams(message),
                redirect: 'error', signal: options.signal });
        }
        assert.equal(url.href, env.CORE_GATEWAY_URL);
        assert.equal(options.redirect, 'manual');
        const packet = JSON.parse(JSON.parse(options.body).packet);
        const destination = new URL(url.pathname, root);
        if (race && packet.kind === 'primary-miniapp' && packet.data.payload.actions === 'agent_apply') {
            destination.port = String(racePort);
        }
        return transport(destination, { method: options.method, body: options.body,
            headers: { 'Content-Type': 'application/json' }, redirect: 'error', signal: options.signal });
    };

    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN, args: ['--no-proxy-server'] });
    try {
        const page = await browser.newPage({ viewport: { width: 390, height: 844 }, isMobile: true });
        // Only the Telegram client boundary is simulated. PHP renders the app and validates init data.
        await page.addInitScript(initData => {
            window.Telegram = { WebApp: { initData, initDataUnsafe: {
                user: JSON.parse(new URLSearchParams(initData).get('user')),
            } } };
        }, proof);
        const actionNames = new Set(['agent_status', 'agent_apply', 'agent_services']);
        await page.route('**/*', async route => {
            const req = route.request();
            const url = new URL(req.url());
            if (url.origin !== root.origin || url.pathname === '/app/js/telegram-web-app.js') return route.abort();
            if (url.pathname !== '/api/miniapp.php' || !actionNames.has(url.searchParams.get('actions'))) return route.continue();
            const forwarded = new Request(url, { method: req.method(),
                headers: req.headers(), body: req.postDataBuffer() ?? undefined });
            if (race && url.searchParams.get('actions') === 'agent_apply') racedSubmission = forwarded.clone();
            const response = await worker.fetch(forwarded, env);
            await route.fulfill({ status: response.status, headers: Object.fromEntries(response.headers),
                body: Buffer.from(await response.arrayBuffer()) });
        });
        const verified = page.waitForResponse(r => r.url().endsWith('/api/verify.php') && r.ok());
        await page.goto(new URL('/app/index.php#/account', root).href);
        assert.equal((await (await verified).json()).status, true);
        const panel = page.locator('.account-agent');
        await panel.getByText('نمایندگی من', { exact: true }).click();
        const description = panel.locator('[name=description]');
        const apply = panel.getByRole('button', { name: 'ثبت درخواست نمایندگی' });
        const refresh = panel.getByRole('button', { name: 'بررسی دوبارهٔ وضعیت' });
        async function submit() {
            await description.fill('درخواست آزمایشی از رابط مینی‌اپ');
            await apply.click();
            await expect(panel).toContainText('درخواست شما در انتظار بررسی است.');
            await expect(refresh).toBeVisible();
        }
        await expect(apply).toBeVisible();
        console.log('mini-ready');
        assert.equal((await read()).command, 'trial');
        await submit();
        if (process.env.YASB_A10_MINI_SCREEN) await panel.screenshot({path: process.env.YASB_A10_MINI_SCREEN});
        console.log('mini-pending');
        const { notice } = await read();
        const notify = envelope => worker.fetch(new Request('https://edge.fixture.invalid/notify', {
            method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(envelope),
        }), env);
        assert.equal((await notify({ ...notice, mac: '0'.repeat(64) })).status, 401);
        assert.equal(sends.length, 0);
        const sent = await notify(notice);
        assert.equal(sent.status, 200);
        assert.equal((await sent.json()).obj.outcome, 'sent');
        assert.equal((await notify(notice)).status, 409);
        assert.deepEqual(sends, [{ chat_id: 9100, text: 'درخواست نمایندگی جدید دارید. در پنل اصلی، بخش «درخواست‌های نمایندگی» را بررسی کنید.' }]);
        console.log('mini-notified');
        assert.equal((await read()).command, 'rejected');
        await refresh.click();
        await expect(panel).toContainText('درخواست قبلی رد شد.');
        await expect(apply).toBeVisible();
        console.log('mini-rejected');
        assert.equal((await read()).command, 'race');
        race = true;
        await submit();
        race = false;
        assert(racedSubmission, 'The browser must submit its application through the Worker');
        const replay = await worker.fetch(racedSubmission, env);
        assert.equal(replay.status, 200);
        assert.equal((await replay.json()).obj.state, 'agent-pending');
        console.log('mini-race-pending');
        assert.equal((await read()).command, 'approved');
        await refresh.click();
        await expect(panel).toContainText('نمایندهٔ عادی · فعال');
        await expect(panel.locator('[data-agent-op=preview]')).toBeVisible();
        console.log('mini-approved');
    } finally {
        await browser.close();
        input.close();
        globalThis.fetch = transport;
    }
}

run().catch(error => {
    console.error(error.message.slice(0, 900));
    process.exitCode = 1;
});
