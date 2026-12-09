import { toast, copyToClipboard } from './utils.js?v=0.0.52';
import { hapticImpact, supportsNativeDownload, downloadFileNative, openLink } from './telegram.js?v=0.0.52';

export function isTelegramApp() {
    try {
        const tg = window.Telegram && window.Telegram.WebApp;
        const platform = tg ? String(tg.platform || '').toLowerCase() : '';
        if (platform && platform !== 'unknown' && platform !== 'web') return true;
        return /Telegram-(Android|iOS)/i.test(navigator.userAgent || '');
    } catch (_) { return false; }
}

export function tgPlatform() {
    try {
        const tg = window.Telegram && window.Telegram.WebApp;
        return tg ? String(tg.platform || '') : '';
    } catch (_) { return ''; }
}

export function dataUriToBlob(uri) {
    const m = /^data:([^;,]*)(;base64)?,([\s\S]*)$/i.exec(String(uri || ''));
    if (!m) return null;
    const mime = m[1] || 'application/octet-stream';
    try {
        if (m[2]) {
            const bin = atob(m[3]);
            return new Blob([Uint8Array.from(bin, (ch) => ch.charCodeAt(0))], { type: mime });
        }
        return new Blob([decodeURIComponent(m[3])], { type: mime });
    } catch (_) { return null; }
}

export function decodeDataUriText(uri) {
    const m = /^data:([^;,]*)(;base64)?,([\s\S]*)$/i.exec(String(uri || ''));
    if (!m) return null;
    try {
        const raw = m[2]
            ? new TextDecoder('utf-8').decode(Uint8Array.from(atob(m[3]), (ch) => ch.charCodeAt(0)))
            : decodeURIComponent(m[3]);
        if (!raw || /[\u0000-\u0008\u000E-\u001F]/.test(raw)) return null;
        return raw;
    } catch (_) { return null; }
}

export function base64ToBlob(b64, mime = 'application/octet-stream') {
    try {
        const bin = atob(String(b64 || ''));
        return new Blob([Uint8Array.from(bin, (ch) => ch.charCodeAt(0))], { type: mime });
    } catch (_) { return null; }
}

function downloadTarget(value) {
    if (typeof value !== 'string' || /[\u0000-\u001f\u007f\\]/.test(value)) return null;
    const input = value.trim();
    try {
        const url = new URL(input);
        if (/^https?:\/\/[^/]/i.test(input) && !url.username && !url.password) return url;
        if (url.protocol === 'blob:' && url.origin === window.location.origin && url.href.startsWith(`blob:${url.origin}/`)) {
            return url;
        }
    } catch (_) {}
    return null;
}

function clickDownloadLink(url, name) {
    const link = document.createElement('a');
    link.href = url;
    link.download = name;
    link.rel = 'noopener';
    try {
        document.body.appendChild(link);
        link.click();
    } finally {
        link.remove();
    }
}

function canDownloadNatively() {
    if (!isTelegramApp() || !supportsNativeDownload()) return false;
    try {
        const webApp = window.Telegram.WebApp;
        return typeof webApp.isVersionAtLeast !== 'function' || webApp.isVersionAtLeast('8.0');
    } catch (_) {
        return false;
    }
}

function downloadFailed() {
    toast('دانلود ممکن نشد. دوباره تلاش کنید.', 'error');
    return false;
}

export async function downloadFromUrl(url, fileName) {
    const target = downloadTarget(url);
    if (!target) {
        toast('پیوند دانلود معتبر نیست.', 'error');
        return false;
    }
    hapticImpact('light');

    // The vendored Telegram SDK accepts HTTPS only for native downloads.
    if (target.protocol === 'https:' && canDownloadNatively()) {
        const result = await downloadFileNative(target.href, fileName);
        if (result.ok) {
            toast('درخواست دانلود پذیرفته شد', 'success');
            return true;
        }
        if (result.reason === 'declined') return false;
        if (result.reason !== 'unsupported') return downloadFailed();
    }

    if (target.protocol === 'blob:') {
        try {
            clickDownloadLink(target.href, fileName);
            return true;
        } catch (_) {
            return downloadFailed();
        }
    }
    if (openLink(target.href)) {
        toast('فایل در مرورگر باز شد', 'success');
        return true;
    }
    return downloadFailed();
}

export async function downloadBlob(blob, fileName, { fallbackText = '' } = {}) {
    if (!blob) {
        toast('فایل نامعتبر است', 'error');
        return false;
    }
    hapticImpact('light');
    let url;
    try {
        url = URL.createObjectURL(blob);
        clickDownloadLink(url, fileName);
    } catch (_) {
        if (url) URL.revokeObjectURL(url);
        if (fallbackText) {
            const copied = await copyToClipboard(fallbackText);
            toast(copied ? 'دانلود ممکن نبود — متن فایل کپی شد' : 'دانلود و کپی ناموفق بود', copied ? 'success' : 'error');
        } else {
            toast('دانلود در این مرورگر ممکن نیست', 'error');
        }
        return false;
    }
    setTimeout(() => URL.revokeObjectURL(url), 4000);
    return true;
}
