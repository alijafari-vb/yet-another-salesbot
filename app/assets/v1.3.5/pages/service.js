import { durationCardsHtml, bindDurationCards, customPriceSummaryHtml, updateCustomPriceSummary } from '../custom-duration.js?v=1';
import { call, ApiError, configFileUrl } from '../api.js?v=0.0.56';
import { getSession, isCurrentSession } from '../state.js';
import { downloadFromUrl, downloadBlob, dataUriToBlob, decodeDataUriText, isTelegramApp, tgPlatform } from '../download.js?v=0.0.52';
import {
    escapeHtml, fmtPrice, fmtGb, fmtDays, fmtBytes, fmtIpLimit, skeletonList, copyToClipboard, toast, trafficPercent, serviceStatusBadge, blobToDataUrl, normalizeDigits,
} from '../utils.js?v=0.0.53';
import { hapticImpact, hapticNotify, showConfirm, openLink, supportsNativeDownload, downloadFileNative } from '../telegram.js?v=0.0.52';
import { icon } from '../icons.js?v=0.0.52';
import { isVerifyPayment, mountVerifiedCard, paymentOrderId, showVerifyPending, isSpecializedPayment, mountSpecializedPayment, paymentContext, showRecovery } from '../card-verify.js?v=0.0.9';
import { renderMethodCard, renderCardToCard, handleInitResult, openLink as openPaymentLink, resolveWalletChoice, walletBreakdownHtml } from '../payment-ui.js?v=0.0.77';
import {
    writeOutcomeUnknown, writeReference, validJourneyAmount, isPaymentInstructions,
    renderJourneyOutcome, resolveJourneyWalletChoice,
} from './buy.js?v=0.0.79';

const ALL_ACTIONS = [
    { id: 'renew',           label: 'تمدید اشتراک',            ico: 'rotate',     cls: '', inline: true  },
    { id: 'extra_time',      label: 'خرید زمان اضافه',         ico: 'hourglass',  cls: '', inline: true  },
    { id: 'extra_volume',    label: 'خرید حجم اضافه',          ico: 'box',        cls: '', inline: true  },
    { id: 'changelink',      label: 'تغییر لینک',              ico: 'link',       cls: '', inline: false },
    { id: 'refund',          label: 'بازگشت وجه',              ico: 'diamond',    cls: 'is-danger', inline: false },
    { id: 'config',          label: 'دریافت کانفیگ',           ico: 'config',     cls: '', inline: true  },
    { id: 'transfer',        label: 'انتقال به کاربر دیگر',    ico: 'transfer',   cls: '', inline: false },
    { id: 'change_location', label: 'تغییر موقعیت',            ico: 'pin',        cls: '', inline: false },
    { id: 'report_problem',  label: 'گزارش اختلال',            ico: 'alert',      cls: '', inline: true  },
    { id: 'note',            label: 'تغییر یادداشت',           ico: 'note',       cls: '', inline: true  },
    { id: 'update_info',     label: 'بروزرسانی اطلاعات',       ico: 'refresh',    cls: '', inline: true  },
    { id: 'subscription',    label: 'لینک اشتراک',             ico: 'book',       cls: '', inline: true  },
    { id: 'toggle_status',   label: 'تغییر وضعیت اشتراک', ico: 'power',      cls: 'is-danger sd-action-toggle', inline: true  },
];
const ACTION_HINTS = {
    renew: 'انتخاب پلن و ادامهٔ اشتراک', extra_time: 'افزایش مدت اشتراک',
    extra_volume: 'افزایش حجم قابل استفاده', changelink: 'ساخت لینک اشتراک جدید',
    refund: 'ثبت درخواست بازگشت وجه', toggle_status: 'مدیریت وضعیت اتصال',
    transfer: 'واگذاری اشتراک به کاربر دیگر', change_location: 'انتخاب موقعیت اتصال',
    report_problem: 'پیگیری مشکل اتصال', note: 'یک نام یا یادداشت شخصی',
    update_info: 'دریافت آخرین وضعیت اشتراک', subscription: 'مشاهده و کپی لینک اشتراک', config: 'نمایش تنظیمات اتصال',
};
const CONNECTION_ACTIONS = ['config', 'subscription', 'update_info'];
const EXTRA_ACTIONS = new Set(['changelink', 'change_location', 'report_problem', 'transfer', 'refund']);

function managementActionGroups(visibleActions) {
    const connection = CONNECTION_ACTIONS.flatMap(id => visibleActions.filter(action => action.id === id));
    const primary = visibleActions.filter(action =>
        action.id !== 'renew' && !CONNECTION_ACTIONS.includes(action.id) && !EXTRA_ACTIONS.has(action.id));
    return { connection, primary, extra: visibleActions.filter(action => EXTRA_ACTIONS.has(action.id)) };
}

function managementButton(a) {
    return `<button type="button" class="action-tile sd-action ${a.id === 'renew' ? 'sd-action-renew' : ''} ${a.cls}" data-action="${a.id}">
        <span class="sd-action-icon">${icon(a.ico)}</span>
        <span class="sd-action-copy"><b>${escapeHtml(a.label)}</b><small>${escapeHtml(ACTION_HINTS[a.id] || '')}</small></span>
        ${icon('chevronLeft', 'class="ico sd-action-arrow"')}
    </button>`;
}

function actionPanelHeading(title, ico) {
    return `<div class="sd-form-heading">
        <span class="sd-form-icon">${icon(ico)}</span>
        <h2>${escapeHtml(title)}</h2>
        <button type="button" class="sd-form-close" data-panel-close aria-label="بستن فرم">${icon('close')}</button>
    </div>`;
}
const downloadSources = new Map();
let downloadSourceSeq = 0;

function storeDownloadSource(source) {
    downloadSourceSeq += 1;
    const id = 'download-' + downloadSourceSeq.toString(36);
    downloadSources.set(id, String(source || ''));
    return id;
}


function isQrEnabled() {
    return (window.__APP_CONFIG__ || {}).qrEnabled !== false;
}

function qrUrl(payload, size = 280) {
    const apiUrl = (window.__APP_CONFIG__ || {}).apiUrl || '';
    const enc = encodeURIComponent(String(payload || ''));

    const v = Math.floor(Date.now() / (60 * 60 * 1000));
    return `${apiUrl}/qr.php?s=${size}&d=${enc}&v=${v}`;
}

async function loadQrImage(img, payload, size = 280) {
    const res = await fetch(qrUrl(payload, size), { credentials: 'same-origin' });
    if (!res.ok) throw new Error('QR load failed');
    img.src = await blobToDataUrl(await res.blob());
}

/* qr.php کند؛ payload بلندتر از این حد یعنی QR ناقص/نامعتبر substr(0,2048) payload را به */
const QR_MAX_BYTES = 2048;

function qrPayloadBytes(payload) {
    const s = String(payload || '');
    try { return new TextEncoder().encode(s).length; } catch (_) { return s.length; }
}

function qrUnavailableHtml() {
    return `<div class="qr-block qr-unavailable">${icon('alert', 'class="ico"')}<span>ساخت QR کد برای این کانفیگ ممکن نیست — محتوای آن طولانی‌تر از ظرفیت QR کد است. از دکمهٔ کپی استفاده کنید.</span></div>`;
}

function isStructuredConnectionInfo(c) {
    const s = String(c || '');
    return s.indexOf('\n') !== -1 && !/^[a-zA-Z][a-zA-Z0-9+.\-]*:\/\//.test(s);
}

function isHttpDownloadLink(c) {
    return /^https?:\/\//i.test(String(c || ''));
}

function configPayload(c) {
    const s = String(c || '');
    if (isHttpDownloadLink(s)) {
        return s.split('#')[0];
    }
    return s;
}

function configName(c, i) {
    const s = String(c || '');
    if (isStructuredConnectionInfo(s)) {
        const firstLine = s.split('\n')[0].trim();
        return firstLine || ('کانفیگ ' + (i + 1));
    }
    const h = s.indexOf('#');
    if (h >= 0 && h < s.length - 1) {
        const raw = s.slice(h + 1);
        try { return decodeURIComponent(raw) || ('کانفیگ ' + (i + 1)); }
        catch (_) { return raw || ('کانفیگ ' + (i + 1)); }
    }
    return 'کانفیگ ' + (i + 1);
}

async function serverDownload(button, username, index, name, clientType, downloadType, orderId) {
    if (button.disabled) return false;
    const session = getSession();
    button.disabled = true;
    try {
        const url = await configFileUrl(username, index, clientType, downloadType, orderId, session);
        if (!button.isConnected || !isCurrentSession(session)) return false;
        if (url && supportsNativeDownload()) {
            const result = await downloadFileNative(url, name);
            if (!button.isConnected || !isCurrentSession(session) || result.reason === 'declined') return false;
            if (result.ok) {
                toast('درخواست دانلود پذیرفته شد', 'success');
                return true;
            }
        } else if (url && openLink(url)) {
            toast('فایل در مرورگر باز شد', 'success');
            return true;
        }
    } catch (_) {
        if (!isCurrentSession(session)) return false;
    } finally {
        button.disabled = false;
    }
    if (button.isConnected) toast('دانلود ممکن نشد. دوباره تلاش کنید.', 'error');
    return false;
}

async function triggerBlobDownload(blob, name, fallbackText) {
    const steps = [];
    const t0 = Date.now();
    let ok = false;
    let url = null;
    try {
        steps.push('start');
        steps.push('blobSize=' + (blob && typeof blob.size === 'number' ? blob.size : 'n/a'));
        url = URL.createObjectURL(blob);
        steps.push('objectUrl=' + (url ? 'ok' : 'null'));
        const a = document.createElement('a');
        a.href = url;
        a.download = name;
        a.rel = 'noopener';
        steps.push('downloadAttrSupported=' + ('download' in a));
        steps.push('anchorDownloadValue=' + String(a.download || ''));
        document.body.appendChild(a);
        a.click();
        steps.push('clicked');
        document.body.removeChild(a);
        setTimeout(() => { try { URL.revokeObjectURL(url); } catch (_) {} }, 4000);
        ok = true;
    } catch (err) {
        steps.push('threw=' + (err && err.message ? String(err.message).slice(0, 200) : String(err).slice(0, 200)));
        ok = false;
    }

    let copied = null;
    if (!ok) {
        if (fallbackText) {
            copied = await copyToClipboard(fallbackText);
            steps.push('fallbackCopy=' + (copied ? 'ok' : 'fail'));
            toast(copied ? 'دانلود ممکن نبود — متن فایل کپی شد' : 'دانلود و کپی ناموفق بود', copied ? 'success' : 'error');
        } else {
            steps.push('fallbackCopy=noText');
            toast('دانلود در این مرورگر ممکن نیست', 'error');
        }
    }

    return ok;
}

function wgDecodeBase64(raw) {
    const clean = String(raw || '').replace(/\s+/g, '');
    if (!clean || !/^[A-Za-z0-9+/=_-]+$/.test(clean)) return null;
    let std = clean.replace(/-/g, '+').replace(/_/g, '/');
    const pad = std.length % 4;
    if (pad > 0) std += '='.repeat(4 - pad);
    try {
        const bin = atob(std);
        const bytes = Uint8Array.from(bin, (ch) => ch.charCodeAt(0));
        const out = new TextDecoder('utf-8').decode(bytes);
        return out || null;
    } catch (_) { return null; }
}

function wgConfProtocol(conf) {
    if (typeof conf !== 'string' || conf.toLowerCase().indexOf('[interface]') === -1) return null;
    if (/^\s*(Jc|Jmin|Jmax|S1|S2|S3|S4|H1|H2|H3|H4|I1|HeaderProtectionKey)\s*=/mi.test(conf)) return 'amneziawg';
    return 'wireguard';
}

function wgValidIpv4(host) {
    const parts = host.split('.');
    return parts.length === 4 && parts.every((part) => /^(?:0|[1-9][0-9]{0,2})$/.test(part) && Number(part) <= 255);
}

function wgValidIpv6(host) {
    if (!host.includes(':') || !/^[0-9A-Fa-f:.]+$/.test(host)) return false;
    let address = host;
    if (address.includes('.')) {
        const colon = address.lastIndexOf(':');
        if (!wgValidIpv4(address.slice(colon + 1))) return false;
        address = address.slice(0, colon + 1) + '0:0';
    }
    const halves = address.split('::');
    if (halves.length > 2) return false;
    const validGroup = (group) => /^[0-9A-Fa-f]{1,4}$/.test(group);
    if (halves.length === 1) {
        const groups = address.split(':');
        return groups.length === 8 && groups.every(validGroup);
    }
    const left = halves[0] ? halves[0].split(':') : [];
    const right = halves[1] ? halves[1].split(':') : [];
    return left.length + right.length < 8 && left.every(validGroup) && right.every(validGroup);
}

