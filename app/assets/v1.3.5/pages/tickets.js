import { call, callForm, callBlob } from '../api.js?v=0.0.53';
import { escapeHtml, skeletonList, toast, fmtNumber, copyToClipboard, blobToDataUrl } from '../utils.js?v=0.0.53';
import { icon } from '../icons.js?v=0.0.52';
import { showBackButton } from '../telegram.js?v=0.0.52';

const REACTION_EMOJI = ['👍', '❤️', '😂', '😮', '😢', '🙏'];
const mediaData = new WeakMap();

function statusMeta(status, open) {
    if (!open || status === 'close') return { key: 'closed', text: 'بسته', cls: 'tk-status-closed', ic: 'check' };
    if (status === 'Unseen' || status === 'Customerresponse') return { key: 'waiting', text: 'در انتظار پاسخ', cls: 'tk-status-waiting', ic: 'clock' };
    if (status === 'Answered') return { key: 'answered', text: 'پاسخ داده شد', cls: 'tk-status-answered', ic: 'check' };
    return { key: 'open', text: 'باز', cls: 'tk-status-waiting', ic: 'info' };
}

function fmtJalaliParts(raw) {
    const s = String(raw || '').trim();
    if (!s) return { date: '', time: '' };
    const m = s.match(/^(\d{3,4})\/(\d{1,2})\/(\d{1,2})[ ](\d{2}):(\d{2})/);
    if (!m) return { date: s, time: '' };
    return { date: `${m[1]}/${m[2].padStart(2, '0')}/${m[3].padStart(2, '0')}`, time: `${m[4]}:${m[5]}` };
}

function loadMediaInto(view) {
    view.querySelectorAll('.tk-thumb[data-media-id]').forEach(async (el) => {
        const id = el.getAttribute('data-media-id');
        const idx = el.getAttribute('data-media-idx') || '0';
        const type = el.getAttribute('data-media-type');
        try {
            const blob = await callBlob('ticket_media', { params: { id, i: idx } });
            const dataUrl = await blobToDataUrl(blob);
            if (!el.isConnected) return;
            mediaData.set(el, dataUrl);
            el.innerHTML = type === 'video'
                ? `<video src="${dataUrl}" preload="metadata" muted></video><span class="tk-media-play" aria-hidden="true">▶</span>`
                : `<img src="${dataUrl}" alt="" />`;
        } catch (_) {
            if (!el.isConnected) return;
            el.innerHTML = icon('alert', 'class="ico"');
            el.setAttribute('aria-label', 'پیوست در دسترس نیست');
        } finally {
            el.removeAttribute('aria-busy');
        }
    });
}

function openLightbox(url, type, trigger) {
    if (!url) return null;
    const dialog = document.createElement('dialog');
    dialog.id = 'tk-lb';
    dialog.setAttribute('aria-label', 'نمایش پیوست');
    dialog.innerHTML = `<button type="button" class="tk-lightbox-close" aria-label="بستن پیوست">${icon('close', 'class="ico"')}</button>` + (type === 'video'
        ? `<video src="${url}" controls autoplay playsinline></video>`
        : `<img src="${url}" alt="" />`);
    const close = dialog.querySelector('button');
    function dismiss(restoreFocus = true) {
        dialog.remove();
        if (restoreFocus && trigger.isConnected) trigger.focus({ preventScroll: true });
    }
    close.addEventListener('click', () => dismiss());
    dialog.addEventListener('click', event => { if (event.target === dialog) dismiss(); });
    dialog.addEventListener('keydown', event => {
        if (event.key === 'Escape') {
            event.preventDefault();
            dismiss();
        }
    });
    document.body.appendChild(dialog);
    if (typeof dialog.showModal === 'function') dialog.showModal();
    else {
        dialog.classList.add('tk-lightbox-fallback');
        dialog.setAttribute('open', '');
    }
    close.focus();
    return dismiss;
}

function gatherFiles(root) {
    const out = [];
    if (!root) return out;
    root.querySelectorAll('.tk-file-input').forEach((i) => {
        if (i.files) { for (let k = 0; k < i.files.length; k++) out.push(i.files[k]); }
    });
    return out.slice(0, 5);
}

function fmtFileSize(bytes) {
    const n = Number(bytes) || 0;
    if (n < 1024) return `${n} B`;
    if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
    return `${(n / (1024 * 1024)).toFixed(1)} MB`;
}

