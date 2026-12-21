const { expect } = require('playwright/test');

// Chromium launches installed apps in its default profile, separate from the web device.
module.exports = async function installed(browser, manifestId, run, standalone = false) {
    const cdp = await browser.newBrowserCDPSession();
    const install = { manifestId, installUrlOrBundleUrl: manifestId };
    await cdp.send('PWA.install', install);
    try {
        if (standalone) await cdp.send('PWA.changeAppUserSettings', { manifestId, displayMode: 'standalone' });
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
        await run(evaluate);
        await cdp.send('Target.closeTarget', { targetId });
    } finally {
        await cdp.send('PWA.uninstall', { manifestId });
        await cdp.detach();
    }
};