function wgParseEndpoint(authorityRaw) {
    let authority = String(authorityRaw || '');
    const slash = authority.indexOf('/');
    if (slash !== -1) {
        if (authority.slice(slash) !== '/') return null;
        authority = authority.slice(0, slash);
    }
    if (!authority) return null;
    let host = '';
    let port = '';
    if (authority.charAt(0) === '[') {
        const close = authority.indexOf(']');
        if (close === -1) return null;
        host = authority.slice(1, close);
        const tail = authority.slice(close + 1);
        if (tail.charAt(0) !== ':') return null;
        port = tail.slice(1);
        if (!wgValidIpv6(host)) return null;
    } else {
        const colon = authority.lastIndexOf(':');
        if (colon === -1) return null;
        host = authority.slice(0, colon);
        port = authority.slice(colon + 1);
        if (!host || host.indexOf(':') !== -1) return null;
        if (/^[0-9.]+$/.test(host)) {
            if (!wgValidIpv4(host)) return null;
        } else {
            const dnsHost = host.endsWith('.') ? host.slice(0, -1) : host;
            if (!dnsHost || dnsHost.length > 253 || !dnsHost.split('.').every((label) => /^[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/.test(label))) return null;
        }
    }
    if (!host || /[\s\[\]@?#\\]/.test(host)) return null;
    if (port.length < 1 || port.length > 5 || /[^0-9]/.test(port)) return null;
    const portNum = parseInt(port, 10);
    if (portNum < 1 || portNum > 65535) return null;
    return (authority.charAt(0) === '[' ? '[' + host + ']' : host) + ':' + port;
}

function wgDecodeComponent(raw) {
    if (/%(?![0-9A-Fa-f]{2})/.test(raw)) return null;
    try {
        const decoded = decodeURIComponent(raw);
        return /[\u0000-\u001F\u007F]/.test(decoded) ? null : decoded;
    } catch (_) {
        return null;
    }
}

function wgParseQuery(queryRaw) {
    const params = Object.create(null);
    const query = String(queryRaw || '');
    if (!query) return params;
    for (const pair of query.split('&')) {
        if (!pair) continue;
        const eq = pair.indexOf('=');
        const keyRaw = eq === -1 ? pair : pair.slice(0, eq);
        const valueRaw = eq === -1 ? '' : pair.slice(eq + 1);
        const key = wgDecodeComponent(keyRaw);
        const value = wgDecodeComponent(valueRaw);
        if (key === null || key === '' || value === null) return null;
        params[key.toLowerCase()] = value;
    }
    return params;
}

function wgConfFromLink(link) {
    const s = String(link || '').trim();
    if (!s) return null;
    const m = /^([a-zA-Z][a-zA-Z0-9+.\-]*):\/\//.exec(s);
    if (!m) return null;
    const scheme = m[1].toLowerCase();

    if (scheme === 'vpn' || scheme === 'awg' || scheme === 'amneziawg') {
        const payload = s.slice(scheme.length + 3).split('#')[0];
        const conf = wgDecodeBase64(payload);
        const proto = conf ? wgConfProtocol(conf) : null;
        return proto ? { protocol: proto, conf } : null;
    }

    if (scheme !== 'wireguard' && scheme !== 'wg') return null;

    let body = s.slice(scheme.length + 3);
    const hash = body.indexOf('#');
    if (hash !== -1) body = body.slice(0, hash);
    let query = '';
    const q = body.indexOf('?');
    if (q !== -1) { query = body.slice(q + 1); body = body.slice(0, q); }
    const at = body.lastIndexOf('@');
    if (at === -1) return null;
    const privateKey = wgDecodeComponent(body.slice(0, at));
    const rest = body.slice(at + 1);
    const endpoint = wgParseEndpoint(rest);
    if (!privateKey || !endpoint) return null;

    const params = wgParseQuery(query);
    if (params === null) return null;

    const lines = ['[Interface]', `PrivateKey = ${privateKey}`];
    if (params.address) lines.push('Address = ' + params.address);
    if (params.dns) lines.push('DNS = ' + params.dns);
    if (params.mtu) lines.push('MTU = ' + params.mtu);
    const awgKeys = { jc: 'Jc', jmin: 'Jmin', jmax: 'Jmax', s1: 'S1', s2: 'S2', s3: 'S3', s4: 'S4', h1: 'H1', h2: 'H2', h3: 'H3', h4: 'H4', i1: 'I1' };
    let isAwg = false;
    Object.keys(awgKeys).forEach((k) => {
        if (params[k]) { lines.push(`${awgKeys[k]} = ${params[k]}`); isAwg = true; }
    });
    lines.push('');
    lines.push('[Peer]');
    if (params.publickey) lines.push('PublicKey = ' + params.publickey);
    if (params.presharedkey) lines.push('PresharedKey = ' + params.presharedkey);
    if (params.allowedips) lines.push('AllowedIPs = ' + params.allowedips);
    lines.push(`Endpoint = ${endpoint}`);
    if (params.keepalive) lines.push('PersistentKeepalive = ' + params.keepalive);

    return { protocol: isAwg ? 'amneziawg' : 'wireguard', conf: lines.join('\n') + '\n' };
}

function wgConfFilename(link, protocol, index) {
    let remark = '';
    const s = String(link || '');
    const hash = s.indexOf('#');
    if (hash !== -1) {
        try { remark = decodeURIComponent(s.slice(hash + 1)); } catch (_) { remark = s.slice(hash + 1); }
    }
    if (!remark) {
        const info = wgConfFromLink(s);
        if (info) {
            const m = /^\s*#\s*(.+)$/m.exec(info.conf);
            if (m) remark = m[1].trim();
        }
    }
    let base = remark.replace(/_/g, '-').replace(/[\/:*?"<>|\s]+/g, '-').replace(/-+/g, '-').replace(/^-+|-+$/g, '');
    base = base.slice(0, 15).replace(/[-.]+$/g, '');
    if (!base) base = protocol === 'amneziawg' ? 'amneziawg' : 'wireguard';
    return base + '.conf';
}

function configDownloadFilename(value, fallback, wireguard) {
    let name = String(fallback || 'config.conf');
    if (String(value || '')) {
        try {
            const parsed = new URL(String(value), window.location.href);
            const fromPath = decodeURIComponent(parsed.pathname.split('/').filter(Boolean).pop() || '');
            if (fromPath) name = fromPath;
        } catch (_) {}
    }
    const dot = name.lastIndexOf('.');
    let ext = dot > 0 ? name.slice(dot + 1).toLowerCase() : (wireguard ? 'conf' : 'bin');
    let stem = dot > 0 ? name.slice(0, dot) : name;
    const stemPattern = wireguard ? /[^A-Za-z0-9.-]+/g : /[^\p{L}\p{N}.-]+/gu;
    stem = stem.replace(/_/g, '-').replace(stemPattern, '-').replace(/-+/g, '-').replace(/^[-.]+|[-.]+$/g, '') || (wireguard ? 'wireguard' : 'config');
    if (wireguard) {
        stem = stem.slice(0, 15).replace(/[-.]+$/g, '');
        ext = 'conf';
    }
    return `${stem}.${ext}`;
}

function wgConfDataUri(conf) {
    const bytes = new TextEncoder().encode(conf);
    let bin = '';
    bytes.forEach((b) => { bin += String.fromCharCode(b); });
    return 'data:application/octet-stream;base64,' + btoa(bin);
}

const CONFIG_SCHEME_LABELS = {
    hysteria2: 'Hysteria2',
    ss: 'Shadowsocks',
    vless: 'VLESS',
    vmess: 'VMess',
    trojan: 'Trojan',
    tg: 'MTProto',
    xuifile: 'WireGuard',
    xuiawgfile: 'AmneziaWG',
    amneziawg: 'AmneziaWG',
    awg: 'AmneziaWG',
};

function configProtocolLabel(c) {
    const s = String(c || '');

    if (isStructuredConnectionInfo(s)) {
        const protoMatch = /^Protocol:\s*(.+)$/mi.exec(s);
        if (protoMatch) return protoMatch[1].trim();
        if (/^\s*(Jc|S1|S2|S3|S4|H1|H2|H3|H4)\s*=/mi.test(s)) return 'AmneziaWG';
        if (/^\s*\[Interface\]/mi.test(s)) return 'WireGuard';
        return null;
    }

    if (isHttpDownloadLink(s)) {
        let path = '';
        try { path = new URL(s.split('#')[0]).pathname; } catch (_) { path = s.split('#')[0]; }
        if (/\/(?:wg|wireguard)(?:\/|$)/i.test(path)) return 'WireGuard';
        if (/\/(?:ov|openvpn)(?:\/|$)/i.test(path) || /\.ovpn$/i.test(path)) return 'OpenVPN';
        return null;
    }

    const schemeMatch = /^([a-zA-Z][a-zA-Z0-9+.\-]*):\/\//.exec(s);
    if (schemeMatch) {
        const scheme = schemeMatch[1].toLowerCase();
        if (['wireguard', 'wg', 'vpn', 'awg', 'amneziawg'].indexOf(scheme) !== -1) {
            const info = wgConfFromLink(s);
            if (info) return info.protocol === 'amneziawg' ? 'AmneziaWG' : 'WireGuard';
        }
        if (scheme === 'wireguard') return 'WireGuard';
        if (CONFIG_SCHEME_LABELS[scheme]) return CONFIG_SCHEME_LABELS[scheme];
    }
    return null;
}

function isDownloadableFileLink(protocolLabel) {
    return protocolLabel === 'WireGuard' || protocolLabel === 'AmneziaWG' || protocolLabel === 'OpenVPN';
}

const EYE_PATH = '<path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7z"/><circle cx="12" cy="12" r="3"/>';
const EYE_OFF_PATH = '<path d="M17.94 17.94A10.94 10.94 0 0 1 12 19c-7 0-11-7-11-7a18.4 18.4 0 0 1 4.22-5.06M9.9 4.24A10.94 10.94 0 0 1 12 5c7 0 11 7 11 7a18.5 18.5 0 0 1-2.16 3.19"/><path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"/><path d="M1 1l22 22"/>';

function svgIcon(pathData, extraAttrs = '') {
    return `<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ${extraAttrs}>${pathData}</svg>`;
}

/** Parse a "Label: value" multi-line structured block into an ordered field list, skipping the title/Protocol lines. */
function parseStructuredFields(c) {
    const lines = String(c || '').split('\n');
    const fields = [];
    let server = '';
    let port = '';
    for (let i = 1; i < lines.length; i++) {
        const m = /^([^:]+):\s*(.*)$/.exec(lines[i]);
        if (!m) continue;
        const label = m[1].trim();
        const value = m[2].trim();
        if (label === 'Protocol' || value === '') continue;
        if (label === 'Server') { server = value; continue; }
        if (label === 'Port') { port = value; continue; }
        fields.push({ label, value });
    }
    const ordered = [];
    if (server !== '') {
        ordered.push({ key: 'server', label: 'سرور', value: port !== '' ? `${server}:${port}` : server, secret: false });
    }
    fields.forEach((f) => {
        const key = f.label.toLowerCase();
        const isSecret = key === 'password';
        const faLabel = key === 'username' ? 'نام اشتراک'
            : key === 'password' ? 'رمز عبور'
            : key === 'ipsec psk' ? 'IPsec PSK'
            : f.label;
        ordered.push({ key, label: faLabel, value: f.value, secret: isSecret });
    });
    return ordered;
}

function buildCleanCopyAllText(c, i) {
    const title = configName(c, i);
    const rows = parseStructuredFields(c);
    const lines = [title, ...rows.map((row) => `${row.label}: ${row.value}`)];
    return lines.join('\n');
}

function structuredInfoCardHtml(c, i) {
    const rows = parseStructuredFields(c);
    return `
        <div class="rx-info-card" data-i="${i}">
            ${rows.map((row, ri) => `
                <div class="rx-info-row" data-copy-row data-copy-value="${escapeHtml(row.value)}" data-copy-label="${escapeHtml(row.label)}">
                    <span class="rx-info-label muted">${escapeHtml(row.label)}</span>
                    <span class="rx-info-value ${row.secret ? 'is-secret' : ''}" data-info-value="${escapeHtml(row.value)}" data-row="${ri}">${row.secret ? '••••••••' : escapeHtml(row.value)}</span>
                    <span class="rx-info-actions">
                        ${row.secret ? `<button type="button" class="rx-icon-btn" data-reveal-toggle data-row="${ri}" aria-label="نمایش رمز">${svgIcon(EYE_PATH)}</button>` : ''}
                        <button type="button" class="rx-icon-btn" data-copy-icon aria-label="کپی ${escapeHtml(row.label)}">${icon('copy', 'class="ico ico-sm"')}</button>
                    </span>
                </div>
            `).join('')}
        </div>
    `;
}

let __cfgUsername = '';
let __cfgOrderId = '';
let __cfgFilePrefix = '';

export function setConfigUsername(u, prefix, orderId = '') {
    __cfgOrderId = String(orderId || '');
    __cfgUsername = String(u || '');
    if (prefix !== undefined) {
        __cfgFilePrefix = String(prefix || '').replace(/_/g, '-').replace(/[^A-Za-z0-9-]/g, '').replace(/-+/g, '-').replace(/^-+|-+$/g, '');
    }
}

function configListHtml(configs, isManual, offset = 0, downloads = {}) {
    return '<div class="cfg-list" style="display:flex;flex-direction:column;gap:10px">' + configs.map((c, localI) => {
        const i = offset + localI;
        const structured = isStructuredConnectionInfo(c);
        const wgInfo = wgConfFromLink(c);
        const payload = wgInfo ? wgConfDataUri(wgInfo.conf) : configPayload(c);
        const protocolLabel = configProtocolLabel(c);
        const isFileDownload = !!wgInfo || isDownloadableFileLink(protocolLabel);
        const download = downloads[i] || {};
        const displayName = download.custom && download.filename
            ? String(download.filename).replace(/\.[^.]+$/, '')
            : configName(c, i);
        const serverIndex = Number.isInteger(download.index) ? download.index : i;
        const wgFileName = wgInfo ? (download.filename || wgConfFilename(c, wgInfo.protocol, i)) : '';
        const remoteFileName = !wgInfo ? (download.filename || configDownloadFilename(payload, protocolLabel === 'OpenVPN' ? 'openvpn.ovpn' : 'wireguard.conf', protocolLabel === 'WireGuard')) : '';
        const downloadId = isFileDownload && !wgInfo ? storeDownloadSource(payload) : '';
        return `
        <div class="cfg-item">
            <button type="button" class="cfg-toggle btn btn-ghost btn-block" data-i="${i}" style="display:flex;justify-content:space-between;align-items:center;text-align:start;gap:8px">
                <span style="display:flex;align-items:center;gap:8px">
                    ${icon('config', 'class="ico ico-sm"')}
                    ${protocolLabel ? `<span class="muted" style="font-size:11px;white-space:nowrap;padding:2px 8px;border:1px solid var(--border);border-radius:999px">${escapeHtml(protocolLabel)}</span>` : ''}
                    ${escapeHtml(displayName)}
                </span>
                <span class="muted" style="font-size:12px;white-space:nowrap">${icon('download', 'class="ico ico-sm"')} دریافت کانفیگ</span>
            </button>
            <div class="cfg-detail" data-i="${i}" style="display:none;margin:8px 0 12px">
                ${isFileDownload
                    ? (wgInfo
                        ? `<button type="button" class="btn btn-ghost btn-block" data-wg-download data-wg-name="${escapeHtml(wgFileName)}" data-wg-user="${escapeHtml(__cfgUsername)}" data-order-id="${escapeHtml(__cfgOrderId)}" data-wg-index="${serverIndex}" data-wg-conf="${escapeHtml(wgInfo.conf)}">${icon('download', 'class="ico ico-sm"')} دانلود فایل کانفیگ (${escapeHtml(wgFileName)})</button>
                       <button type="button" class="btn btn-ghost btn-block copy-btn" data-copy="${escapeHtml(wgInfo.conf)}" style="margin-top:6px">${icon('copy', 'class="ico ico-sm"')} کپی متن کانفیگ</button>`
                        : `<button type="button" class="btn btn-ghost btn-block" data-url-download data-url-name="${escapeHtml(remoteFileName)}" data-url-user="${escapeHtml(__cfgUsername)}" data-order-id="${escapeHtml(__cfgOrderId)}" data-url-index="${serverIndex}" data-download-id="${downloadId}">${icon('download', 'class="ico ico-sm"')} دانلود فایل کانفیگ (${escapeHtml(remoteFileName)})</button>`)
                    : structured
                    ? `
                <div class="rx-info-card-wrap" style="position:relative">
                    <button type="button" class="rx-icon-btn rx-copy-all" data-copy-all data-copy-value="${escapeHtml(buildCleanCopyAllText(c, i))}" aria-label="کپی همه" style="position:absolute;top:8px;inset-inline-start:8px;z-index:1">
                        ${icon('copy', 'class="ico ico-sm"')} <span style="font-size:11px">کپی همه</span>
                    </button>
                    ${structuredInfoCardHtml(c, i)}
                </div>
                `
                    : `
                ${(!isManual && !structured && isQrEnabled()) ? (qrPayloadBytes(payload) > QR_MAX_BYTES ? qrUnavailableHtml() : `<div class="qr-block"><img class="qr-img" data-qr="${escapeHtml(payload)}" alt="QR" /></div>`) : ''}
                <div class="codeblock">${escapeHtml(payload)}<button class="copy-btn" data-copy="${escapeHtml(payload)}">${icon('copy', 'class="ico ico-sm"')} کپی</button></div>
                `}
            </div>
        </div>`;
    }).join('') + '</div>';
}

const CFG_PAGE_SIZE = 5;

function configListPaginatedHtml(configs, isManual, downloads = {}) {
    const totalPages = Math.max(1, Math.ceil(configs.length / CFG_PAGE_SIZE));
    if (totalPages <= 1) {
        return configListHtml(configs, isManual, 0, downloads);
    }
    const pages = [];
    for (let p = 0; p < totalPages; p++) {
        const offset = p * CFG_PAGE_SIZE;
        const pageConfigs = configs.slice(offset, offset + CFG_PAGE_SIZE);
        pages.push(`<div class="cfg-page" data-page="${p}" ${p === 0 ? '' : 'hidden'}>${configListHtml(pageConfigs, isManual, offset, downloads)}</div>`);
    }
    return `
        <div class="cfg-pages" data-total-pages="${totalPages}">${pages.join('')}</div>
        <div class="pager" id="cfg-pager-${Math.random().toString(36).slice(2, 8)}" data-cfg-pager data-page="0">
            <button type="button" class="btn btn-ghost" data-cfg-prev disabled>${icon('chevronRight', 'class="ico ico-leading"')}قبلی</button>
            <span class="pager-info" data-cfg-pager-info>صفحه 1 از ${totalPages}</span>
            <button type="button" class="btn btn-ghost" data-cfg-next>بعدی${icon('chevronLeft', 'class="ico ico-trailing"')}</button>
        </div>
    `;
}

async function flashCopyFeedback(iconEl, label) {
    if (iconEl) {
        const original = iconEl.innerHTML;
        iconEl.innerHTML = svgIcon('<path d="M20 6L9 17l-5-5"/>');
        iconEl.classList.add('is-copied');
        setTimeout(() => {
            iconEl.innerHTML = original;
            iconEl.classList.remove('is-copied');
        }, 1000);
    }
    try { hapticImpact('light'); } catch (_) {}
    toast(`${label} کپی شد`, 'success', 1400);
}

export function bindConfigList($scope) {
    if (!$scope) return;
    $scope.querySelectorAll('.cfg-toggle').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const item = btn.closest('.cfg-item');
            const detail = item ? item.querySelector('.cfg-detail') : null;
            if (!detail) return;
            const isOpen = detail.style.display !== 'none';
            document.querySelectorAll('.cfg-detail').forEach((d) => { d.style.display = 'none'; });
            document.querySelectorAll('.cfg-toggle').forEach((toggle) => toggle.setAttribute('aria-expanded', 'false'));
            if (isOpen) return;
            const img = detail.querySelector('.qr-img');
            if (img && !img.getAttribute('src') && img.dataset.qr) {
                const fail = () => {
                    const block = img.closest('.qr-block');
                    if (block) block.outerHTML = qrUnavailableHtml();
                };
                try {
                    await loadQrImage(img, img.dataset.qr);
                } catch (_) {
                    fail();
                }
            }
            detail.style.display = 'block';
            btn.setAttribute('aria-expanded', 'true');
            try { hapticImpact('light'); } catch (_) {}
        });
    });

    const wgBtns = $scope.querySelectorAll('[data-wg-download]');
    const fileBtns = $scope.querySelectorAll('[data-file-download]');
    if (wgBtns.length || fileBtns.length) {
    }
    wgBtns.forEach((btn) => {
        btn.addEventListener('click', async (ev) => {
            ev.preventDefault();
            ev.stopPropagation();
            const conf = btn.dataset.wgConf || '';
            const name = btn.dataset.wgName || 'config.conf';
            if (!conf) {
                return;
            }
            try { hapticImpact('light'); } catch (_) {}
            const user = btn.dataset.wgUser || '';
            const idx = parseInt(btn.dataset.wgIndex || '0', 10) || 0;
            if (isTelegramApp() && user) {
                if (await serverDownload(btn, user, idx, name, '', 'config', btn.dataset.orderId)) closeOpenConfigDetail(btn);
                return;
            }
            const ok = await triggerBlobDownload(new Blob([conf], { type: 'application/octet-stream' }), name, conf);
            if (ok) closeOpenConfigDetail(btn);
        });
    });

    $scope.querySelectorAll('[data-url-download]').forEach((btn) => {
        btn.addEventListener('click', async (ev) => {
            ev.preventDefault();
            ev.stopPropagation();
            const src = downloadSources.get(btn.dataset.downloadId || '') || '';
            const name = btn.dataset.urlName || 'config.conf';
            if (!src) return;
            const sourceUser = btn.dataset.urlUser || '';
            if (sourceUser) {
                const index = parseInt(btn.dataset.urlIndex || '0', 10) || 0;
                if (await serverDownload(btn, sourceUser, index, name, '', 'config', btn.dataset.orderId)) closeOpenConfigDetail(btn);
                return;
            }
            const uok = await downloadFromUrl(src, name, { label: 'remote-file' });
            if (uok) closeOpenConfigDetail(btn);
        });
    });

    fileBtns.forEach((btn) => {
        btn.addEventListener('click', async (ev) => {
            ev.preventDefault();
            ev.stopPropagation();
            const src = btn.dataset.fileSrc || '';
            const rawText = btn.dataset.fileText || '';
            const name = btn.dataset.fileName || 'config.conf';
            if (!src && !rawText) {
                return;
            }
            try { hapticImpact('light'); } catch (_) {}
            const fileUser = btn.dataset.fileUser || '';
            if (isTelegramApp() && fileUser) {
                const index = parseInt(btn.dataset.fileIndex || '0', 10) || 0;
                if (await serverDownload(btn, fileUser, index, name, '', 'file', btn.dataset.orderId)) closeOpenConfigDetail(btn);
                return;
            }
            const blob = src
                ? dataUriToBlob(src)
                : new Blob([rawText], { type: 'application/octet-stream' });
            if (!blob) {
                toast('فایل نامعتبر است', 'error');
                return;
            }
            const fok = await downloadBlob(blob, name, { fallbackText: src ? decodeDataUriText(src) : rawText, label: 'inline-file' });
            if (fok) closeOpenConfigDetail(btn);
        });
    });

    $scope.querySelectorAll('[data-reveal-toggle]').forEach((btn) => {
        btn.addEventListener('click', (ev) => {
            ev.stopPropagation();
            const row = btn.closest('.rx-info-row');
            const valueEl = row ? row.querySelector('[data-info-value]') : null;
            if (!valueEl) return;
            const revealed = valueEl.classList.toggle('is-revealed');
            valueEl.textContent = revealed ? valueEl.dataset.infoValue : '••••••••';
            btn.innerHTML = svgIcon(revealed ? EYE_OFF_PATH : EYE_PATH);
            try { hapticImpact('light'); } catch (_) {}
        });
    });

    $scope.querySelectorAll('[data-copy-row]').forEach((row) => {
        row.addEventListener('click', async (ev) => {
            if (ev.target.closest('[data-reveal-toggle]')) return;
            ev.stopPropagation();
            const iconEl = row.querySelector('[data-copy-icon]');
            const ok = await copyToClipboard(row.dataset.copyValue || '');
            if (ok) await flashCopyFeedback(iconEl, row.dataset.copyLabel || 'مقدار');
            else toast('خطا در کپی', 'error');
        });
    });

    $scope.querySelectorAll('[data-copy-all]').forEach((btn) => {
        btn.addEventListener('click', async (ev) => {
            ev.stopPropagation();
            const ok = await copyToClipboard(btn.dataset.copyValue || '');
            if (ok) await flashCopyFeedback(btn.querySelector('svg') ? btn : null, 'اطلاعات کانفیگ');
            else toast('خطا در کپی', 'error');
        });
    });

    $scope.querySelectorAll('[data-cfg-pager]').forEach((pagerEl) => {
        const $pages = pagerEl.previousElementSibling;
        if (!$pages || !$pages.classList.contains('cfg-pages')) return;
        const totalPages = Number($pages.dataset.totalPages) || 1;
        const $prev = pagerEl.querySelector('[data-cfg-prev]');
        const $next = pagerEl.querySelector('[data-cfg-next]');
        const $info = pagerEl.querySelector('[data-cfg-pager-info]');

        function showPage(page) {
            pagerEl.dataset.page = String(page);
            $pages.querySelectorAll('.cfg-page').forEach((el) => {
                el.hidden = Number(el.dataset.page) !== page;
            });
            $info.textContent = `صفحه ${page + 1} از ${totalPages}`;
            $prev.disabled = page <= 0;
            $next.disabled = page >= totalPages - 1;
        }

        $prev.addEventListener('click', () => {
            const page = Number(pagerEl.dataset.page) || 0;
            if (page <= 0) return;
            try { hapticImpact('light'); } catch (_) {}
            showPage(page - 1);
            pagerEl.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        });
        $next.addEventListener('click', () => {
            const page = Number(pagerEl.dataset.page) || 0;
            if (page >= totalPages - 1) return;
            try { hapticImpact('light'); } catch (_) {}
            showPage(page + 1);
            pagerEl.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        });
    });
}

function fmtNum(n) {
    return Number(n || 0).toLocaleString('fa-IR');
}

const unavailableMetric = 'نامشخص';
const unboundedTraffic = Symbol('unbounded traffic');
const unknownTraffic = { used: null, total: null, remaining: null, percent: null };
const maxTrafficBytes = 9223372036854775807n;
const maxSafeBytes = BigInt(Number.MAX_SAFE_INTEGER);
const validMetric = value => Number.isFinite(value) && value >= 0;
const validCount = value => Number.isSafeInteger(value) && value >= 0;
const displayText = value => typeof value === 'string' ? value.trim() : '';

function metricBytes(bytes, gigabytes) {
    if (validMetric(bytes)) return bytes;
    if (!validMetric(gigabytes)) return null;
    const converted = gigabytes * 1024 ** 3;
    return Number.isFinite(converted) ? converted : null;
}

function rebeccaTraffic(evidence) {
    if (!evidence || typeof evidence !== 'object' || Array.isArray(evidence) || Object.keys(evidence).length !== 3) {
        return unknownTraffic;
    }

    // undefined means an invalid field; null is the contract's explicit unknown.
    function read(entry) {
        if (!entry || typeof entry !== 'object' || Array.isArray(entry) || Object.keys(entry).length !== 2) return undefined;
        if (entry.state === 'unknown' && entry.bytes === null) return null;
        if (entry.state === 'unbounded' && entry.bytes === null) return unboundedTraffic;
        if (entry.state !== 'known' || typeof entry.bytes !== 'string' || !/^(?:0|[1-9][0-9]{0,18})$/.test(entry.bytes)) {
            return undefined;
        }
        const bytes = BigInt(entry.bytes);
        return bytes <= maxTrafficBytes ? bytes : undefined;
    }

    const used = read(evidence.usage);
    const total = read(evidence.quota);
    const remaining = read(evidence.remaining);
    if ([used, total, remaining].includes(undefined) || used === unboundedTraffic || used === 0n || total === 0n
        || (remaining === unboundedTraffic && total !== unboundedTraffic)) return unknownTraffic;

    const hasFinitePair = typeof used === 'bigint' && typeof total === 'bigint';
    const expectedRemaining = hasFinitePair ? (total > used ? total - used : 0n) : null;
    if (typeof remaining === 'bigint' && remaining !== expectedRemaining) return unknownTraffic;

    // Calculate tenths of a percent with integers, then convert the bounded display result.
    const percent = hasFinitePair ? (used >= total ? 100 : Number((used * 1000n + total / 2n) / total) / 10) : null;
    return { used, total, remaining, percent };
}

function legacyTraffic(info) {
    const used = metricBytes(info.used_traffic_bytes, info.used_traffic_gb);
    // A rounded zero GB alone cannot distinguish a small finite quota from legacy unbounded quota.
    const roundedTotal = validMetric(info.total_traffic_gb) && info.total_traffic_gb > 0 ? info.total_traffic_gb : null;
    const total = metricBytes(info.total_traffic_bytes, roundedTotal);
    const remaining = metricBytes(info.remaining_traffic_bytes, info.remaining_traffic_gb);
    const percent = total > 0 && used !== null ? trafficPercent(used, total) : null;
    return total === 0 ? { used, total: unboundedTraffic, remaining: unboundedTraffic, percent } : { used, total, remaining, percent };
}

function trafficBytesHtml(value) {
    // fmtBytes is safe for exact integers within the JS number range and for legacy numbers.
    if (typeof value === 'bigint' && value > maxSafeBytes) {
        return `${escapeHtml(value.toLocaleString('en-US')).replaceAll(',', ',<wbr>')} B`;
    }
    return escapeHtml(fmtBytes(Number(value)));
}

function renderTraffic(info) {
    const { used, total, remaining, percent } = info.panel_type === 'rebecca'
        ? rebeccaTraffic(info.traffic_evidence_v1) : legacyTraffic(info);
    const incomplete = used === null || total === null || remaining === null;

    const trend = info.traffic_forecast;
    const withinDateRange = value => Number.isSafeInteger(value) && value > 0 && value <= 8640000000000;
    let forecast = '';
    if (percent !== null && withinDateRange(trend?.estimated_at) && withinDateRange(trend?.checked_at)) {
        const date = new Intl.DateTimeFormat('fa-IR', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Tehran' });
        forecast = `<p class="muted">برآورد اتمام حجم بر اساس مصرف اخیر ${escapeHtml(date.format(trend.estimated_at * 1000))} · دادهٔ ${escapeHtml(date.format(trend.checked_at * 1000))}</p>`;
    }

    const metric = (label, value) => `<div><dt>${label}</dt><dd>${value === unboundedTraffic ? 'نامحدود' :
        value === null ? unavailableMetric : `<bdi dir="ltr">${trafficBytesHtml(value)}</bdi>`}</dd></div>`;
    const pctClass = percent >= 85 ? 'is-danger' : percent >= 60 ? 'is-warn' : '';
    return `
        <section class="sd-panel sd-traffic" aria-labelledby="service-traffic-title">
            <h2 class="sd-section-title" id="service-traffic-title">${icon('chart')} مصرف ترافیک</h2>
            <dl class="sd-traffic-metrics">
                ${metric('مصرف‌شده', used)}
                ${metric('حجم کل', total)}
                ${metric('باقی‌مانده', remaining)}
            </dl>
            ${percent === null ? '' : `
                <div class="progress" role="progressbar" aria-label="درصد مصرف ترافیک" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${percent.toFixed(1)}"><span class="progress-fill ${pctClass}" style="width:${percent.toFixed(1)}%"></span></div>
                <p class="sd-metric-note">${fmtNum(Math.round(percent))}٪ مصرف شده</p>`}
            ${forecast}
            ${incomplete ? '<p class="sd-metric-note">بخشی از اطلاعات مصرف در پاسخ اشتراک موجود نیست.</p>' : ''}
        </section>`;
}

function displayDate(value, labels = []) {
    const text = displayText(value);
    const format = /^[1-9][0-9]{3}\/(0[1-9]|1[0-2])\/(0[1-9]|[12][0-9]|3[01])(?: ([01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9])?$/;
    return labels.includes(text) || format.test(normalizeDigits(text))
        ? text : unavailableMetric;
}

let tehranTimeFormatter;
function timeEvidenceHtml(instant, dateOnly = false) {
    tehranTimeFormatter ??= new Intl.DateTimeFormat('fa-IR-u-ca-persian', {
        timeZone: 'Asia/Tehran', year: 'numeric', month: '2-digit', day: '2-digit',
        hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
    });
    const parts = Object.fromEntries(tehranTimeFormatter.formatToParts(instant).map(({ type, value }) => [type, value]));
    const day = `${parts.year}/${parts.month}/${parts.day}`;
    const label = dateOnly ? day : `${day} ${parts.hour}:${parts.minute}:${parts.second}`;
    return `<time datetime="${escapeHtml(instant.toISOString())}"><bdi>${escapeHtml(label)}</bdi></time>`;
}

function rebeccaTime(evidence) {
    const result = { expiry: unavailableMetric, onlineLabel: 'شواهد اتصال', online: unavailableMetric, reportedStatus: false };
    if (!evidence || typeof evidence !== 'object' || Array.isArray(evidence)
        || Object.keys(evidence).length !== 2 || !Object.hasOwn(evidence, 'expiry') || !Object.hasOwn(evidence, 'online')) {
        return result;
    }

    const { expiry, online } = evidence;
    if (expiry && typeof expiry === 'object' && !Array.isArray(expiry) && Object.keys(expiry).length === 2) {
        if (expiry.state === 'unbounded' && expiry.unix_seconds === null) {
            result.expiry = 'نامحدود';
        } else if (expiry.state === 'known' && typeof expiry.unix_seconds === 'string'
            && /^[1-9][0-9]{0,11}$/.test(expiry.unix_seconds) && Number(expiry.unix_seconds) <= 253402300799) {
            result.expiry = timeEvidenceHtml(new Date(Number(expiry.unix_seconds) * 1000), true);
        }
    }

    if (online && typeof online === 'object' && !Array.isArray(online) && Object.keys(online).length === 2) {
        if (online.state === 'known' && (online.value === 'online' || online.value === 'offline')) {
            result.onlineLabel = 'وضعیت اتصال گزارش‌شده';
            result.online = online.value === 'online' ? 'آنلاین' : 'آفلاین';
            result.reportedStatus = true;
        } else if (online.state === 'timestamp' && typeof online.value === 'string'
            && /^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/.test(online.value)) {
            const instant = new Date(online.value);
            // Some Date parsers normalize impossible days and 24:00 instead of rejecting them.
            if (Number.isFinite(instant.getTime()) && instant.toISOString() === online.value.replace('Z', '.000Z')) {
                result.onlineLabel = 'زمان اتصال ثبت‌شده';
                result.online = timeEvidenceHtml(instant);
            }
        }
    }
    return result;
}

export async function service(view, encodedUsername, encodedOrderId) {
    if (!view.isConnected) return;
    const route = window.location.hash;
    let username;
    let orderId;
    try {
        username = decodeURIComponent(encodedUsername || '');
        orderId = encodedOrderId ? decodeURIComponent(encodedOrderId) : '';
    } catch {
        view.innerHTML = '<div class="journey-feedback" role="status"><h1>نشانی اشتراک معتبر نیست</h1><a href="#/services">اشتراک‌های من</a></div>';
        return;
    }

    view.innerHTML = `
        <a href="#/services" class="page-back sd-back">
            ${icon('chevronRight', 'class="ico"')}
            <span>اشتراک‌های من</span>
        </a>

        <article class="service-detail-page" aria-label="جزئیات اشتراک">
            <p id="service-status" class="journey-status" role="status" aria-atomic="true" tabindex="-1"></p>
            <div class="sd-body" id="service-body" aria-busy="true">
            </div>
        </article>
    `;


    let read = 0;
    const $body = view.querySelector('#service-body');
    const status = view.querySelector('#service-status');
    const isCurrent = id => id === read && $body.isConnected && window.location.hash === route;
    async function loadAndRender(fresh = false) {
        if (!$body.isConnected) return;
        const id = ++read;
        const restoreFocus = $body.contains(document.activeElement) || document.activeElement === status;
        const mayReturnFocus = () => restoreFocus && (document.activeElement === status || document.activeElement === document.body);
        status.textContent = fresh ? 'در حال به‌روزرسانی جزئیات اشتراک…' : 'در حال دریافت جزئیات اشتراک…';
        if (restoreFocus) status.focus({ preventScroll: true });
        $body.setAttribute('aria-busy', 'true');
        $body.innerHTML = `<div aria-hidden="true">${skeletonList(4)}</div>`;
        let info;
        try {
            const params = { username, ...(orderId ? { order_id: orderId } : {}), ...(fresh ? { fresh: '1' } : {}) };
            const res = await call('service', { params });
            if (!isCurrent(id)) return;
            info = res?.obj;
            // The detail endpoint returns the exact resolved order for both URL forms.
            if (typeof info?.order_id !== 'string' || !info.order_id || (orderId && info.order_id !== orderId)) {
                throw new Error('Invalid service detail result');
            }
        } catch (err) {
            if (!isCurrent(id)) return;
            const sessionChanged = err?.code === 'SESSION_CHANGED';
            const isNational = err?.status === 200 && displayText(err.message).includes('وضعیت نت ملی این پنل روشن است');
            const title = isNational ? 'وضعیت نت ملی روشن است' : 'جزئیات اشتراک دریافت نشد';
            const description = sessionChanged ? 'نشست شما تغییر کرده است. جزئیات را از فهرست اشتراک‌ها باز کنید.'
                : isNational ? 'نمایش این اشتراک پس از خاموش‌شدن نت ملی پنل دوباره در دسترس خواهد بود.'
                    : 'برای دریافت جزئیات همین اشتراک دوباره تلاش کنید.';
            status.textContent = fresh ? 'به‌روزرسانی جزئیات اشتراک انجام نشد.' : 'اطلاعات اشتراک دریافت نشد.';
            $body.innerHTML = `
                <div class="empty journey-feedback sd-read-error">
                    ${icon(isNational ? 'box' : 'alert', 'class="ico ico-xxl ' + (isNational ? 'ico-muted' : 'ico-warn') + '"')}
                    <h2 tabindex="-1">${title}</h2>
                    <p>${description}</p>
                    <div class="journey-links">
                        ${sessionChanged ? '' : '<button class="btn btn-ghost" type="button">تلاش مجدد</button>'}
                        <a class="btn btn-ghost" href="#/services">فهرست اشتراک‌ها</a>
                        <a class="btn btn-ghost" href="#/account?payments=1">وضعیت پرداخت‌ها</a>
                    </div>
                </div>
            `;
            const retry = $body.querySelector('button');
            retry?.addEventListener('click', () => { if (isCurrent(id)) loadAndRender(fresh); });
            if (mayReturnFocus()) (retry || $body.querySelector('h2')).focus();
            return;
        } finally {
            if (isCurrent(id)) $body.setAttribute('aria-busy', 'false');
        }
        orderId = info.order_id;
        const session = getSession();
        renderBody($body, info, username, (force = false) => {
            if ($body.isConnected && isCurrentSession(session)) return loadAndRender(force);
        });
        status.textContent = fresh ? 'جزئیات اشتراک دریافت شد.' : '';
        if (mayReturnFocus()) {
            const target = fresh ? $body.querySelector('[data-action="update_info"]') : null;
            (target || $body.querySelector('h1')).focus();
        }
    }

    await loadAndRender();
}

function renderBody($body, info, username, reload) {
    setConfigUsername(info && info.username ? info.username : username, info && info.file_prefix, info?.order_id);


    const isStock = info.is_stock === true;
    const isStale = info.data_stale === true;
    const isManual = String(info.panel_type || '') === 'Manualsale';
    const timeEvidence = info.panel_type === 'rebecca' && !isStock
        ? rebeccaTime(isStale ? null : info.subscription_time_evidence_v1) : null;
    const online = timeEvidence?.online ?? escapeHtml(displayDate(info.online_at, ['آنلاین', 'آفلاین', 'متصل نشده']));
    const expiration = timeEvidence?.expiry ?? escapeHtml(displayDate(info.expiration_time, ['پس از اولین اتصال', 'نامحدود']));
    const lastUpdate = displayDate(info.last_subscription_update);
    const providerStatus = isStale ? '' : displayText(info.status).toLowerCase();
    const knownStatus = /^(active|expired|end_of_time|limited|end_of_volume|sendedwarn|on_hold|send_on_hold|disabled|disablebyadmin|disabledn|deactivev)$/.test(providerStatus);
    const st = serviceStatusBadge(knownStatus ? providerStatus : '');
    const statusBadge = st.badge;
    const statusText = st.text;
    const statusIcon = st.icon;

    const disabled = !isStale && Array.isArray(info.disabled_actions)
        && info.disabled_actions.every(action => typeof action === 'string' && action !== '')
        ? new Set(info.disabled_actions) : null;
    const visibleActions = disabled === null ? [] : ALL_ACTIONS.filter(a => !disabled.has(a.id)
        && (a.id !== 'toggle_status' || knownStatus));
    const { connection: connectionActions, primary: primaryActions, extra: extraActions } = managementActionGroups(visibleActions);
    const outputs = Array.isArray(info.service_output) ? info.service_output.filter(o => o && typeof o.type === 'string') : [];
    const shownOutputs = outputs.filter(o => {
        const type = o.type.toLowerCase();
        if (isStale) return type === 'link' && o.value === info.subscription_url && typeof o.value === 'string' && o.value !== '';
        return disabled !== null && (type !== 'config' || !disabled.has('config'));
    });
    const ips = Array.isArray(info.ip_summary?.ips) ? info.ip_summary.ips.filter(ip => displayText(ip)) : [];
    const devices = Array.isArray(info.hwid_info?.devices)
        ? info.hwid_info.devices.filter(device => device && typeof device === 'object' && !Array.isArray(device)) : [];
    const allowedUsers = displayText(info.allowed_users);
    const displayCount = value => validCount(value) ? String(value) : unavailableMetric;
    $body.innerHTML = `
        <section class="sd-hero sd-panel ${statusBadge}" aria-label="مشخصات اشتراک">
            <div class="sd-hero-top"><span class="sd-hero-icon">${icon('globe')}</span><span class="sd-eyebrow">جزئیات اشتراک</span>
            <span class="badge ${statusBadge}">
                ${icon(statusIcon, 'class="ico"')}
                ${escapeHtml(statusText)}
            </span>
            </div>
            <h1 class="journey-title" tabindex="-1"><bdi>${escapeHtml(info.display_username || info.username || username)}</bdi></h1>
            ${info.panel_user_id ? `<div class="sd-identifier"><span>شناسهٔ اشتراک</span><bdi>${escapeHtml(info.panel_user_id)}</bdi></div>` : ''}
            <p class="muted">نام پلن · ${escapeHtml(info.plan_label || info.product_name || '—')}</p>
        </section>

        ${['on_hold', 'send_on_hold'].includes(providerStatus) ? `
        <details class="sd-panel">
            <summary>راهنمای اولین اتصال</summary>
            <ol><li>از دکمهٔ دریافت کانفیگ یا لینک اشتراک در همین صفحه استفاده کنید.</li>
                <li>کانفیگ را در برنامهٔ اتصال دستگاه وارد کنید و یک‌بار وصل شوید.</li>
                <li>برای دیدن وضعیت جدید، «به‌روزرسانی اطلاعات» را بزنید.</li></ol>
        </details>` : ''}
        ${info.has_queued_renewal ? `
        <div class="queued-renewal-notice">
            <span class="dot"></span>
            <span style="white-space:pre-line">${escapeHtml(info.queued_renewal && info.queued_renewal.text ? info.queued_renewal.text : 'تمدید رزرو شده پس از پایان اعتبار اشتراک اعمال می‌شود.')}</span>
        </div>
        ` : ''}

        ${isStock ? `
        <section class="sd-panel sd-stock">
            <p class="muted center" style="font-size:13px">
                ${icon('box', 'class="ico ico-leading"')}
                این اشتراک از انبار کانفیگ ارسال شده است؛ نمایش لحظه‌ای مصرف برای آن در دسترس نیست.
            </p>
        </section>
        ` : isStale ? `
        <section class="sd-panel sd-read-notice">
            <h2 class="sd-section-title">${info.ownership_review === true ? 'مالکیت اشتراک در حال بررسی است' : 'اطلاعات پنل در دسترس نیست'}</h2>
            ${shownOutputs.length ? '<p class="sd-metric-note">لینک ذخیره‌شده را در بخش دریافت اتصال می‌بینید.</p>' : ''}
        </section>` : isManual ? '' : renderTraffic(info)}
        ${disabled === null && !isStale ? `
        <p class="sd-metric-note sd-read-notice">گزینه‌های مدیریت اشتراک در پاسخ سرور مشخص نشده‌اند.</p>` : ''}

        ${visibleActions.length > 0 ? `
        <section class="sd-management" aria-labelledby="service-management-title">
            <div class="sd-management-heading"><h2 class="sd-section-title" id="service-management-title">مدیریت اشتراک</h2></div>
            <div id="action-grid" class="sd-action-groups">
                ${connectionActions.length ? `<div class="sd-action-grid sd-connection-actions">${connectionActions.map(managementButton).join('')}</div>` : ''}
                ${visibleActions.filter(a => a.id === 'renew').map(managementButton).join('')}
                ${primaryActions.length > 0 ? `<div class="sd-action-grid">${primaryActions.map(managementButton).join('')}</div>` : ''}
                ${extraActions.length > 0 ? `<details class="sd-sensitive"><summary>${icon('settings')} تنظیمات بیشتر ${icon('chevronDown')}</summary><p>موقعیت، پشتیبانی و درخواست‌های سرویس</p><div class="sd-action-grid">${extraActions.map(managementButton).join('')}</div></details>` : ''}
            </div>
        </section>` : ''}

        <div id="action-panel-host" tabindex="-1"></div>
        <section class="sd-panel sd-config" id="service-config-host" aria-label="دریافت اتصال" tabindex="-1"></section>
        <section class="sd-panel sd-details" aria-label="اطلاعات اتصال">
            <h2 class="sd-section-title">اطلاعات اتصال</h2>
            <div class="kv">
                <span class="kv-label">${icon('calendar')} تاریخ انقضا</span>
                <span class="kv-value">${isStale ? unavailableMetric : expiration}</span>
            </div>
            ${!isStock && (!isStale || timeEvidence) ? `
            <div class="kv">
                <span class="kv-label">${icon('online')} ${timeEvidence?.onlineLabel ?? 'آخرین آنلاین'}</span>
                <span class="kv-value">${online}${timeEvidence?.reportedStatus ? ' <small class="muted">· زمان مشاهده نامشخص</small>' : ''}</span>
            </div>` : ''}
            ${isStock || isStale ? '' : `
            ${info.allowed_users != null ? `
            <div class="kv">
                <span class="kv-label">${icon('users')} تعداد کاربر مجاز</span>
                <span class="kv-value">${escapeHtml(allowedUsers || unavailableMetric)}</span>
            </div>
            ` : ''}
            ${info.ip_summary ? `
            <div class="kv">
                <span class="kv-label">${icon('globe')} تعداد IP مشاهده‌شده</span>
                <span class="kv-value">${displayCount(info.ip_summary.count)}</span>
            </div>
            ${ips.map((ip) => `
            <div class="kv">
                <span class="kv-label">${icon('pin')} IP متصل</span>
                <span class="kv-value mono">${escapeHtml(ip)}</span>
            </div>
            `).join('')}
            ` : ''}
            ${info.hwid_info ? `
            <div class="kv">
                <span class="kv-label">${icon('mobileDevice')} دستگاه‌های متصل</span>
                <span class="kv-value">${displayCount(info.hwid_info.used)} از ${displayCount(info.hwid_info.limit)} دستگاه</span>
            </div>
            ${devices.map((d) => `
            <div class="kv" style="flex-wrap:wrap;row-gap:4px">
                <span class="kv-label" style="flex:1 1 auto;min-width:0">${icon('mobileDevice')} ${escapeHtml(d.device_os ? (d.device_model ? `${d.device_os} (${d.device_model})` : d.device_os) : 'نامشخص')}</span>
                <span class="kv-value muted mono" style="font-size:12px;flex:0 0 auto">آخرین اتصال: ${escapeHtml(displayDate(d.last_seen))}</span>
            </div>
            `).join('')}
            ` : ''}
            <div class="kv">
                <span class="kv-label">${icon('refresh')} آخرین به‌روزرسانی</span>
                <span class="kv-value">${escapeHtml(lastUpdate)}</span>
            </div>
            `}
            ${info.note ? `
            <div class="kv">
                <span class="kv-label">${icon('note')} یادداشت</span>
                <span class="kv-value">${escapeHtml(info.note)}</span>
            </div>` : ''}
        </section>

        ${info.order_id ? `<a class="btn btn-outline mt-sm" href="#/tickets/new/${encodeURIComponent(info.order_id)}">${icon('shield')} تیکت برای این اشتراک</a>` : ''}
    `;
    const $cfgHost = $body.querySelector('#service-config-host');
    $cfgHost.innerHTML = shownOutputs.length === 0
        ? `<div class="muted center mono" style="font-size:12px">کانفیگی برای نمایش وجود ندارد</div>`
        : shownOutputs.map((o) => renderOutput({ ...o, isManual: isManual || isStock, compact: true })).join('');

    const hasLinkConfigs = shownOutputs.some(o => o.type.toLowerCase() === 'config');
    if (info.panel_type === 'pasarguard' && !isStock && hasLinkConfigs) {
        $cfgHost.insertAdjacentHTML('beforeend', clientFormatCardHtml());
        bindClientFormatCard($cfgHost, username, info.order_id);
    }

    bindConfigList($body);
    $body.querySelectorAll('.copy-btn').forEach((btn) => {
        btn.addEventListener('click', async (ev) => {
            ev.preventDefault();
            ev.stopPropagation();
            const txt = btn.dataset.copy || '';
            const ok = await copyToClipboard(txt);
            toast(ok ? 'کپی شد' : 'خطا در کپی', ok ? 'success' : 'error');
        });
    });

    const $grid = $body.querySelector('#action-grid');
    const $panel = $body.querySelector('#action-panel-host');
    let activeAction = null;
    const noteDraft = { text: String(info.note || '') };
    if ($grid) {
        $grid.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-action]');
            if (!btn?.isConnected || btn.disabled) return;
            const actionId = btn.dataset.action;
            hapticImpact('light');
            $panel.removeAttribute('role');
            $panel.removeAttribute('aria-label');
            activeAction = null;
            handleAction(actionId, info, username, $body, reload, btn, noteDraft);
            if (actionId === 'config' || actionId === 'subscription') {
                $cfgHost.focus({ preventScroll: true });
            } else if (actionId !== 'update_info') {
                activeAction = btn;
                $panel.setAttribute('role', 'region');
                $panel.setAttribute('aria-label', btn.querySelector('b').textContent);
                $panel.focus();
            }
        });
    }
    $panel.addEventListener('click', e => {
        if (!e.target.closest('[data-panel-close]')) return;
        activeAction?.focus();
        $panel.innerHTML = '';
        $panel.removeAttribute('role');
        $panel.removeAttribute('aria-label');
        $body.querySelectorAll('.sd-action.is-active').forEach(btn => btn.classList.remove('is-active'));
    });
}


