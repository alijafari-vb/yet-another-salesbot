const content = document.querySelector('#content');
const dialog = document.querySelector('#dialog');
const form = document.querySelector('#action-form');
const localized = new Intl.NumberFormat('fa-IR');
const orders = [
  { id: 'YS-1042', label: 'خرید اشتراک خانوادگی', service: 'family', billed: 780000, received: 500000 },
  { id: 'YS-1008', label: 'تمدید اشتراک شخصی', service: 'personal', billed: 420000, received: 420000 },
  { id: 'YS-0983', label: 'افزایش ۲۰ گیگابایت', service: 'family', billed: 180000, received: 0 },
];
const receipts = [];
const services = {
  family: { name: 'اشتراک خانوادگی', display: 'family-demo', remote: '۴۲۷۱', expires: '۲۸ آذر ۱۴۰۵', used: 68, capacity: 100 },
  personal: { name: 'اشتراک شخصی', display: 'personal-demo', remote: '۴۱۲۴', expires: '۱۲ دی ۱۴۰۵', used: 14, capacity: 50 },
};
const queue = [
  { id: 'YS-1041', title: 'پرداخت در انتظار تأیید', detail: 'نتیجه پرداخت از درگاه دریافت نشده است.', state: 'انتظار', kind: 'wait' },
  { id: 'YS-1038', title: 'تحویل پس از پرداخت', detail: 'پرداخت تأیید شده است. وضعیت تحویل در Rebecca باید بررسی شود.', state: 'نیاز به بررسی', kind: 'info' },
  { id: 'YS-1012', title: 'تطبیق هویت اشتراک قدیمی', detail: 'مدرک اتصال این اشتراک به شناسه ثابت هنوز کافی نیست.', state: 'هویت نامشخص', kind: 'info' },
];
const routes = { person: 'پرونده مشتری', subscription: 'اشتراک و تمدید', queue: 'صف پیگیری', checkout: 'خرید مشتری' };
let selected = 'family';
let checkoutMethod;
const requestedRenewals = new Set();
let action;
let opener;
let toastTimer;

const count = (value) => localized.format(value);
const amount = (value) => count(value) + ' تومان';
const due = (order) => order.billed - order.received;
const status = (order) => {
  if (due(order) === 0) return '<span class="badge good">تسویه شده</span>';
  return '<span class="badge wait">' + (order.received ? 'پرداخت ناقص' : 'پرداخت نشده') + '</span>';
};
const metric = (label, value, unit) => `<div class="metric"><dt>${label}</dt><dd class="num">${count(value)} <small>${unit}</small></dd></div>`;

function orderTable(rows) {
  return `<table>
    <thead><tr><th scope="col">سفارش</th><th scope="col">مبلغ</th><th scope="col">دریافت</th><th scope="col">مانده</th><th scope="col">وضعیت</th></tr></thead>
    <tbody>${rows.map((order) => `<tr>
      <td data-label="سفارش"><strong>${order.label}</strong><div class="meta"><bdi>${order.id}</bdi></div></td>
      <td data-label="مبلغ" class="num">${count(order.billed)}</td>
      <td data-label="دریافت" class="num">${count(order.received)}</td>
      <td data-label="مانده" class="num ${due(order) ? 'money-alert' : ''}">${count(due(order))}</td>
      <td data-label="وضعیت">${status(order)}</td>
    </tr>`).join('')}</tbody>
  </table>`;
}