function createUploadSlot(file) {
    const slot = document.createElement('div');
    slot.className = 'tk-upload-slot';
    slot.innerHTML = `
        <input type="file" accept="image/*,video/*" class="tk-file-input" hidden />
        <div class="tk-upload-preview">
            <div class="tk-upload-thumb"></div>
            <div class="tk-upload-info">
                <div class="tk-upload-name"></div>
                <div class="tk-upload-meta muted"></div>
            </div>
            <button type="button" class="tk-upload-remove" aria-label="حذف فایل">
                ${icon('close', 'class="ico"')}
            </button>
        </div>
    `;

    const input = slot.querySelector('.tk-file-input');
    const thumb = slot.querySelector('.tk-upload-thumb');
    const nameEl = slot.querySelector('.tk-upload-name');
    const metaEl = slot.querySelector('.tk-upload-meta');
    const removeBtn = slot.querySelector('.tk-upload-remove');
    async function setFile(f) {
        const dt = new DataTransfer();
        dt.items.add(f);
        input.files = dt.files;

        const isVideo = f.type.startsWith('video/');
        if (isVideo) {
            thumb.innerHTML = icon('fileText', 'class="ico ico-lg"');
        } else {
            try {
                const dataUrl = await blobToDataUrl(f);
                thumb.innerHTML = `<img src="${dataUrl}" alt="" />`;
            } catch (_) {
                thumb.innerHTML = icon('fileText', 'class="ico ico-lg"');
            }
        }
        nameEl.textContent = f.name;
        metaEl.textContent = fmtFileSize(f.size);
    }

    removeBtn.addEventListener('click', () => {
        slot.dispatchEvent(new CustomEvent('tk-slot-remove', { bubbles: true }));
        slot.remove();
    });

    if (file) setFile(file);

    return slot;
}

function wireAddFile(wrapId, btnId) {
    const wrap = document.getElementById(wrapId);
    const btn = document.getElementById(btnId);
    if (!wrap || !btn) return;
    const label = btn.querySelector('.tk-add-file-label');

    function updateAddButton() {
        const count = wrap.querySelectorAll('.tk-file-input').length;
        btn.style.display = count >= 5 ? 'none' : '';
        if (label) label.textContent = count > 0 ? 'افزودن پیوست' : 'عکس یا ویدیو';
    }

    wrap.addEventListener('tk-slot-remove', updateAddButton);

    const picker = document.createElement('input');
    picker.type = 'file';
    picker.accept = 'image/*,video/*';
    picker.hidden = true;
    wrap.parentElement.appendChild(picker);

    function openPicker() {
        if (wrap.querySelectorAll('.tk-file-input').length >= 5) return;
        picker.value = '';
        picker.click();
    }

    picker.addEventListener('change', () => {
        const f = picker.files && picker.files[0];
        if (!f) return;
        wrap.appendChild(createUploadSlot(f));
        updateAddButton();
    });

    btn.addEventListener('click', openPicker);
    updateAddButton();
}

function ticketRowHtml(t, meta) {
    const title = t.subject && t.subject !== '' ? t.subject : t.department;
    const { date, time } = fmtJalaliParts(t.last_time);
    return `
        <a href="#/tickets/${encodeURIComponent(t.tracking)}" class="tk-ticket-row">
            <span class="tk-ticket-icon">${icon('fileText')}</span><div class="li-main">
                <div class="li-title">${escapeHtml(title)}</div>
                <div class="li-sub tk-ticket-meta"><span>${escapeHtml(t.department)}</span>
                    <span>${escapeHtml(date)} ${escapeHtml(time)}</span>
                </div>
            </div>
            <span class="badge tk-status ${meta.cls}">${icon(meta.ic, 'class="ico"')} ${escapeHtml(meta.text)}</span>
            <span class="li-action" aria-hidden="true">${icon('chevronLeft', 'class="ico"')}</span>
        </a>
    `;
}

