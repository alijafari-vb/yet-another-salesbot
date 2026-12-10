const encoder = new TextEncoder();
const maxMagnitude = '9223372036854775807';
const directions = new Map([['fa', 'rtl'], ['en', 'ltr']]);

function exactKeys(value, keys) {
    return value !== null && typeof value === 'object' && !Array.isArray(value)
        && Object.keys(value).length === keys.length && keys.every(key => Object.hasOwn(value, key));
}

function token(value) {
    return typeof value === 'string' && value.length > 0 && value.length <= 128 && !/[^a-z0-9_-]/i.test(value);
}

function text(value, maxBytes) {
    return typeof value === 'string' && value.length <= maxBytes && !/[\p{Cc}\p{Cs}]/u.test(value)
        && /\P{Z}/u.test(value) && encoder.encode(value).length <= maxBytes;
}

function brandText(value, maxBytes) {
    // Keep the ASCII word boundary used by the OpenAPI ECMAScript pattern.
    return text(value, maxBytes) && !/[<>]|\/\/|\b(?:https?|ftp|file|mailto|data|javascript|tel|tg|vbscript):/i.test(value);
}

export function readPublicStore(envelope, expectedReference) {
    if (!exactKeys(envelope, ['schema_version', 'state', 'store']) || envelope.schema_version !== 1
        || envelope.state !== 'available' || !token(expectedReference)) return null;

    const store = envelope.store;
    if (!exactKeys(store, ['store_id', 'brand_revision', 'locale', 'direction', 'name', 'short_label', 'theme', 'logo', 'support'])
        || store.store_id !== expectedReference || !token(store.brand_revision)
        || !directions.has(store.locale) || directions.get(store.locale) !== store.direction
        || !brandText(store.name, 256) || (store.short_label !== null && !brandText(store.short_label, 128)) || store.support !== null) return null;

    const { theme, logo } = store;
    if (!exactKeys(theme, ['mode', 'accent']) || !['light', 'dark'].includes(theme.mode)
        || typeof theme.accent !== 'string' || theme.accent.length !== 7 || !/^#[a-f0-9]{6}$/i.test(theme.accent)
        || !exactKeys(logo, ['kind', 'mark']) || logo.kind !== 'initials' || !brandText(logo.mark, 32)) return null;

    return store;
}

function validMoney(value) {
    if (!exactKeys(value, ['amount_minor', 'currency', 'currency_spec_version'])
        || value.currency !== 'IRR' || value.currency_spec_version !== 1) return false;

    const amount = value.amount_minor;
    if (typeof amount !== 'string' || amount.length > maxMagnitude.length + 1 || amount.trim() !== amount
        || !/^(?:0|-?[1-9][0-9]*)$/.test(amount)) return false;
    const magnitude = amount.startsWith('-') ? amount.slice(1) : amount;
    return magnitude.length < maxMagnitude.length || (magnitude.length === maxMagnitude.length && magnitude <= maxMagnitude);
}

// The display-only batch is bound to the public store and the brand revision supplied by the caller.
export function readDisplayOffers(batch, store) {
    if (!exactKeys(batch, ['store_id', 'brand_revision', 'items']) || batch.store_id !== store.store_id
        || batch.brand_revision !== store.brand_revision || !Array.isArray(batch.items)) return null;

    for (const offer of batch.items) {
        if (!exactKeys(offer, ['name', 'description', 'details', 'price']) || !text(offer.name, 256)
            || !text(offer.description, 512) || !text(offer.details, 768) || !validMoney(offer.price)) return null;
    }
    return batch.items;
}
