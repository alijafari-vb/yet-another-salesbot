import { call } from '../api.js?v=0.0.53';
import { escapeHtml, fmtPrice, normalizeDigits, skeletonList, emptyState, copyToClipboard, toast } from '../utils.js?v=0.0.53';
import { icon } from '../icons.js?v=0.0.52';
import { mountHistoryReadContext, readHistoryCount } from '../history-read-context.js?v=1';

function dateParts(raw) {
    const value = String(raw || '').trim();
    const match = value.match(/^(\d{4})[-/](\d{2})[-/](\d{2})[ T](\d{2}):(\d{2}):(\d{2})/);
    if (!match) return { date: value || 'تاریخ نامشخص', time: '' };
    const date = new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]), Number(match[4]), Number(match[5]), Number(match[6]));
    if (isNaN(date.getTime())) return { date: value, time: '' };
    return { date: date.toLocaleDateString('fa-IR', { year: 'numeric', month: 'long', day: 'numeric' }), time: date.toLocaleTimeString('fa-IR', { hour: '2-digit', minute: '2-digit', hour12: false }) };
}

function rowHtml(item) {
    const credit = item.direction === 'credit';
    const category = String(item.category || '');
    const visual = category.includes('purchase') ? 'box' : category.includes('transfer') ? 'transfer' : category.includes('gift') || category.includes('cashback') ? 'diamond' : 'wallet';
    const { time } = dateParts(item.created_at);
    const label = item.category_label || category || 'تراکنش کیف پول';
    return `<details class="history-entry ${credit ? 'is-credit' : 'is-debit'}"><summary><span class="history-entry-icon">${icon(visual)}</span><span class="history-entry-copy"><b>${escapeHtml(label)}</b><small>${time ? `<span dir="ltr">${escapeHtml(time)}</span><i></i>` : ''}${credit ? 'افزایش موجودی' : 'کاهش موجودی'}</small></span><span class="history-entry-amount"><strong dir="ltr">${credit ? '+' : '−'}${escapeHtml(Math.abs(Number(item.amount) || 0).toLocaleString('fa-IR'))}</strong><small>تومان</small></span>${icon('chevronDown', 'class="ico history-entry-chevron"')}</summary><div class="history-entry-detail">${item.description ? `<p>${escapeHtml(item.description)}</p>` : ''}${item.balance_after !== null && item.balance_after !== undefined ? `<div><span>موجودی پس از تراکنش</span><b>${escapeHtml(fmtPrice(item.balance_after))}</b></div>` : ''}${item.order_id ? `<div><span>کد پیگیری</span><span class="history-reference"><b dir="ltr">${escapeHtml(item.order_id)}</b><button type="button" data-history-copy="${escapeHtml(item.order_id)}" aria-label="کپی کد پیگیری">${icon('copy')}</button></span></div>` : ''}${!item.description && (item.balance_after === null || item.balance_after === undefined) && !item.order_id ? '<p>جزئیات بیشتری برای این تراکنش ثبت نشده است.</p>' : ''}</div></details>`;
}

