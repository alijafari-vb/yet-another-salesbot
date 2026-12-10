import { escapeHtml, skeletonList } from './utils.js?v=0.0.53';
import { icon } from './icons.js?v=0.0.52';

const states = {
    loading: { icon: 'clock', title: 'در حال بارگذاری گفتگو' },
    unavailable: { icon: 'info', title: 'تیکت در دسترس نیست', detail: 'از فهرست تیکت‌ها یک گفتگو انتخاب کنید.' },
    error: { icon: 'alert', title: 'گفتگو بارگذاری نشد', detail: 'برای دریافت دوبارهٔ پیام‌ها تلاش کنید.' },
};

export function threadReadState(state) {
    const { icon: symbol, title, detail } = states[state];
    return `
        <section class="tk-thread-state" data-thread-state="${state}">
            ${icon(symbol, 'class="ico"')}
            <div role="${state === 'error' ? 'alert' : 'status'}">
                <h1 id="tk-thread-title" tabindex="-1">${title}</h1>
                ${detail ? `<p>${detail}</p>` : ''}
            </div>
            ${state === 'loading' ? `<div aria-hidden="true">${skeletonList(3)}</div>` : ''}
            ${state === 'error' ? '<button type="button" class="btn btn-ghost" id="tk-thread-retry">تلاش مجدد</button>' : ''}
            ${state === 'unavailable' ? '<a href="#/tickets" class="btn btn-ghost">فهرست تیکت‌ها</a>' : ''}
        </section>
    `;
}

function receiptIcons(seen) {
    return icon('check', 'class="ico"') + (seen ? icon('check', 'class="ico tk-receipt-2"') : '');
}

const receiptLabel = seen => seen ? 'دیده‌شده توسط پشتیبانی' : 'ارسال شده';

function reactionsMarkup(reactions) {
    if (!Array.isArray(reactions) || !reactions.length) return '';
    return `<div class="tk-reactions" role="group" aria-label="واکنش‌ها">${reactions.map(r => `
        <span class="tk-reaction-chip${r.mine ? ' is-mine' : ''}" data-emoji="${escapeHtml(r.emoji)}">${escapeHtml(r.emoji)}${r.mine ? '<span class="tk-sr-only"> (واکنش شما)</span>' : ''}</span>
    `).join('')}</div>`;
}

export function updateThreadMessage(row, before, after) {
    if (after.seen !== before.seen) {
        before.seen = after.seen;
        const receipt = row?.querySelector('.tk-receipt');
        if (receipt) {
            receipt.classList.toggle('is-seen', !!after.seen);
            receipt.title = receiptLabel(after.seen);
            receipt.querySelector('.tk-sr-only').textContent = receiptLabel(after.seen);
            receipt.querySelector('[aria-hidden]').innerHTML = receiptIcons(after.seen);
        }
    }
    if (JSON.stringify(before.reactions || []) !== JSON.stringify(after.reactions || [])) {
        before.reactions = after.reactions;
        if (row) {
            row.querySelector('.tk-reactions')?.remove();
            row.querySelector('.tk-bubble').insertAdjacentHTML('afterend', reactionsMarkup(after.reactions));
        }
    }
}

