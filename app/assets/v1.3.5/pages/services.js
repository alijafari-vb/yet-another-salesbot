import { call } from '../api.js?v=0.0.53';
import { escapeHtml, skeletonList, fmtNumber, fmtBytes, serviceStatusBadge } from '../utils.js?v=0.0.53';
import { icon } from '../icons.js?v=0.0.52';
import { mountSubscriptionListContext } from '../subscription-list-context.js?v=1';

export async function services(view) {
    let page = 1;
    const limit = 10;
    let query = '';
    let totalPages = 1;
    let sort = 'recent';
    let direction = 'desc';
    let searchAll = false;
    let statusFilter = 'all';
    let result = { kind: 'loading' };
    let searchTimer = null;
    let requestSeq = 0;
    let disposed = false;

    view.innerHTML = `
        <article class="services-page">
            <div class="services-content">
                <header class="services-heading journey-heading">
                    <h1 class="journey-title">اشتراک‌های من</h1>
                    <a href="#/buy" class="services-add">${icon('plus')}<span>اشتراک جدید</span></a>
                </header>

                <div class="services-controls journey-panel" role="search" aria-label="جستجو و فیلتر اشتراک‌ها">
                    <div class="search-field services-search">
                        ${icon('search', 'class="ico search-field-ico"')}
                        <input id="services-search" type="search" aria-label="جستجوی اشتراک" placeholder="جستجو در اشتراک‌ها" maxlength="2048" dir="auto" spellcheck="false" inputmode="search" autocomplete="off" />
                        <button type="button" class="search-field-clear hidden" id="services-search-clear" aria-label="پاک کردن جستجو">
                            ${icon('close', 'class="ico"')}
                        </button>
                    </div>

                    <div class="subscription-tools">
                        <details><summary>روش‌های جستجو</summary><p>نام اشتراک، شناسهٔ عددی یا لینک کامل را وارد کنید.</p></details>
                        <label id="subscriptions-scope" hidden><input type="checkbox" id="subscriptions-all" /> جستجو در همهٔ اشتراک‌ها</label>
                        <p id="subscriptions-cached" class="muted" hidden>وضعیت، حجم و زمان بر اساس آخرین استعلام ثبت‌شده نمایش داده می‌شوند.</p>
                        <div id="subscriptions-sort" class="subscription-sort">
                            <label for="subscriptions-sort-field">مرتب‌سازی</label>
                            <select id="subscriptions-sort-field">
                                <option value="recent">جدیدترین</option><option value="username">نام</option>
                                <option value="panel_user_id">شناسه</option><option value="remaining_bytes">حجم مانده</option>
                                <option value="days_remaining">روز مانده</option><option value="expires_at">انقضا</option>
                            </select>
                            <button type="button" class="btn btn-ghost" id="subscriptions-direction" aria-label="مرتب‌سازی صعودی" aria-pressed="false" disabled>↓</button>
                        </div>
                    </div>
                    <div class="services-filter-bar" id="services-filter-bar">
                        <span class="services-filter-label">وضعیت</span>
                        <div class="services-filters" role="group" aria-label="فیلتر وضعیت اشتراک‌ها">
                            <button type="button" data-service-filter="all" aria-pressed="true">همه</button>
                            <button type="button" data-service-filter="active" aria-pressed="false">فعال</button>
                            <button type="button" data-service-filter="attention" aria-pressed="false">نیاز به بررسی</button>
                            <button type="button" data-service-filter="on_hold" aria-pressed="false">در انتظار اتصال</button>
                            <button type="button" data-service-filter="expired" aria-pressed="false">منقضی</button>
                            <button type="button" data-service-filter="limited" aria-pressed="false">حجم تمام</button>
                            <button type="button" data-service-filter="disabled" aria-pressed="false">غیرفعال</button>
                        </div>
                    </div>
                </div>
                <div id="services-list-context" class="services-list-context" hidden>
                    <ul aria-label="فیلترهای فعال اشتراک‌ها"></ul>
                    <button type="button" class="btn btn-ghost">بازنشانی فیلترها</button>
                </div>
                <div class="services-results-head" role="status" aria-atomic="true">
                    <span id="services-results-label" dir="rtl" tabindex="-1">در حال دریافت اشتراک‌ها…</span>
                    <span id="services-count" dir="rtl" hidden></span>
                </div>
                <div id="services-list" class="services-list" aria-busy="true">
                </div>

                <nav class="pager services-pager hidden" id="services-pager" aria-label="صفحه‌بندی اشتراک‌ها">
                    <button class="btn btn-ghost" id="services-prev">${icon('chevronRight', 'class="ico ico-leading"')}قبلی</button>
                    <span class="pager-info" id="services-pager-info"></span>
                    <button class="btn btn-ghost" id="services-next">بعدی${icon('chevronLeft', 'class="ico ico-trailing"')}</button>
                </nav>
            </div>
        </article>
    `;

    const $list = view.querySelector('#services-list');
    const $pager = view.querySelector('#services-pager');
    const $info = view.querySelector('#services-pager-info');
    const $prev = view.querySelector('#services-prev');
    const $next = view.querySelector('#services-next');
    const $search = view.querySelector('#services-search');
    const $searchClear = view.querySelector('#services-search-clear');
    const $filterBar = view.querySelector('#services-filter-bar');
    const $filters = [...view.querySelectorAll('[data-service-filter]')];

    const $cached = view.querySelector('#subscriptions-cached');
    const $scope = view.querySelector('#subscriptions-scope');
    const $all = view.querySelector('#subscriptions-all');
    const $sort = view.querySelector('#subscriptions-sort');
    const $sortField = view.querySelector('#subscriptions-sort-field');
    const $direction = view.querySelector('#subscriptions-direction');
    const context = mountSubscriptionListContext(view, resetList);

    function cancelPendingSearch() {
        clearTimeout(searchTimer);
        searchTimer = null;
    }

    function readSearch() {
        return $search.value.trim();
    }

    function hasFilters() {
        return searchAll || query !== '' || statusFilter !== 'all' || sort !== 'recent' || page !== 1;
    }

    function syncFilters() {
        $filters.forEach(btn => btn.setAttribute('aria-pressed', String(btn.dataset.serviceFilter === statusFilter)));
    }

    function syncScope() {
        $all.checked = searchAll;
        $sort.hidden = searchAll;
        $filterBar.hidden = searchAll;
    }

    function submitSearch() {
        cancelPendingSearch();
        query = readSearch();
        page = 1;
        load();
    }

    function resetList() {
        const reload = hasFilters();
        cancelPendingSearch();
        $search.value = '';
        query = '';
        searchAll = false;
        statusFilter = 'all';
        sort = $sortField.value = 'recent';
        direction = 'desc';
        page = 1;
        syncScope();
        syncFilters();
        updateDirection();
        $search.focus();
        if (reload) load();
        else render();
    }

    $all.addEventListener('change', () => {
        searchAll = $all.checked;
        statusFilter = 'all';
        syncScope();
        syncFilters();
        submitSearch();
    });
    function updateDirection() {
        const ascending = direction === 'asc';
        $direction.textContent = ascending ? '↑' : '↓';
        $direction.setAttribute('title', ascending ? 'ترتیب صعودی' : 'ترتیب نزولی');
        $direction.setAttribute('aria-pressed', String(ascending));
        $direction.disabled = sort === 'recent';
    }
    $sortField.addEventListener('change', () => {
        sort = $sortField.value;
        direction = sort === 'username' ? 'asc' : 'desc';
        updateDirection();
        submitSearch();
    });
    $direction.addEventListener('click', () => {
        direction = direction === 'asc' ? 'desc' : 'asc';
        updateDirection();
        submitSearch();
    });

    function renderItems(items) {
        if (!items.length) {
            const filtered = statusFilter !== 'all' || Boolean(query);
            $list.innerHTML = `<div class="services-empty">
                <span class="services-empty-icon">${icon(filtered ? 'search' : 'box')}</span>
                <h2>${query ? 'نتیجه‌ای پیدا نشد' : filtered ? 'اشتراکی با این وضعیت پیدا نشد' : 'اولین اشتراک را بسازید'}</h2>
                <p>${filtered ? 'عبارت جستجو یا فیلترها را تغییر دهید.' : 'اشتراک‌های آماده در این فهرست نمایش داده می‌شوند.'}</p>
                ${filtered ? '' : `<div class="journey-links"><a href="#/buy" class="btn btn-primary">${icon('plus')} خرید اشتراک</a>
                    <a href="#/account?payments=1" class="btn btn-ghost">پیگیری پرداخت‌ها</a></div>`}
            </div>`;
        } else {
            $list.innerHTML = items.map(renderItem).join('');
        }
    }

    function setFilter(value) {
        if (statusFilter === value) return;
        statusFilter = value;
        syncFilters();
        submitSearch();
    }
    $filters.forEach(btn => btn.addEventListener('click', () => {
        if (btn.getAttribute('aria-disabled') !== 'true') setFilter(btn.dataset.serviceFilter);
    }));

    function render() {
        const pending = searchTimer !== null;
        const kind = pending ? 'pending' : result.kind;
        const busy = kind === 'loading' || pending;
        context.filters({
            active: hasFilters() || pending,
            searching: Boolean(query),
            pending,
            searchAll,
            status: !searchAll && statusFilter !== 'all'
                ? $filters.find(btn => btn.dataset.serviceFilter === statusFilter).textContent : '',
            sort: !searchAll && sort !== 'recent' ? $sortField.selectedOptions[0].textContent : '',
            ascending: direction === 'asc',
            page,
        });
        $searchClear.classList.toggle('hidden', readSearch() === '');
        $list.setAttribute('aria-busy', String(busy));
        $filters.forEach(btn => btn.setAttribute('aria-disabled', String(searchAll || kind === 'loading')));
        $pager.classList.add('hidden');
        $info.textContent = '';
        $cached.hidden = true;

        if (kind === 'ready') {
            context.results(result.items.length, result.total, Boolean(query) || statusFilter !== 'all');
            renderItems(result.items);
            $cached.hidden = searchAll || !result.cached || !result.items.length;
            if (totalPages > 1) {
                $pager.classList.remove('hidden');
                $info.textContent = `صفحهٔ ${fmtNumber(page)} از ${fmtNumber(totalPages)}`;
                $prev.disabled = page <= 1;
                $next.disabled = page >= totalPages;
            }
        } else if (kind === 'needs-search') {
            context.feedback('جستجوی همهٔ اشتراک‌ها');
            $list.innerHTML = '<p class="muted">عبارت جستجو را وارد کنید.</p>';
        } else if (kind === 'error') {
            context.feedback('دریافت اشتراک‌ها انجام نشد');
            $list.innerHTML = `
                <div class="empty">
                    ${icon('alert', 'class="ico ico-xxl ico-warn"')}
                    <h3>خطا در دریافت لیست</h3>
                    <p class="muted">وضعیت فعلی اشتراک‌ها در دسترس نیست.</p>
                    ${hasFilters() ? '<p class="muted">می‌توانید فیلترها را بازنشانی کنید.</p>' : ''}
                    <div class="journey-links">
                        <button type="button" class="btn btn-ghost" id="services-retry">تلاش مجدد</button>
                        <a href="#/account?payments=1" class="btn btn-ghost">پیگیری پرداخت‌ها</a>
                    </div>
                </div>
            `;
            $list.querySelector('#services-retry')?.addEventListener('click', () => {
                $search.focus();
                load();
            });
        } else {
            context.feedback(pending ? 'در انتظار جستجو…' : 'در حال دریافت اشتراک‌ها…');
            $list.innerHTML = skeletonList(4);
        }
    }

    async function load() {
        const seq = ++requestSeq;
        const current = () => !disposed && $list.isConnected && seq === requestSeq;
        result = { kind: searchAll && !query ? 'needs-search' : 'loading' };
        render();
        if (result.kind === 'needs-search') return;

        try {
            const params = { page, limit, sort, direction, status_filter: statusFilter };
            const res = query
                ? await call('invoices', { method: 'POST', body: { ...params, q: query, scope: searchAll ? 'all' : 'mine' } })
                : await call('invoices', { params });
            if (!current()) return;

            if (!Array.isArray(res?.obj?.items) || res.obj.items.some(row => !row || Array.isArray(row) || typeof row !== 'object')) {
                throw new Error('Invalid invoice list');
            }
            const { items, page: responsePage, total, total_pages: pages, cached_usage: cached, can_search_all: allowed } = res.obj;
            $scope.hidden = allowed !== true;
            page = Number(responsePage) || page;
            totalPages = Number(pages) || 1;
            result = { kind: 'ready', items, total: total ?? items.length, cached: cached === true };
        } catch {
            if (!current()) return;
            result = { kind: 'error' };
        }
        if (searchTimer === null) render();
    }

    function renderItem(it) {
        const st = serviceStatusBadge(it.status || it.Status || '');
        const badge = st.badge;
        const badgeText = st.text;
        const badgeIcon = st.icon;

        const username = it.username || '—';
        const displayUsername = it.display_username || username;
        const productName = it.plan_label || it.name_product || '';
        const location = it.Service_location || '';
        let href = '';
        if (!searchAll && typeof it.id_invoice === 'string' && it.id_invoice.trim() !== ''
            && typeof it.username === 'string' && it.username.trim() !== '') {
            try { href = `#/services/${encodeURIComponent(it.username)}/${encodeURIComponent(it.id_invoice)}`; }
            catch (_) { /* A damaged identity remains visible without a detail link. */ }
        }
        const canOpen = Boolean(href);
        const days = metric(it.days_remaining, value => value === 0 ? 'منقضی' : fmtNumber(value));
        const traffic = metric(it.remaining_bytes, value => value === 0 ? 'تمام' : fmtBytes(value));
        const expiry = it.expires_at == null ? '—' : Number(it.expires_at) === 0 ? '∞'
            : new Intl.DateTimeFormat('fa-IR', { dateStyle: 'short', timeZone: 'Asia/Tehran' }).format(it.expires_at * 1000);
        const tag = canOpen ? 'a' : 'article';
        return `
            <${tag} ${canOpen ? `href="${href}"` : ''} class="service-preview ${badge}">
                <div class="service-preview-head">
                    <span class="service-preview-icon">${icon('globe')}</span>
                    <h2><bdi>${escapeHtml(displayUsername)}</bdi></h2>
                    <span class="service-state">${icon(badgeIcon)} ${escapeHtml(badgeText)}</span>
                </div>
                <div class="service-preview-identity"><span>شناسهٔ اشتراک</span><bdi>${escapeHtml(it.panel_user_id || '—')}</bdi></div>
                ${searchAll ? (it.panel_only
                    ? '<div class="service-preview-identity"><span>فقط در پنل ربکا</span></div>'
                    : `<div class="service-preview-identity"><span>شمارهٔ سفارش</span><bdi>${escapeHtml(it.id_invoice)}</bdi></div>`) : `
                    <dl class="subscription-metrics">
                        <div><dt>روز مانده</dt><dd>${escapeHtml(days)}</dd></div>
                        <div><dt>حجم مانده</dt><dd>${escapeHtml(traffic)}</dd></div>
                        <div><dt>انقضا</dt><dd>${escapeHtml(expiry)}</dd></div>
                    </dl>`}
                <div class="service-preview-footer">
                    <div class="service-preview-tags">
                        ${location ? `<span>${icon('globe')} ${escapeHtml(location)}</span>` : ''}
                        ${productName ? `<span>${escapeHtml(productName)}</span>` : ''}
                        ${it.has_queued_renewal ? `<span class="service-queued">${icon('clock')} رزرو اشتراک</span>` : ''}
                    </div>
                    ${canOpen ? `<span class="service-details-link">جزئیات ${icon('arrowLeft')}</span>` : ''}
                </div>
            </${tag}>`;
    }

    function metric(value, format) {
        return value == null ? '—' : Number(value) === -1 ? '∞' : format(Number(value));
    }

    function applySearch() {
        if (readSearch() !== query) submitSearch();
        else {
            cancelPendingSearch();
            render();
        }
    }
    $search.addEventListener('input', () => {
        const wasPending = searchTimer !== null;
        cancelPendingSearch();
        const value = readSearch();
        if (value !== query) searchTimer = setTimeout(applySearch, 400);
        $searchClear.classList.toggle('hidden', value === '');
        if (wasPending !== (searchTimer !== null)) render();
    });
    $search.addEventListener('keydown', (e) => {
        if (e.isComposing) return;
        if (e.key === 'Enter') {
            e.preventDefault();
            applySearch();
        } else if (e.key === 'Escape' && $search.value) {
            e.preventDefault();
            $searchClear.click();
        }
    });
    $searchClear.addEventListener('click', () => {
        $search.value = '';
        applySearch();
        $search.focus();
    });
    function movePage(nextPage, control) {
        if (nextPage < 1 || nextPage > totalPages) return;
        if (document.activeElement === control) view.querySelector('#services-results-label').focus();
        page = nextPage;
        load();
    }
    $prev.addEventListener('click', () => movePage(page - 1, $prev));
    $next.addEventListener('click', () => movePage(page + 1, $next));

    load();
    return () => { disposed = true; ++requestSeq; cancelPendingSearch(); };
}
