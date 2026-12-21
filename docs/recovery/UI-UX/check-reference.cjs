const { chromium } = require('playwright/test');
const { readFileSync } = require('node:fs');
const assert = require('node:assert/strict');

async function check() {
    const rows = readFileSync(__dirname + '/../post-2.7/roadmap/checks.tsv', 'utf8')
        .trim().split('\n').slice(1).map(line => line.split('\t'));
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN });
    try {
        const page = await browser.newPage({ viewport: { width: 390, height: 844 } });
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        const origin = 'http://localhost/';
        const architecture = 'YASB-Architecture-v3.html';
        const design = 'YASB-Design-v3.html';
        await page.route('**/*', route => {
            const file = [architecture, design].find(name => route.request().url() === origin + name);
            return file ? route.fulfill({ path: __dirname + '/' + file }) : route.abort();
        });
        await page.goto(origin + architecture);
        const tests = await page.locator('.testrow').evaluateAll(nodes => nodes.map(node =>
            [node.querySelector('bdi').textContent, node.dataset.st, node.lastElementChild.textContent]));
        const routes = await page.evaluate(() => [...new Set([...document.links]
            .filter(link => link.href.includes('YASB-Design-v3.html#')).map(link => link.hash))]);
        await page.goto(origin + design + '#web/map');
        const map = await page.evaluate(() => workMap.flatMap(item => item.tests));
        for (const items of [map, tests]) {
            assert.equal(items.length, rows.length);
            for (const [id, , state, , description] of rows) {
                // The public prototype uses the payment method name, never the internal provider.
                const expected = description.replace(/فوراپ/g, 'کارت‌به‌کارت (تأیید فوری)');
                assert.deepEqual(items.find(row => row[0] === id), [id, state, expected], id);
            }
        }
        assert.equal(routes.length, 317);
        for (const hash of routes) {
            await page.evaluate(target => new Promise(resolve => {
                if (location.hash === target) return resolve();
                window.addEventListener('hashchange', () => requestAnimationFrame(() => resolve()), { once: true });
                location.hash = target;
            }), hash);
            if (!await page.evaluate(() => document.body.innerText.trim().length > 20)) errors.push(hash);
        }
        assert.deepEqual(errors, []);
        console.log(rows.length, 'criteria match both maps.', routes.length, 'offline routes opened.');
    } finally {
        await browser.close();
    }
}

check().catch(error => { console.error(error); process.exitCode = 1; });