function messageMarkup(message, timeLabel) {
    const support = message.sender === 'admin';
    const who = support ? 'پشتیبانی' : 'شما';
    const id = escapeHtml(String(message.id));
    const media = Array.isArray(message.media) ? message.media : [];
    return `
        <li class="tk-bubble-row ${support ? 'is-support' : 'is-self'}" data-msg-id="${id}">
            <article class="tk-bubble-wrap" aria-label="پیام ${who}">
                <div class="tk-bubble">
                    <p class="tk-message-author">${who}</p>
                    ${message.reply_to ? `<blockquote class="tk-quote" dir="auto">${escapeHtml((message.reply_to.body || '').slice(0, 120) || 'پیوست')}</blockquote>` : ''}
                    ${message.body ? `<p dir="auto" class="tk-message-text">${escapeHtml(message.body)}</p>` : ''}
                    ${media.length ? `<div class="tk-message-media">${media.map((item, index) => `
                        <button type="button" class="tk-thumb" data-media-id="${id}" data-media-idx="${index}"
                            data-media-type="${escapeHtml(item.type || 'photo')}" aria-label="باز کردن پیوست ${index + 1}" aria-busy="true">
                            ${icon('clock', 'class="ico"')}
                        </button>`).join('')}</div>` : ''}
                    <div class="tk-message-meta">
                        <bdi title="${escapeHtml(message.time || '')}">${escapeHtml(timeLabel)}</bdi>
                        ${support ? '' : `<span class="tk-receipt${message.seen ? ' is-seen' : ''}" title="${receiptLabel(message.seen)}">
                            <span class="tk-sr-only">${receiptLabel(message.seen)}</span><span class="tk-receipt-icons" aria-hidden="true">${receiptIcons(message.seen)}</span>
                        </span>`}
                    </div>
                </div>
                ${reactionsMarkup(message.reactions)}
                <div class="tk-msg-actions">
                    ${support ? '<button type="button" class="tk-msg-action-btn" data-act="react" title="واکنش" aria-label="واکنش به پیام" aria-expanded="false">🙂</button>' : ''}
                    <button type="button" class="tk-msg-action-btn" data-act="reply" title="پاسخ" aria-label="پاسخ به پیام">${icon('send', 'class="ico"')}</button>
                    <button type="button" class="tk-msg-action-btn" data-act="copy" title="کپی" aria-label="کپی پیام">${icon('copy', 'class="ico"')}</button>
                </div>
            </article>
        </li>`;
}

export function threadMarkup(data, messages, meta, formatTime) {
    return `
        <header class="tk-thread-heading">
            <div>
                <h1 id="tk-thread-title" dir="auto" tabindex="-1">${escapeHtml(data.subject || data.department)}</h1>
                <div class="tk-thread-meta"><bdi class="mono">#${escapeHtml(data.tracking)}</bdi><bdi>${escapeHtml(data.department)}</bdi></div>
            </div>
            <span class="badge tk-status ${meta.cls}">${icon(meta.ic, 'class="ico"')} ${escapeHtml(meta.text)}</span>
        </header>
        <div class="tk-conversation">
            <h2 id="tk-conversation-title">پیام‌ها</h2>
            ${messages.length ? `<div id="tk-msgs" tabindex="0" role="region" aria-labelledby="tk-conversation-title">
                <ol class="tk-message-list" role="list">${messages.map(m => messageMarkup(m, formatTime(m.time))).join('')}</ol>
            </div>` : '<p class="tk-thread-empty" role="status">هنوز پیامی در این گفتگو نیست.</p>'}
        </div>
        ${data.open ? `<section class="tk-composer" aria-labelledby="tk-composer-title">
            <div class="tk-composer-heading"><h2 id="tk-composer-title">ارسال پاسخ</h2><span id="tk-attachment-hint">عکس یا ویدیو تا ۵ مورد</span></div>
            <div id="tk-reply-preview" class="tk-reply-preview hidden"></div>
            <label class="tk-sr-only" for="tk-reply">متن پاسخ</label>
            <textarea id="tk-reply" rows="2" maxlength="2000" placeholder="پیامت را بنویس…" dir="auto"></textarea>
            <div id="tk-reply-file-wrap" class="tk-upload-wrap"></div>
            <div class="tk-composer-actions">
                <button type="button" id="tk-reply-add-file" class="btn btn-ghost" aria-describedby="tk-attachment-hint">${icon('plus')}<span class="tk-add-file-label">پیوست</span></button>
                <button id="tk-reply-send" type="button" class="btn btn-primary">${icon('send')}<span class="tk-reply-label">ارسال پاسخ</span></button>
            </div>
            <button id="tk-close" type="button" class="tk-close-link">${icon('check')} بستن تیکت</button>
        </section>` : `<div class="tk-closed-note">${icon('checkCircle')}<div><b>این گفتگو بسته شده</b><p>تا زمانی که پشتیبانی آن را باز نکند، امکان ارسال پاسخ نیست.</p></div></div>`}
    `;
}
