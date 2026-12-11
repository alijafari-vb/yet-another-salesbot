(function () {
    'use strict';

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
            const controls = Array.from(drawer.querySelectorAll('button, summary, a[href]')).filter(el => {
                if (el.disabled || (el.hasAttribute('tabindex') && el.tabIndex < 0)
                    || el.closest('[hidden], [inert]') || !el.getClientRects().length) return false;
                for (let ancestor = el.parentElement; ancestor !== drawer; ancestor = ancestor.parentElement) {
                    if (ancestor.matches('details:not([open])') && el !== ancestor.querySelector(':scope > summary')) return false;
                }
                return true;
            });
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
    const directoryLinks = new Map(Array.from(drawer.querySelectorAll('.panel-nav-children .sidebar-menu a'), link => [link.getAttribute('href'), link]));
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

    const variants = {
        ي: 'ی', ى: 'ی', ك: 'ک', آ: 'ا', أ: 'ا', إ: 'ا', ٱ: 'ا', ة: 'ه', ۀ: 'ه',
    };
    const panelPath = location.pathname.slice(0, location.pathname.lastIndexOf('/') + 1);
    let tools = null;
    try {
        const index = JSON.parse(document.getElementById('panelToolIndex')?.textContent || 'null');
        if (Array.isArray(index)) {
            tools = index.map(item => ({
                ...item,
                name: normalize(item.title),
                aliases: item.aliases.map(normalize),
                text: normalize([item.group, item.section, item.title, item.description, item.url, ...item.aliases].join(' ')),
            }));
        }
    } catch { /* Leave the server-rendered directory usable. */ }

    let settings = [];
    try {
        const index = JSON.parse(document.getElementById('panelSettingsFieldIndex')?.textContent || '[]');
        if (Array.isArray(index)) {
            settings = index.filter(item => typeof item?.title === 'string' && typeof item.section === 'string'
                && typeof item.url === 'string'
                && /^(?:settings|finance)\.php\?section=[a-z]+#settings-(?:field|section)-[a-z][a-z0-9-]*$/.test(item.url))
                .map(item => ({
                    ...item,
                    name: normalize(item.title),
                    context: normalize(item.section),
                    aliases: Array.isArray(item.aliases) ? item.aliases.filter(alias => typeof alias === 'string').map(normalize) : [],
                }));
        }
    } catch { /* The tool index and native editors remain available. */ }

    // Keep query normalization and rank weights in sync with PanelNavigation.
    function normalize(value) {
        return value.replace(/[A-Z]/g, char => char.toLowerCase())
            .replace(/[يىكآأإٱةۀ]/g, char => variants[char])
            .replace(/[۰-۹٠-٩]/g, char => String('۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩'.indexOf(char) % 10))
            .replace(/[\u0640\u064b-\u065f\u0670\u200b-\u200f]/g, '')
            .replace(/[^\p{L}\p{N}]+/gu, ' ').trim();
    }

    function rankedTools(query) {
        if (!query || !tools) return [];
        const tokens = [...new Set(query.split(' '))];
        return tools.map((item, position) => {
            if (!tokens.every(token => item.text.includes(token))) return null;
            let rank = 0;
            if (item.name === query) rank = 4;
            else if (item.aliases.includes(query)) rank = 3;
            else if (item.name.startsWith(query)) rank = 2;
            else if (item.name.includes(query)) rank = 1;
            const score = tokens.reduce((sum, token) => sum + (item.name.includes(token) ? 3 : 1), 0);
            return {item, rank, score, position};
        }).filter(Boolean).sort((a, b) => b.rank - a.rank || b.score - a.score || a.position - b.position)
            .map(match => match.item);
    }

    function rankedSettings(query) {
        if (!query) return [];
        const words = [...new Set(query.split(' '))];
        const compact = query.replaceAll(' ', '');
        return settings.map(item => {
            if (item.name === query) return {item, rank: 5};
            if (item.aliases.includes(query)) return {item, rank: 4};
            if (item.name.startsWith(query)) return {item, rank: 3};
            const labels = [item.name, ...item.aliases];
            if (labels.some(label => words.every(word => label.includes(word)) || label.replaceAll(' ', '').includes(compact))) {
                return {item, rank: 2};
            }
            const matchesLabel = word => labels.some(label => label.includes(word));
            if (words.some(matchesLabel) && words.every(word => matchesLabel(word) || item.context.includes(word))) {
                return {item, rank: 1};
            }
            return null;
        }).filter(Boolean).sort((a, b) => b.rank - a.rank);
    }

    function focusSettingsDestination() {
        const main = document.querySelector('#main-content .aw-editor');
        if (!main) return;
        const status = main.querySelector('[data-settings-destination-status]');
        if (status) {
            status.hidden = true;
            status.textContent = '';
        }
        if (!location.hash || !settings.some(item => new URL(item.url, location.href).href === location.href)) return;
        const fragment = document.getElementById(location.hash.slice(1));
        const rendered = fragment?.hasAttribute('data-settings-anchor') && main.contains(fragment);
        const target = rendered ? fragment : main.querySelector('h2[data-settings-anchor]');
        if (!target) return;
        if (!rendered && status) {
            status.hidden = false;
            status.textContent = 'این گزینه در تنظیمات فعلی در دسترس نیست.';
        }
        for (let details = target.closest('details'); details && main.contains(details); details = details.parentElement.closest('details')) {
            details.open = true;
        }
        const control = target.querySelector('input:not([type="hidden"]):not([type="password"]):enabled, select:enabled') || target;
        control.focus({preventScroll: true});
        control.scrollIntoView({block: 'center', inline: 'nearest'});
    }

    const number = new Intl.NumberFormat('fa-IR');
    const toolCount = count => count ? number.format(count) + ' ابزار پیدا شد.' : 'ابزاری با این عبارت پیدا نشد.';

    function mountHeaderSearch() {
        const wrap = document.getElementById('hdrSearch');
        if (!wrap) return;
        const input = document.getElementById('hdrSearchInput');
        const clear = document.getElementById('hdrSearchClear');
        const popup = document.getElementById('hdrSearchPopup');
        const help = document.getElementById('hdrSearchHelp');
        const localHelp = help.textContent;
        const localPlaceholder = input.placeholder;
        const status = document.getElementById('hdrSearchStatus');
        const quick = document.getElementById('hdrSearchQuick');
        const results = document.getElementById('hdrSearchResults');
        const mobileButton = document.getElementById('hdrSearchMob');
        const small = matchMedia('(max-width: 600px)');
        const drafts = {tools: '', all: ''};
        let scope = 'tools';
        let timer = null;
        let pending = null;

        function panelLink(url) {
            if (typeof url !== 'string' || !url.trim()) return null;
            try {
                const dest = new URL(url, location.href);
                if (dest.origin === location.origin && !dest.username && !dest.password && dest.pathname.startsWith(panelPath)
                    && /^[a-z][a-z0-9_]*\.php$/i.test(dest.pathname.slice(panelPath.length))) return url;
            } catch { /* Ignore malformed results. */ }
            return null;
        }

        function render(groups) {
            const output = document.createDocumentFragment();
            let count = 0;
            for (const group of groups) {
                if (!Array.isArray(group.items)) continue;
                const section = document.createElement('section');
                const label = document.createElement('h2');
                label.className = 'hdr-search__group-label';
                label.textContent = group.label;
                section.append(label);
                for (const item of group.items) {
                    const href = panelLink(item.url);
                    if (!href) continue;
                    const link = document.createElement('a');
                    link.className = 'hdr-search__res';
                    link.href = href;
                    if (group.settings) {
                        link.classList.add('hdr-search__res--setting');
                        if (item.exact) link.dataset.settingsExact = '';
                    }
                    const title = document.createElement('strong');
                    title.textContent = item.title;
                    link.append(title);
                    if (item.sub) {
                        const context = document.createElement('small');
                        context.textContent = item.sub;
                        link.append(context);
                    }
                    if (item.description) {
                        const description = document.createElement('span');
                        description.textContent = item.description;
                        link.append(description);
                    }
                    section.append(link);
                    count++;
                }
                if (section.childElementCount > 1) output.append(section);
            }
            results.replaceChildren(output);
            return count;
        }

        async function searchAll(query) {
            timer = null;
            const request = new AbortController();
            pending = request;
            try {
                const response = await fetch('index.php?ajax=search', {
                    method: 'POST', credentials: 'same-origin', signal: request.signal,
                    body: new URLSearchParams({q: query, _csrf: input.dataset.searchCsrf}),
                    headers: {'Accept': 'application/json'},
                });
                if (!response.ok) throw new Error('Search request failed');
                const data = await response.json();
                if (pending !== request) return;
                if (!data?.ok) {
                    status.textContent = 'جست‌وجوی سراسری در دسترس نیست.';
                    return;
                }
                const count = render(Array.isArray(data.groups) ? data.groups : []);
                status.textContent = count ? number.format(count) + ' نتیجه پیدا شد.' : 'نتیجه‌ای پیدا نشد.';
            } catch {
                if (pending === request) status.textContent = 'جست‌وجو انجام نشد. برای تلاش دوباره Enter را بزنید.';
            } finally {
                if (pending === request) {
                    pending = null;
                    results.setAttribute('aria-busy', 'false');
                }
            }
        }

        function update(immediately = false) {
            clearTimeout(timer);
            timer = null;
            pending?.abort();
            pending = null;
            results.replaceChildren();
            results.setAttribute('aria-busy', 'false');
            drafts[scope] = input.value;
            clear.hidden = input.value === '';
            const query = input.value.trim();
            const active = query.length >= 2 || /^[0-9۰-۹٠-٩]$/.test(query);
            quick.hidden = active;
            status.textContent = '';
            if (!active) return;
            if (scope === 'tools') {
                const normalized = normalize(query);
                const matches = rankedTools(normalized);
                const fields = rankedSettings(normalized);
                render([
                    {label: 'ابزارها و تنظیمات', items: matches.slice(0, 6).map(item => ({...item, sub: item.group + ' · ' + item.section}))},
                    {label: 'فیلدها و بخش‌های تنظیمات', settings: true, items: fields.slice(0, 6)
                        .map(({item, rank}) => ({...item, sub: item.section, exact: rank >= 4}))},
                ]);
                const toolStatus = !tools ? 'فهرست ابزارها در دسترس نیست.'
                    : matches.length > 6 ? '۶ مورد از ' + number.format(matches.length) + ' ابزار منطبق' : toolCount(matches.length);
                const fieldStatus = fields.length > 6 ? '۶ مورد از ' + number.format(fields.length) + ' مقصد تنظیمات'
                    : fields.length ? number.format(fields.length) + ' مقصد تنظیمات پیدا شد.' : '';
                status.textContent = tools && !matches.length && fields.length ? fieldStatus : [toolStatus, fieldStatus].filter(Boolean).join(' · ');
                return;
            }
            results.setAttribute('aria-busy', 'true');
            status.textContent = 'در حال جست‌وجو…';
            if (immediately) searchAll(query);
            else timer = setTimeout(() => searchAll(query), 250);
        }

        function open() {
            popup.hidden = false;
            wrap.classList.add('is-open');
        }
        function closeSearch() {
            popup.hidden = true;
            wrap.classList.remove('is-open', 'is-mobile-open');
            mobileButton.setAttribute('aria-expanded', 'false');
        }
        mobileButton.addEventListener('click', () => {
            if (wrap.classList.contains('is-mobile-open')) {
                closeSearch();
                return;
            }
            wrap.classList.add('is-mobile-open');
            mobileButton.setAttribute('aria-expanded', 'true');
            open();
            input.focus({preventScroll: true});
        });
        small.addEventListener('change', () => {
            const hadFocus = wrap.contains(document.activeElement);
            closeSearch();
            if (small.matches && hadFocus) mobileButton.focus();
        });
        input.addEventListener('focus', open);
        input.addEventListener('click', open);
        input.addEventListener('input', event => { if (!event.isComposing) { open(); update(); } });
        clear.addEventListener('click', () => {
            input.value = '';
            input.focus();
            update();
        });
        wrap.addEventListener('change', event => {
            if (event.target.name !== 'panel-search-scope') return;
            scope = event.target.value;
            input.value = drafts[scope];
            input.placeholder = scope === 'tools' ? localPlaceholder : 'عبارت جست‌وجوی سراسری…';
            help.textContent = scope === 'tools' ? localHelp : 'عبارت جست‌وجو برای یافتن نتایج مجاز به سرور فرستاده می‌شود.';
            update();
        });
        results.addEventListener('click', event => {
            if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            const link = event.target.closest('.hdr-search__res--setting');
            if (link?.href === location.href) requestAnimationFrame(focusSettingsDestination);
        });
        wrap.addEventListener('focusout', event => {
            if (!wrap.contains(event.relatedTarget) && event.relatedTarget !== mobileButton) closeSearch();
        });
        document.addEventListener('pointerdown', event => {
            if (!wrap.contains(event.target) && !mobileButton.contains(event.target)) closeSearch();
        });
        wrap.addEventListener('keydown', event => {
            if (event.isComposing) return;
            if (event.key === 'Escape' && !popup.hidden) {
                event.preventDefault();
                (small.matches ? mobileButton : input).focus({preventScroll: true});
                closeSearch();
                return;
            }
            const links = Array.from((quick.hidden ? results : quick).querySelectorAll('a[href]'));
            const index = links.indexOf(event.target);
            if (event.target === input && event.key === 'Enter' && !quick.hidden) return;
            if (event.target === input && event.key === 'Enter') {
                event.preventDefault();
                open();
                const exact = scope === 'tools' ? links.filter(link => link.hasAttribute('data-settings-exact')) : [];
                if (exact.length === 1) exact[0].click();
                else if (links.length) links[0].click();
                else if (scope === 'all' && !pending) update(true);
            } else if (['ArrowDown', 'ArrowUp'].includes(event.key) && links.length && (event.target === input || index >= 0)) {
                event.preventDefault();
                open();
                const next = event.key === 'ArrowDown' ? index + 1 : (index < 0 ? links.length - 1 : index - 1);
                (links[next] || input).focus();
            }
        });
    }

    if (location.hash) {
        const focusAfterNavigation = () => requestAnimationFrame(focusSettingsDestination);
        if (document.readyState === 'complete') focusAfterNavigation();
        else window.addEventListener('load', focusAfterNavigation, {once: true});
    }
    window.addEventListener('hashchange', focusSettingsDestination);

    function mountDirectorySearch() {
        const filter = document.querySelector('[data-tool-filter]');
        if (!filter || !tools) return;
        const directory = filter.closest('.panel-directory');
        const search = filter.closest('[data-tool-search]');
        const status = search.querySelector('[data-tool-status]');
        const reset = search.querySelector('[data-tool-reset]');
        const overview = Boolean(directory.querySelector('[data-tool-overview]'));
        const groups = Array.from(directory.querySelectorAll('[data-tool-group]'), card => ({
            card, rows: Array.from(card.querySelectorAll('[data-tool-url]')),
        }));
        function applyFilter() {
            const query = normalize(filter.value);
            const ranks = new Map(rankedTools(query).map((item, position) => [item.url, position]));
            directory.classList.toggle('is-filtered', Boolean(query));
            const focused = document.activeElement;
            let count = 0;
            for (const {card, rows} of groups) {
                let matches = 0;
                const order = query ? [...rows].sort((a, b) => (ranks.get(a.dataset.toolUrl) ?? Infinity) - (ranks.get(b.dataset.toolUrl) ?? Infinity)) : rows;
                const list = card.querySelector('ul');
                order.forEach((row, position) => {
                    row.hidden = query ? !ranks.has(row.dataset.toolUrl) : overview && position >= 3;
                    if (!row.hidden) matches++;
                    if (list.children[position] !== row) list.insertBefore(row, list.children[position]);
                });
                count += matches;
                card.hidden = query !== '' && !matches;
            }
            if (directory.contains(focused) && focused !== filter) {
                (focused.closest('[hidden]') ? filter : focused).focus({preventScroll: true});
            }
            reset.hidden = filter.value === '';
            status.textContent = query ? toolCount(count) : '';
        }
        function clearFilter() {
            filter.value = '';
            filter.focus();
            applyFilter();
        }
        search.hidden = false;
        filter.addEventListener('input', event => { if (!event.isComposing) applyFilter(); });
        filter.addEventListener('keydown', event => {
            if (event.key === 'Escape' && !event.isComposing && filter.value) {
                event.preventDefault();
                clearFilter();
            }
        });
        reset.addEventListener('click', clearFilter);
        window.addEventListener('pageshow', applyFilter);
        applyFilter();
    }

    mountHeaderSearch();
    mountDirectorySearch();
})();
