import { hapticImpact, hapticNotify } from '../telegram.js?v=0.0.52';
import { icon } from '../icons.js?v=0.0.52';
import { call } from '../api.js?v=0.0.53';
import { getToken } from '../state.js';
import { toast } from '../utils.js?v=0.0.52';
import { applyBrand } from '../brand.js?v=0.0.52';
import { mountBrandPreview, normalizeHex } from '../brand-preview.js';
import { applyColor, applyMode, getUserMode, THEMES as ACCENT_THEMES } from '../theme.js?v=0.0.52';

const THEME_NAMES = {
    gold: 'طلایی', red: 'قرمز', blue: 'آبی', purple: 'بنفش',
    yellow: 'زرد', green: 'سبز', orange: 'نارنجی',
};
const THEMES = ACCENT_THEMES.map((t) => ({ ...t, name: THEME_NAMES[t.key] || t.key }));

function globalMode() {
    try {
        const cfg = (window.__APP_CONFIG__ || {});
        if (cfg.forceDark) {
            return 'dark';
        }
    } catch (_) {  }
    const userMode = getUserMode();
    if (userMode) {
        return userMode;
    }
    try {
        const raw = localStorage.getItem('faoxima.brand');
        if (raw) { const o = JSON.parse(raw); if (o && (o.mode === 'light' || o.mode === 'dark')) {
            return o.mode;
        } }
    } catch (_) {  }
    try {
        const f = (window.__FAOXIMA__ || {});
        if (f.brand && (f.brand.mode === 'light' || f.brand.mode === 'dark')) {
            return f.brand.mode;
        }
    } catch (_) {  }
    try {
        const c = (window.__APP_CONFIG__ || {});
        if (c.brand && (c.brand.mode === 'light' || c.brand.mode === 'dark')) {
            return c.brand.mode;
        }
    } catch (_) {  }
    return 'dark';
}

function globalAccent() {
    try {
        const raw = localStorage.getItem('faoxima.brand');
        if (raw) { const o = JSON.parse(raw); if (o && o.accent) return o.accent; }
    } catch (_) {  }
    try {
        const f = (window.__FAOXIMA__ || {});
        if (f.brand && f.brand.accent) return f.brand.accent;
    } catch (_) {  }
    try {
        const c = (window.__APP_CONFIG__ || {});
        if (c.brand && c.brand.accent) return c.brand.accent;
    } catch (_) {  }
    return 'purple';
}

export function loadSavedTheme() {
    const accent = globalAccent();
    applyColor(accent);
    const mode = globalMode();
    applyMode(mode);
    try { window.__applyAccent = applyColor; } catch (_) {  }
    return accent;
}

try { window.__applyAccent = applyColor; } catch (_) {  }