export function tickets(view) {
    if (!view.isConnected) return;
    let page = 1;
    const limit = 4;
    let totalPages = 0;
    let requestSeq = 0;
    let loading = false;
    let rows = [];
    let filter;

    view.innerHTML = `
        <article class="support-page ticket-list-page">
            <div class="support-content">
                <header class="support-hero"><span>${icon('shield')}</span><div><small>ارتباط با پشتیبانی</small><h1>کنارت هستیم.</h1><p>سؤال یا مشکلت را از همین‌جا پیگیری کن.</p></div></header>
                <div class="tk-list-heading"><h2 id="tk-list-title" tabindex="-1">گفتگوهای تو</h2><a href="#/tickets/new" class="btn btn-primary">${icon('plus')} تیکت جدید</a></div>
                <section id="tk-page-filter" class="tk-page-filter journey-panel" aria-label="وضعیت تیکت‌های این صفحه" hidden></section>
                <p id="tk-list-status" class="tk-list-status" role="status" aria-atomic="true" dir="rtl"></p>
                <div id="tk-list" class="list" aria-busy="true"></div>
                <div id="tk-filter-empty" class="empty" hidden></div>

                <nav class="pager" id="tk-pager" aria-label="صفحه‌بندی تیکت‌ها" hidden>
                    <button type="button" class="btn btn-ghost" id="tk-prev">${icon('chevronRight', 'class="ico ico-leading"')}قبلی</button>
                    <span class="pager-info" id="tk-pager-info" dir="rtl"></span>
                    <button type="button" class="btn btn-ghost" id="tk-next">بعدی${icon('chevronLeft', 'class="ico ico-trailing"')}</button>
                </nav>
            </div>
        </article>
    `;

    const $list = view.querySelector('#tk-list');
    const $pager = view.querySelector('#tk-pager');
    const $info = view.querySelector('#tk-pager-info');
    const $prev = view.querySelector('#tk-prev');
    const $next = view.querySelector('#tk-next');
    const $title = view.querySelector('#tk-list-title');
    const $status = view.querySelector('#tk-list-status');

    function showCount(shown, total) {
        $status.textContent = `${fmtNumber(shown)} از ${fmtNumber(total)} تیکت در این صفحه`;
    }

    function syncPager(showTotal) {
        if (page === 1 && totalPages <= 1 && $pager.contains(document.activeElement)) $title.focus();
        $pager.hidden = page === 1 && totalPages <= 1;
        $info.textContent = showTotal && page <= totalPages
            ? `صفحهٔ ${fmtNumber(page)} از ${fmtNumber(totalPages)}` : `صفحهٔ ${fmtNumber(page)}`;
        $prev.setAttribute('aria-disabled', String(loading || page <= 1));
        $next.setAttribute('aria-disabled', String(loading || page >= totalPages));
    }

    async function load(nextPage) {
        if (loading || !view.isConnected) return;
        const seq = ++requestSeq;
        const current = () => seq === requestSeq && view.isConnected;
        page = nextPage;
        loading = true;
        rows = [];
        filter?.setRows(rows);
        $status.textContent = 'در حال دریافت تیکت‌ها…';
        $list.setAttribute('aria-busy', 'true');
        $list.innerHTML = skeletonList(4);
        syncPager(false);
        try {
            const res = await call('tickets', { params: { page: String(page), limit: String(limit) } });
            if (!current()) return;
            const items = Array.isArray(res?.obj?.items) ? res.obj.items : [];
            totalPages = Number(res?.obj?.total_pages) || 0;
            loading = false;
            if (items.length === 0) {
                $list.innerHTML = `
                    <div class="empty">
                        ${icon('info', 'class="ico ico-xxl ico-muted"')}
                        <h3>${page === 1 ? 'تیکتی ندارید' : 'این صفحه تیکتی ندارد'}</h3>
                        <p class="muted">${page === 1 ? 'برای ارتباط با پشتیبانی یک تیکت جدید بسازید.' : 'صفحهٔ قبلی را باز کنید.'}</p>
                    </div>
                `;
            } else {
                const meta = items.map(item => statusMeta(item.status, item.open));
                $list.innerHTML = items.map((item, index) => ticketRowHtml(item, meta[index])).join('');
                rows = Array.from($list.children, (element, index) => ({ element, status: meta[index].key }));
            }
            if (filter && rows.length) filter.setRows(rows);
            else showCount(rows.length, rows.length);
            syncPager(true);
        } catch {
            if (!current()) return;
            loading = false;
            $status.textContent = 'دریافت تیکت‌ها انجام نشد';
            $list.innerHTML = `
                <div class="empty">
                    ${icon('alert', 'class="ico ico-xxl ico-warn"')}
                    <h3>خطا در دریافت تیکت‌ها</h3>
                    <button type="button" class="btn btn-ghost" id="tk-retry">تلاش مجدد</button>
                </div>
            `;
            $list.querySelector('#tk-retry').addEventListener('click', () => {
                $title.focus();
                load(page);
            });
            syncPager(false);
        } finally {
            if (current()) $list.setAttribute('aria-busy', 'false');
        }
    }

    $prev.addEventListener('click', () => { if (page > 1) load(page - 1); });
    $next.addEventListener('click', () => { if (page < totalPages) load(page + 1); });

    import('../ticket-list-context.js?v=1').then(({ mountTicketListContext }) => {
        if (!view.isConnected) return;
        const statuses = ['Unseen', 'Answered', '', 'close'].map(status => statusMeta(status, true));
        filter = mountTicketListContext(view, statuses, showCount);
        filter.setRows(rows);
    }).catch(error => console.warn('[tickets] page filter unavailable', error));
    load(1);
    return () => { ++requestSeq; };
}