function handleAction(actionId, info, username, $body, reload, btn, noteDraft) {
    const $panel = $body.querySelector('#action-panel-host');
    if (!$panel) return;


    $body.querySelectorAll('.action-tile').forEach((t) => t.classList.remove('is-active'));
    btn.classList.add('is-active');

    switch (actionId) {
        case 'config':
            showConfigSection($body, info, username);
            $panel.innerHTML = '';
            return;
        case 'subscription':
            scrollToSubscription($body, info);
            $panel.innerHTML = '';
            return;
        case 'update_info':
            $panel.innerHTML = '';
            reload(true);
            return;
        case 'note':
            renderNotePanel($panel, info, username, reload, noteDraft);
            return;
        case 'toggle_status':
            renderToggleStatusPanel($panel, info, username, reload);
            return;
        case 'report_problem':
            renderReportProblemPanel($panel, info, username);
            return;
        case 'renew':
            renderRenewPanel($panel, info, username, reload);
            return;
        case 'extra_time':
            renderExtraPanel($panel, info, username, 'time', reload);
            return;
        case 'extra_volume':
            renderExtraPanel($panel, info, username, 'volume', reload);
            return;
        case 'change_location':
            renderChangeLocationPanel($panel, username, info.order_id, reload);
            return;

        default:
            requestAdminAction($panel, actionId, username, info.order_id);
            return;
    }
}


