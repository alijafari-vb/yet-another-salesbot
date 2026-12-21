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
        const command = async (method, params) => {
            // Keep the calling fixture line without logging expressions, cookies or arguments.
            const failure = new Error('PWA action failed');
            const id = ++next;
            const response = new Promise((resolve, reject) => {
                const receive = event => {
                    if (event.sessionId !== sessionId) return;
                    const message = JSON.parse(event.message);
                    if (message.id !== id) return;
                    clearTimeout(timeout);
                    cdp.off('Target.receivedMessageFromTarget', receive);
                    const details = message.result?.exceptionDetails;
                    if (message.error || details || message.result?.errorText) {
                        const reason = message.error?.message || details?.text || '';
                        const transient = /context was destroyed|cannot find context|execution context is not available/i.test(reason);
                        const type = details?.exception?.className;
                        const kind = transient ? 'context was destroyed' :
                            /^(TypeError|ReferenceError|SyntaxError|DOMException)$/.test(type) ? type : 'protocol or page error';
                        failure.message += ' (' + method + ' #' + id + ', ' + kind + ')';
                        return reject(failure);
                    }
                    resolve(message.result);
                };
                const timeout = setTimeout(() => {
                    cdp.off('Target.receivedMessageFromTarget', receive);
                    reject(new Error('Installed app recovery timed out at ' + method + ' #' + id));
                }, 20000);
                cdp.on('Target.receivedMessageFromTarget', receive);
            });
            await cdp.send('Target.sendMessageToTarget', { sessionId, message: JSON.stringify({
                id, method, params,
            }) });
            return response;
        };
        const evaluate = async (fn, input = {}) => (await command('Runtime.evaluate', {
            awaitPromise: true, returnByValue: true,
            expression: '(' + fn.toString() + ')(' + JSON.stringify(input) + ')',
        })).result?.value;
        const loaded = url => expect.poll(() => evaluate(expected =>
            location.href === expected && document.readyState === 'complete', url).catch(error => {
            if (/context was destroyed/i.test(error.message)) return false;
            throw error;
        }), {timeout:15000}).toBe(true);
        // A tab target can exist before its first document or during a context swap.
        await loaded(manifestId);
        await run(evaluate, async url => {
            if (new URL(url).origin !== new URL(manifestId).origin) throw new Error('Unexpected app origin');
            await command('Page.navigate', {url});
            await loaded(url);
        });
        await cdp.send('Target.closeTarget', { targetId });
    } finally {
        await cdp.send('PWA.uninstall', { manifestId });
        await cdp.detach();
    }
};
