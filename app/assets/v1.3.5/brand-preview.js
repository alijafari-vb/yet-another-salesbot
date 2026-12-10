export function normalizeHex(value) {
    const match = /^#?([0-9a-f]{6})$/i.exec(String(value ?? '').trim());
    return match ? '#' + match[1].toLowerCase() : null;
}

function foreground(hex) {
    const channels = hex.slice(1).match(/../g).map(pair => parseInt(pair, 16) / 255);
    const linear = channels.map(value => value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4);
    const luminance = linear[0] * 0.2126 + linear[1] * 0.7152 + linear[2] * 0.0722;
    return luminance >= 0.179 ? '#000000' : '#ffffff';
}

export function mountBrandPreview(host, { mode, onReset }) {
    host.innerHTML = `
        <div class="brand-preview-heading">
            <h3 id="brand-preview-title" tabindex="-1">پیش‌نمایش برند</h3>
            <p class="brand-preview-status" role="status"></p>
        </div>
        <div class="brand-preview-actions">
            <div class="brand-preview-modes" role="group" aria-label="حالت پیش‌نمایش">
                <button type="button" class="btn btn-ghost" data-preview-choice="light">روشن</button>
                <button type="button" class="btn btn-ghost" data-preview-choice="dark">تاریک</button>
            </div>
            <button type="button" class="btn btn-ghost" data-preview-reset>بازنشانی پیش‌نویس</button>
        </div>
        <div class="brand-preview-canvas" role="group" aria-label="نمونهٔ سربرگ و طرح">
            <div class="brand-preview-header">
                <span class="brand-preview-avatar" aria-hidden="true">
                    <span data-preview-mark></span><img alt="" hidden />
                </span>
                <b data-preview-title dir="auto"></b>
            </div>
            <div class="brand-preview-catalog">
                <div>
                    <b>طرح ماهانه</b>
                    <small>۳۰ روز · ۲۰ گیگابایت</small>
                </div>
                <span class="brand-preview-sample-action">جزئیات</span>
            </div>
            <small class="brand-preview-fallback" hidden>حروف جایگزین لوگو <bdi></bdi></small>
        </div>
        <p class="brand-preview-help">طرح نمونه است. انتخاب روشن یا تاریک فقط همین پیش‌نمایش را تغییر می‌دهد.</p>
    `;

    const heading = host.querySelector('h3');
    const canvas = host.querySelector('.brand-preview-canvas');
    const status = host.querySelector('[role="status"]');
    const title = host.querySelector('[data-preview-title]');
    const mark = host.querySelector('[data-preview-mark]');
    const image = host.querySelector('img');
    const fallback = host.querySelector('.brand-preview-fallback');
    const fallbackText = fallback.querySelector('bdi');
    const buttons = [...host.querySelectorAll('[data-preview-choice]')];
    const reset = host.querySelector('[data-preview-reset]');
    const savedMode = mode === 'light' ? 'light' : 'dark';
    let previewMode = savedMode;
    let logoSource = '';
    let renderedAccent = '';
    let hasDraft = false;

    function showLogo(show) {
        image.hidden = !show;
        mark.hidden = show;
        fallback.hidden = !show;
    }

    function updateControls() {
        const message = hasDraft ? 'پیش‌نویس ذخیره‌نشده' : 'برند ذخیره‌شده';
        if (status.textContent !== message) status.textContent = message;
        canvas.dataset.previewMode = previewMode;
        for (const button of buttons) {
            button.setAttribute('aria-pressed', String(button.dataset.previewChoice === previewMode));
        }
        reset.disabled = !hasDraft && previewMode === savedMode;
    }

    image.addEventListener('load', () => showLogo(true));
    image.addEventListener('error', () => showLogo(false));
    for (const button of buttons) {
        button.addEventListener('click', () => {
            previewMode = button.dataset.previewChoice;
            updateControls();
        });
    }
    reset.addEventListener('click', () => {
        previewMode = savedMode;
        onReset();
        updateControls();
        heading.focus({ preventScroll: true });
    });
    updateControls();

    return {
        focus: () => heading.focus(),
        render(brand, dirty) {
            const name = brand.name?.trim() || 'Faoxima';
            const initials = brand.mark.trim() || Array.from(name)[0];
            const accent = normalizeHex(brand.accent) || '#7c5cff';
            title.textContent = brand.title.trim() || name;
            mark.textContent = initials;
            fallbackText.textContent = initials;
            if (accent !== renderedAccent) {
                canvas.style.setProperty('--brand-preview-accent', accent);
                canvas.style.setProperty('--brand-preview-on-accent', foreground(accent));
                renderedAccent = accent;
            }
            // The legacy header shows initials for the bundled default. Custom images arrive as raster data URIs.
            const source = brand.avatar_state === 'custom' ? brand.logo_url || '' : '';
            if (source !== logoSource) {
                logoSource = source;
                showLogo(false);
                if (/^data:image\/(?:png|jpeg|webp|gif);base64,[a-z0-9+/]+=*$/i.test(source)) image.src = source;
                else image.removeAttribute('src');
            }
            if (hasDraft !== dirty) {
                hasDraft = dirty;
                updateControls();
            }
        },
    };
}