function escapeAttr(s) {
    return String(s == null ? '' : s).replace(/"/g, '&quot;');
}
function escapeHtml(s) {
    const d = document.createElement('div');
    d.textContent = String(s == null ? '' : s);
    return d.innerHTML;
}

export async function settings(view) {
    loadSavedTheme();

    view.innerHTML = `
        <a href="#/" class="page-back settings-back">
            ${icon('chevronRight', 'class="ico"')}
            <span>بازگشت به خانه</span>
        </a>

        <article class="settings-page">
            <header class="settings-hero journey-heading">
                <span aria-hidden="true">${icon('settings')}</span>
                <h1 id="settings-title" class="journey-title" tabindex="-1">تنظیمات مینی‌اپ</h1>
            </header>
            <p id="settings-status" class="journey-status" role="status"></p>
            <div id="settings-body" aria-busy="true"></div>
        </article>
    `;

    const body = view.querySelector('#settings-body');
    const status = view.querySelector('#settings-status');

    async function load() {
        status.textContent = 'در حال دریافت تنظیمات…';
        body.setAttribute('aria-busy', 'true');
        body.innerHTML = '';
        try {
            const res = await call('brand_info');
            if (!body.isConnected) return;
            status.textContent = '';
            const brand = res?.obj || {};
            if (!brand.is_admin) {
                body.innerHTML = `
                    <div class="empty journey-feedback">
                        ${icon('settings', 'class="ico ico-xxl"')}
                        <h2>این بخش مخصوص ادمین است</h2>
                        <p>ظاهر مینی‌اپ را مدیر تنظیم می‌کند.</p>
                        <a href="#/" class="btn btn-primary mt-md">بازگشت به خانه</a>
                    </div>
                `;
                return;
            }
            renderAdminPanel(body, brand);
        } catch (_) {
            if (!body.isConnected) return;
            status.textContent = 'تنظیمات دریافت نشد.';
            body.innerHTML = '<div class="empty journey-feedback"><button type="button" class="btn btn-ghost">تلاش مجدد</button></div>';
            body.querySelector('button').addEventListener('click', () => {
                view.querySelector('#settings-title').focus();
                load();
            });
        } finally {
            body.setAttribute('aria-busy', 'false');
        }
    }
    await load();
}

function normalizeSettingsSearch(value) {
    return value.normalize('NFKC').toLowerCase()
        .replace(/[يى]/g, 'ی').replace(/ك/g, 'ک').replace(/[آأإٱ]/g, 'ا')
        .replace(/[\u0640\u064b-\u065f\u0670\u200c-\u200f]/g, '')
        .replace(/[\p{P}\s]+/gu, ' ').trim();
}

function wireSettingsSearch(host) {
    const input = host.querySelector('#settings-search-input');
    const clear = host.querySelector('#settings-search-clear');
    const status = host.querySelector('#settings-search-status');
    const categories = Array.from(host.querySelectorAll('[data-settings-category]'), element => ({
        element,
        label: normalizeSettingsSearch(Array.from(element.querySelectorAll('[data-settings-label]'),
            label => label.textContent).join(' ')),
    }));

    function filter() {
        const query = normalizeSettingsSearch(input.value);
        const terms = query ? query.split(' ') : [];
        let matches = 0;
        for (const { element, label } of categories) {
            const visible = terms.every(term => label.includes(term));
            if (!visible && element.contains(document.activeElement)) input.focus();
            element.hidden = !visible;
            if (visible) matches++;
        }
        clear.disabled = input.value === '';
        const message = !query ? '' : matches
            ? `${matches.toLocaleString('fa-IR')} دسته پیدا شد.`
            : 'دسته‌ای با این جست‌وجو پیدا نشد.';
        if (status.textContent !== message) status.textContent = message;
    }

    function reset() {
        input.value = '';
        input.focus();
        filter();
    }

    input.addEventListener('input', filter);
    input.addEventListener('keydown', event => {
        if (event.isComposing || !input.value) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            reset();
        } else if (event.key === 'Enter' && normalizeSettingsSearch(input.value)) {
            event.preventDefault();
            const first = categories.find(({ element }) => !element.hidden);
            first?.element.querySelector('summary, h2')?.focus();
        }
    });
    clear.addEventListener('click', reset);
    filter();
    return reset;
}

