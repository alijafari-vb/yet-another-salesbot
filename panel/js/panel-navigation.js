(function () {
    'use strict';

    function revealSetting() {
        if (!location.hash.startsWith('#setting-')) return;
        const row = document.getElementById(location.hash.slice(1));
        if (!row) return;
        for (let parent = row.parentElement; parent; parent = parent.parentElement) {
            if (parent.tagName === 'DETAILS') parent.open = true;
        }
        row.tabIndex = -1;
        row.focus({preventScroll: true});
        row.scrollIntoView({block: 'center'});
    }
    window.addEventListener('hashchange', revealSetting);
    window.addEventListener('load', revealSetting);

    const drawer = document.getElementById('panel-sidebar');
    const toggle = document.getElementById('panel-menu-toggle');
    if (!drawer || !toggle) return;

    const mobile = window.matchMedia('(max-width: 992px)');
    const close = drawer.querySelector('[data-close-menu]');
    let background = [];

    function setMenu(open, restoreFocus = false) {
        const modal = mobile.matches && open;
        document.body.classList.toggle('sidebar-open', modal);
        document.body.classList.toggle('sidebar-collapsed', !mobile.matches && !open);
        toggle.setAttribute('aria-expanded', String(open));
        drawer.inert = !open;
        for (const element of background) element.inert = false;
        background = [];
        if (open) {
            const current = drawer.querySelector('details[open] [aria-current]');
            if (current) current.scrollIntoView({block: 'nearest'});
        }
        if (modal) {
            drawer.setAttribute('role', 'dialog');
            drawer.setAttribute('aria-modal', 'true');
            drawer.setAttribute('aria-label', 'منوی مدیریت');
            close.focus({preventScroll: true});
            background = Array.from(document.querySelectorAll('.app-header, #main-content')).filter(el => !el.inert);
            for (const element of background) element.inert = true;
        } else {
            drawer.removeAttribute('role');
            drawer.removeAttribute('aria-modal');
            drawer.removeAttribute('aria-label');
            if (restoreFocus) toggle.focus();
        }
    }

    toggle.addEventListener('click', () => setMenu(toggle.getAttribute('aria-expanded') !== 'true'));
    close.addEventListener('click', () => setMenu(false, true));
    document.querySelector('.sidebar-overlay').addEventListener('click', () => setMenu(false, true));
    drawer.addEventListener('click', event => {
        if (mobile.matches && event.target instanceof Element && event.target.closest('a[href]')) setMenu(false);
    });
    drawer.addEventListener('keydown', event => {
        if (!mobile.matches) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            setMenu(false, true);
        } else if (event.key === 'Tab') {
            const controls = Array.from(drawer.querySelectorAll('button, summary, a[href]')).filter(el =>
                el.checkVisibility ? el.checkVisibility() : el.offsetHeight > 0 && !(el.matches('summary') ? el.parentElement.parentElement : el).closest('details:not([open])')
            );
            const first = controls[0];
            const last = controls[controls.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        }
    });
    mobile.addEventListener('change', () => setMenu(!mobile.matches, drawer.contains(document.activeElement)));
    setMenu(!mobile.matches);

    const switcher = document.querySelector('.panel-section-switch');
    if (switcher) {
        const narrow = window.matchMedia('(max-width: 760px)');
        const layout = () => { switcher.open = !narrow.matches; };
        narrow.addEventListener('change', layout);
        layout();
    }

    const favorites = drawer.querySelector('[data-panel-favorites]');
    const directoryLinks = new Map(Array.from(drawer.querySelectorAll('.panel-nav-children a'), link => [link.getAttribute('href'), link]));
    const favoriteButtons = document.querySelectorAll('[data-favorite]');
    const storageKey = 'faoxima.menu:' + location.pathname.slice(0, location.pathname.lastIndexOf('/') + 1) + favorites.dataset.panelFavorites;
    let saved = new Set();

    function loadFavorites() {
        try {
            const values = JSON.parse(localStorage.getItem(storageKey) || '[]');
            saved = new Set(Array.isArray(values) ? values.filter(url => directoryLinks.has(url)) : []);
        } catch { /* Browser storage is optional. */ }
    }
    function renderFavorites() {
        const list = favorites.querySelector('ul');
        list.replaceChildren();
        for (const url of saved) {
            const item = document.createElement('li');
            const link = document.createElement('a');
            link.href = url;
            link.textContent = directoryLinks.get(url).textContent;
            item.append(link);
            list.append(item);
        }
        favorites.hidden = !saved.size;
        for (const button of favoriteButtons) {
            button.hidden = false;
            const active = saved.has(button.dataset.favorite);
            button.setAttribute('aria-pressed', String(active));
            button.title = active ? 'حذف از دسترسی سریع' : 'افزودن به دسترسی سریع';
        }
    }
    for (const button of favoriteButtons) {
        button.addEventListener('click', () => {
            loadFavorites();
            const url = button.dataset.favorite;
            if (!directoryLinks.has(url)) return;
            if (saved.has(url)) saved.delete(url);
            else saved.add(url);
            try { localStorage.setItem(storageKey, JSON.stringify([...saved])); } catch {}
            renderFavorites();
        });
    }
    function syncFavorites() { loadFavorites(); renderFavorites(); }
    syncFavorites();
    window.addEventListener('storage', event => { if (!event.key || event.key === storageKey) syncFavorites(); });
    window.addEventListener('pageshow', syncFavorites);

    const filter = document.querySelector('[data-tool-filter]');
    if (!filter) return;
    const directory = filter.closest('.panel-directory');
    const cards = Array.from(directory.querySelectorAll('[data-tool-group]'));
    const status = directory.querySelector('[data-tool-status]');
    const normalize = value => value.toLowerCase().replace(/ي/g, 'ی').replace(/ك/g, 'ک').replace(/[\u200c\u064b-\u0654]/g, '').trim();
    const groups = cards.map(card => ({
        card,
        rows: Array.from(card.querySelectorAll('[data-tool-text]'), row => ({
            row, text: normalize(card.dataset.toolGroup + ' ' + row.dataset.toolText)
        }))
    }));
    function applyFilter() {
        const tokens = normalize(filter.value).split(/\s+/).filter(Boolean);
        let count = 0;
        for (const {card, rows} of groups) {
            let matches = 0;
            rows.forEach(({row, text}, index) => {
                const match = tokens.every(token => text.includes(token));
                row.hidden = tokens.length ? !match : index >= 3;
                if (match) matches++;
            });
            count += matches;
            card.hidden = !matches;
        }
        status.textContent = tokens.length ? (count ? count.toLocaleString('fa-IR') + ' ابزار پیدا شد' : 'ابزاری با این عبارت پیدا نشد.') : '';
    }
    filter.closest('label').hidden = false;
    filter.addEventListener('input', applyFilter);
    window.addEventListener('pageshow', applyFilter);
    applyFilter();
})();
