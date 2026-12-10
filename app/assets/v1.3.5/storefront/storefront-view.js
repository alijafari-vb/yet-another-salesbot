import { readDisplayOffers, readPublicStore } from './public-store-contract.js';

const copy = {
    en: {
        mock: 'Demo catalog', title: 'Plans to explore', catalog: 'Plans', offer: 'Sample plan',
        intro: 'These sample plans and prices are for illustration only.',
        details: 'Plan details', currency: 'IRR', empty: 'There are no sample plans for this store.',
        missing: 'The sample plans are unavailable.', unavailable: 'Store unavailable',
        unavailableHelp: 'This storefront cannot be displayed right now.',
        loading: 'Loading storefront', loadHelp: 'Getting the store and its sample plans.',
        readError: 'The storefront could not be loaded', errorHelp: 'Try loading this store again.', retry: 'Try again',
    },
    fa: {
        mock: 'کاتالوگ نمونه', title: 'طرح‌ها در یک نگاه', catalog: 'طرح‌ها', offer: 'طرح نمونه',
        intro: 'طرح‌ها و قیمت‌های این کاتالوگ صرفاً نمونه‌اند.',
        details: 'جزئیات طرح', currency: 'ریال', empty: 'برای این فروشگاه طرح نمونه‌ای وجود ندارد.',
        missing: 'طرح‌های نمونه در دسترس نیستند.', unavailable: 'فروشگاه در دسترس نیست',
        unavailableHelp: 'در حال حاضر امکان نمایش این فروشگاه وجود ندارد.',
        loading: 'در حال بارگیری فروشگاه', loadHelp: 'اطلاعات فروشگاه و طرح‌های نمونه در حال دریافت‌اند.',
        readError: 'اطلاعات فروشگاه دریافت نشد', errorHelp: 'برای دریافت اطلاعات همین فروشگاه دوباره تلاش کن.', retry: 'تلاش دوباره',
    },
};

const numbers = {
    en: new Intl.NumberFormat('en', { maximumFractionDigits: 0 }),
    fa: new Intl.NumberFormat('fa', { maximumFractionDigits: 0 }),
};

function element(doc, tag, className = '', value) {
    const node = doc.createElement(tag);
    if (className) node.className = className;
    if (value !== undefined) node.textContent = value;
    return node;
}

function heading(doc, title) {
    const node = element(doc, 'h1');
    node.tabIndex = -1;
    node.append(element(doc, 'bdi', '', title));
    return node;
}

function offerCard(doc, offer, locale) {
    const labels = copy[locale];
    const card = element(doc, 'article', 'sf-card');
    const title = element(doc, 'h3');
    const description = element(doc, 'p', 'sf-description');
    title.append(element(doc, 'bdi', '', offer.name));
    description.append(element(doc, 'bdi', '', offer.description));

    const price = element(doc, 'p', 'sf-price');
    const amount = element(doc, 'bdi', 'sf-amount', numbers[locale].format(BigInt(offer.price.amount_minor)));
    price.append(amount, ' ', element(doc, 'span', 'sf-currency', labels.currency));

    const disclosure = element(doc, 'details', 'sf-details');
    const summary = element(doc, 'summary', '', labels.details);
    summary.setAttribute('aria-label', `${labels.details} — ${offer.name}`);
    const detailText = element(doc, 'p');
    detailText.append(element(doc, 'bdi', '', offer.details));
    disclosure.append(summary, detailText);
    card.append(element(doc, 'p', 'sf-label', labels.offer), title, description, price, disclosure);
    return card;
}

function catalog(doc, store, offers) {
    const labels = copy[store.locale];
    const section = element(doc, 'section', 'sf-catalog');
    section.setAttribute('aria-label', labels.catalog);
    section.append(element(doc, 'h2', '', labels.title), element(doc, 'p', 'sf-intro', labels.intro));

    if (!offers?.length) {
        section.append(element(doc, 'p', 'sf-message', offers === null ? labels.missing : labels.empty));
        return section;
    }

    const list = element(doc, 'ul', 'sf-grid');
    list.setAttribute('role', 'list');
    for (const offer of offers) {
        const item = element(doc, 'li');
        item.append(offerCard(doc, offer, store.locale));
        list.append(item);
    }
    section.append(list);
    return section;
}

function makeFrame(doc, language, theme, state) {
    const frame = element(doc, 'div', 'sf-root');
    frame.lang = language;
    frame.dir = language === 'fa' ? 'rtl' : 'ltr';
    frame.dataset.theme = theme;
    frame.dataset.state = state;
    return frame;
}

function replaceFrame(root, frame, body, title) {
    const restoreFocus = root.contains(root.ownerDocument.activeElement);
    frame.append(body);
    root.replaceChildren(frame);
    if (restoreFocus) title.focus();
}

export function renderStorefrontReadState(root, locale, retry) {
    const doc = root.ownerDocument;
    const labels = copy[locale];
    const frame = makeFrame(doc, locale, 'light', retry ? 'read-error' : 'loading');
    const body = element(doc, 'div', 'sf-shell');
    const status = element(doc, 'section', 'sf-message sf-read-state');
    const title = heading(doc, retry ? labels.readError : labels.loading);
    status.append(title, element(doc, 'p', '', retry ? labels.errorHelp : labels.loadHelp));

    if (retry) {
        const button = element(doc, 'button', 'sf-retry', labels.retry);
        button.type = 'button';
        button.addEventListener('click', retry);
        status.append(button);
    } else {
        frame.setAttribute('aria-busy', 'true');
    }
    body.append(status);
    replaceFrame(root, frame, body, title);
}

/** Render the current snapshot synchronously. The reader owns asynchronous request ordering. */
export function renderStorefront(root, { expectedReference, metadata, offers, locale } = {}) {
    const doc = root.ownerDocument;
    const store = readPublicStore(metadata, expectedReference);
    const language = store?.locale ?? (locale === 'fa' ? 'fa' : 'en');
    const labels = copy[language];
    const frame = makeFrame(doc, language, store?.theme.mode ?? 'light', store ? 'available' : 'unavailable');

    const body = element(doc, 'div', 'sf-shell');
    let title;
    if (store) {
        frame.style.setProperty('--sf-accent', store.theme.accent);
        const header = element(doc, 'header', 'sf-hero');
        const brand = element(doc, 'div', 'sf-brand');
        const mark = element(doc, 'span', 'sf-mark');
        mark.setAttribute('aria-hidden', 'true');
        mark.append(element(doc, 'bdi', '', store.logo.mark));
        const identity = element(doc, 'div', 'sf-identity');
        title = heading(doc, store.name);
        identity.append(title);
        if (store.short_label !== null) {
            const label = element(doc, 'p', 'sf-short-label');
            label.append(element(doc, 'bdi', '', store.short_label));
            identity.append(label);
        }
        brand.append(mark, identity);
        header.append(brand, element(doc, 'p', 'sf-demo', labels.mock));
        body.append(header, catalog(doc, store, readDisplayOffers(offers, store)));
    } else {
        const status = element(doc, 'section', 'sf-message sf-unavailable');
        title = heading(doc, labels.unavailable);
        status.append(title, element(doc, 'p', '', labels.unavailableHelp));
        body.append(status);
    }

    replaceFrame(root, frame, body, title);
}