function renderAdminPanel(host, brand) {
    const accent = globalAccent();
    const curHex = normalizeHex(brand.accent) || THEMES.find(t => t.key === brand.accent)?.color
        || normalizeHex(accent) || THEMES.find(t => t.key === accent)?.color || THEMES.find(t => t.key === 'purple').color;
    brand = { ...brand, mark: brand.mark ?? '', title: brand.title ?? '', accent: curHex };

    const tiles = THEMES.map((t) => `
        <button class="theme-tile ${normalizeHex(t.color) === normalizeHex(curHex) ? 'is-active' : ''}" data-accent="${t.color}" type="button" aria-label="${escapeAttr(t.name)}" aria-pressed="${normalizeHex(t.color) === normalizeHex(curHex)}">
            <span class="theme-swatch" style="background:${t.color}"></span>
            <span class="theme-name">${t.name}</span>
            ${normalizeHex(t.color) === normalizeHex(curHex) ? icon('check', 'class="ico ico-accent"') : ''}
        </button>
    `).join('');

    host.innerHTML = `
        <div class="settings-search journey-panel" role="search" aria-label="تنظیمات مینی‌اپ">
            <label for="settings-search-input">جست‌وجو در تنظیمات</label>
            <div class="settings-search-controls">
                <input id="settings-search-input" type="search" placeholder="مثلاً رنگ یا لوگو" autocomplete="off" spellcheck="false" maxlength="100" aria-controls="settings-categories" aria-describedby="settings-search-help" />
                <button id="settings-search-clear" type="button" class="btn btn-ghost" aria-label="پاک کردن جست‌وجو" disabled>پاک کردن</button>
            </div>
            <p id="settings-search-help" class="journey-status">جست‌وجو در عنوان و برچسب‌های این صفحه. کلید Enter به اولین نتیجه می‌رود.</p>
            <p id="settings-search-status" class="settings-search-status" role="status" aria-atomic="true"></p>
        </div>
        <div id="settings-categories">
        <section class="settings-color-card" data-settings-category><div class="settings-section-heading"><div><h2 data-settings-label tabindex="-1">رنگ اصلی</h2><p>رنگ ذخیره‌شده برای همهٔ کاربران اعمال می‌شود.</p></div></div>
        <div class="theme-grid" id="accent-grid">${tiles}</div>
        <div class="settings-custom-color"><label for="accent-hex" data-settings-label>رنگ دلخواه <span>کد HEX</span></label><div><input id="accent-native" type="color" value="${escapeAttr(curHex)}" aria-label="انتخاب رنگ دلخواه" /><input id="accent-hex" type="text" maxlength="7" placeholder="#7c5cff" value="${escapeAttr(curHex)}" class="input-mono" dir="ltr" spellcheck="false" aria-describedby="accent-status" /></div></div>
        <div class="settings-save-row"><span id="accent-status" role="status">رنگ ذخیره‌شده</span><button id="accent-save" type="button" class="btn btn-primary">${icon('check')}<span class="accent-save-label">ذخیره رنگ</span></button></div>
        <button id="open-brand-preview" type="button" class="btn btn-ghost mt-sm">دیدن پیش‌نمایش برند</button></section>
        <details class="settings-accordion" data-settings-category><summary><span>${icon('bell')}</span><div><b data-settings-label>اعلان به کاربران</b><small data-settings-label>ارسال و مدیریت پیام‌های عمومی</small></div>${icon('chevronDown')}</summary><div id="admin-notification-host" class="settings-accordion-body"></div></details>
        <details class="settings-accordion" data-settings-category><summary><span>${icon('user')}</span><div><b data-settings-label>نام و نشان مینی‌اپ</b><small data-settings-label>عنوان، حروف نشان و تصویر لوگو</small></div>${icon('chevronDown')}</summary><div id="admin-brand-host" class="settings-accordion-body"></div></details>
        </div>
    `;

    const grid = host.querySelector('#accent-grid');
    const $hex = host.querySelector('#accent-hex');
    const $native = host.querySelector('#accent-native');
    const $save = host.querySelector('#accent-save');
    const $saveLabel = $save.querySelector('.accent-save-label');
    const $status = host.querySelector('#accent-status');

    const brandHost = host.querySelector('#admin-brand-host');
    const brandSection = brandHost.closest('details');
    const fields = renderBrandFields(brandHost, brand, renderPreview);
    const preview = mountBrandPreview(brandHost.querySelector('.brand-preview-panel'), {
        mode: brand.mode || globalMode(),
        onReset: () => {
            fields.mark.value = brand.mark;
            fields.title.value = brand.title;
            chooseAccent(brand.accent);
        },
    });

    function renderPreview() {
        const draftColor = normalizeHex($hex.value);
        const mark = fields.mark.value;
        const title = fields.title.value;
        const dirty = mark !== brand.mark || title !== brand.title || draftColor !== brand.accent;
        preview.render({ ...brand, mark, title, accent: draftColor || brand.accent }, dirty);
    }

    function setPending(hex) {
        const color = normalizeHex(hex);
        $status.textContent = color === brand.accent ? 'رنگ ذخیره‌شده'
            : color ? 'رنگ پیش‌نویس هنوز ذخیره نشده' : 'تا ورود رنگ معتبر، رنگ ذخیره‌شده در پیش‌نمایش دیده می‌شود';
        if (color) $hex.removeAttribute('aria-invalid');
        else $hex.setAttribute('aria-invalid', 'true');
        if (color) $native.value = color;
        for (const tile of grid.querySelectorAll('[data-accent]')) {
            const active = tile.dataset.accent.toLowerCase() === color;
            if (tile.classList.contains('is-active') === active) continue;
            tile.classList.toggle('is-active', active);
            tile.setAttribute('aria-pressed', String(active));
            if (active) tile.insertAdjacentHTML('beforeend', icon('check', 'class="ico ico-accent"'));
            else tile.querySelector('svg')?.remove();
        }
        renderPreview();
    }

    function chooseAccent(color) {
        $hex.value = color;
        setPending(color);
    }

    grid.addEventListener('click', (e) => {
        const btn = e.target.closest('[data-accent]');
        if (!btn) return;
        hapticImpact('light');
        chooseAccent(btn.dataset.accent);
    });
    $native.addEventListener('input', () => chooseAccent($native.value));
    $hex.addEventListener('input', () => setPending($hex.value));

    $save.addEventListener('click', async () => {
        if ($save.disabled) return;
        const entered = $hex.value;
        const norm = normalizeHex(entered);
        if (!norm) { $hex.setAttribute('aria-invalid', 'true'); $status.textContent = 'کد رنگ شش‌رقمی معتبر وارد کن؛ مثلاً #7c5cff'; $hex.focus(); return; }
        const old = $saveLabel.textContent;
        $save.disabled = true;
        $saveLabel.textContent = 'در حال ذخیره…';
        try {
            const res = await call('brand_save', { method: 'POST', body: { accent: norm }, timeoutMs: 15000 });
            const o = res?.obj || {};
            const saved = normalizeHex(o.accent) || norm;
            brand.accent = saved;
            applyColor(saved);
            if ($hex.value === entered) {
                chooseAccent(saved);
                $status.textContent = 'برای همهٔ کاربران ذخیره شد';
            } else {
                setPending($hex.value);
            }
            try {
                const raw = localStorage.getItem('faoxima.brand');
                const cache = raw ? JSON.parse(raw) : {};
                cache.accent = saved;
                localStorage.setItem('faoxima.brand', JSON.stringify(cache));
            } catch (_) {  }
            try {
                const c = (window.__APP_CONFIG__ || {});
                if (c.brand) c.brand.accent = saved;
            } catch (_) {  }
            hapticNotify('success');
            toast('رنگ برای همهٔ کاربران ذخیره شد', 'success', 2800);
        } catch (err) {
            hapticNotify('error');
            $status.textContent = err.message || 'ذخیره انجام نشد؛ دوباره تلاش کن.';
            toast(err.message || 'خطا در ذخیره رنگ', 'error', 4000);
        } finally {
            $save.disabled = false;
            $saveLabel.textContent = old;
        }
    });

    const clearSearch = wireSettingsSearch(host);
    host.querySelector('#open-brand-preview').addEventListener('click', () => {
        if (brandSection.hidden) clearSearch();
        brandSection.open = true;
        preview.focus();
    });
    renderNotificationSection(host.querySelector('#admin-notification-host'));
    renderPreview();
}