function personView() {
  const debt = orders.reduce((total, order) => total + due(order), 0);
  const receiptsTotal = orders.reduce((total, order) => total + order.received, 0);
  return `<section class="line title-row">
    <div class="title-person"><div class="avatar" aria-hidden="true">ن‌ر</div><div><h1>نسترن رضایی</h1><p class="meta">شناسه مشتری <bdi>CU-0208</bdi></p></div></div>
    <div class="actions"><button type="button" class="primary" data-action="sale">ثبت فروش دستی</button>
    <button type="button" class="secondary" data-action="receipt">ثبت دریافت</button></div>
  </section>
  <dl class="hero">${metric('مانده بدهی مشتری', debt, 'تومان')}${metric('دریافت‌شده', receiptsTotal, 'تومان')}${metric('سفارش باز', orders.filter(due).length, 'سفارش')}</dl>
  <div class="grid">
    <section class="card"><div class="line card-head"><h2>سفارش‌ها</h2><span class="meta">مبالغ به تومان</span></div>${orderTable(orders)}</section>
    <div>
      <section class="card"><div class="card-head"><h2>اشتراک‌ها</h2></div>
        <ul class="subscription-list">${Object.entries(services).map(([key, service]) => `<li><a href="#subscription" data-service="${key}">
          <div><h3>${service.name}</h3><div class="meta">انقضا ${service.expires}</div></div><span class="badge good">فعال</span></a></li>`).join('')}</ul>
      </section>
      <section class="card"><div class="card-head"><h2>تاریخچه دریافت</h2></div>
        <div class="card-body"><ul class="activity">
          ${receipts.map((receipt) => `<li><strong>${receipt.reversed ? 'ابطال دریافت' : 'ثبت دریافت'} · ${amount(receipt.value)}</strong>
            <p class="meta"><bdi>${receipt.order.id}</bdi> · ${receipt.method}</p>
            ${receipt.reversed ? '' : `<button class="quiet" type="button" data-action="reverse" data-receipt="${receipt.id}">ابطال دریافت</button>`}</li>`).join('')}
          <li><strong>دریافت ${amount(500000)}</strong><p class="meta">۲۷ آبان · <bdi>YS-1042</bdi></p></li>
        </ul></div>
      </section>
    </div>
  </div>`;
}

function subscriptionView() {
  const service = services[selected];
  return `<a href="#person" class="back">→ بازگشت به پرونده مشتری</a>
    <section class="line title-row"><div><h1>${service.name}</h1>
    <p class="meta"><bdi>${service.display}</bdi> · شناسه ثابت <bdi>${service.remote}</bdi></p></div>
    <button type="button" class="primary" data-action="renewal">بررسی تمدید</button></section>
    <dl class="hero">${metric('مصرف', service.used, 'گیگابایت')}${metric('سقف', service.capacity, 'گیگابایت')}
    <div class="metric"><dt>انقضا</dt><dd>${service.expires}</dd></div></dl>
    <div class="grid">
      <section class="card"><div class="line card-head"><h2>گردش اشتراک</h2><span class="meta">مبالغ به تومان</span></div>
      ${orderTable(orders.filter((order) => order.service === selected))}</section>
      <section class="card"><div class="card-head"><h2>وضعیت سرویس</h2></div><div class="card-body">
      <div class="line"><strong>حجم باقی‌مانده</strong><span class="num">${count(service.capacity - service.used)} گیگابایت</span></div>
      <progress class="meter" aria-label="حجم مصرف‌شده" value="${service.used}" max="${service.capacity}"></progress>
      <span class="badge good">فعال</span>
      ${requestedRenewals.has(selected) ? '<p class="note">درخواست آزمایشی در صف پیگیری ثبت شد. تاریخ انقضا پس از تحویل تغییر می‌کند.</p>' : ''}
      </div></section>
    </div>`;
}

function queueView() {
  return `<section class="line title-row"><div><h1>صف پیگیری</h1>
    <p class="meta">پرداخت، تحویل و هویت اشتراک</p></div>
    <div class="field"><label for="queue-filter">وضعیت</label> <select id="queue-filter"><option value="all">همه</option><option value="wait">انتظار</option><option value="info">نیاز به بررسی</option></select></div></section>
    <section class="card"><div class="card-head"><h2>موارد باز</h2></div>
    ${queue.map((item) => `<article class="queue-row" data-kind="${item.kind}"><div>
    <h3>${item.title}</h3><p class="meta"><bdi>${item.id}</bdi> · ${item.detail}</p></div><span class="badge ${item.kind}">${item.state}</span></article>`).join('')}
    </section>`;
}

