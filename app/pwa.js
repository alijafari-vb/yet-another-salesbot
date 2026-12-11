(() => {
    'use strict';

    const scope = new URL('./', document.currentScript.src);
    const widget = document.querySelector('[data-pwa]');
    const button = widget?.querySelector('[data-pwa-install]');
    const offline = widget?.querySelector('[data-pwa-offline]');
    const telegram = window.Telegram?.WebApp;
    const insideTelegram = Boolean(telegram?.initData || (telegram?.platform && telegram.platform !== 'unknown'));
    let installEvent;
    let prompted = false;

    function update() {
        if (!widget) return;
        offline.hidden = navigator.onLine;
        button.hidden = !navigator.onLine || !installEvent;
        widget.hidden = offline.hidden && button.hidden;
    }

    window.addEventListener('online', update);
    window.addEventListener('offline', update);
    update();
    if (insideTelegram || !window.isSecureContext || !('serviceWorker' in navigator)) return;

    if (!document.querySelector('link[rel="manifest"]')) {
        const manifest = document.createElement('link');
        manifest.rel = 'manifest';
        manifest.href = new URL('manifest.webmanifest', scope).href;
        document.head.append(manifest);
    }
    navigator.serviceWorker.register(new URL('sw.js', scope), {scope: scope.href, updateViaCache: 'none'}).catch(() => {});

    if (!button || matchMedia('(display-mode: standalone)').matches) return;
    window.addEventListener('beforeinstallprompt', event => {
        event.preventDefault();
        if (prompted) return;
        installEvent = event;
        update();
    });
    window.addEventListener('appinstalled', () => {
        prompted = true;
        installEvent = null;
        update();
    });
    button.addEventListener('click', async () => {
        if (!installEvent || !navigator.onLine) return;
        const event = installEvent;
        prompted = true;
        installEvent = null;
        try {
            await event.prompt();
        } catch {
            // The browser may withdraw the prompt, for example after installation elsewhere.
        } finally {
            update();
        }
    });
})();