const CLIENT_FORMATS = [
    { id: 'xray', label: 'Xray (JSON)' },
    { id: 'sing_box', label: 'sing-box (JSON)' },
    { id: 'clash_meta', label: 'Clash Meta (YAML)' },
];
const CLIENT_FORMAT_KEY = 'fx_client_format';

function defaultClientFormat() {
    try {
        const saved = localStorage.getItem(CLIENT_FORMAT_KEY);
        if (CLIENT_FORMATS.some((f) => f.id === saved)) return saved;
    } catch (_) {}
    const platform = String(tgPlatform() || '').toLowerCase();
    return (platform === 'ios' || platform === 'macos') ? 'sing_box' : 'xray';
}

function clientFormatCardHtml() {
    const selected = defaultClientFormat();
    return `
        <div class="sub-card" data-client-format-card>
            <p class="section-title">${icon('fileText')} کانفیگ کامل برنامه</p>
            <p class="muted" style="font-size:12px;margin:0 0 8px">فایل کامل تنظیمات (شامل DNS و مسیریابی پنل) را برای برنامه موردنظر دریافت کنید.</p>
            <div style="display:flex;gap:8px;align-items:center">
                <select data-client-format style="flex:1 1 auto;min-width:0;background:var(--surface-2);color:var(--text);border:1px solid var(--border);border-radius:12px;padding:11px 12px;font:inherit">
                    ${CLIENT_FORMATS.map((f) => `<option value="${f.id}" ${f.id === selected ? 'selected' : ''}>${escapeHtml(f.label)}</option>`).join('')}
                </select>
                <button type="button" class="btn btn-ghost" data-client-format-fetch style="white-space:nowrap">${icon('download', 'class="ico ico-sm"')} دریافت</button>
            </div>
            <div data-client-format-result style="margin-top:8px"></div>
        </div>
    `;
}

function bindClientFormatCard($host, username, orderId) {
    const $card = $host.querySelector('[data-client-format-card]');
    if (!$card) return;
    const $select = $card.querySelector('[data-client-format]');
    const $fetch = $card.querySelector('[data-client-format-fetch]');
    const $result = $card.querySelector('[data-client-format-result]');
    let documents = [];
    let names = [];
    let loadedType = '';

    $select.addEventListener('change', () => {
        try { localStorage.setItem(CLIENT_FORMAT_KEY, $select.value); } catch (_) {}
        $result.innerHTML = '';
        documents = [];
        names = [];
        loadedType = '';
    });

    $fetch.addEventListener('click', async () => {
        const clientType = $select.value;
        if (!CLIENT_FORMATS.some((f) => f.id === clientType)) return;
        $fetch.disabled = true;
        $result.innerHTML = `<div class="muted center mono" style="font-size:12px;padding:6px 0">در حال دریافت…</div>`;
        try {
            const res = await call('service_configs', { params: { username, order_id: orderId, client_type: clientType } });
            const obj = res?.obj || {};
            if (obj.client_type !== clientType || !Array.isArray(obj.configs) || obj.configs.length === 0) {
                $result.innerHTML = `<div class="muted center" style="font-size:12px;padding:6px 0">این فرمت از پنل دریافت نشد؛ از لینک‌ها یا لینک اشتراک بالا استفاده کنید.</div>`;
                return;
            }
            documents = obj.configs.map((c) => String(c || ''));
            names = documents.map((_, i) => String((Array.isArray(obj.filenames) && obj.filenames[i]) || `config-${i + 1}.txt`));
            loadedType = clientType;
            $result.innerHTML = documents.map((_, i) => `
                <div style="display:flex;gap:6px;margin-top:6px">
                    <button type="button" class="btn btn-ghost" data-client-doc-download="${i}" style="flex:1 1 auto">${icon('download', 'class="ico ico-sm"')} ${escapeHtml(names[i])}</button>
                    <button type="button" class="btn btn-ghost" data-client-doc-copy="${i}" aria-label="کپی">${icon('copy', 'class="ico ico-sm"')}</button>
                </div>
            `).join('');
        } catch (err) {
            $result.innerHTML = `<div class="muted center" style="font-size:12px;padding:6px 0">${escapeHtml(err && err.message ? err.message : 'خطا در دریافت')}</div>`;
        } finally {
            $fetch.disabled = false;
        }
    });

    $result.addEventListener('click', async (ev) => {
        const dl = ev.target.closest('[data-client-doc-download]');
        const cp = ev.target.closest('[data-client-doc-copy]');
        if (!dl && !cp) return;
        ev.preventDefault();
        const i = parseInt((dl || cp).getAttribute(dl ? 'data-client-doc-download' : 'data-client-doc-copy'), 10) || 0;
        const doc = documents[i];
        if (!doc) return;
        try { hapticImpact('light'); } catch (_) {}
        if (cp) {
            const ok = await copyToClipboard(doc);
            toast(ok ? 'کپی شد' : 'خطا در کپی', ok ? 'success' : 'error');
            return;
        }
        if (isTelegramApp()) {
            await serverDownload(dl, username, i, names[i], loadedType, 'config', orderId);
            return;
        }
        await triggerBlobDownload(new Blob([doc], { type: 'application/octet-stream' }), names[i], doc);
    });
}

function closeOpenConfigDetail(btn) {
    try {
        const detail = btn.closest('.cfg-detail');
        if (detail) {
            detail.style.display = 'none';
        }
    } catch (_) {}
}

function scrollToConfig($body) {
    const $cfg = $body.querySelector('#service-config-host');
    if ($cfg) {
        const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)').matches;
        $cfg.scrollIntoView({ behavior: reducedMotion ? 'instant' : 'smooth', block: 'start' });
        if (reducedMotion) return;
        $cfg.classList.add('is-flash');
        setTimeout(() => $cfg.classList.remove('is-flash'), 1200);
    }
}

function scrollToSubscription($body, info) {


    scrollToConfig($body);
    if (!info.subscription_url) {
        toast('لینک اشتراک برای این اشتراک موجود نیست', 'warn', 3000);
    }
}


async function showConfigSection($body, info, username) {
    setConfigUsername(username, info && info.file_prefix, info?.order_id);
    const $cfg = $body.querySelector('#service-config-host');
    if (!$cfg) return;

    const outputs = Array.isArray(info.service_output) ? info.service_output : [];
    const hasInlineConfig = outputs.some((o) => {
        const t = String(o?.type || '').toLowerCase();
        return t === 'config' || t === 'password' || t === 'file';
    });


    if (hasInlineConfig) {
        scrollToConfig($body);
        return;
    }


    $cfg.innerHTML = `
        <p class="section-title">${icon('config')} کانفیگ‌ها</p>
        <div class="muted center mono" style="font-size:12px;padding:10px 0">در حال دریافت کانفیگ‌ها…</div>
    `;
    scrollToConfig($body);

    try {
        const res = await call('service_configs', { params: { username, order_id: info.order_id } });
        const obj = res?.obj || {};
        const configs = Array.isArray(obj.configs) ? obj.configs : [];

        if (configs.length === 0) {
            $cfg.innerHTML = `
                <p class="section-title">${icon('config')} کانفیگ‌ها</p>
                <div class="muted center" style="padding:10px 0">کانفیگی برای نمایش وجود ندارد</div>
            `;
            return;
        }

        const pageSize = 5;
        let page = 1;
        const totalPages = Math.max(1, Math.ceil(configs.length / pageSize));

        $cfg.innerHTML = `
            <p class="section-title">${icon('config')} کانفیگ‌ها (${configs.length})</p>
            <div id="cfg-list-host"></div>
            <div class="pager hidden" id="cfg-pager">
                <button class="btn btn-ghost" id="cfg-prev">${icon('chevronRight', 'class="ico ico-leading"')}قبلی</button>
                <span class="pager-info" id="cfg-pager-info"></span>
                <button class="btn btn-ghost" id="cfg-next">بعدی${icon('chevronLeft', 'class="ico ico-trailing"')}</button>
            </div>
        `;

        const $listHost = $cfg.querySelector('#cfg-list-host');
        const $pager = $cfg.querySelector('#cfg-pager');
        const $pagerInfo = $cfg.querySelector('#cfg-pager-info');
        const $prev = $cfg.querySelector('#cfg-prev');
        const $next = $cfg.querySelector('#cfg-next');

        function renderPage() {
            const offset = (page - 1) * pageSize;
            const pageConfigs = configs.slice(offset, offset + pageSize);
            $listHost.innerHTML = configListHtml(pageConfigs, undefined, offset, obj.downloads || {});

            $listHost.querySelectorAll('.copy-btn').forEach((btn) => {
                btn.addEventListener('click', async (ev) => {
                    ev.preventDefault();
                    ev.stopPropagation();
                    const txt = btn.dataset.copy || '';
                    const ok = await copyToClipboard(txt);
                    toast(ok ? 'کپی شد' : 'خطا در کپی', ok ? 'success' : 'error');
                });
            });
            bindConfigList($listHost);

            if (totalPages > 1) {
                $pager.classList.remove('hidden');
                $pagerInfo.textContent = `صفحه ${page} از ${totalPages}`;
                $prev.disabled = page <= 1;
                $next.disabled = page >= totalPages;
            } else {
                $pager.classList.add('hidden');
            }
        }

        $prev.addEventListener('click', () => {
            if (page <= 1) return;
            page -= 1;
            hapticImpact('light');
            renderPage();
            scrollToConfig($body);
        });
        $next.addEventListener('click', () => {
            if (page >= totalPages) return;
            page += 1;
            hapticImpact('light');
            renderPage();
            scrollToConfig($body);
        });

        renderPage();
        scrollToConfig($body);
    } catch (err) {
        $cfg.innerHTML = `
            <p class="section-title">${icon('config')} کانفیگ‌ها</p>
            <div class="empty">
                ${icon('alert', 'class="ico ico-xxl ico-warn"')}
                <h3>خطا در دریافت کانفیگ‌ها</h3>
                <p class="muted">${escapeHtml(err.message || '')}</p>
            </div>
        `;
    }
}


