// The standalone specimen has synthetic data. This does not certify the authenticated storefront.
const assert = require('node:assert/strict');
const { chromium } = require('playwright/test');
const { mkdirSync, writeFileSync } = require('node:fs');
const { join } = require('node:path');
const { createHash } = require('node:crypto');

const root = join(__dirname, '../..');
const origin = 'http://localhost/';
const design = 'YASB-Design-v3.html';
const architecture = 'YASB-Architecture-v3.html';
const preview = 'design-preview.html';
const assets = new Map([
    [origin + design, join(root, 'docs/recovery/UI-UX', design)],
    [origin + architecture, join(root, 'docs/recovery/UI-UX', architecture)],
    [origin + preview, join(root, 'app', preview)],
]);
const screens = [
    ['web/login', 320], ['web/signup', 1440], ['web/home', 390],
    ['web/services', 760], ['web/service', 761], ['web/buy', 390],
    ['web/quote', 390], ['web/methods', 1440], ['dealer/home', 390],
    ['dealer/card', 360], ['owner/manage', 1280], ['admin/dash', 1440],
];
const output = process.env.YASB_DESIGN_SCREENSHOTS;
const digest = value => createHash('sha256').update(value).digest('hex');

// The upstream design only handles the initial URL. Change its view through the
// same function used by its startup script. Exercise actual hash changes in the preview.
async function snapshot(doc, route, isPreview) {
    return doc.evaluate(async ({ route, isPreview }) => {
        const [actor, view] = route.split('/');
        const old = document.querySelector('main');
        if (isPreview) {
            if (location.hash === '#' + route) throw new Error('Already open ' + route);
            await new Promise(resolve => {
                window.addEventListener('hashchange', resolve, { once: true });
                location.hash = route;
            });
        } else {
            newRole(actor, view);
        }
        const current = document.querySelector('main');
        if (!current || old === current || !current.innerText.trim()) throw new Error('Stale screen ' + route);
        return {
            route: role + '/' + page,
            markup: document.querySelector('#app').innerHTML,
            controls: [...current.querySelectorAll('input, textarea, select, button')].map(e =>
                [e.id, e.value, e.checked, e.disabled]),
        };
    }, { route, isPreview });
}

async function capture(doc, file, route, width, dark) {
    await doc.setViewportSize({ width, height: 844 });
    // Force a new document for every capture, including consecutive theme pairs.
    await doc.goto('about:blank');
    await doc.goto(origin + file + '#' + route);
    assert.equal(await doc.evaluate(() => role + '/' + page), route, file + ' did not load ' + route);
    if (dark) await doc.locator('.lab [data-go="theme"]').click();
    assert.equal(await doc.evaluate(() => document.body.classList.contains('dark')), dark);
    await doc.evaluate(() => document.fonts.ready.then(() => null));
    return doc.screenshot({ fullPage: true, animations: 'disabled', caret: 'hide' });
}

async function run() {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN });
    try {
        const context = await browser.newContext({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 1 });
        const errors = [];
        context.on('weberror', err => errors.push(err.error().message));
        await context.route('**/*', route => {
            const path = assets.get(route.request().url().split('#')[0]);
            if (path) return route.fulfill({ path });
            errors.push('Unexpected request: ' + route.request().url());
            return route.abort();
        });
        const [reference, specimen] = await Promise.all([context.newPage(), context.newPage()]);
        await reference.goto(origin + architecture);
        const routes = await reference.evaluate(() => [...new Set([...document.links]
            .filter(link => link.href.includes('YASB-Design-v3.html#')).map(link => link.hash.slice(1)))]);
        assert.equal(routes.length, 317);
        await Promise.all([reference.goto(origin + design + '#web/login'), specimen.goto(origin + preview + '#web/login')]);
        for (const route of routes) {
            const [a, b] = await Promise.all([snapshot(reference, route, false), snapshot(specimen, route, true)]);
            const expected = route === 'web/power' ? 'web/services' : route;
            assert.equal(a.route, expected, 'Reference did not render ' + route);
            assert.equal(b.route, expected, 'Preview did not render ' + route);
            assert.equal(digest(b.markup), digest(a.markup), route + ' markup, text or controls differ');
            assert.deepEqual(b.controls, a.controls, route + ' form state differs');
        }
        assert.deepEqual(errors, []);
        console.log(routes.length + ' rendered screens match reference markup and form state.');
        if (output) mkdirSync(output, { recursive: true });
        const evidence = [];
        for (const [route, width] of screens) {
            for (const dark of [false, true]) {
                const [a, b] = await Promise.all([
                    capture(reference, design, route, width, dark),
                    capture(specimen, preview, route, width, dark),
                ]);
                const key = [route.replace('/', '-'), width, dark ? 'dark' : 'light'].join('-');
                if (output) {
                    writeFileSync(join(output, key + '-reference.png'), a);
                    writeFileSync(join(output, key + '-preview.png'), b);
                }
                assert.equal(digest(b), digest(a), key + ': full-page PNG differs');
                evidence.push([key, digest(a), digest(b)].join('\t'));
            }
        }
        assert.deepEqual(errors, []);
        if (output) writeFileSync(join(output, 'comparison.tsv'), 'screen\treference\tpreview\n' + evidence.join('\n') + '\n');
        console.log(evidence.length + ' full-page PNG pairs are byte-identical in the same Chromium instance.');
    } finally {
        await browser.close();
    }
}

run().catch(error => { console.error(error); process.exitCode = 1; });
