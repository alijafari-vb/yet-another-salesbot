const assert = require('node:assert/strict');
const { expect } = require('playwright/test');
const { randomUUID } = require('node:crypto');

// Chromium launches installed apps in its default profile, separate from the web device.
module.exports = async function recoverInstalled({ browser, origin, credentials, invoice, device }) {
    const manifestId = origin + '/app/storefront.php?channel=alpha';
    const endpoint = origin + '/api/storefront.php?channel=alpha&';
    const codes = await device.request.post(endpoint + 'session=codes', {
        headers: { Origin: origin }, data: { password: credentials.password },
    });
    assert.equal(codes.status(), 200);
    const code = (await codes.json()).obj.codes[0];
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
        // Only return status codes and a boolean. Recovery material never enters test output.
        const exercise = async ({ endpoint, code, username, password, invoice }) => {
            await navigator.serviceWorker.ready;
            const post = (action, data) => fetch(endpoint + 'session=' + action, {
                method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data),
            });
            const reset = { username, password, code };
            const recovery = await post('recover', reset);
            const replay = await post('recover', reset);
            const login = await post('login', { username, password });
            const order = await fetch(endpoint + 'invoiceId=' + invoice);
            const found = (await order.json()).obj?.invoiceId === invoice;
            const logout = await post('end', {});
            const denied = await fetch(endpoint + 'invoiceId=' + invoice);
            return [recovery.status, replay.status, login.status, found, logout.status, denied.status];
        };
        const password = randomUUID();
        const args = { endpoint, code, username: credentials.username, password, invoice };
        const response = new Promise((resolve, reject) => {
            const timeout = setTimeout(() => reject(new Error('Installed app recovery timed out')), 20000);
            cdp.on('Target.receivedMessageFromTarget', event => {
                if (event.sessionId !== sessionId) return;
                const message = JSON.parse(event.message);
                if (message.id !== 1) return;
                clearTimeout(timeout);
                resolve(message.result?.result?.value);
            });
        });
        await cdp.send('Target.sendMessageToTarget', { sessionId, message: JSON.stringify({
            id: 1, method: 'Runtime.evaluate', params: { awaitPromise: true, returnByValue: true,
                expression: '(' + exercise.toString() + ')(' + JSON.stringify(args) + ')' },
        }) });
        assert.deepEqual(await response, [200, 401, 200, true, 200, 401]);
        assert.equal((await device.request.get(endpoint + 'view=brand')).status(), 401);
        const login = await device.request.post(endpoint + 'session=login', {
            headers: { Origin: origin }, data: { username: credentials.username, password },
        });
        assert.equal(login.status(), 200);
        assert.equal((await device.request.get(endpoint + 'invoiceId=' + invoice)).status(), 200);
        await cdp.send('Target.closeTarget', { targetId });
        console.log('Installed PWA recovery, code replay rejection, logout, second web session revocation and original invoice verified.');
    } finally {
        await cdp.send('PWA.uninstall', { manifestId });
        await cdp.detach();
    }
};
