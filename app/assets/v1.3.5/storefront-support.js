import { escapeHtml } from './utils.js?v=0.0.52';

const listButton = '<button type="button" class="btn btn-ghost" data-section="tickets">همهٔ تیکت‌ها</button>';
const action = (name, value, label) => `<button type="button" class="btn btn-ghost" data-${name}="${escapeHtml(value)}">${label}</button>`;

function messageForm(ticket = '', invoice = '') {
    return `<form class="seller-message" data-ticket-form="${escapeHtml(ticket)}">
        ${ticket ? '' : '<label>موضوع<input class="seller-link" name="subject" required maxlength="160"></label>'}
        ${invoice ? `<p>شمارهٔ سفارش <bdi class="seller-order-id">${escapeHtml(invoice)}</bdi></p>` : ''}
        <label>متن پیام<textarea rows="4" class="seller-link" required maxlength="${invoice ? 3940 : 4000}" name="body"></textarea></label>
        <p class="muted">کد ورود، رمز یا لینک اشتراک را نفرستید.</p>
        <label>پیوست اختیاری · تصویر یا PDF تا یک مگابایت
            <input class="seller-link" type="file" name="file" accept="image/png,image/jpeg,image/webp,application/pdf"></label>
        <button type="submit" class="btn btn-primary">${ticket ? 'ارسال پاسخ' : 'ارسال تیکت'}</button>
    </form>`;
}

async function encodeFile(file) {
    if (!file.name) return undefined;
    if (!file.size || file.size > 1048576) throw Object.assign(new Error(), { status: 413 });
    const data = await file.arrayBuffer();
    let raw = '';
    for (let i = 0; i < data.byteLength; i += 8192) {
        raw += String.fromCharCode(...new Uint8Array(data.slice(i, i + 8192)));
    }
    return btoa(raw);
}

export function supportView(content, request, select) {
    const call = (query, body) => request({ tickets: 'customer', ...query }, body);
    const render = html => {
        select('tickets');
        content.innerHTML = `<article class="card seller-order"><div class="card-body">${html}</div></article>`;
    };

    async function list(after) {
        const page = await call(after ? { after } : {});
        render(`<h2>پشتیبانی</h2>
            <button type="button" class="btn btn-primary" data-new-ticket="">تیکت جدید</button>
            ${page.items.map(item => `<button type="button" class="plan" data-thread="${item.id}">
                <span class="plan-title">${escapeHtml(item.subject)}</span>
                <span>${item.closed ? 'بسته' : 'باز'}</span></button>`).join('') || '<p>هنوز تیکتی ندارید.</p>'}
            ${page.next ? action('ticket-page', page.next, 'تیکت‌های بیشتر') : ''}`);
    }

    async function thread(ticketId, after) {
        const data = await call({ ticketId, ...(after ? { after } : {}) });
        render(`<h2>${escapeHtml(data.subject)}</h2>
            ${data.messages.map(message => `<div class="seller-bubble ${message.author === 'seller' ? 'staff' : ''}">
                <strong>${message.author === 'seller' ? 'پشتیبانی' : 'شما'}</strong>
                <p>${escapeHtml(message.body)}</p>
                ${message.attachmentType ? `<a href="#attachment" data-file="${message.id}" data-for="${ticketId}">دریافت پیوست</a>` : ''}
            </div>`).join('')}
            ${data.next ? `<button type="button" class="btn btn-ghost" data-thread="${ticketId}" data-next="${data.next}">پیام‌های بعدی</button>` : ''}
            ${data.closed ? '<p>تیکت بسته شده است.</p>' : messageForm(ticketId)}
            ${action('thread', ticketId, 'به‌روزرسانی گفتگو')}
            ${!data.closed ? `<details class="seller-guide"><summary>بستن تیکت</summary>
                <p>پس از بستن، امکان ارسال پاسخ ندارید.</p>${action('close-ticket', ticketId, 'تأیید بستن')}</details>` : ''}
            ${listButton}`);
    }

    async function open(data) {
        if (data.newTicket !== undefined) {
            render(`<h2>تیکت جدید</h2>${messageForm('', data.newTicket)}${listButton}`);
        } else if (data.closeTicket) {
            await call({ ticketId: data.closeTicket }, { close: true });
            await thread(data.closeTicket);
        } else if (data.thread) {
            await thread(data.thread, data.next);
        } else if (data.file) {
            const file = await call({ ticketId: data.for, attachmentId: data.file });
            const download = document.createElement('a');
            download.href = URL.createObjectURL(file.blob);
            download.download = file.name;
            download.click();
            setTimeout(() => URL.revokeObjectURL(download.href), 30000);
        } else await list(data.ticketPage);
    }

    async function submit(form) {
        const ticketId = form.dataset.ticketForm;
        const values = new FormData(form);
        const invoice = form.querySelector('.seller-order-id')?.textContent;
        const body = values.get('body').trim();
        if (!body || (!ticketId && !values.get('subject').trim())) throw Object.assign(new Error(), { status: 400 });
        const attachment = await encodeFile(values.get('file'));
        // Keep the same id when the reply is lost. A changed payload must not silently duplicate a ticket.
        const id = form.dataset.messageId ||= crypto.randomUUID().replaceAll('-', '');
        await call(ticketId ? { ticketId } : {}, {
            id, attachment, body: invoice ? 'شمارهٔ سفارش ' + invoice + '\n' + body : body,
            ...(ticketId ? {} : { subject: values.get('subject').trim() }),
        });
        await thread(ticketId || id);
    }
    return { open, submit };
}