function checkoutView() {
  if (checkoutMethod) {
    const instructions = checkoutMethod === 'card'
      ? 'برای پرداخت کارت به کارت، سفارش در انتظار بررسی دریافت است.'
      : 'نتیجه پرداخت هنوز از درگاه دریافت نشده است. همین سفارش را پیگیری کنید.';
    return `<section class="summary"><section class="title-row"><h1>در انتظار تأیید پرداخت</h1>
      <p class="meta">کد پیگیری <bdi>YS-1041</bdi></p></section>
      <div class="card card-body"><span class="badge wait">در انتظار</span>
      <p class="note">${instructions}</p>
      <button class="primary" type="button" data-action="track">پیگیری همین سفارش</button></div></section>`;
  }
  return `<section class="summary"><section class="title-row"><h1>مرور و پرداخت</h1><p class="meta">خرید اشتراک شخصی</p></section>
    <form id="checkout-form" class="card"><div class="line card-head"><h2>پلن ۳۰ روزه</h2><span class="badge info">۵۰ گیگابایت</span></div>
    <div class="card-body"><div class="line"><span>قیمت پلن</span><strong class="num">${amount(420000)}</strong></div>
    <fieldset><legend>روش پرداخت</legend>
      <label class="option"><input type="radio" name="payment" value="bank" checked> درگاه بانکی</label>
      <label class="option"><input type="radio" name="payment" value="card"> کارت به کارت</label>
    </fieldset>
    <div class="line"><strong>مبلغ قابل پرداخت</strong><strong class="num">${amount(420000)}</strong></div>
    <button class="primary" type="submit">ادامه پرداخت آزمایشی</button></div></form></section>`;
}

function currentRoute() {
  const route = location.hash.slice(1);
  return Object.hasOwn(routes, route) ? route : 'person';
}

function render() {
  const route = currentRoute();
  const views = { person: personView, subscription: subscriptionView, queue: queueView, checkout: checkoutView };
  content.innerHTML = views[route]();
  document.querySelector('#breadcrumb').textContent = 'میز فروش / ' + routes[route];
  document.querySelectorAll('.nav a').forEach((link) => {
    if (link.hash === '#' + route) link.setAttribute('aria-current', 'page');
    else link.removeAttribute('aria-current');
  });
}

function notify(message) {
  const toast = document.querySelector('.toast');
  toast.hidden = false;
  toast.textContent = message;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { toast.hidden = true; }, 3400);
}

function showDialog(kind, trigger) {
  const fields = document.querySelector('#fields');
  const serviceOptions = Object.entries(services).map(([key, service]) => `<option value="${key}">${service.name}</option>`).join('');
  const orderOptions = orders.filter(due).map((order) => `<option value="${order.id}">${order.label} · ${order.id}</option>`).join('');
  const views = {
    sale: ['ثبت فروش دستی', 'ثبت سفارش', `<label class="field">اشتراک <select name="service">${serviceOptions}</select></label>
      <label class="field">مبلغ توافق‌شده به تومان <input name="amount" type="number" inputmode="numeric" min="1" max="1000000000" step="1" required></label>`],
    receipt: ['ثبت دریافت', 'ثبت دریافت', `<div class="field"><label for="receipt-order">سفارش</label> <select id="receipt-order" name="order" required>${orderOptions || '<option value="">سفارش بازی وجود ندارد</option>'}</select></div>
      <label class="field">مبلغ به تومان <input name="amount" type="number" inputmode="numeric" min="1" step="1" required></label>
      <label class="field">روش دریافت <select name="method"><option>واریز بانکی</option><option>نقدی</option></select></label>
      <dl class="receipt-preview" aria-live="polite">
        <div><dt>مانده فعلی سفارش</dt><dd id="receipt-balance"></dd></div>
        <div><dt>مانده پس از دریافت</dt><dd id="receipt-result"></dd></div>
      </dl>`],
    reverse: ['ابطال دریافت', 'تأیید ابطال', '<p class="note">مانده سفارش به اندازه این دریافت افزایش می‌یابد و سابقه ابطال در پرونده می‌ماند.</p>'],
    renewal: ['پیش‌نمایش تمدید', 'ثبت درخواست آزمایشی', `<p class="note">تمدید ۳۰ روزه برای ${services[selected].name} · ${amount(420000)}. اعمال تمدید به تأیید پرداخت و تحویل وابسته است.</p>`],
  };
  const [title, button, html] = views[kind];
  action = kind;
  opener = trigger;
  document.querySelector('#dialog-title').textContent = title;
  document.querySelector('#submit-label').textContent = button;
  document.querySelector('#submit-label').disabled = kind === 'receipt' && !orderOptions;
  document.querySelector('#form-error').textContent = '';
  fields.innerHTML = html;
  if (kind === 'receipt') refreshReceiptPreview();
  dialog.showModal();
}

