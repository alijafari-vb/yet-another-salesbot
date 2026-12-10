import { renderStorefront, renderStorefrontReadState } from './storefront-view.js';

/** Owns one mount. The caller supplies the read and disposes the controller on unmount. */
export function createStorefrontReadController(root, read) {
    const doc = root.ownerDocument;
    const announcements = doc.createElement('span');
    announcements.className = 'sf-announcement';
    announcements.setAttribute('role', 'status');
    announcements.setAttribute('aria-atomic', 'true');
    const content = doc.createElement('div');
    content.className = 'sf-read-content';
    root.replaceChildren(announcements, content);

    let active = null;
    let disposed = false;
    const mounted = () => !disposed && root.isConnected && content.parentNode === root;
    const current = request => active === request && mounted();

    function announce(request) {
        if (!current(request)) return;
        announcements.lang = content.firstElementChild.lang;
        announcements.textContent = content.querySelector('h1').textContent;
    }

    async function open(expectedReference, { locale = 'en' } = {}) {
        if (!mounted()) return;
        const language = locale === 'fa' ? 'fa' : 'en';
        const previous = active;
        const request = new AbortController();
        active = request;
        previous?.abort();
        if (!current(request)) return;

        // The metadata parser also verifies the returned reference against the exact selection.
        if (typeof expectedReference !== 'string' || expectedReference.length < 1 || expectedReference.length > 128
            || /[^a-z0-9_-]/i.test(expectedReference)) {
            renderStorefront(content, { locale: language });
            announce(request);
            return;
        }

        renderStorefrontReadState(content, language);
        announce(request);
        if (!current(request)) return;
        let snapshot;
        try {
            snapshot = await read(expectedReference, { signal: request.signal });
        } catch {
            if (!current(request)) return;
            renderStorefrontReadState(content, language, () => {
                if (current(request)) void open(expectedReference, { locale: language });
            });
            announce(request);
            return;
        }
        if (!current(request)) return;

        renderStorefront(content, {
            expectedReference, locale: language, metadata: snapshot?.metadata, offers: snapshot?.offers,
        });
        announce(request);
    }

    function dispose() {
        disposed = true;
        const previous = active;
        active = null;
        previous?.abort();
        announcements.remove();
        content.remove();
    }

    return { open, dispose };
}