function fmtRemainingHours(expiresAt) {
    const secs = Number(expiresAt) - Math.floor(Date.now() / 1000);
    if (secs <= 0) return null;
    const hrs = Math.ceil(secs / 3600);
    return hrs;
}

async function renderNotificationSection(host) {
    if (!host) return;

    host.innerHTML = `
        <p class="section-title">${icon('bell')} اعلان به کاربران</p>
        <p class="muted" style="font-size:13px">این پیام یک‌بار به‌صورت شناور برای همهٔ کاربران نمایش داده می‌شود و تا انقضا با آیکون زنگ قابل مشاهدهٔ مجدد است.</p>
        <div id="notif-current"></div>
        <div class="form-row mt-md">
            <label class="muted" style="font-size:12px" for="notif-message">متن اعلان</label>
            <textarea id="notif-message" maxlength="500" rows="3" placeholder="متن اعلان..."></textarea>
        </div>
        <div class="seg mt-sm" id="notif-duration-seg">
            <button type="button" class="seg-btn is-active" data-duration="24">۲۴ ساعت</button>
            <button type="button" class="seg-btn" data-duration="48">۴۸ ساعت</button>
            <button type="button" class="seg-btn" data-duration="custom">مدت دلخواه</button>
        </div>
        <div class="form-row mt-sm" id="notif-custom-row" style="display:none">
            <label class="muted" style="font-size:12px" for="notif-custom-minutes">مدت به دقیقه</label>
            <input id="notif-custom-minutes" type="number" inputmode="numeric" min="1" step="1" placeholder="مثلاً ۹۰" />
        </div>
        <button id="notif-save" type="button" class="btn btn-primary btn-block mt-sm">
            ${icon('bell', 'class="ico ico-leading"')}
            <span class="notif-save-label">ارسال اعلان</span>
        </button>
        <div class="row-spread mt-md" style="align-items:center">
            <p class="muted" style="font-size:12px;margin:0">اعلان‌های اخیر</p>
            <button id="notif-manage-refresh" type="button" class="btn btn-ghost" style="padding:4px 10px;font-size:12px">
                ${icon('refresh', 'class="ico ico-leading"')}
                <span>به‌روزرسانی</span>
            </button>
        </div>
        <div id="notif-manage-list" class="mt-sm"></div>
    `;

    const $current = host.querySelector('#notif-current');
    const $message = host.querySelector('#notif-message');
    const $seg = host.querySelector('#notif-duration-seg');
    const $save = host.querySelector('#notif-save');
    const $saveLabel = $save.querySelector('.notif-save-label');
    const $manageList = host.querySelector('#notif-manage-list');
    const $manageRefresh = host.querySelector('#notif-manage-refresh');
    const $customRow = host.querySelector('#notif-custom-row');
    const $customMinutes = host.querySelector('#notif-custom-minutes');
    let duration = 24;

    function renderCurrent(notif) {
        if (!notif) {
            $current.innerHTML = `<p class="muted" style="font-size:12px">اعلان فعالی وجود ندارد.</p>`;
            return;
        }
        const hrs = fmtRemainingHours(notif.expires_at);
        $current.innerHTML = `
            <div class="callout mt-sm" style="gap:10px">
                ${icon('bell', 'style="width:18px;height:18px;flex-shrink:0"')}
                <div style="flex:1;min-width:0">
                    <p style="margin:0;font-size:12px;color:var(--text-muted)">اعلان فعال — ${hrs ? `تا ${hrs} ساعت دیگر` : 'در حال انقضا'}</p>
                    <p style="margin:4px 0 0;font-size:13px">${escapeHtml(notif.message)}</p>
                </div>
            </div>
        `;
    }

    function fmtNotifDate(unixSeconds) {
        try {
            return new Intl.DateTimeFormat('fa-IR', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(unixSeconds * 1000));
        } catch (_) {
            return '';
        }
    }

    function renderManageList(notifications) {
        if (!notifications.length) {
            $manageList.innerHTML = `<p class="muted" style="font-size:12px">اعلانی برای نمایش وجود ندارد.</p>`;
            return;
        }
        $manageList.innerHTML = notifications.map((n) => `
            <div class="callout mt-sm" style="gap:10px;align-items:center" data-notif-id="${n.id}">
                <div style="flex:1;min-width:0">
                    <p style="margin:0;font-size:11px;color:var(--text-muted);direction:rtl;text-align:right;unicode-bidi:isolate">${escapeHtml(fmtNotifDate(n.created_at))}</p>
                    <p style="margin:4px 0 0;font-size:13px;white-space:pre-wrap">${escapeHtml(n.message)}</p>
                </div>
                <button type="button" class="notif-delete-btn" data-id="${n.id}" aria-label="حذف اعلان">
                    ${icon('trash')}
                </button>
            </div>
        `).join('');
    }

    async function loadManageList() {
        $manageList.innerHTML = `<p class="muted" style="font-size:12px">در حال بارگذاری…</p>`;
        try {
            const res = await call('notification_recent');
            renderManageList(res?.obj?.notifications || []);
        } catch (err) {
            $manageList.innerHTML = `<p class="muted" style="font-size:12px">خطا در بارگذاری اعلان‌ها.</p>`;
        }
    }

    $manageList.addEventListener('click', async (e) => {
        const btn = e.target.closest('.notif-delete-btn');
        if (!btn || btn.disabled) return;
        const id = Number(btn.dataset.id);
        if (!id) return;

        btn.disabled = true;
        try {
            await call('notification_delete', { method: 'POST', body: { id }, timeoutMs: 15000 });
            hapticNotify('success');
            toast('اعلان حذف شد', 'success', 2200);
            const row = btn.closest('[data-notif-id]');
            if (row) row.remove();
            if (!$manageList.querySelector('[data-notif-id]')) {
                renderManageList([]);
            }
            try {
                const res = await call('notification_info');
                renderCurrent(res?.obj?.notification || null);
            } catch (_) {  }
        } catch (err) {
            hapticNotify('error');
            toast(err.message || 'خطا در حذف اعلان', 'error', 3500);
            btn.disabled = false;
        }
    });

    $manageRefresh.addEventListener('click', () => {
        hapticImpact('light');
        loadManageList();
    });

    try {
        const res = await call('notification_info');
        renderCurrent(res?.obj?.notification || null);
    } catch (_) {
        renderCurrent(null);
    }

    loadManageList();

    $seg.addEventListener('click', (e) => {
        const btn = e.target.closest('[data-duration]');
        if (!btn) return;
        hapticImpact('light');
        duration = btn.dataset.duration === 'custom' ? 'custom' : (Number(btn.dataset.duration) || 24);
        $seg.querySelectorAll('[data-duration]').forEach((b) => b.classList.toggle('is-active', b === btn));
        $customRow.style.display = duration === 'custom' ? '' : 'none';
    });

    $save.addEventListener('click', async () => {
        if ($save.disabled) return;
        const message = ($message.value || '').trim();
        if (!message) { toast('متن اعلان را وارد کنید', 'error', 3000); return; }

        const body = { message };
        if (duration === 'custom') {
            const minutes = Math.floor(Number($customMinutes.value));
            if (!Number.isFinite(minutes) || minutes <= 0) {
                toast('مدت دلخواه باید یک عدد صحیح مثبت باشد', 'error', 3000);
                return;
            }
            body.duration_minutes = minutes;
        } else {
            body.duration = duration;
        }

        const old = $saveLabel.textContent;
        $save.disabled = true;
        $saveLabel.textContent = 'در حال ارسال…';
        try {
            const res = await call('notification_save', { method: 'POST', body, timeoutMs: 15000 });
            const o = res?.obj || {};
            renderCurrent(o.notification || null);
            $message.value = '';
            hapticNotify('success');
            toast(o.message || 'اعلان با موفقیت ارسال شد', 'success', 2800);
            loadManageList();
        } catch (err) {
            hapticNotify('error');
            toast(err.message || 'خطا در ارسال اعلان', 'error', 4000);
        } finally {
            $save.disabled = false;
            $saveLabel.textContent = old;
        }
    });
}

