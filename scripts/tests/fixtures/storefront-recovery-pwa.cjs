const assert = require('node:assert/strict');
const { expect } = require('playwright/test');
const { randomUUID } = require('node:crypto');

// Chromium launches installed apps in its default profile, separate from the web device.
module.exports = async function recoverInstalled({ browser, origin, credentials, invoice, device, approve }) {
    const manifestId = origin + '/app/storefront.php?channel=alpha';
    const endpoint = origin + '/api/storefront.php?channel=alpha&';
    const cdp = await browser.newBrowserCDPSession();
    const install = { manifestId, installUrlOrBundleUrl: manifestId };
    await cdp.send('PWA.install', install);
    try {
        const { targetId } = await cdp.send('PWA.launch', { manifestId });
        await expect.poll(async () => (await cdp.send('Target.getTargetInfo', { targetId })).targetInfo.url).toBe(manifestId);
        // PWA.launch returns a tab target. Runtime commands belong to its page in the same profile.
        const { targetInfo } = await cdp.send('Target.getTargetInfo', { targetId });
        const pages = async () => (await cdp.send('Target.getTargets')).targetInfos.filter(t =>
            t.type === 'page' && t.url === manifestId && t.browserContextId === targetInfo.browserContextId);
        await expect.poll(async () => (await pages()).length).toBe(1);
        const [target] = await pages();
        const { sessionId } = await cdp.send('Target.attachToTarget', { targetId: target.targetId });
        let next = 0;
        const evaluate = async (fn, input = {}) => {
            const id = ++next;
            const response = new Promise((resolve, reject) => {
                const receive = event => {
                    if (event.sessionId !== sessionId) return;
                    const message = JSON.parse(event.message);
                    if (message.id !== id) return;
                    clearTimeout(timeout);
                    cdp.off('Target.receivedMessageFromTarget', receive);
                    if (message.result?.exceptionDetails) return reject(new Error('PWA action failed'));
                    resolve(message.result?.result?.value);
                };
                const timeout = setTimeout(() => {
                    cdp.off('Target.receivedMessageFromTarget', receive);
                    reject(new Error('Installed app recovery timed out'));
                }, 20000);
                cdp.on('Target.receivedMessageFromTarget', receive);
            });
            await cdp.send('Target.sendMessageToTarget', { sessionId, message: JSON.stringify({
                id, method: 'Runtime.evaluate', params: { awaitPromise: true, returnByValue: true,
                    expression: '(' + fn.toString() + ')(' + JSON.stringify(input) + ')' },
            }) });
            return response;
        };
        const visible = selector => expect.poll(() => evaluate(s => !!document.querySelector(s), selector),
            { timeout: 10000 }).toBe(true);
        await visible('[data-tg-start=reset]');
        await evaluate(async () => {
            await navigator.serviceWorker.ready;
            window.open = () => null;
            document.querySelector('[data-tg-start=reset]').click();
        });
        await visible('[data-tg-pending] a');
        const request = await evaluate(() => ({
            url: document.querySelector('[data-tg-pending] a').href,
            device: document.querySelector('[data-tg-device]').textContent,
        }));
        const challenge = new URL(request.url).searchParams.get('start').slice('seller_'.length);
        await approve(request, 'reset');
        await evaluate(() => window.dispatchEvent(new Event('focus')));
        await visible('[data-login=tg-reset] input[name=password]');
        const password = randomUUID();
        assert.equal(await evaluate(secret => {
            const form = document.querySelector('[data-login=tg-reset]');
            if (form.querySelectorAll('input').length !== 1) return false;
            const input = form.elements.password;
            const eye = form.querySelector('[data-reveal=password]');
            eye.click();
            if (input.type !== 'text') return false;
            eye.click();
            if (input.type !== 'password' || input.autocomplete !== 'new-password') return false;
            input.value = secret;
            input.dispatchEvent(new Event('input', { bubbles: true }));
            form.requestSubmit();
            return true;
        }, password), true);
        await visible('[data-tg-start=login]');
        const result = await evaluate(async ({ endpoint, challenge, password, username, invoice }) => {
            const post = (action, data) => fetch(endpoint + 'session=' + action, {
                method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data),
            });
            const replay = await post('tg-reset', { password, purpose: 'reset', challenge });
            const read = () => fetch(endpoint + 'invoiceId=' + invoice);
            const before = await read();
            const login = await post('login', { username, password });
            const order = await read();
            const found = (await order.json()).obj?.invoiceId === invoice;
            const logout = await post('end', {});
            return [replay.status >= 400 && replay.status < 500, before.status, login.status, found, logout.status, (await read()).status];
        }, { endpoint, challenge, password, invoice, username: credentials.username });
        assert.deepEqual(result, [true, 401, 200, true, 200, 401]);
        assert.equal((await device.request.get(endpoint + 'view=brand')).status(), 401);
        const login = (seller, password) => device.request.post(endpoint.replace('alpha', seller) + 'session=login', {
            headers: { Origin: origin }, data: { username: credentials.username, password },
        });
        assert.equal((await login('alpha', credentials.password)).status(), 401);
        assert.equal((await login('beta', password)).status(), 401);
        assert.equal((await login('beta', credentials.password)).status(), 200);
        assert.equal((await login('alpha', password)).status(), 200);
        assert.equal((await device.request.get(endpoint + 'invoiceId=' + invoice)).status(), 200);
        await cdp.send('Target.closeTarget', { targetId });
        console.log('Installed PWA Telegram reset, seller isolation, replay rejection, logout, session revocation and original invoice verified.');
    } finally {
        await cdp.send('PWA.uninstall', { manifestId });
        await cdp.detach();
    }
};