export function history(view) {
    if (!view.isConnected) return;
    let page = 1;
    let days = 30;
    let selectedFilter = '30';
    const limit = 10;
    let totalPages = null;
    let loading = false;
    let requestSeq = 0;
    const pageGroups = [];
    const pageFilterHtml = `<fieldset class="history-page-filter" hidden>
        <legend>فیلتر تراکنش‌های این صفحه</legend>
        <div class="history-page-filter-controls">
            <label>جهت تراکنش
                <select id="history-direction" aria-controls="history-host">
                    <option value="">همهٔ جهت‌ها</option>
                    <option value="credit">افزایش موجودی</option>
                    <option value="debit">کاهش موجودی</option>
                </select>
            </label>
            <label>دستهٔ تراکنش
                <select id="history-category" aria-controls="history-host"></select>
            </label>
            <button type="button" class="btn btn-ghost" id="history-clear-filter" disabled>پاک کردن فیلتر</button>
        </div>
        <p class="history-page-filter-status" role="status" aria-atomic="true"></p>
    </fieldset>`;
    view.innerHTML = `
        <a href="#/account" class="page-back">${icon('chevronRight')} بازگشت به حساب</a>
        <article class="history-page">
            <header class="history-hero"><span class="history-hero-icon">${icon('clock')}</span><div><span>گردش کیف پول</span><h1>تاریخچهٔ تراکنش‌ها</h1><p><span id="history-range">جزئیات تغییرات موجودی در ۳۰ روز گذشته</span></p></div></header>
            <section class="history-filters" aria-label="بازهٔ زمانی تراکنش‌ها">
                <div class="history-filter-options"><button type="button" data-history-days="1" aria-pressed="false">۲۴ ساعت</button><button type="button" data-history-days="3" aria-pressed="false">۳ روز</button><button type="button" data-history-days="30" class="is-selected" aria-pressed="true">۳۰ روز</button><button type="button" id="history-custom-toggle" aria-expanded="false" aria-controls="history-custom-form">${icon('calendar')} دلخواه</button></div>
                <form id="history-custom-form" hidden><label for="history-custom-days">تعداد روز گذشته</label><div><input type="text" inputmode="numeric" id="history-custom-days" autocomplete="off" placeholder="۱ تا ۳۶۵" aria-describedby="history-days-error" /><span>روز</span><button type="submit" id="history-apply-days">نمایش</button></div><p id="history-days-error" role="alert"></p></form>
            </section>
            ${pageFilterHtml}
            <div class="history-list-heading"><h2 id="history-list-title" tabindex="-1">تراکنش‌های تو</h2><div class="history-legend"><span>افزایش</span><span>کاهش</span></div></div>
            <div class="history-read-context" role="status" aria-atomic="true">
                <p id="history-read-status" dir="rtl"></p>
                <p id="history-range-total" dir="rtl" hidden><b id="history-count"></b> <span id="history-range-total-label"></span></p>
            </div>
            <div id="history-host" aria-busy="true"></div>
            <nav class="history-pager hidden" id="history-pager" aria-label="صفحه‌بندی تراکنش‌ها"><button type="button" class="btn btn-ghost" id="history-prev">${icon('chevronRight')} قبلی</button><span id="history-pager-info" dir="rtl" aria-live="polite"></span><button type="button" class="btn btn-ghost" id="history-next">بعدی ${icon('chevronLeft')}</button></nav>
        </article>`;
    const host = view.querySelector('#history-host');
    const pager = view.querySelector('#history-pager');
    const info = view.querySelector('#history-pager-info');
    const prev = view.querySelector('#history-prev');
    const next = view.querySelector('#history-next');
    const pageFilter = view.querySelector('.history-page-filter');
    const directionFilter = view.querySelector('#history-direction');
    const categoryFilter = view.querySelector('#history-category');
    const clearFilter = view.querySelector('#history-clear-filter');
    const matchStatus = view.querySelector('.history-page-filter-status');
    const title = view.querySelector('#history-list-title');
    const context = mountHistoryReadContext(view);

    function loadPageFilters() {
        const categories = new Set();
        let group;
        for (const element of host.children) {
            if (element.classList.contains('history-date')) {
                group = { heading: element, rows: [] };
                pageGroups.push(group);
                continue;
            }
            const label = element.querySelector('.history-entry-copy b').textContent;
            const direction = element.classList.contains('is-credit') ? 'credit' : 'debit';
            group.rows.push({ element, label, direction });
            categories.add(label);
        }
        categoryFilter.replaceChildren(new Option('همهٔ دسته‌ها', ''), ...Array.from(categories, label => new Option(label, label)));
        pageFilter.hidden = false;
    }

    function applyPageFilter() {
        const direction = directionFilter.value;
        const category = categoryFilter.value;
        let matches = 0;
        for (const group of pageGroups) {
            let groupMatches = 0;
            for (const row of group.rows) {
                const matchesFilter = (!direction || row.direction === direction) && (!category || row.label === category);
                if (!matchesFilter && row.element.contains(document.activeElement)) directionFilter.focus();
                row.element.hidden = !matchesFilter;
                if (matchesFilter) groupMatches++;
            }
            group.heading.hidden = groupMatches === 0;
            matches += groupMatches;
        }
        clearFilter.disabled = !direction && !category;
        matchStatus.textContent = clearFilter.disabled ? '' : matches > 0
            ? `${matches.toLocaleString('fa-IR')} تراکنش منطبق در این صفحه.`
            : 'در این صفحه تراکنش مطابق فیلتر پیدا نشد.';
    }

    directionFilter.addEventListener('change', applyPageFilter);
    categoryFilter.addEventListener('change', applyPageFilter);
    clearFilter.addEventListener('click', () => {
        directionFilter.value = categoryFilter.value = '';
        directionFilter.focus();
        applyPageFilter();
    });

    const filterButtons = [...view.querySelectorAll('[data-history-days]'), view.querySelector('#history-custom-toggle')];
    const customForm = view.querySelector('#history-custom-form');
    const customInput = view.querySelector('#history-custom-days');
    const filterError = view.querySelector('#history-days-error');
    const applyDays = view.querySelector('#history-apply-days');
    function updateRange() {
        page = 1;
        totalPages = null;
        filterButtons.forEach(button => {
            const active = (button.dataset.historyDays || 'custom') === selectedFilter;
            button.classList.toggle('is-selected', active);
            button.setAttribute('aria-pressed', String(active));
        });
        view.querySelector('#history-range').textContent = days === 1 ? 'جزئیات تغییرات موجودی در ۲۴ ساعت گذشته' : `جزئیات تغییرات موجودی در ${days.toLocaleString('fa-IR')} روز گذشته`;
        load();
    }
    filterButtons.forEach(button => button.addEventListener('click', () => {
        if (loading) return;
        filterError.textContent = '';
        if (!button.dataset.historyDays) {
            customForm.hidden = !customForm.hidden;
            button.setAttribute('aria-expanded', String(!customForm.hidden));
            if (!customForm.hidden) customInput.focus();
            return;
        }
        days = Number(button.dataset.historyDays);
        selectedFilter = button.dataset.historyDays;
        customForm.hidden = true;
        view.querySelector('#history-custom-toggle').setAttribute('aria-expanded', 'false');
        updateRange();
    }));
    customForm.addEventListener('submit', event => {
        event.preventDefault();
        if (loading) return;
        const raw = normalizeDigits(customInput.value.trim());
        const value = Number(raw);
        if (!/^\d+$/.test(raw) || !Number.isInteger(value) || value < 1 || value > 365) {
            filterError.textContent = 'تعداد روز را از ۱ تا ۳۶۵ وارد کن.';
            customInput.setAttribute('aria-invalid', 'true');
            return;
        }
        filterError.textContent = '';
        customInput.removeAttribute('aria-invalid');
        days = value;
        selectedFilter = 'custom';
        updateRange();
    });

    function syncPager(showTotal) {
        const hidden = page === 1 && (totalPages ?? 0) <= 1;
        const atStart = page === 1;
        const atEnd = totalPages === null || page >= totalPages;
        if ((hidden && pager.contains(document.activeElement))
            || (!loading && ((atStart && document.activeElement === prev) || (atEnd && document.activeElement === next)))) {
            title.focus();
        }
        pager.classList.toggle('hidden', hidden);
        info.textContent = showTotal && totalPages !== null && page <= totalPages
            ? `${page.toLocaleString('fa-IR')} از ${totalPages.toLocaleString('fa-IR')}`
            : `صفحهٔ ${page.toLocaleString('fa-IR')}`;
        for (const [button, edge] of [[prev, atStart], [next, atEnd]]) {
            if (!loading) button.disabled = edge;
            button.setAttribute('aria-disabled', String(loading || edge));
        }
    }

    async function load() {
        if (loading || !view.isConnected) return;
        const seq = ++requestSeq;
        const current = () => seq === requestSeq && view.isConnected;
        const requestedPage = page;
        let success = false;
        loading = true;
        [...filterButtons, applyDays].forEach(button => button.setAttribute('aria-disabled', 'true'));
        pageFilter.hidden = true;
        directionFilter.value = categoryFilter.value = '';
        clearFilter.disabled = true;
        matchStatus.textContent = '';
        pageGroups.length = 0;
        host.setAttribute('aria-busy', 'true');
        host.innerHTML = skeletonList(4);
        context.feedback('در حال دریافت تاریخچه…');
        syncPager(false);
        try {
            const res = await call('transactions', { params: { page: String(requestedPage), limit: String(limit), days: String(days) } });
            if (!current()) return;
            const obj = res?.obj || {};
            page = readHistoryCount(obj.page) || requestedPage;
            const items = Array.isArray(obj.items) ? obj.items : [];
            totalPages = readHistoryCount(obj.total_pages);
            const total = readHistoryCount(obj.total);
            context.success(items.length, total, page, requestedPage);
            if (!items.length) {
                host.innerHTML = `<div class="history-empty">${page === 1 && total === 0
                    ? emptyState('هنوز تراکنشی ثبت نشده', `در ${days === 1 ? '۲۴ ساعت' : days.toLocaleString('fa-IR') + ' روز'} گذشته تراکنشی ثبت نشده است.`, 'clock')
                    : emptyState('در این صفحه تراکنشی نیست', page > 1 ? 'برای دیدن تراکنش‌ها به صفحهٔ قبلی برگرد.' : '', 'clock')}</div>`;
            } else {
                let lastDate = '';
                host.innerHTML = items.map(item => {
                    const { date } = dateParts(item.created_at);
                    const heading = date !== lastDate ? `<div class="history-date">${icon('calendar')}<span>${escapeHtml(date)}</span><i></i></div>` : '';
                    lastDate = date;
                    return heading + rowHtml(item);
                }).join('');
                loadPageFilters();
            }
            success = true;
        } catch {
            if (!current()) return;
            context.feedback('دریافت تاریخچه انجام نشد');
            host.innerHTML = `<div class="history-empty history-error">${icon('alert')}<h3>تاریخچه دریافت نشد</h3><p>می‌توانی همین صفحه را دوباره دریافت کنی.</p><button type="button" class="btn btn-primary" data-history-retry>تلاش دوباره</button></div>`;
        } finally {
            if (current()) {
                loading = false;
                [...filterButtons, applyDays].forEach(button => button.removeAttribute('aria-disabled'));
                host.setAttribute('aria-busy', 'false');
                syncPager(success);
            }
        }
    }
    host.addEventListener('click', async event => {
        const copy = event.target.closest('[data-history-copy]');
        if (copy) {
            const ok = await copyToClipboard(copy.dataset.historyCopy || '');
            toast(ok ? 'کد پیگیری کپی شد' : 'کپی انجام نشد', ok ? 'success' : 'error');
        }
        if (event.target.closest('[data-history-retry]')) {
            title.focus();
            load();
        }
    });
    prev.addEventListener('click', () => { if (!loading && page > 1) { page--; load(); } });
    next.addEventListener('click', () => { if (!loading && page < totalPages) { page++; load(); } });
    load();
    return () => { ++requestSeq; };
}