export async function ticketNew(view, encodedOrder = '') {
    let order = '';
    try { order = decodeURIComponent(encodedOrder); } catch (_) { /* An invalid route opens the generic form. */ }
    const cleanup = showBackButton(() => { window.location.hash = '#/tickets'; });

    view.innerHTML = `
        <a href="#/tickets" class="page-back">${icon('chevronLeft', 'class="ico"')}<span>بازگشت</span></a>
        <article class="support-page">
            <div class="support-content">
                <header class="support-form-heading"><span>${icon('send')}</span><div><h1>تیکت جدید</h1><p>موضوع و شرح مشکل را بنویسید.</p></div></header>
                ${order ? `<p>شمارهٔ سفارش مرتبط <bdi>${escapeHtml(order)}</bdi></p>` : ''}
                <div class="form-row mt-sm">
                    <label for="tk-dep" class="muted" style="font-size:12px;display:block;margin-bottom:4px">بخش پشتیبانی</label>
                    <select id="tk-dep" style="width:100%;background:var(--surface-2);color:var(--text);border:1px solid var(--border);border-radius:12px;padding:11px 12px;font:inherit"></select>
                </div>
                <div class="form-row mt-sm">
                    <label for="tk-subj" class="muted" style="font-size:12px;display:block;margin-bottom:4px">موضوع</label>
                    <input id="tk-subj" type="text" maxlength="120" placeholder="مثلاً: مشکل در اتصال" />
                </div>
                <div class="form-row mt-sm">
                    <label for="tk-text" class="muted" style="font-size:12px;display:block;margin-bottom:4px">متن پیام</label>
                    <textarea id="tk-text" rows="3" maxlength="2000" placeholder="پیام خود را بنویسید..."></textarea>
                </div>
                <div class="form-row mt-sm">
                    <label class="muted" style="font-size:12px;display:block;margin-bottom:4px">پیوست (عکس یا ویدیو، تا ۵ مورد، اختیاری)</label>
                    <div id="tk-file-wrap" class="tk-upload-wrap"></div>
                    <button type="button" id="tk-add-file" class="btn btn-ghost btn-block mt-sm">${icon('plus', 'class="ico ico-leading"')}<span class="tk-add-file-label">انتخاب عکس یا ویدیو</span></button>
                </div>
                <button id="tk-submit" type="button" class="btn btn-primary btn-block mt-md">
                    ${icon('send', 'class="ico ico-leading"')}
                    <span class="tk-submit-label">ارسال تیکت</span>
                </button>
            </div>
        </article>
    `;

    const $dep = view.querySelector('#tk-dep');
    const $subj = view.querySelector('#tk-subj');
    if (order) $subj.value = 'مشکل در اشتراک';
    const $text = view.querySelector('#tk-text');
    const $submit = view.querySelector('#tk-submit');
    const $label = $submit.querySelector('.tk-submit-label');
    wireAddFile('tk-file-wrap', 'tk-add-file');

    try {
        const res = await call('ticket_departments');
        const deps = res?.obj?.items || [];
        if (deps.length === 0) {
            $dep.innerHTML = `<option value="0">پشتیبانی</option>`;
        } else {
            $dep.innerHTML = deps.map((d) => `<option value="${escapeHtml(String(d.id))}">${escapeHtml(d.name)}</option>`).join('');
        }
    } catch (_) {
        $dep.innerHTML = `<option value="0">پشتیبانی</option>`;
    }

    $submit.addEventListener('click', async () => {
        const text = ($text.value || '').trim();
        const subject = ($subj.value || '').trim();
        const files = gatherFiles(document.getElementById('tk-file-wrap'));
        if (text === '' && files.length === 0) { toast('متن یا پیوست را وارد کنید', 'warn'); return; }

        const old = $label.textContent;
        $submit.disabled = true;
        $label.textContent = 'در حال ارسال…';
        try {
            const res = await callForm('ticket_create', {
                department_id: $dep.value || '0',
                subject,
                text,
                ...(order ? { order_id: order } : {}),
            }, files);
            toast(res?.obj?.message || 'تیکت ثبت شد', 'success', 2500);
            const tracking = res?.obj?.tracking || '';
            window.location.hash = tracking ? `#/tickets/${encodeURIComponent(tracking)}` : '#/tickets';
        } catch (err) {
            toast(err.message || 'خطا در ثبت تیکت', 'error', 4000);
            $submit.disabled = false;
            $label.textContent = old;
        }
    });

    return cleanup;
}