function renderBrandFields(host, brand, onChange) {
    host.innerHTML = `
        <div class="brand-editor-layout">
            <div class="brand-editor-fields">
                <div class="form-row">
                    <label class="muted" for="brand-mark-input">حروف نشان (۱ تا ۲ کاراکتر)</label>
                    <input id="brand-mark-input" type="text" maxlength="2" placeholder="M" dir="auto" />
                </div>
                <div class="form-row">
                    <label class="muted" for="brand-title-input">عنوان برند در کنار نشان (۱ تا ۱۰ کاراکتر)</label>
                    <input id="brand-title-input" type="text" maxlength="10" placeholder="مثلاً Faoxima" dir="auto" />
                </div>
                <button id="brand-save-btn" type="button" class="btn btn-primary btn-block mt-sm">
                    ${icon('check', 'class="ico ico-leading"')}
                    <span class="brand-save-label">ذخیره نشان</span>
                </button>
            </div>
            <section class="brand-preview-panel" aria-labelledby="brand-preview-title"></section>
        </div>
        <div class="brand-editor-logo">
            <h3>لوگو (اختیاری)</h3>
            <p class="muted">انتخاب تصویر یا حذف لوگو فوراً تغییر را ذخیره می‌کند.</p>
            <div class="brand-editor-logo-actions">
                <input id="brand-logo-file" type="file" accept="image/*" hidden />
                <button id="brand-logo-pick" type="button" class="btn btn-ghost">
                    ${icon('download', 'class="ico ico-leading"')}
                    <span>انتخاب تصویر</span>
                </button>
                <button id="brand-logo-clear" type="button" class="btn btn-ghost" hidden>
                    ${icon('close', 'class="ico ico-leading"')}
                    <span>حذف لوگو</span>
                </button>
            </div>
            <p class="muted mt-sm">PNG/JPG/WebP — حداکثر ۴ مگابایت. اندازهٔ نهایی ۲۵۶×۲۵۶ پیکسل.</p>
        </div>
    `;

    const $mark = host.querySelector('#brand-mark-input');
    const $title = host.querySelector('#brand-title-input');
    const $save = host.querySelector('#brand-save-btn');
    const $saveLabel = $save.querySelector('.brand-save-label');
    $mark.value = brand.mark;
    $title.value = brand.title;
    $mark.addEventListener('input', onChange);
    $title.addEventListener('input', onChange);

    $save.addEventListener('click', async () => {
        if ($save.disabled) return;
        const enteredMark = $mark.value;
        const enteredTitle = $title.value;
        const mark = enteredMark.trim();
        const title = enteredTitle.trim();
        if (title.length < 1 || title.length > 10) {
            toast('عنوان برند باید بین ۱ تا ۱۰ کاراکتر باشد', 'error', 3000);
            return;
        }
        const old = $saveLabel.textContent;
        $save.disabled = true;
        $saveLabel.textContent = 'در حال ذخیره…';
        try {
            const res = await call('brand_save', { method: 'POST', body: { mark, title }, timeoutMs: 15000 });
            const obj = res?.obj || {};
            brand.mark = obj.mark ?? mark;
            brand.title = obj.title ?? title;
            if ($mark.value === enteredMark) $mark.value = brand.mark;
            if ($title.value === enteredTitle) $title.value = brand.title;
            applyBrand(brand);
            onChange();
            hapticNotify('success');
            toast(obj.message || 'نشان ذخیره شد', 'success', 2500);
        } catch (err) {
            hapticNotify('error');
            toast(err.message || 'خطا در ذخیره نشان', 'error', 4000);
        } finally {
            $save.disabled = false;
            $saveLabel.textContent = old;
        }
    });

    const $file = host.querySelector('#brand-logo-file');
    const $pick = host.querySelector('#brand-logo-pick');
    const $pickLabel = $pick.querySelector('span');
    const $clear = host.querySelector('#brand-logo-clear');
    let writingLogo = false;

    function updateLogoControls() {
        $clear.hidden = !['custom', 'default'].includes(brand.avatar_state);
    }

    async function saveLogo(file) {
        if (writingLogo) return;
        writingLogo = true;
        const button = file ? $pick : $clear;
        const moveFocus = button === document.activeElement;
        const oldLabel = $pickLabel.textContent;
        $pick.disabled = $clear.disabled = true;
        if (file) $pickLabel.textContent = 'در حال آپلود…';
        try {
            const form = new FormData();
            if (file) form.append('logo', file);
            else form.append('clear', '1');
            const obj = await uploadBrandLogoForm(form);
            for (const key of ['avatar_state', 'logo_url', 'is_default_logo', 'has_custom_logo']) {
                if (Object.hasOwn(obj, key)) brand[key] = obj[key];
            }
            applyBrand(brand);
            updateLogoControls();
            onChange();
            if (file) hapticNotify('success');
            toast(file ? obj.message || 'لوگو ذخیره شد' : 'لوگو حذف شد', 'success', file ? 2500 : 2000);
        } catch (err) {
            if (file) hapticNotify('error');
            toast(err.message || (file ? 'خطا در آپلود لوگو' : 'خطا در حذف لوگو'), 'error', 4000);
        } finally {
            writingLogo = false;
            $pick.disabled = $clear.disabled = false;
            $pickLabel.textContent = oldLabel;
            if (moveFocus && host.isConnected && document.activeElement === document.body) {
                (button.hidden ? $pick : button).focus();
            }
        }
    }

    updateLogoControls();
    $pick.addEventListener('click', () => $file.click());
    $file.addEventListener('change', async () => {
        const f = $file.files && $file.files[0];
        if (!f) return;
        if (f.size > 4 * 1024 * 1024) {
            toast('حجم فایل نباید بیشتر از ۴ مگابایت باشد', 'error', 4000);
            $file.value = '';
            return;
        }
        await saveLogo(f);
        $file.value = '';
    });
    $clear.addEventListener('click', () => saveLogo(null));
    return { mark: $mark, title: $title };
}

async function uploadBrandLogoForm(formData) {
    const apiUrl = (window.__APP_CONFIG__ || {}).apiUrl || '';
    const tok = getToken();
    const res = await fetch(`${apiUrl}/miniapp.php?actions=brand_upload_logo`, {
        method: 'POST',
        headers: { 'Authorization': 'Bearer ' + (tok || '') },
        body: formData,
    });
    let envelope = null;
    try { envelope = await res.json(); } catch (_) {}
    if (!res.ok || !envelope || !envelope.status) {
        const msg = (envelope && envelope.msg) || `Upload failed (${res.status})`;
        throw new Error(msg);
    }
    return envelope.obj || {};
}
