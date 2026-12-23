export const sellerWelcome = name => `به ${name} خوش آمدید.`;

export function shopLogoCanvas(encoded) {
    if (!/^[A-Za-z0-9+/]{1536}$/.test(encoded || '')) return null;
    const raw = atob(encoded);
    const canvas = document.createElement('canvas');
    canvas.width = canvas.height = 24;
    canvas.setAttribute('aria-hidden', 'true');
    const context = canvas.getContext('2d');
    const image = context.createImageData(24, 24);
    for (let i = 0; i < raw.length; i += 2) {
        const color = raw.charCodeAt(i) << 8 | raw.charCodeAt(i + 1);
        image.data.set([(color >> 11) * 255 / 31, ((color >> 5) & 63) * 255 / 63, (color & 31) * 255 / 31, 255], i * 2);
    }
    context.putImageData(image, 0, 0);
    return canvas;
}