function renderNotePanel($panel, info, username, reload, draft) {
    $panel.innerHTML = `
        <div class="card-section sd-form">
            ${actionPanelHeading('یادداشت اشتراک', 'note')}
            <div class="form-row mt-sm">
                <label for="note-input">متن یادداشت (حداکثر ۲۰۰ کاراکتر)</label>
                <input id="note-input" type="text" maxlength="200"
                       placeholder="مثلاً: گوشی همسر"
                       value="${escapeHtml(draft.text)}" />
            </div>
            <div class="row-spread mt-md" style="gap:8px">
                <button id="note-save" type="button" class="btn btn-primary" style="flex:1">
                    ${icon('check', 'class="ico ico-leading"')}
                    <span class="note-save-label">ذخیره یادداشت</span>
                </button>
                <button id="note-clear" type="button" class="btn btn-ghost">
                    ${icon('close', 'class="ico ico-leading"')}
                    <span>پاک کردن</span>
                </button>
            </div>
        </div>
    `;

    const $input = $panel.querySelector('#note-input');
    const $save = $panel.querySelector('#note-save');
    const $clear = $panel.querySelector('#note-clear');
    const $close = $panel.querySelector('[data-panel-close]');
    const $label = $save.querySelector('.note-save-label');
    $input.addEventListener('input', () => { draft.text = $input.value; });

    async function submit(text) {
        draft.text = $input.value;
        const old = $label.textContent;
        $save.disabled = true;
        $clear.disabled = true;
        $close.disabled = true;
        $label.textContent = 'در حال ذخیره…';
        try {
            const res = await call('service_simple_action', {
                method: 'POST',
                body: { action: 'note', username, order_id: info.order_id, text },
            });
            const obj = res?.obj || {};
            toast(obj.message || 'انجام شد', 'success', 2500);
            hapticNotify('success');
            await reload();
        } catch (err) {
            hapticNotify('error');
            toast(err.message || 'خطا در ذخیره یادداشت', 'error', 4000);
        } finally {
            $save.disabled = false;
            $clear.disabled = false;
            $close.disabled = false;
            $label.textContent = old;
        }
    }

    $save.addEventListener('click', () => submit(($input.value || '').trim()));
    $clear.addEventListener('click', () => {
        $input.value = '';
        submit('');
    });
}


function renderToggleStatusPanel($panel, info, username, reload) {
    const isActive = displayText(info.status).toLowerCase() === 'active';
    const willBecome = isActive ? 'غیرفعال' : 'فعال';
    const cta = isActive ? 'تأیید و غیرفعال کردن' : 'تأیید و فعال کردن';
    const ico = isActive ? 'power' : 'online';

    $panel.innerHTML = `
        <div class="card-section sd-form">
            ${actionPanelHeading('تغییر وضعیت اشتراک', ico)}
            <div class="sd-status-change">
                <span><small>وضعیت فعلی</small><b class="${isActive ? 'sd-state-on' : 'sd-state-off'}">${escapeHtml(isActive ? 'فعال' : 'غیرفعال')}</b></span>
                ${icon('arrowLeft')}
                <span><small>پس از تأیید</small><b class="${isActive ? 'sd-state-off' : 'sd-state-on'}">${willBecome}</b></span>
            </div>
            <p class="sd-form-description">${isActive ? 'با غیرفعال‌کردن، اتصال این اشتراک متوقف می‌شود.' : 'با فعال‌کردن، وضعیت این اشتراک به فعال تغییر می‌کند.'}</p>
            <button id="toggle-confirm" type="button" class="btn btn-primary btn-block mt-md ${isActive ? 'sd-confirm-off' : ''}">
                ${icon(ico, 'class="ico"')}
                <span class="toggle-label">${escapeHtml(cta)}</span>
            </button>
        </div>
    `;

    const $btn = $panel.querySelector('#toggle-confirm');
    const $label = $btn.querySelector('.toggle-label');
    $btn.addEventListener('click', async () => {
        const old = $label.textContent;
        $btn.disabled = true;
        $label.textContent = 'در حال انجام…';
        try {
            const res = await call('service_simple_action', {
                method: 'POST',
                body: { action: 'toggle_status', username, order_id: info.order_id, desired_status: isActive ? 'disabled' : 'active' },
            });
            const obj = res?.obj || {};
            toast(obj.message || 'انجام شد', 'success', 2500);
            hapticNotify('success');
            await reload();
        } catch (err) {
            hapticNotify('error');
            toast(err.message || 'خطا در تغییر وضعیت', 'error', 4000);
            $btn.disabled = false;
            $label.textContent = old;
        }
    });
}


function renderReportProblemPanel($panel, info, username) {
    $panel.innerHTML = `
        <div class="card-section">
            <p class="section-title">${icon('alert')} ارسال گزارش اختلال</p>
            <p class="muted" style="font-size:13px">یک پیام کوتاه (اختیاری) برای ادمین بنویسید. ادمین پس از بررسی با شما در تماس خواهد بود.</p>
            <div class="form-row mt-sm">
                <textarea id="report-text" rows="3" maxlength="500"
                          placeholder="مثلاً: سرعت اشتراک از ساعت ۲۰ افت کرده است."></textarea>
            </div>
            <button id="report-submit" type="button" class="btn btn-primary btn-block mt-md">
                ${icon('send', 'class="ico ico-leading"')}
                <span class="report-label">ارسال گزارش</span>
            </button>
        </div>
    `;

    const $btn = $panel.querySelector('#report-submit');
    const $txt = $panel.querySelector('#report-text');
    const $label = $btn.querySelector('.report-label');
    $btn.addEventListener('click', async () => {
        const old = $label.textContent;
        $btn.disabled = true;
        $label.textContent = 'در حال ارسال…';
        try {
            const res = await call('service_simple_action', {
                method: 'POST',
                body: { action: 'report_problem', username, order_id: info.order_id, text: ($txt.value || '').trim() },
            });
            const obj = res?.obj || {};
            $panel.innerHTML = `
                <div class="card-section">
                    <div class="empty">
                        ${icon('checkCircle', 'class="ico ico-xxl ico-success"')}
                        <h3>گزارش ارسال شد</h3>
                        <p class="muted">${escapeHtml(obj.message || 'ادمین به‌زودی بررسی می‌کند.')}</p>
                    </div>
                </div>`;
            hapticNotify('success');
        } catch (err) {
            hapticNotify('error');
            toast(err.message || 'خطا در ارسال گزارش', 'error', 4000);
            $btn.disabled = false;
            $label.textContent = old;
        }
    });
}


const renewalAttempts = new Map();
let renewalGeneration = -1;
function renewalsForSession() {
    const generation = getSession().generation;
    if (generation !== renewalGeneration) {
        renewalAttempts.clear();
        renewalGeneration = generation;
    }
    return renewalAttempts;
}

async function renderRenewPanel($panel, info, username, reload) {
    const orderId = info.order_id;
    const outstanding = renewalsForSession().get(orderId);
    if (outstanding) {
        $panel.innerHTML = `<div class="card-section sd-form">
            ${actionPanelHeading('پیگیری تمدید', 'rotate')}<div data-renew-recovery></div>
        </div>`;
        renderJourneyOutcome($panel.querySelector('[data-renew-recovery]'),
            { kind: outstanding === 'payment' ? 'pending' : 'unknown', focus: false });
        return;
    }
    $panel.innerHTML = `
        <div class="card-section sd-form">
            ${actionPanelHeading('تمدید اشتراک', 'rotate')}
            <div id="renew-list">${skeletonList(3)}</div>
            <div id="renew-confirm-host"></div>
            <div id="renew-pay-host"></div>
        </div>
    `;

    const $loadingList = $panel.querySelector('#renew-list');
    let opts = null;
    try {
        const res = await call('service_renew_options', { params: { username, order_id: info.order_id } });
        if (!$loadingList.isConnected) return;
        opts = res?.obj;
        if (!Array.isArray(opts?.products)) throw new Error('پلن‌های تمدید دریافت نشد.');
    } catch (err) {
        if (!$loadingList.isConnected) return;
        $loadingList.innerHTML = `
            <div class="empty">
                ${icon('alert', 'class="ico ico-xxl ico-warn"')}
                <h3>دریافت پلن‌ها با خطا روبرو شد</h3>
                <p class="muted">${escapeHtml(err.message || '')}</p>
                <button class="btn btn-ghost" type="button">تلاش مجدد</button>
            </div>`;
        $loadingList.querySelector('button').addEventListener('click', () => renderRenewPanel($panel, info, username, reload), { once: true });
        return;
    }

    const products = Array.isArray(opts.products) ? opts.products : [];
    const current = opts.current_plan || null;
    const showPrice = !!opts.show_price;
    const custom = opts.custom || {};
    const $list = $panel.querySelector('#renew-list');

    if (products.length === 0 && !custom.enabled) {
        $list.innerHTML = `
            <div class="empty">
                ${icon('info', 'class="ico ico-xxl ico-muted"')}
                <h3>پلنی برای تمدید یافت نشد</h3>
                <p class="muted">برای این پنل، محصول یا تعرفه‌ی حجم دلخواه فعالی تنظیم نشده است. لطفاً با پشتیبانی در ارتباط باشید.</p>
            </div>`;
        return;
    }

    const planRow = (p, cls = '') => {
        const meta = [];
        if (Number(p.volume_gb) > 0) meta.push(`<span>${icon('box','class="ico ico-sm"')} ${escapeHtml(String(p.volume_gb))} گیگابایت</span>`);
        if (Number(p.time_days) > 0) meta.push(`<span>${icon('hourglass','class="ico ico-sm"')} ${escapeHtml(String(p.time_days))} روز</span>`);
        if (p.ip_limit_guard_active) meta.push(`<span>${icon('users','class="ico ico-sm"')} ${escapeHtml(fmtIpLimit(p.ip_limit))}</span>`);
        const priceTag = showPrice
            ? `<span class="amt mono">${fmtNum(p.price)} <span class="muted" style="font-weight:400">تومان</span></span>`
            : `<span class="amt">${icon('select', 'class="ico ico-lg"')}</span>`;
        return `
            <button class="plan ${cls}" data-code="${escapeHtml(p.code)}"
                    data-price="${escapeHtml(String(p.price))}"
                    data-name="${escapeHtml(p.name)}"
                    data-volume="${escapeHtml(String(p.volume_gb))}"
                    data-time="${escapeHtml(String(p.time_days))}">
                <div class="plan-info">
                    <div class="plan-title">${escapeHtml(`${fmtGb(p.volume_gb)} · ${fmtDays(p.time_days)}`)}${p.is_current ? ' · پلن فعلی' : ''}</div>
                    <div class="plan-meta">${meta.join('')}</div>
                </div>
                <div class="plan-price">${priceTag}</div>
            </button>
        `;
    };

    let listHtml = '';
    if (current) listHtml += planRow(current, 'plan-current');
    listHtml += products.filter((p) => !current || p.code !== current.code).map((p) => planRow(p)).join('');

    if (custom.enabled) {
        listHtml += `
            <button class="plan plan-custom" data-code="__custom__">
                <div class="plan-info">
                    <div class="plan-title">${icon('settings')} ساخت پلن سفارشی</div>
                    <div class="plan-meta">
                        <span>${custom.duration_pricing ? 'تعرفه بر اساس مدت' : `${fmtNum(custom.price_per_gb)} تومان/گیگ`}</span>
                        <span>${custom.duration_pricing ? '' : `${fmtNum(custom.price_per_day)} تومان/روز`}</span>
                    </div>
                </div>
                <div class="plan-price"><span class="amt">${icon('select', 'class="ico ico-lg"')}</span></div>
            </button>`;
    }

    $list.innerHTML = listHtml;

    $list.addEventListener('click', (e) => {
        const btn = e.target.closest('.plan');
        if (!btn || renewalsForSession().has(orderId)) return;
        hapticImpact('light');
        if (btn.dataset.code === '__custom__') {
            renderRenewCustomForm($panel, opts, username, orderId, reload, info.is_stock === true);
        } else {
            const choice = {
                code: btn.dataset.code,
                name: btn.dataset.name,
                price: Number(btn.dataset.price || 0),
                volume_gb: Number(btn.dataset.volume || 0),
                time_days: Number(btn.dataset.time || 0),
            };
            renderRenewConfirm($panel, opts, choice, username, orderId, reload, info.is_stock === true);
        }
    });

    if (products.length === 0 && custom.enabled) {
        $list.hidden = true;
        renderRenewCustomForm($panel, opts, username, orderId, reload, info.is_stock === true);
    }
}

function renderRenewCustomForm($panel, opts, username, orderId, reload, stock) {
    const c = opts.custom || {};
    const volFixed = Number(c.min_volume_gb) === Number(c.max_volume_gb) && Number(c.max_volume_gb) > 0;
    const timeFixed = Number(c.min_time_days) === Number(c.max_time_days) && Number(c.max_time_days) > 0;
    const tariffs = Object.keys(c.duration_tariffs || {}).map(Number);
    let selectedDays = c.duration_pricing ? (tariffs[0] ?? NaN) : Number(c.min_time_days);
    const $host = $panel.querySelector('#renew-confirm-host');
    $panel.querySelector('#renew-pay-host').innerHTML = '';
    $host.innerHTML = `
        <div class="card-section sd-custom-renew">
            <h3>پلن را متناسب با نیازت بساز</h3>
            <p class="sd-form-description">
                حجم: بین ${fmtNum(c.min_volume_gb)} و ${fmtNum(c.max_volume_gb)} گیگابایت ·
                زمان: ${timeFixed ? `${fmtNum(c.min_time_days)} روز` : `بین ${fmtNum(c.min_time_days)} و ${fmtNum(c.max_time_days)} روز`}
            </p>
            <div class="form-row mt-sm">
                <label for="cv-volume">حجم (گیگابایت)</label>
                <input id="cv-volume" type="number" inputmode="numeric"
                       min="${c.min_volume_gb}" max="${c.max_volume_gb}"
                       value="${volFixed ? c.min_volume_gb : ''}" ${volFixed ? 'readonly' : ''}
                       placeholder="${c.min_volume_gb}-${c.max_volume_gb}" />
            </div>
            <div class="form-row mt-sm">
                <label${c.duration_pricing ? '' : ' for="cv-time"'}>مدت اشتراک (روز)</label>
                ${c.duration_pricing ? durationCardsHtml(c.duration_tariffs, selectedDays) : `<input id="cv-time" type="number" inputmode="numeric"
                       min="${c.min_time_days}" max="${c.max_time_days}"
                       value="${timeFixed ? c.min_time_days : ''}" ${timeFixed ? 'readonly' : ''}
                       placeholder="${c.min_time_days}-${c.max_time_days}" />`}
            </div>
            ${customPriceSummaryHtml()}
            <button id="cv-submit" type="button" disabled class="btn btn-primary btn-block mt-md">
                ${icon('check', 'class="ico ico-leading"')}
                <span class="cv-label">ادامه</span>
            </button>
        </div>
    `;

    const $vol = $host.querySelector('#cv-volume');
    const $time = $host.querySelector('#cv-time');
    const $summary = $host.querySelector('[data-price-summary]');
    const $submit = $host.querySelector('#cv-submit');
    let priceSeq = 0;
    let monetary = null;
    const currentDays = () => $time ? Number($time.value || 0) : selectedDays;
    const recompute = async () => {
        const seq = ++priceSeq;
        monetary = null;
        const v = $vol.value === '' ? NaN : Number($vol.value);
        const d = currentDays();
        $submit.disabled = true;
        const knownTariff = c.duration_pricing ? Number(c.duration_tariffs?.[d]) : NaN;
        const tariff = Number.isFinite(knownTariff) ? knownTariff : null;
        if (!Number.isInteger(v) || !Number.isInteger(d) || v < c.min_volume_gb || v > c.max_volume_gb || d < c.min_time_days || d > c.max_time_days
            || (c.duration_pricing && !tariffs.includes(d))) {
            updateCustomPriceSummary($summary, { volume: v, days: d, tariff, state: 'error', message: 'حجم و زمان مجاز را انتخاب کنید' });
            return;
        }
        updateCustomPriceSummary($summary, { volume: v, days: d, tariff });
        try {
            const r = await call('service_renew_preview', { method: 'POST', body: { username, order_id: orderId, custom: { volume_gb: v, time_days: d } } });
            if (seq !== priceSeq || !$summary.isConnected) return;
            const pricing = r?.obj?.pricing;
            if (!pricing || pricing.volume_gb !== v || pricing.time_days !== d || pricing.price === null || pricing.price === undefined || !Number.isFinite(pricing.price) || Number(pricing.price) < 0
                || pricing.price_per_gb === null || pricing.price_per_gb === undefined || !Number.isFinite(pricing.price_per_gb) || pricing.price_per_gb < 0) {
                throw new Error('قیمت معتبر دریافت نشد؛ دوباره تلاش کنید.');
            }
            const blocked = !!r?.obj?.blocked;
            monetary = blocked ? null : pricing;
            updateCustomPriceSummary($summary, { volume: v, days: d, tariff: Number(pricing.price_per_gb), total: Number(pricing.price),
                state: blocked ? 'error' : 'ready', message: blocked ? (r.obj.text || 'تمدید این اشتراک فعلاً امکان‌پذیر نیست.') : '' });
            $submit.disabled = blocked;
        } catch (err) {
            if (seq !== priceSeq || !$summary.isConnected) return;
            monetary = null;
            updateCustomPriceSummary($summary, { volume: v, days: d, state: 'error', message: err.message || 'خطا در محاسبه قیمت' });
        }
    };
    $vol.addEventListener('input', recompute);
    if ($time) $time.addEventListener('input', recompute);
    bindDurationCards($host, (days) => { selectedDays = days; recompute(); });
    recompute();

    $submit.addEventListener('click', () => {
        const v = parseInt($vol.value || '0', 10);
        const d = currentDays();
        if (!v || !d) { toast('حجم و زمان را وارد کنید', 'warn'); return; }
        if (v < c.min_volume_gb || v > c.max_volume_gb) {
            toast(`حجم باید بین ${c.min_volume_gb} و ${c.max_volume_gb} گیگ باشد`, 'warn', 4000);
            return;
        }
        if (d < c.min_time_days || d > c.max_time_days) {
            toast(`زمان باید بین ${c.min_time_days} و ${c.max_time_days} روز باشد`, 'warn', 4000);
            return;
        }
        if ($submit.disabled || !monetary || monetary.volume_gb !== v || monetary.time_days !== d) return;
        const price = Number(monetary.price);
        const choice = {
            code: '__custom__',
            fx_quote: monetary.fx_quote,
            price_per_gb: monetary.price_per_gb,
            duration_pricing: c.duration_pricing,
            name: '⚙️ پلن دلخواه',
            price,
            volume_gb: v,
            time_days: d,
            custom: { volume_gb: v, time_days: d },
        };
        renderRenewConfirm($panel, opts, choice, username, orderId, reload, stock);
    });
}