export async function ticketDetail(view, encodedTracking) {
    const { threadMarkup, threadReadState, updateThreadMessage } = await import('../ticket-thread-view.js?v=1');
    if (!view.isConnected) return;
    const tracking = decodeURIComponent(encodedTracking || '');
    const cleanup = showBackButton(() => { window.location.hash = '#/tickets'; });
    view.innerHTML = `
        <a href="#/tickets" class="page-back">${icon('chevronLeft', 'class="ico"')}<span>بازگشت</span></a>
        <article class="support-page tk-thread-page">
            <div class="support-content" id="tk-body"></div>
        </article>
    `;

    const $body = view.querySelector('#tk-body');
    let active = true;
    let currentData = null;
    let messageRows = null;
    let loadVersion = 0;
    let threadVersion = 0;
    let pollSequence = 0;
    let appliedPoll = 0;
    let replyTarget = null;
    let picker = null;
    let pickerAnchor = null;
    let pickerScrollOffsets = null;
    let dismissLightbox = null;
    const isActive = () => active && view.isConnected;

    function closePicker(restoreFocus = false) {
        picker?.remove();
        picker = null;
        pickerScrollOffsets = null;
        if (pickerAnchor) {
            pickerAnchor.setAttribute('aria-expanded', 'false');
            if (restoreFocus && pickerAnchor.isConnected) pickerAnchor.focus({ preventScroll: true });
            pickerAnchor = null;
        }
    }

    function closePickerOnMove() {
        closePicker(picker?.contains(document.activeElement));
    }

    function closePickerOnScroll(event) {
        if (!pickerScrollOffsets) return;
        const scroller = event.target === document ? document.scrollingElement : event.target;
        const openingOffset = pickerScrollOffsets.get(scroller);
        // The trigger may already be visible when its focus scroll notification arrives.
        if (!openingOffset || scroller.scrollTop !== openingOffset.top || scroller.scrollLeft !== openingOffset.left) {
            closePickerOnMove();
        }
    }

    function showReadState(state) {
        const moveFocus = $body.contains(document.activeElement);
        closePicker();
        dismissLightbox?.(false);
        dismissLightbox = null;
        $body.onclick = null;
        $body.innerHTML = threadReadState(state);
        $body.querySelector('#tk-thread-retry')?.addEventListener('click', load);
        if (moveFocus) focusTitle();
    }

    function focusTitle() {
        $body.querySelector('#tk-thread-title')?.focus({ preventScroll: true });
    }

    async function load() {
        if (!isActive()) return;
        const version = ++loadVersion;
        threadVersion++;
        messageRows = null;
        showReadState('loading');
        try {
            const res = await call('ticket_thread', { params: { t: tracking } });
            if (!isActive() || version !== loadVersion) return;
            const data = res?.obj;
            if (!data) {
                showReadState('unavailable');
                return;
            }
            const moveFocus = $body.contains(document.activeElement);
            render(data);
            currentData = data;
            if (moveFocus) focusTitle();
        } catch (err) {
            if (!isActive() || version !== loadVersion) return;
            messageRows = null;
            showReadState(err.status === 404 ? 'unavailable' : 'error');
        }
    }

    // Keep the existing cadence and update only the currently rendered receipts and reactions.
    async function refreshReceipts() {
        if (!isActive() || !currentData) return;
        const sequence = ++pollSequence;
        const version = threadVersion;
        const rows = messageRows;
        const data = currentData;
        try {
            const res = await call('ticket_thread', { params: { t: tracking } });
            if (!isActive() || !rows || version !== threadVersion || sequence <= appliedPoll) return;
            const fresh = res?.obj;
            if (!Array.isArray(fresh?.messages)) return;
            appliedPoll = sequence;
            const freshById = new Map(fresh.messages.map(message => [String(message.id), message]));
            for (const message of data.messages || []) {
                const id = String(message.id);
                const update = freshById.get(id);
                if (!update) continue;
                updateThreadMessage(rows.get(id), message, update);
            }
        } catch (_) {
            // A background read failure should not interrupt the conversation.
        }
    }

    function render(data) {
        const meta = statusMeta(data.status, data.open);
        const msgs = Array.isArray(data.messages) ? data.messages : [];
        $body.innerHTML = threadMarkup(data, msgs, meta, raw => fmtJalaliParts(raw).time || raw || '');
        messageRows = new Map(Array.from($body.querySelectorAll('.tk-bubble-row'), row => [row.dataset.msgId, row]));
        loadMediaInto($body);
        const messages = $body.querySelector('#tk-msgs');
        if (messages) messages.scrollTop = messages.scrollHeight;
        const msgById = new Map(msgs.map(msg => [String(msg.id), msg]));

        function updateReplyPreview() {
            const $preview = $body.querySelector('#tk-reply-preview');
            if (!$preview) return;
            if (!replyTarget) {
                $preview.classList.add('hidden');
                $preview.innerHTML = '';
                return;
            }
            const snippet = (replyTarget.body || '').slice(0, 140) || 'پیوست';
            const who = replyTarget.sender === 'admin' ? 'پشتیبانی' : 'شما';
            $preview.classList.remove('hidden');
            $preview.innerHTML = `
                <div class="tk-reply-preview-bar">
                    <div class="tk-reply-preview-body">
                        <div class="tk-reply-preview-who">${escapeHtml(who)}</div>
                        <div class="tk-reply-preview-text">${escapeHtml(snippet)}</div>
                    </div>
                    <button type="button" id="tk-reply-cancel" class="tk-reply-cancel" aria-label="لغو پاسخ">${icon('close', 'class="ico"')}</button>
                </div>
            `;
            const $cancel = $preview.querySelector('#tk-reply-cancel');
            $cancel?.addEventListener('click', () => {
                replyTarget = null;
                updateReplyPreview();
                $body.querySelector('#tk-reply')?.focus();
            });
        }
        updateReplyPreview();

        $body.onclick = async (e) => {
            const thumb = e.target.closest('.tk-thumb');
            if (thumb) {
                closePicker();
                dismissLightbox = openLightbox(mediaData.get(thumb), thumb.dataset.mediaType, thumb);
                return;
            }
            const actBtn = e.target.closest('.tk-msg-action-btn');
            if (!actBtn) {
                closePicker();
                return;
            }
            const msg = msgById.get(actBtn.closest('.tk-bubble-row').dataset.msgId);
            if (!msg) return;
            const act = actBtn.dataset.act;

            if (act === 'copy') {
                const ok = await copyToClipboard(msg.body || '');
                if (isActive()) toast(ok ? 'کپی شد' : 'خطا در کپی', ok ? 'success' : 'error', 1800);
                return;
            }

            if (act === 'reply') {
                replyTarget = { id: msg.id, body: msg.body, sender: msg.sender };
                updateReplyPreview();
                $body.querySelector('#tk-reply')?.focus();
                return;
            }

            closePicker();
            pickerAnchor = actBtn;
            actBtn.setAttribute('aria-expanded', 'true');
            picker = document.createElement('div');
            picker.className = 'tk-reaction-picker tk-reaction-picker-floating';
            picker.setAttribute('role', 'group');
            picker.setAttribute('aria-label', 'انتخاب واکنش');
            picker.innerHTML = REACTION_EMOJI.map((emoji) => `<button type="button" class="tk-reaction-opt" data-emoji="${escapeHtml(emoji)}">${escapeHtml(emoji)}</button>`).join('');
            document.body.appendChild(picker);
            const bounds = actBtn.getBoundingClientRect();
            const top = bounds.top - picker.offsetHeight - 6;
            picker.style.top = `${top < 8 ? bounds.bottom + 6 : top}px`;
            picker.style.left = `${Math.max(8, Math.min(bounds.left, window.innerWidth - picker.offsetWidth - 8))}px`;
            pickerScrollOffsets = new Map();
            for (let ancestor = actBtn.parentElement; ancestor; ancestor = ancestor.parentElement) {
                pickerScrollOffsets.set(ancestor, { top: ancestor.scrollTop, left: ancestor.scrollLeft });
            }
            picker.querySelector('button').focus({ preventScroll: true });
            picker.addEventListener('keydown', ev => {
                if (ev.key === 'Escape') {
                    ev.preventDefault();
                    closePicker(true);
                }
            });
            picker.addEventListener('focusout', ev => {
                if (ev.relatedTarget && !picker?.contains(ev.relatedTarget)) closePicker();
            });
            picker.addEventListener('click', async (ev) => {
                const opt = ev.target.closest('.tk-reaction-opt');
                if (!opt) return;
                const emoji = opt.dataset.emoji;
                const existingMine = (msg.reactions || []).find(r => r.mine);
                const toSend = existingMine && existingMine.emoji === emoji ? '' : emoji;
                closePicker(true);
                const version = loadVersion;
                try {
                    const res = await call('ticket_react', { method: 'POST', body: { message_id: String(msg.id), emoji: toSend } });
                    if (!isActive() || version !== loadVersion) return;
                    msg.reactions = res?.obj?.reactions || [];
                    threadVersion++;
                    const restoreFocus = document.activeElement === actBtn;
                    closePicker();
                    render(data);
                    if (restoreFocus) {
                        messageRows.get(String(msg.id))?.querySelector('[data-act="react"]')?.focus({ preventScroll: true });
                    }
                } catch (err) {
                    if (isActive()) toast(err.message || 'خطا در ثبت واکنش', 'error', 2500);
                }
            });
        };

        if (data.open) {
            const $reply = $body.querySelector('#tk-reply');
            const $send = $body.querySelector('#tk-reply-send');
            const $rlabel = $send.querySelector('.tk-reply-label');
            const $close = $body.querySelector('#tk-close');
            wireAddFile('tk-reply-file-wrap', 'tk-reply-add-file');

            $send.addEventListener('click', async () => {
                const text = ($reply.value || '').trim();
                const files = gatherFiles(document.getElementById('tk-reply-file-wrap'));
                if (text === '' && (!files || files.length === 0)) { toast('متن یا پیوست را وارد کنید', 'warn'); return; }
                const old = $rlabel.textContent;
                $send.disabled = true;
                $rlabel.textContent = 'در حال ارسال…';
                try {
                    const payload = { t: tracking, text };
                    if (replyTarget) payload.reply_to_id = String(replyTarget.id);
                    const res = await callForm('ticket_reply', payload, files);
                    if (!isActive()) return;
                    toast(res?.obj?.message || 'ارسال شد', 'success', 2500);
                    replyTarget = null;
                    await load();
                } catch (err) {
                    if (!isActive()) return;
                    toast(err.message || 'خطا در ارسال', 'error', 4000);
                    $send.disabled = false;
                    $rlabel.textContent = old;
                }
            });

            $close.addEventListener('click', async () => {
                $close.disabled = true;
                try {
                    const res = await callForm('ticket_close', { t: tracking }, null);
                    if (!isActive()) return;
                    toast(res?.obj?.message || 'تیکت بسته شد', 'success', 2500);
                    await load();
                } catch (err) {
                    if (!isActive()) return;
                    toast(err.message || 'خطا', 'error', 4000);
                    $close.disabled = false;
                }
            });
        }
    }

    const pollTimer = setInterval(refreshReceipts, 4000);
    window.addEventListener('scroll', closePickerOnScroll, true);
    window.addEventListener('resize', closePickerOnMove);
    void load();
    return () => {
        active = false;
        clearInterval(pollTimer);
        closePicker();
        dismissLightbox?.(false);
        window.removeEventListener('scroll', closePickerOnScroll, true);
        window.removeEventListener('resize', closePickerOnMove);
        cleanup();
    };
}