function selectedOrder(id) {
  return orders.find((order) => order.id === id);
}

function refreshReceiptPreview() {
  const order = selectedOrder(form.elements.order.value);
  const entered = form.elements.amount.valueAsNumber;
  const balance = order ? due(order) : null;
  document.querySelector('#receipt-balance').textContent = balance === null ? '—' : amount(balance);
  document.querySelector('#receipt-result').textContent = balance !== null && Number.isInteger(entered) && entered > 0 && entered <= balance
    ? amount(balance - entered)
    : '—';
}

function applyAction(data) {
  const value = Number(data.get('amount'));
  if (action === 'sale') {
    orders.unshift({ id: 'YS-' + (1050 + orders.length), label: 'فروش دستی', service: data.get('service'), billed: value, received: 0 });
    return 'سفارش آزمایشی ثبت شد.';
  }
  if (action === 'receipt') {
    const order = selectedOrder(data.get('order'));
    if (!order || !Number.isInteger(value) || value <= 0 || value > due(order)) return '';
    order.received += value;
    receipts.unshift({ id: receipts.length + 1, order, value, method: data.get('method'), reversed: false });
    return 'دریافت آزمایشی ثبت شد.';
  }
  if (action === 'reverse') {
    const receipt = receipts.find((item) => item.id === Number(opener.dataset.receipt));
    receipt.order.received -= receipt.value;
    receipt.reversed = true;
    return 'ابطال آزمایشی ثبت شد.';
  }
  if (!requestedRenewals.has(selected)) {
    const id = 'YS-' + (1044 + requestedRenewals.size);
    requestedRenewals.add(selected);
    queue.unshift({ id, title: 'درخواست تمدید', detail: services[selected].name + ' · در انتظار تأیید پرداخت و تحویل.', state: 'انتظار', kind: 'wait' });
  }
  return 'درخواست آزمایشی تمدید ثبت شد.';
}

form.addEventListener('input', () => {
  if (action !== 'receipt') return;
  document.querySelector('#form-error').textContent = '';
  refreshReceiptPreview();
});

form.addEventListener('submit', (event) => {
  event.preventDefault();
  const message = applyAction(new FormData(form));
  if (!message) {
    document.querySelector('#form-error').textContent = 'مبلغ دریافت باید از صفر بیشتر و حداکثر برابر مانده این سفارش باشد.';
    form.elements.amount.focus();
    return;
  }
  dialog.close();
  render();
  const next = content.querySelector('[data-action="' + action + '"]') || content.querySelector('h1');
  next?.setAttribute('tabindex', '0');
  next?.focus();
  notify(message);
});

document.querySelectorAll('.close, .close-dialog').forEach((button) => {
  button.addEventListener('click', () => dialog.close());
});
dialog.addEventListener('close', () => {
  if (opener?.isConnected) opener.focus();
});
content.addEventListener('click', (event) => {
  const service = event.target.closest('[data-service]');
  if (service) selected = service.dataset.service;
  const trigger = event.target.closest('[data-action]');
  if (!trigger) return;
  if (trigger.dataset.action === 'track') {
    notify('در نمونه، سفارش YS-1041 همچنان در انتظار تأیید است.');
    return;
  }
  showDialog(trigger.dataset.action, trigger);
});
content.addEventListener('change', (event) => {
  if (event.target.id !== 'queue-filter') return;
  const value = event.target.value;
  content.querySelectorAll('[data-kind]').forEach((row) => {
    row.hidden = value !== 'all' && row.dataset.kind !== value;
  });
});
content.addEventListener('submit', (event) => {
  if (event.target.id !== 'checkout-form') return;
  event.preventDefault();
  checkoutMethod = new FormData(event.target).get('payment');
  render();
  content.focus();
});
window.addEventListener('hashchange', () => {
  document.querySelector('.toast').hidden = true;
  render();
  content.focus();
});
render();