function renderRenewConfirm($panel, opts, choice, username, orderId, reload, stock) {
    const route = window.location.hash;
    const balance = Number(opts.balance || 0);
    const $host = $panel.querySelector('#renew-confirm-host');
    $panel.querySelector('#renew-pay-host').innerHTML = '';

    const meta = [];
    if (choice.volume_gb > 0) meta.push(`${icon('box','class="ico ico-sm"')} حجم: ${fmtNum(choice.volume_gb)} گیگابایت`);
    if (choice.time_days > 0) meta.push(`${icon('hourglass','class="ico ico-sm"')} زمان: ${fmtNum(choice.time_days)} روز`);

    $host.innerHTML = `
        <div class="card-section mt-md">
            <p class="section-title">${icon('rotate')} تأیید تمدید</p>
            <div class="kv">
                <span class="kv-label">پلن انتخابی</span>
                <span class="kv-value">${escapeHtml(choice.name)}</span>
            </div>
            ${meta.map((m) => `
            <div class="kv">
                <span class="kv-label muted" style="font-size:12px">${m.split(' ')[0]}</span>
                <span class="kv-value mono">${escapeHtml(m.replace(/<[^>]+>/g,'').trim())}</span>
            </div>`).join('')}
            <div id="rc-preview" class="muted mt-sm" style="font-size:12px;white-space:pre-line">در حال دریافت پیش‌نمایش تمدید…</div>
            <div class="kv">
                <span class="kv-label">${icon('coin')} مبلغ</span>
                <span class="kv-value mono accent" style="font-size:18px;font-weight:700" id="rc-amount">${fmtNum(choice.price)} تومان</span>
            </div>
            <div class="kv">
                <span class="kv-label">${icon('wallet')} موجودی</span>
                <span class="kv-value mono">${fmtNum(balance)} تومان</span>
            </div>

            <div class="form-row mt-sm" id="rc-discount-row" style="display:flex;gap:8px">
                <input id="rc-discount" type="text" inputmode="text" autocomplete="off"
                       placeholder="کد تخفیف (اختیاری)" style="flex:1" />
                <button id="rc-discount-apply" type="button" class="btn btn-secondary">اعمال</button>
            </div>
            <p class="muted" id="rc-discount-msg" style="font-size:12px;display:none"></p>

            <button id="rc-submit" type="button" class="btn btn-primary btn-block mt-md">
                ${icon('check', 'class="ico ico-leading"')}
                <span class="rc-label">پرداخت و تمدید</span>
            </button>
        </div>
    `;

    let appliedDiscount = '';
    let basePrice = Number(choice.price || 0);
    let payable = basePrice;
    if (choice.fx_quote === undefined) {
        choice.fx_quote = (choice.code === '__custom__' ? opts?.fx_quote?.custom : opts?.fx_quote?.product) || '';
    }
    const $disc = $host.querySelector('#rc-discount');
    const $discApply = $host.querySelector('#rc-discount-apply');
    const $discMsg = $host.querySelector('#rc-discount-msg');
    const $amount = $host.querySelector('#rc-amount');
    let submitting = false;

    if ($discApply && $disc) {
        $discApply.addEventListener('click', async () => {
            if (submitting) return;
            const code = String($disc.value || '').trim();
            if (!code) { toast('کد تخفیف را وارد کنید', 'warn'); return; }
            $discApply.disabled = true;
            try {
                appliedDiscount = code;
                await loadPreview();
                if (!$host.querySelector('#rc-submit')?.isConnected || !$discMsg.isConnected) return;
                $discMsg.style.display = 'block';
                $discMsg.textContent = 'کد تخفیف اعمال شد';
                hapticNotify('success');
            } catch (err) {
                appliedDiscount = '';
                await loadPreview(false);
                if (!$discMsg.isConnected) return;
                $discMsg.style.display = 'block';
                $discMsg.textContent = err.message || 'کد تخفیف نامعتبر است';
                hapticNotify('error');
            } finally {
                $discApply.disabled = false;
            }
        });
    }

    const $btn = $host.querySelector('#rc-submit');
    const $label = $btn.querySelector('.rc-label');
    const $preview = $host.querySelector('#rc-preview');
    let previewSeq = 0;
    const loadPreview = async (throwOnError = true) => {
        const seq = ++previewSeq;
        $btn.disabled = true;
        try {
            const previewBody = { username, order_id: orderId };
            if (appliedDiscount) previewBody.discount_code = appliedDiscount;
            if (choice.code === '__custom__') {
                previewBody.custom = choice.custom;
            } else {
                previewBody.product_code = choice.code;
            }
            const pr = await call('service_renew_preview', { method: 'POST', body: previewBody });
            if (seq !== previewSeq || !$btn.isConnected) return;
            const pobj = pr?.obj;
            if (!pobj || (pobj.payable == null && pobj.pricing?.price == null && typeof pobj.text !== 'string')) {
                throw new Error('پیش‌نمایش تمدید دریافت نشد.');
            }
            const price = pobj.payable ?? pobj.pricing?.price ?? basePrice;
            if (!validJourneyAmount(price) || (pobj.pricing && !validJourneyAmount(pobj.pricing.price))) {
                throw new Error('مبلغ تمدید دریافت نشد.');
            }
            if ($preview) $preview.textContent = String(pobj.text || '');
            if (choice.code === '__custom__' && pobj.pricing) {
                choice.price = basePrice = Number(pobj.pricing.price);
                choice.fx_quote = pobj.pricing.fx_quote || '';
                choice.price_per_gb = pobj.pricing.price_per_gb;
                choice.duration_pricing = pobj.pricing.mode === 'duration';
                if (choice.duration_pricing && $preview) $preview.textContent += `\n${choice.time_days} روز · ${choice.volume_gb} گیگ · ${fmtNum(choice.price_per_gb)} تومان به ازای هر گیگ`;
            }
            payable = Number(price);
            if ($amount) $amount.textContent = `${fmtNum(payable)} تومان`;
            if (pobj.renewal_reward > 0 && $preview) {
                $preview.textContent += `\n${fmtNum(pobj.renewal_reward)} تومان هدیهٔ تمدید از مبلغ کم شد.`;
            }
            $btn.disabled = !!pobj.blocked;
        } catch (err) {
            if (seq !== previewSeq || !$btn.isConnected) return;
            if ($preview) $preview.textContent = err.message || 'دریافت مبلغ تمدید ممکن نشد. دوباره تلاش کنید.';
            $btn.disabled = true;
            if (throwOnError) throw err;
        }
    };
    loadPreview(false);
    const renewalOperationId = Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');

    $btn.addEventListener('click', async () => {
        const attempts = renewalsForSession();
        if (!$btn.isConnected || $btn.disabled || submitting || attempts.has(orderId)) return;
        const session = getSession();
        const current = () => $btn.isConnected && window.location.hash === route && isCurrentSession(session);
        const setBusy = flag => {
            submitting = flag;
            $btn.disabled = flag;
            $discApply.disabled = flag;
        };
        const recover = (reference = '') => {
            if (current()) renderJourneyOutcome($host, { kind: 'unknown', reference });
        };
        setBusy(true);
        attempts.set(orderId, 'confirming');
        const shownAmount = $host.querySelector('#rc-amount')?.textContent || `${fmtNum(basePrice)} تومان`;
        const sure = await showConfirm(`آیا از تمدید اشتراک «${choice.name}» با مبلغ ${shownAmount} مطمئن هستید؟`).catch(() => false);
        if (!sure || !current()) {
            if (renewalGeneration === session.generation && attempts.get(orderId) === 'confirming') attempts.delete(orderId);
            if ($btn.isConnected) setBusy(!isCurrentSession(session));
            return;
        }
        const old = $label.textContent;
        attempts.set(orderId, 'writing');
        $label.textContent = 'در حال انجام…';
        try {
            const body = { username, order_id: orderId, operation_id: renewalOperationId, expected_price: payable };
            if (choice.code === '__custom__') {
                body.custom = choice.custom;
            } else {
                body.product_code = choice.code;
            }
            if (appliedDiscount) {
                body.discount_code = appliedDiscount;
            }
            if (choice.fx_quote) {
                body.fx_quote = choice.fx_quote;
            }
            const res = await call('service_renew_confirm', { method: 'POST', body });
            if (!current()) return;
            const obj = res?.obj || {};
            // The stock handler's explicit done payload predates the state field.
            if (obj.kind === 'done' && (['pending_verification', 'reserved', 'applied'].includes(obj.state)
                || (stock && obj.state == null && typeof obj.product?.code === 'string'))) {
                if (obj.state === 'pending_verification') {
                    attempts.set(orderId, 'payment');
                } else {
                    attempts.delete(orderId);
                }
                hapticNotify('success');
                const doneTitle = obj.state === 'pending_verification' ? 'در انتظار تأیید نهایی' : (obj.state === 'reserved' ? 'رزرو ثبت شد' : 'اشتراک تمدید شد');
                $host.innerHTML = `
                    <div class="card-section mt-md">
                        <div class="empty">
                            ${icon(obj.state === 'applied' || obj.state == null ? 'checkCircle' : 'clock', 'class="ico ico-xxl"')}
                            <h3 tabindex="-1">${escapeHtml(doneTitle)}</h3>
                            <p class="muted" style="white-space:pre-line">${escapeHtml(obj.message || '')}</p>
                            ${obj.cashback ? `<p class="muted mt-sm">🎉 ${fmtNum(obj.cashback)} تومان هدیهٔ تمدید از مبلغ پرداخت کم شد.</p>` : ''}
                            <p class="muted mono mt-sm" style="font-size:12px">موجودی جدید: ${fmtNum(obj.balance_after)} تومان</p>
                            <button type="button" class="btn btn-primary btn-block mt-md" data-renew-continue>بازخوانی جزئیات اشتراک</button>
                            ${obj.state === 'pending_verification' ? '<a href="#/account" class="btn btn-ghost">وضعیت پرداخت‌ها</a>' : ''}
                        </div>
                    </div>`;
                $host.querySelector('h3').focus();
                const $continue = $host.querySelector('[data-renew-continue]');
                if ($continue) {
                    $continue.addEventListener('click', () => {
                        $continue.disabled = true;
                        reload();
                    }, { once: true });
                }
                return;
            }
            if (obj.kind === 'requires_payment') {
                const $ckRenew = $panel.querySelector('#renew-pay-host');
                const outcome = await resolveJourneyWalletChoice($ckRenew, obj, call, current, resolveWalletChoice);
                if (!current()) return;
                if (outcome.kind === 'unknown') {
                    $ckRenew.replaceChildren();
                    recover(outcome.reference);
                    return;
                }
                if (outcome.kind === 'canceled') {
                    if ($ckRenew) $ckRenew.innerHTML = '';
                    attempts.delete(orderId);
                    setBusy(false);
                    $label.textContent = old;
                    $btn.focus();
                    return;
                }
                attempts.set(orderId, 'payment');
                renderRenewInlinePayment($panel, outcome.payment, reload, () => attempts.set(orderId, 'unknown'));
                return;
            }
            recover();
        } catch (err) {
            if (!current()) return;
            hapticNotify('error');
            const fxObj = err && err.data && err.data.obj;
            if (err && err.status === 409 && fxObj && fxObj.code === 'price_changed') {
                attempts.delete(orderId);
                if (!validJourneyAmount(fxObj.price)) {
                    setBusy(false);
                    $btn.disabled = true;
                    $label.textContent = old;
                    $preview.textContent = 'مبلغ جدید تمدید دریافت نشد. پلن را دوباره انتخاب کنید.';
                    return;
                }
                choice.price = Number(fxObj.price || choice.price || 0);
                choice.fx_quote = fxObj.fx_quote || '';
                toast(`${err.message || ''} مبلغ جدید: ${fmtNum(choice.price)} تومان`, 'warn', 7000);
                renderRenewConfirm($panel, opts, choice, username, orderId, reload, stock);
                return;
            }
            if (fxObj?.code === 'renewal_price_changed') {
                attempts.delete(orderId);
                setBusy(false);
                toast(err.message, 'warn', 5000);
                $label.textContent = old;
                await loadPreview(false);
                return;
            }
            if (fxObj?.code === 'checkout_closed') {
                attempts.delete(orderId);
                renderRenewConfirm($panel, opts, choice, username, orderId, reload, stock);
                toast(err.message, 'warn', 5000);
                return;
            }
            const msg = err.message || 'خطا در تمدید اشتراک';
            if (writeOutcomeUnknown(err)) {
                recover(writeReference(err));
            } else {
                attempts.delete(orderId);
                toast(msg, 'error', 5000);
                setBusy(false);
                $label.textContent = old;
            }
        }
    });
}


async function renderRenewInlinePayment($panel, pay, reload, markUnknown) {
    const $host = $panel.querySelector('#renew-pay-host');
    if (!$host) return;
    const amountDue = Number(pay.amount_due || 0);
    const username = String(pay.username || '');

    $host.innerHTML = `
        <div class="card-section mt-md">
            <div class="cart-banner">
                ${icon('wallet', 'class="ico ico-xxl ico-accent"')}
                <h3>پرداخت مبلغ کسری</h3>
                <p class="muted center" style="font-size:12px">
                    مبلغ کسری را با یکی از روش‌های زیر پرداخت کنید. نتیجهٔ تمدید پس از بررسی پرداخت مشخص می‌شود.
                </p>
            </div>

            <div class="kv mt-md">
                <span class="kv-label">${icon('alert')} مبلغ قابل پرداخت</span>
                <span class="kv-value mono accent" style="font-size:18px;font-weight:700">${fmtNum(amountDue)} تومان</span>
            </div>

            ${walletBreakdownHtml(pay.checkout)}
            <p class="section-title mt-md">${icon('creditCard')} انتخاب روش پرداخت</p>
            <div class="payment-methods" id="renew-pay-list">${skeletonList(3)}</div>

            <div id="pay-form-host"></div>
            <div id="pay-result-host"></div>
            <div data-payment-recovery></div>
            <a class="btn btn-ghost" data-payment-followup href="#/account?payments=1">وضعیت پرداخت‌ها</a>
        </div>
    `;

    const $list = $host.querySelector('#renew-pay-list');
    const recovery = $host.querySelector('[data-payment-recovery]');
    const session = getSession();
    const route = window.location.hash;
    const currentRoute = () => $list.isConnected && window.location.hash === route;
    const current = () => currentRoute() && isCurrentSession(session);
    let selecting = false;
    const setSelecting = (flag) => {
        selecting = flag;
        $list.querySelectorAll('button').forEach(button => { button.disabled = flag; });
    };
    let methods = [];
    try {
        const r = await call('payment_methods');
        const data = r?.obj || {};
        if (!Array.isArray(data.methods)) throw new Error('روش‌های پرداخت دریافت نشد.');
        methods = data.methods;
    } catch (err) {
        if (!current()) return;
        $list.innerHTML = `
            <div class="empty">
                ${icon('alert', 'class="ico ico-xxl ico-warn"')}
                <h3>خطا در دریافت روش‌های پرداخت</h3>
                <p class="muted">${escapeHtml(err.message || '')}</p>
                <button class="btn btn-ghost" type="button">تلاش مجدد</button>
            </div>`;
        $list.querySelector('button').addEventListener('click', () => {
            if (current()) renderRenewInlinePayment($panel, pay, reload, markUnknown);
            else if (currentRoute()) renderJourneyOutcome(recovery, { kind: 'unknown' });
        }, { once: true });
        return;
    }
    if (!current()) return;

    if (!methods.length) {
        $host.querySelector('#renew-pay-list').innerHTML = `
            <div class="empty">
                ${icon('info', 'class="ico ico-xxl ico-muted"')}
                <h3>روش پرداختی فعال نیست</h3>
            </div>`;
        return;
    }

    $list.innerHTML = methods.map(renderMethodCard).join('');
    $list.addEventListener('click', async (e) => {
        const card = e.target.closest('[data-method]');
        if (!card || selecting || !currentRoute()) return;
        if (!current()) {
            setSelecting(true);
            markUnknown();
            renderJourneyOutcome(recovery, { kind: 'unknown' });
            return;
        }
        $list.querySelectorAll('.pay-card').forEach((c) => c.classList.remove('is-selected'));
        card.classList.add('is-selected');
        hapticImpact('light');

        const method = methods.find((m) => m.id === card.dataset.method);
        if (!method) return;

        if (method.kind === 'url' && method.url) {
            const tg = window.Telegram && window.Telegram.WebApp;
            const u = String(method.url || '');
            const isTme = u.startsWith('https://t.me/') || u.startsWith('http://t.me/');
            if (tg && isTme && typeof tg.openTelegramLink === 'function') {
                tg.openTelegramLink(u);
            } else if (tg && typeof tg.openLink === 'function') {
                tg.openLink(u);
            } else {
                window.open(u, '_blank', 'noopener');
            }
            return;
        }

        const cryptoOfflineIds = ['crypto_offline', 'digitaltron'];
        if (method.kind === 'crypto_offline' || cryptoOfflineIds.includes(method.id)) {
            setSelecting(true);
            try {
                const mod = await import('./crypto-offline.js?v=7');
                if (!current()) return;
                if (mod && typeof mod.renderCryptoOffline === 'function') {
                    mod.renderCryptoOffline($panel, {
                        amount: amountDue,
                        checkoutId: pay.checkout_id || '',
                        pendingKind: 'renew',
                        pendingOne: `${username}%${pay.order_id}`,
                        onBack: () => reload(),
                    });
                    return;
                }
            } catch (loadErr) {
                console.warn('[service] crypto-offline import failed', loadErr);
            }
            setSelecting(false);
            toast('فلوی ارز آفلاین در دسترس نیست', 'error', 4000);
            return;
        }

        setSelecting(true);
        try {
            const r = await call('payment_init', {
                method: 'POST',
                body: {
                    method: method.id,
                    amount: amountDue,
                    renew_username: username,
                    checkout_id: pay.checkout_id || '',
                },
            });
            if (!current()) return;
            const obj = r?.obj;
            if (!isPaymentInstructions(method.id, obj)) {
                markUnknown();
                renderJourneyOutcome(recovery, { kind: 'unknown' });
                return;
            }
            const paymentId = paymentOrderId(obj.order_id);
            if (paymentId && isSpecializedPayment(obj)) {
                await mountSpecializedPayment($panel, obj, 'pending_action', paymentContext($list));
                return;
            }
            if (paymentId && obj.kind === 'url') {
                // The generic inline gateway assumes wallet recharge without a purchase username.
                // The exact watch route reads the renewal flow from the payment record.
                try {
                    if (/^https?:\/\//i.test(obj.url || '')) openPaymentLink(obj.url);
                } finally {
                    window.location.hash = `#/watch/${encodeURIComponent(paymentId)}`;
                }
                return;
            }
            const receiptRequired = obj.kind === 'carttocart' && !isVerifyPayment(obj);
            $host.querySelector('[data-payment-followup]').hidden = receiptRequired;
            const instructions = obj.kind === 'manual' && !obj.message
                ? { ...obj, message: 'وضعیت درخواست تمدید را با کد پیگیری بررسی کنید.' } : obj;
            if (mountVerifiedCard($host, instructions, renderCardToCard, { flow: 'pending_action' })) {
                renderJourneyOutcome(recovery, { kind: 'pending', paymentId, focus: false });
                return;
            }
            handleInitResult($host, method.id, instructions, {
                successText: 'پس از تأیید ادمین، اشتراک شما به‌صورت خودکار تمدید خواهد شد.',
                successCta:  { href: '#/services', label: 'بازگشت به اشتراک‌ها' },
                onSuccess: () => {
                    if (current() && receiptRequired) {
                        renderJourneyOutcome(recovery, { kind: 'pending', paymentId, focus: false });
                    }
                },
            });
            if (current()) {
                if (paymentId && !receiptRequired) renderJourneyOutcome(recovery, { kind: 'pending', paymentId, focus: false });
                const heading = $host.querySelector('#pay-result-host :is(h2,h3)');
                if (heading) { heading.tabIndex = -1; heading.focus(); }
            }
        } catch (err) {
            if (!currentRoute()) return;
            if (!current()) {
                markUnknown();
                renderJourneyOutcome(recovery, { kind: 'unknown' });
                return;
            }
            if (showVerifyPending($host, err, { onCancelled: () => {
                if (current()) setSelecting(false);
            } })) return;
            hapticNotify('error');
            const paymentId = paymentOrderId(err.data?.obj?.order_id);
            if (err.data?.obj?.code === 'gateway_payment_pending' && paymentId) {
                renderJourneyOutcome(recovery, { kind: 'pending', paymentId });
            } else if (writeOutcomeUnknown(err)) {
                markUnknown();
                renderJourneyOutcome(recovery, { kind: 'unknown', reference: writeReference(err) });
            } else {
                toast(err.message || 'خطا در آغاز پرداخت', 'error', 4000);
                renderJourneyOutcome(recovery, { kind: 'failed' });
                setSelecting(false);
            }
        }
    });
}


async function renderExtraPanel($panel, info, username, kind, reload) {
    const titleIcon = kind === 'time' ? 'hourglass' : 'box';
    const titleText = kind === 'time' ? 'خرید زمان اضافه' : 'خرید حجم اضافه';
    const unitLabel = kind === 'time' ? 'روز' : 'گیگابایت';

    $panel.innerHTML = `
        <div class="card-section">
            <p class="section-title">${icon(titleIcon)} ${escapeHtml(titleText)}</p>
            <div id="extra-host">${skeletonList(2)}</div>
        </div>
    `;
    const $host = $panel.querySelector('#extra-host');

    let q = null;
    try {
        const res = await call('service_extra_quote', { params: { username, order_id: info.order_id, kind } });
        q = res?.obj || {};
    } catch (err) {
        $host.innerHTML = `
            <div class="empty">
                ${icon('alert', 'class="ico ico-xxl ico-warn"')}
                <h3>خطا</h3>
                <p class="muted">${escapeHtml(err.message || '')}</p>
            </div>`;
        return;
    }

    const minA = Number(q.min || 1);
    const maxA = Number(q.max || 9999);
    let ppu = Number(q.price_per_unit || 0);
    let fxQuote = q.fx_quote || '';
    let fxStep = Number(q.fx_round_step || 0);
    let personalDiscount = Number(q.personal_discount || 0);
    const fxRound = (amount) => (fxStep > 0 && amount > 0 ? Math.ceil(amount / fxStep) * fxStep : amount);
    const estimatedPrice = (amount) => Math.round(fxRound(fxRound(amount * ppu) * (1 - personalDiscount / 100)));

    $host.innerHTML = `
        <p class="muted" style="font-size:13px">تعرفه هر ${unitLabel}: <span class="accent mono">${fmtNum(ppu)} تومان</span></p>
        <div class="form-row mt-sm">
            <label class="muted" style="font-size:12px">مقدار (${unitLabel})</label>
            <input id="extra-amount" type="number" inputmode="numeric" min="${minA}" max="${maxA}"
                   placeholder="بین ${minA} و ${maxA}" />
        </div>
        <div class="kv mt-sm">
            <span class="kv-label">${icon('coin')} مبلغ کل</span>
            <span class="kv-value mono accent" id="extra-total">۰ تومان</span>
        </div>
        <div class="kv">
            <span class="kv-label">${icon('wallet')} موجودی</span>
            <span class="kv-value mono">${fmtNum(q.balance || 0)} تومان</span>
        </div>
        <div class="form-row mt-sm" id="extra-discount-row" style="display:flex;gap:8px">
            <input id="extra-discount" type="text" autocomplete="off" placeholder="کد تخفیف (اختیاری)" style="flex:1" />
            <button id="extra-discount-apply" type="button" class="btn btn-secondary">اعمال</button>
        </div>
        <p class="muted" id="extra-discount-msg" style="font-size:12px;display:none"></p>
        <button id="extra-submit" type="button" class="btn btn-primary btn-block mt-md">
            ${icon('check', 'class="ico ico-leading"')}
            <span class="extra-label">پرداخت و افزودن</span>
        </button>
        <div id="extra-pay-host"></div>
    `;

    const $amount = $host.querySelector('#extra-amount');
    const $total = $host.querySelector('#extra-total');
    let appliedDiscount = '';
    let discountedTotal = null;
    const recompute = () => {
        const a = Number($amount.value || 0);
        appliedDiscount = '';
        discountedTotal = null;
        const $dmsg = $host.querySelector('#extra-discount-msg');
        if ($dmsg) $dmsg.style.display = 'none';
        $total.textContent = `${fmtNum(estimatedPrice(a))} تومان`;
    };
    $amount.addEventListener('input', recompute);

    const $disc = $host.querySelector('#extra-discount');
    const $discApply = $host.querySelector('#extra-discount-apply');
    const $discMsg = $host.querySelector('#extra-discount-msg');

    if ($discApply && $disc) {
        $discApply.addEventListener('click', async () => {
            const code = String($disc.value || '').trim();
            const a = parseInt($amount.value || '0', 10);
            if (!code) { toast('کد تخفیف را وارد کنید', 'warn'); return; }
            if (!a || a < minA || a > maxA) { toast(`ابتدا مقدار معتبر وارد کنید`, 'warn'); return; }
            $discApply.disabled = true;
            try {
                const r = await call('discount_validate', {
                    method: 'POST',
                    body: { code, context: kind === 'time' ? 'time' : 'volume', username, order_id: info.order_id, base_price: fxRound(a * ppu) },
                });
                const obj = r?.obj || {};
                appliedDiscount = code;
                if (obj.final_price != null) {
                    discountedTotal = Number(obj.final_price);
                    $total.textContent = `${fmtNum(discountedTotal)} تومان`;
                }
                $discMsg.style.display = 'block';
                $discMsg.textContent = obj.message || 'کد تخفیف اعمال شد';
                hapticNotify('success');
            } catch (err) {
                appliedDiscount = '';
                discountedTotal = null;
                $discMsg.style.display = 'block';
                $discMsg.textContent = err.message || 'کد تخفیف نامعتبر است';
                $total.textContent = `${fmtNum(estimatedPrice(a))} تومان`;
                hapticNotify('error');
            } finally {
                $discApply.disabled = false;
            }
        });
    }

    const $btn = $host.querySelector('#extra-submit');
    const $label = $btn.querySelector('.extra-label');
    const confirmationIds = new Map();
    $btn.addEventListener('click', async () => {
        const a = parseInt($amount.value || '0', 10);
        if (!a || a < minA || a > maxA) {
            toast(`مقدار باید بین ${minA} و ${maxA} ${unitLabel} باشد`, 'warn', 4000);
            return;
        }
        const sure = await showConfirm(`آیا از افزودن ${fmtNum(a)} ${unitLabel} با مبلغ ${$total.textContent} مطمئن هستید؟`);
        if (!sure) return;
        const old = $label.textContent;
        $btn.disabled = true;
        $label.textContent = 'در حال انجام…';
        try {
            const extraBody = appliedDiscount
                ? { username, order_id: info.order_id, kind, amount: a, discount_code: appliedDiscount }
                : { username, order_id: info.order_id, kind, amount: a };
            if (fxQuote) extraBody.fx_quote = fxQuote;
            const inputs = JSON.stringify([a, appliedDiscount || '']);
            if (!confirmationIds.has(inputs)) {
                const bytes = crypto.getRandomValues(new Uint8Array(16));
                confirmationIds.set(inputs, Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join(''));
            }
            extraBody.operation_id = confirmationIds.get(inputs);
            const res = await call('service_extra_confirm', {
                method: 'POST',
                body: extraBody,
            });
            const obj = res?.obj || {};
            if (obj.kind === 'done') {
                hapticNotify('success');
                $host.innerHTML = `
                    <div class="empty">
                        ${icon('checkCircle', 'class="ico ico-xxl ico-success"')}
                        <h3>${escapeHtml(obj.message || 'انجام شد')}</h3>
                        <p class="muted mono mt-sm" style="font-size:12px">موجودی جدید: ${fmtNum(obj.balance_after || 0)} تومان</p>
                    </div>`;
                $host.scrollIntoView({ behavior: 'smooth', block: 'center' });
                setTimeout(() => reload(), 2200);
                return;
            }
            if (obj.kind === 'requires_payment') {
                const $ckExtra = $host.querySelector('#extra-pay-host');
                const readyExtra = await resolveWalletChoice($ckExtra, obj, call);
                if (!readyExtra) {
                    if ($ckExtra) $ckExtra.innerHTML = '';
                    $btn.disabled = false;
                    $label.textContent = old;
                    return;
                }
                renderExtraInlinePayment($ckExtra, readyExtra, reload, $panel, kind);
                return;
            }
            toast(obj.message || 'انجام شد', 'success');
        } catch (err) {
            hapticNotify('error');
            const fxObj = err && err.data && err.data.obj;
            if (err && err.status === 409 && fxObj && fxObj.code === 'price_changed') {
                fxQuote = fxObj.fx_quote || '';
                try {
                    const fresh = await call('service_extra_quote', { params: { username, order_id: info.order_id, kind, amount: String(a) } });
                    const fo = fresh?.obj || {};
                    ppu = Number(fo.price_per_unit || ppu);
                    fxStep = Number(fo.fx_round_step || 0);
                    personalDiscount = Number(fo.personal_discount || 0);
                    fxQuote = fo.fx_quote || fxQuote;
                } catch (_) {  }
                appliedDiscount = '';
                discountedTotal = null;
                $total.textContent = `${fmtNum(estimatedPrice(a))} تومان`;
                toast(`${err.message || ''} مبلغ جدید: ${fmtNum(estimatedPrice(a))} تومان`, 'warn', 7000);
                $btn.disabled = false;
                $label.textContent = old;
                return;
            }
            if (fxObj?.code === 'checkout_closed') confirmationIds.delete(JSON.stringify([a, appliedDiscount || '']));
            toast(err.message || 'خطا در افزودن', 'error', 5000);
            $btn.disabled = false;
            $label.textContent = old;
        }
    });
}


async function renderExtraInlinePayment($host, pay, reload, $panel, kind) {
    const amountDue = Number(pay.amount_due || 0);
    const username = String(pay.username || '');

    $host.innerHTML = `
        <div class="card-section mt-md">
            <div class="cart-banner">
                ${icon('wallet', 'class="ico ico-xxl ico-accent"')}
                <h3>پرداخت مبلغ کسری</h3>
                <p class="muted center" style="font-size:12px">
                    موجودی کیف پول شما کافی نیست. مبلغ کسری را پرداخت کنید؛ پس از تأیید ادمین، خرید به‌صورت خودکار انجام خواهد شد.
                </p>
            </div>
            <div class="kv mt-md">
                <span class="kv-label">${icon('alert')} مبلغ قابل پرداخت</span>
                <span class="kv-value mono accent" style="font-size:18px;font-weight:700">${fmtNum(amountDue)} تومان</span>
            </div>
            ${walletBreakdownHtml(pay.checkout)}
            <p class="section-title mt-md">${icon('creditCard')} انتخاب روش پرداخت</p>
            <div class="payment-methods" id="extra-pay-list">${skeletonList(3)}</div>
            <div id="pay-form-host"></div>
            <div id="pay-result-host"></div>
        </div>
    `;

    const owner = $host.querySelector('#extra-pay-list');
    const context = paymentContext(owner);
    let selecting = false;
    let methods = [];
    try {
        const r = await call('payment_methods');
        const data = r?.obj || {};
        methods = Array.isArray(data.methods) ? data.methods : [];
    } catch (err) {
        $host.querySelector('#extra-pay-list').innerHTML = `
            <div class="empty">
                ${icon('alert', 'class="ico ico-xxl ico-warn"')}
                <h3>خطا در دریافت روش‌های پرداخت</h3>
                <p class="muted">${escapeHtml(err.message || '')}</p>
            </div>`;
        return;
    }

    if (!methods.length) {
        $host.querySelector('#extra-pay-list').innerHTML = `
            <div class="empty">
                ${icon('info', 'class="ico ico-xxl ico-muted"')}
                <h3>روش پرداختی فعال نیست</h3>
            </div>`;
        return;
    }

    const $list = $host.querySelector('#extra-pay-list');
    $list.innerHTML = methods.map(renderMethodCard).join('');
    $list.addEventListener('click', async (e) => {
        const card = e.target.closest('[data-method]');
        if (!card || selecting || !context.current()) return;
        $list.querySelectorAll('.pay-card').forEach((c) => c.classList.remove('is-selected'));
        card.classList.add('is-selected');
        hapticImpact('light');
        const method = methods.find((m) => m.id === card.dataset.method);
        if (!method) return;

        if (method.kind === 'url' && method.url) {
            const tg = window.Telegram && window.Telegram.WebApp;
            const u = String(method.url || '');
            const isTme = u.startsWith('https://t.me/') || u.startsWith('http://t.me/');
            if (tg && isTme && typeof tg.openTelegramLink === 'function') {
                tg.openTelegramLink(u);
            } else if (tg && typeof tg.openLink === 'function') {
                tg.openLink(u);
            } else {
                window.open(u, '_blank', 'noopener');
            }
            return;
        }

        const cryptoOfflineIds = ['crypto_offline', 'digitaltron'];
        if ((method.kind === 'crypto_offline' || cryptoOfflineIds.includes(method.id)) && $panel) {
            selecting = true;
            try {
                const mod = await import('./crypto-offline.js?v=7');
                if (!context.current()) return;
                if (mod && typeof mod.renderCryptoOffline === 'function') {
                    mod.renderCryptoOffline($panel, {
                        amount: amountDue,
                        checkoutId: pay.checkout_id || '',
                        pendingKind: kind === 'time' ? 'extra_time' : 'extra_volume',
                        pendingOne: pay.pending_target || `${username}%${pay.extra_amount}`,
                        onBack: () => reload(),
                    });
                    return;
                }
            } catch (loadErr) {
                console.warn('[service] crypto-offline import failed', loadErr);
            }
            selecting = false;
            toast('فلوی ارز آفلاین در دسترس نیست', 'error', 4000);
            return;
        }

        selecting = true;
        try {
            const r = await call('payment_init', {
                method: 'POST',
                body: {
                    method: method.id,
                    amount: amountDue,
                    renew_username: username,
                    checkout_id: pay.checkout_id || '',
                },
            });
            if (!context.current()) return;
            const obj = r?.obj;
            if (!isPaymentInstructions(method.id, obj)) {
                showRecovery($host.querySelector('#pay-result-host'), '', 'نتیجهٔ آغاز پرداخت مشخص نیست', 'از حساب یا تاریخچه وضعیت را بررسی کنید.');
                return;
            }
            if (isSpecializedPayment(obj)) {
                await mountSpecializedPayment($panel, obj, 'pending_action', context);
                return;
            }
            handleInitResult($host, method.id, obj, {
                successText: 'پس از تأیید ادمین، خرید شما به‌صورت خودکار اعمال خواهد شد.',
                successCta:  { href: '#/services', label: 'بازگشت به اشتراک‌ها' },
            });
        } catch (err) {
            if (!context.current()) return;
            if (showVerifyPending($host, err, { onCancelled: () => { selecting = false; } })) return;
            const orderId = paymentOrderId(err.data?.obj?.order_id);
            if (orderId || writeOutcomeUnknown(err)) {
                showRecovery($host.querySelector('#pay-result-host'), orderId, 'نتیجهٔ آغاز پرداخت مشخص نیست', 'وضعیت پرداخت را بررسی کنید.');
                return;
            }
            selecting = false;
            hapticNotify('error');
            toast(err.message || 'خطا در آغاز پرداخت', 'error', 4000);
        }
    });
}


async function renderChangeLocationPanel($panel, username, orderId, reload) {
    $panel.innerHTML = `
        <div class="card-section">
            <p class="section-title">${icon('pin')} تغییر موقعیت اشتراک</p>
            <p class="muted" style="font-size:13px">موقعیت و هزینهٔ انتقال را بررسی کنید. پس از انتقال، کانفیگ جدید را دریافت کنید.</p>
            <div id="cl-list" class="list mt-md">${skeletonList(3)}</div>
        </div>
    `;
    const $list = $panel.querySelector('#cl-list');

    let data = null;
    try {
        const res = await call('service_locations', { params: { username, order_id: orderId } });
        data = res?.obj || {};
    } catch (err) {
        $list.innerHTML = `<div class="empty">${icon('alert', 'class="ico ico-xxl ico-warn"')}<p class="muted">${escapeHtml(err.message || '')}</p></div>`;
        return;
    }

    const panels = Array.isArray(data.panels) ? data.panels : [];
    if (!panels.length) {
        $list.innerHTML = `<div class="empty">${icon('info', 'class="ico ico-xxl ico-muted"')}<h3>${data.limit_left === 0 ? 'سهمیهٔ تغییر موقعیت تمام شده است' : 'موقعیت دیگری موجود نیست'}</h3></div>`;
        return;
    }

    $list.innerHTML = panels.map((p) => `
        <button class="plan" data-id="${escapeHtml(p.id)}" data-name="${escapeHtml(p.name)}" data-price="${escapeHtml(p.price)}">
            <div class="plan-info"><div class="plan-title">${escapeHtml(p.name)}</div></div>
            <div class="plan-price"><span class="amt">${Number(p.price) === 0 ? 'رایگان' : escapeHtml(fmtPrice(p.price))}</span></div>
        </button>
    `).join('');

    $list.querySelectorAll('.plan').forEach((btn) => {
        btn.addEventListener('click', async () => {
            hapticImpact('light');
            const targetName = btn.dataset.name;
            const price = Number(btn.dataset.price);
            const amount = price === 0 ? 'رایگان' : fmtPrice(price);
            const ok = await showConfirm(`موقعیت اشتراک به «${targetName}» تغییر کند؟ هزینهٔ انتقال ${amount} است و باید کانفیگ جدید را دریافت کنید.`);
            if (!ok) return;

            $list.querySelectorAll('.plan').forEach((b) => { b.disabled = true; });
            btn.innerHTML = `<div class="plan-info"><div class="plan-title">در حال انتقال…</div></div>`;

            try {
                const res = await call('service_action', {
                    method: 'POST',
                    body: { action: 'change_location', username, order_id: orderId, payload: { target_panel: btn.dataset.id, expected_price: price, expected_source: data.source_panel } },
                });
                const obj = res?.obj || {};
                hapticNotify('success');
                toast(obj.message || 'موقعیت اشتراک تغییر کرد', 'success', 3500);
                reload();
            } catch (err) {
                hapticNotify('error');
                toast(err.message || 'خطا در تغییر موقعیت', 'error', 4500);
                $list.querySelectorAll('.plan').forEach((b) => { b.disabled = false; });
                renderChangeLocationPanel($panel, username, orderId, reload);
            }
        });
    });
}

function requestAdminAction($panel, actionId, username, orderId) {
    const meta = ACTION_REQUEST_META[actionId];
    if (!meta) {
        toast('عملیات نامعتبر است', 'error');
        return;
    }
    if (meta.fields && meta.fields.length > 0) {
        renderAdminRequestForm($panel, actionId, username, orderId, meta);
    } else {
        submitAdminRequest($panel, actionId, username, orderId, {});
    }
}

const ACTION_REQUEST_META = {
    transfer: {
        title:   'انتقال اشتراک به کاربر دیگر',
        intro:   'شناسهٔ تلگرام کاربر مقصد را وارد کنید. با تأیید نهایی، مالکیت در فاکسیما منتقل می‌شود. در ربکا، پس از انتقال باید لینک تازه را از اشتراک دریافت کرد.',
        ico:     'transfer',
        immediate: true,
        submitLabel: 'انتقال اشتراک',
        fields: [
            { id: 'target_user_id', label: 'شناسهٔ تلگرام کاربر مقصد', type: 'tel', placeholder: 'مثلاً 123456789', required: true,
              help: 'شناسهٔ عددی تلگرام کاربر مقصد را وارد کنید؛ یوزرنیم و شماره تلفن قابل استفاده نیست.' },
        ],
    },
    refund: {
        title:   'درخواست بازگشت وجه',
        intro:   'با ارسال این درخواست، ادمین وضعیت اشتراک و امکان بازگشت وجه را بررسی می‌کند. در صورت نیاز، توضیحات کوتاهی اضافه کنید.',
        ico:     'diamond',
        fields: [
            { id: 'reason', label: 'توضیحات (اختیاری)', type: 'textarea', placeholder: 'مثلاً: اشتراک در دو روز اخیر کار نمی‌کند', required: false, maxlength: 500 },
        ],
    },
    changelink: {
        title:   'تغییر لینک',
        intro:   'با تایید، لینک کانفیگ شما فوراً تغییر می‌کند. توجه: لینک قبلی پس از تغییر دیگر معتبر نخواهد بود.',
        ico:     'link',
        fields: [],
        submitLabel: 'تغییر لینک',
        immediate: true,
    },
};

function renderAdminRequestForm($panel, actionId, username, orderId, meta) {
    const fieldsHtml = meta.fields.map((f) => {
        if (f.type === 'textarea') {
            return `
                <div class="form-row mt-sm">
                    <label for="sd-field-${escapeHtml(f.id)}">${escapeHtml(f.label)}</label>
                    <textarea id="sd-field-${escapeHtml(f.id)}" data-field="${escapeHtml(f.id)}" rows="3" maxlength="${f.maxlength || 500}"
                              placeholder="${escapeHtml(f.placeholder || '')}"></textarea>
                    ${f.help ? `<p class="muted" style="font-size:11px">${escapeHtml(f.help)}</p>` : ''}
                </div>`;
        }
        return `
            <div class="form-row mt-sm">
                <label for="sd-field-${escapeHtml(f.id)}">${escapeHtml(f.label)}</label>
                <input id="sd-field-${escapeHtml(f.id)}" data-field="${escapeHtml(f.id)}" type="${escapeHtml(f.type || 'text')}"
                       inputmode="${f.type === 'tel' ? 'numeric' : 'text'}"
                       maxlength="${f.maxlength || 100}"
                       placeholder="${escapeHtml(f.placeholder || '')}" />
                ${f.help ? `<p class="muted" style="font-size:11px">${escapeHtml(f.help)}</p>` : ''}
            </div>`;
    }).join('');

    const submitLabel = meta.submitLabel || 'ارسال درخواست برای ادمین';
    const submitIcon = meta.immediate ? 'refresh' : 'send';
    $panel.innerHTML = `
        <div class="card-section sd-form">
            ${actionPanelHeading(meta.title, meta.ico)}
            <p class="sd-form-description">${escapeHtml(meta.intro)}</p>
            ${fieldsHtml}
            <button id="ar-submit" type="button" class="btn btn-primary btn-block mt-md">
                ${icon(submitIcon, 'class="ico"')}
                <span class="ar-label">${escapeHtml(submitLabel)}</span>
            </button>
        </div>
    `;

    const $submit = $panel.querySelector('#ar-submit');
    const $label = $submit.querySelector('.ar-label');
    $submit.addEventListener('click', async () => {
        const payload = {};
        let firstError = null;
        for (const f of meta.fields) {
            const $el = $panel.querySelector(`[data-field="${f.id}"]`);
            let val = ($el?.value || '').trim();
            if (f.type === 'tel') val = val.replace(/[۰-۹٠-٩]/g, digit => String('۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩'.indexOf(digit) % 10));
            if (f.required && val === '') {
                firstError = firstError || `لطفاً «${f.label}» را وارد کنید`;
                continue;
            }
            if (f.type === 'tel' && val !== '' && !/^\d+$/.test(val)) {
                firstError = firstError || `«${f.label}» باید عدد باشد`;
                continue;
            }
            if (val !== '') payload[f.id] = val;
        }
        if (firstError) {
            toast(firstError, 'warn', 3500);
            return;
        }
        if (meta.immediate) {
            const ok = await showConfirm(actionId === 'transfer' ? `اشتراک به کاربر با شناسهٔ ${payload.target_user_id} منتقل شود؟` : meta.intro);
            if (!ok) return;
        }
        const old = $label.textContent;
        $submit.disabled = true;
        $label.textContent = meta.immediate ? 'در حال انجام…' : 'در حال ارسال…';
        submitAdminRequest($panel, actionId, username, orderId, payload).catch(() => {
            $submit.disabled = false;
            $label.textContent = old;
        });
    });
}

async function submitAdminRequest($panel, actionId, username, orderId, payload) {
    if (!$panel.querySelector('#ar-submit')) {
        $panel.innerHTML = `
            <div class="card-section">
                <div class="empty">
                    ${icon('send', 'class="ico ico-xxl ico-muted"')}
                    <p class="muted">در حال پردازش…</p>
                </div>
            </div>
        `;
    }
    try {
        const res = await call('service_action', {
            method: 'POST',
            body: { action: actionId, username, order_id: orderId, payload },
        });
        const obj = res?.obj || {};
        hapticNotify('success');


        if (obj.kind === 'transfer_done') {
            toast(obj.message, 'success');
            location.hash = '#/services';
            return;
        }

        if (obj.kind === 'changelink_done') {
            const newLink = String(obj.subscription_url || '');
            $panel.innerHTML = `
                <div class="sd-result" role="status">
                    <div class="sd-result-heading">
                        <span class="sd-result-symbol">${icon('checkCircle')}</span>
                        <h2>لینک جدید آماده است</h2>
                        <p>${escapeHtml(obj.message || 'لینک قبلی دیگر معتبر نیست؛ لینک جدید را در برنامه جایگزین کنید.')}</p>
                    </div>
                    ${newLink ? `
                        <div class="sd-result-link">
                            <label for="new-sub-link">لینک جدید اشتراک</label>
                            <textarea readonly rows="3" dir="ltr" id="new-sub-link">${escapeHtml(newLink)}</textarea>
                        </div>
                        <button id="copy-new-link" type="button" class="btn btn-primary btn-block mt-sm">
                            ${icon('copy', 'class="ico"')}
                            <span>کپی لینک جدید</span>
                        </button>
                    ` : ''}
                    <div class="sd-result-footer">
                        <button type="button" class="btn btn-ghost" data-service-refresh>${icon('refresh')} به‌روزرسانی سرویس</button>
                        <button type="button" class="btn btn-ghost" data-panel-close>بستن</button>
                    </div>
                </div>`;
            const $copyBtn = $panel.querySelector('#copy-new-link');
            const $linkVal = $panel.querySelector('#new-sub-link');
            const doCopy = async () => {
                const ok = await copyToClipboard(newLink);
                hapticImpact('light');
                toast(ok ? 'لینک کپی شد' : 'خطا در کپی', ok ? 'success' : 'error');
            };
            if ($copyBtn) $copyBtn.addEventListener('click', doCopy);
            if ($linkVal) $linkVal.addEventListener('click', doCopy);
            $panel.querySelector('[data-service-refresh]')?.addEventListener('click', () => {
                const refresh = $panel.closest('#service-body')?.querySelector('[data-action="update_info"]');
                if (refresh) refresh.click();
                else location.reload();
            });
            return;
        }


        $panel.innerHTML = `
            <div class="sd-result" role="status">
                <div class="sd-result-heading">
                    <span class="sd-result-symbol">${icon('checkCircle')}</span>
                    <h2>درخواست ارسال شد</h2>
                    <p>${escapeHtml(obj.message || 'ادمین پس از بررسی با شما تماس می‌گیرد.')}</p>
                </div>
                <button type="button" class="btn btn-ghost btn-block" data-panel-close>بازگشت به مدیریت اشتراک</button>
            </div>`;
    } catch (err) {
        hapticNotify('error');
        toast(err.message || 'خطا در ارسال درخواست', 'error', 4500);
        throw err;
    }
}


export function bindOutputCopy($scope) {
    if (!$scope) return;
    $scope.querySelectorAll('.copy-btn').forEach((btn) => {
        btn.addEventListener('click', async (ev) => {
            ev.preventDefault();
            ev.stopPropagation();
            const txt = btn.dataset.copy || '';
            const ok = await copyToClipboard(txt);
            toast(ok ? 'کپی شد' : 'خطا در کپی', ok ? 'success' : 'error');
        });
    });
}

export function renderServiceOutputs($host, outputs, opts) {
    if (opts && opts.username) setConfigUsername(opts.username, opts.filePrefix || '', opts.orderId);
    if (!$host) return false;
    const list = Array.isArray(outputs) ? outputs : [];
    const isManual = !!(opts && opts.isManual);
    const html = list.map((o) => renderOutput({ ...o, isManual })).filter(Boolean).join('');
    if (html === '') return false;
    $host.innerHTML = html;
    bindConfigList($host);
    bindOutputCopy($host);
    return true;
}

export function renderOutput(o) {
    const type = (o?.type || '').toLowerCase();

    if (type === 'link') {
        const url = String(o.value || '');
        if (url === '') return '';
        const showQr = (!o.isManual && isQrEnabled());
        if (o.compact) {
            return `<div class="sd-subscription cfg-item">
                <div class="sd-subscription-heading"><span class="sd-subscription-icon">${icon('link')}</span><div><h2 class="sd-section-title">لینک اشتراک</h2><p>برای اتصال، لینک را در برنامهٔ خود وارد کن.</p></div></div>
                <div class="sd-subscription-actions">
                    <button type="button" class="copy-btn" data-copy="${escapeHtml(url)}">${icon('copy')} کپی لینک</button>
                    <button type="button" class="cfg-toggle" aria-expanded="false">${icon('book')} ${showQr ? 'نمایش لینک و QR' : 'نمایش لینک'}</button>
                </div>
                <div class="cfg-detail" style="display:none">
                    ${showQr ? (qrPayloadBytes(url) > QR_MAX_BYTES ? qrUnavailableHtml() : `<div class="qr-block"><img class="qr-img" data-qr="${escapeHtml(url)}" alt="کد QR لینک اشتراک" /></div>`) : ''}
                    <div class="codeblock" dir="ltr">${escapeHtml(url)}</div>
                </div>
            </div>`;
        }
        return `
            <div class="sub-card">
                <p class="section-title">${icon('book')} لینک اشتراک</p>
                <div class="cfg-list" style="display:flex;flex-direction:column;gap:10px">
                    <div class="cfg-item">
                        <button type="button" class="cfg-toggle btn btn-ghost btn-block" data-i="0" style="display:flex;justify-content:space-between;align-items:center;text-align:start;gap:8px">
                            <span>${icon('book', 'class="ico ico-sm"')} لینک اشتراک</span>
                            <span class="muted" style="font-size:12px;white-space:nowrap">${icon('download', 'class="ico ico-sm"')} دریافت لینک اشتراک</span>
                        </button>
                        <div class="cfg-detail" data-i="0" style="display:none;margin:8px 0 12px">
                            ${showQr ? (qrPayloadBytes(url) > QR_MAX_BYTES ? qrUnavailableHtml() : `<div class="qr-block"><img class="qr-img" data-qr="${escapeHtml(url)}" alt="QR" /></div>`) : ''}
                            <div class="codeblock">${escapeHtml(url)}<button class="copy-btn" data-copy="${escapeHtml(url)}">${icon('copy', 'class="ico ico-sm"')} کپی</button></div>
                        </div>
                    </div>
                </div>
            </div>
        `;
    }

    if (type === 'config') {
        const items = Array.isArray(o.value) ? o.value : String(o.value || '').split('\n').filter(Boolean);
        if (items.length === 0) return '';
        const downloads = {};
        items.forEach((_, index) => {
            downloads[index] = { filename: o.download_filenames?.[index] || '', custom: !!o.download_custom_names?.[index], index: (o.download_offset || 0) + index };
        });
        return `
            <div class="sub-card">
                <p class="section-title">${icon('config')} کانفیگ‌ها (${items.length})</p>
                ${configListPaginatedHtml(items, o.isManual, downloads)}
            </div>
        `;
    }

    if (type === 'text') {
        const val = String(o.value || '');
        if (val === '') return '';
        return `
            <div class="sub-card">
                <p class="section-title">${icon('config')} کانفیگ</p>
                <div class="cfg-list" style="display:flex;flex-direction:column;gap:10px">
                    <div class="cfg-item">
                        <button type="button" class="cfg-toggle btn btn-ghost btn-block" data-i="0" style="display:flex;justify-content:space-between;align-items:center;text-align:start;gap:8px">
                            <span>${icon('config', 'class="ico ico-sm"')} کانفیگ</span>
                            <span class="muted" style="font-size:12px;white-space:nowrap">${icon('download', 'class="ico ico-sm"')} دریافت کانفیگ</span>
                        </button>
                        <div class="cfg-detail" data-i="0" style="display:none;margin:8px 0 12px">
                            <div class="codeblock codeblock--plain" style="white-space:pre-wrap;word-break:break-all">${escapeHtml(val)}<button class="copy-btn" data-copy="${escapeHtml(val)}">${icon('copy', 'class="ico ico-sm"')} کپی</button></div>
                        </div>
                    </div>
                </div>
            </div>
        `;
    }


    if (type === 'file') {
        const fileValue = String(o.value || '');
        const fileName = configDownloadFilename('', String(o.filename || 'config.conf'), /\.conf$/i.test(String(o.filename || '')));
        if (fileValue === '') return '';
        const isDataUri = /^data:/i.test(fileValue);
        const isRemoteUrl = /^(https?|blob):/i.test(fileValue);
        const fileText = isDataUri ? decodeDataUriText(fileValue) : (isRemoteUrl ? null : fileValue);
        const downloadId = isRemoteUrl ? storeDownloadSource(fileValue) : '';
        return `
            <div class="sub-card">
                <p class="section-title">${icon('fileText')} فایل کانفیگ</p>
                ${isRemoteUrl
                    ? `<button type="button" class="btn btn-ghost btn-block" data-url-download data-url-name="${escapeHtml(fileName)}" data-download-id="${downloadId}">${icon('download', 'class="ico ico-leading"')} دانلود ${escapeHtml(fileName)}</button>`
                    : `<button type="button" class="btn btn-ghost btn-block" data-file-download data-file-name="${escapeHtml(fileName)}" data-file-user="${escapeHtml(__cfgUsername)}" data-order-id="${escapeHtml(__cfgOrderId)}" data-file-index="${Number.isInteger(o.file_index) ? o.file_index : 0}" ${isDataUri ? `data-file-src="${escapeHtml(fileValue)}"` : `data-file-text="${escapeHtml(fileValue)}"`}>${icon('download', 'class="ico ico-leading"')} دانلود ${escapeHtml(fileName)}</button>
                       ${fileText ? `<button type="button" class="btn btn-ghost btn-block copy-btn" data-copy="${escapeHtml(fileText)}" style="margin-top:6px">${icon('copy', 'class="ico ico-sm"')} کپی متن فایل</button>` : ''}`}
            </div>
        `;
    }

    if (type === 'password') {
        const pw = String(o.value || '');
        if (pw === '') return '';
        const showQr = isQrEnabled();
        return `
            <div class="sub-card">
                <p class="section-title">${icon('config')} رمز عبور</p>
                <div class="cfg-list" style="display:flex;flex-direction:column;gap:10px">
                    <div class="cfg-item">
                        <button type="button" class="cfg-toggle btn btn-ghost btn-block" data-i="0" style="display:flex;justify-content:space-between;align-items:center;text-align:start;gap:8px">
                            <span>${icon('config', 'class="ico ico-sm"')} رمز عبور</span>
                            <span class="muted" style="font-size:12px;white-space:nowrap">${icon('download', 'class="ico ico-sm"')} دریافت رمز عبور</span>
                        </button>
                        <div class="cfg-detail" data-i="0" style="display:none;margin:8px 0 12px">
                            ${showQr ? (qrPayloadBytes(pw) > QR_MAX_BYTES ? qrUnavailableHtml() : `<div class="qr-block"><img class="qr-img" data-qr="${escapeHtml(pw)}" alt="QR" /></div>`) : ''}
                            <div class="codeblock">${escapeHtml(pw)}<button class="copy-btn" data-copy="${escapeHtml(pw)}">${icon('copy', 'class="ico ico-sm"')} کپی</button></div>
                        </div>
                    </div>
                </div>
            </div>
        `;
    }

    return '';
}
