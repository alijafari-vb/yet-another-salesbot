const { chromium, expect } = require('playwright/test');
const { execFileSync } = require('node:child_process');
const { createHash } = require('node:crypto');
const { createInterface } = require('node:readline');
const fs = require('node:fs');
const http = require('node:http');
const https = require('node:https');
const installed = require('./installed-storefront.cjs');

async function run() {
    const input = createInterface({ input: process.stdin })[Symbol.asyncIterator]();
    const read = async () => JSON.parse((await input.next()).value);
    const { ports, password } = await read();
    const host = 'store-fixture.invalid';
    const origin = 'https://' + host;
    const manifest = origin + '/app/storefront.php?channel=primary';
    const data = { username: 'four_entry', password };
    // Two loopback listeners allow independent PHP requests to contend on the same user row.
    execFileSync('openssl', ['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1',
        '-subj', '/CN=' + host, '-addext', 'subjectAltName=DNS:' + host,
        '-keyout', 'key.pem', '-out', 'cert.pem'], { stdio: 'ignore' });
    const pub = execFileSync('openssl', ['x509', '-in', 'cert.pem', '-pubkey', '-noout']);
    const pin = createHash('sha256').update(execFileSync('openssl', ['pkey', '-pubin', '-outform', 'DER'], { input: pub })).digest('base64');
    let submissions = 0;
    const tls = https.createServer({ key: fs.readFileSync('key.pem'), cert: fs.readFileSync('cert.pem') }, (req, res) => {
        if (req.headers.host !== host) return res.writeHead(404).end();
        const port = ports[req.url.includes('session=seller-apply') ? submissions++ % 2 : 0];
        const upstream = http.request({ hostname: '127.0.0.1', port, path: req.url, headers: req.headers, method: req.method },
            reply => reply.pipe(res.writeHead(reply.statusCode, reply.headers)));
        upstream.on('error', () => res.destroy());
        req.pipe(upstream);
    });
    await new Promise(resolve => tls.listen(0, '127.0.0.1', resolve));
    const bin = process.env.CHROMIUM_BIN;
    const browser = await chromium.launch({ executablePath: bin, channel: bin ? undefined : 'chromium',
        args: ['--no-proxy-server', '--ignore-certificate-errors-spki-list=' + pin,
            '--host-resolver-rules=MAP ' + host + ':443 127.0.0.1:' + tls.address().port + ', EXCLUDE localhost'] });
    try {
        const page = await browser.newPage({ viewport: { width: 390, height: 900 } });
        await page.goto(manifest);
        await installed(browser, manifest, async pwa => {
            expect(await pwa(async () => {
                const worker = await navigator.serviceWorker.ready;
                return worker.active.state === 'activated' && matchMedia('(display-mode: standalone)').matches;
            })).toBe(true);
            const both = (fn, arg) => Promise.all([page.evaluate(fn, arg), pwa(fn, arg)]);
            const waitFor = async fn => expect.poll(() => both(fn), { timeout: 15000 }).toEqual([true, true]);
            await waitFor(() => !!document.querySelector('[data-login=login] button[type=submit]:enabled'));
            // Both the installed window and the tab replace their execution context.
            const afterNavigation = fn => expect.poll(() => both(fn).catch(error => {
                if (/context was destroyed|PWA action failed/i.test(error.message)) return [];
                throw error;
            }), {timeout:15000}).toEqual([true,true]);
            await both(() => { location.search += '&ui=design'; });
            await afterNavigation(() => !!document.querySelector('#auth [data-go=signup]'));
            await both(() => document.querySelector('#auth [data-go=signup]').click());
            await waitFor(() => !!document.querySelector('#auth input[autocomplete=new-password]'));
            expect(await pwa(() => matchMedia('(display-mode: standalone)').matches)).toBe(true);
            await both(() => { location.search = '?channel=primary'; });
            await afterNavigation(() => !!document.querySelector('[data-login=login] button[type=submit]:enabled'));
            await both(credentials => {
                const form = document.querySelector('[data-login=login]');
                form.elements.username.value = credentials.username;
                form.elements.password.value = credentials.password;
                form.requestSubmit();
            }, data);
            await waitFor(() => !!document.querySelector('.seller-nav [data-section=account]:enabled')?.offsetWidth
                && !document.querySelector('#seller-content[aria-busy=true]') && !document.querySelector('[data-login]'));
            // Reuse the linked account in both authenticated Design surfaces.
            await both(() => { location.search += '&ui=design'; });
            await afterNavigation(() => !!document.querySelector('main [data-go=buy]'));
            await both(() => document.querySelector('main [data-go=buy]').click());
            await waitFor(() => document.body.innerText.includes('۱۰ گیگابایت') && !!document.querySelector('[data-go=toQuote]'));
            await both(() => document.querySelector('[data-go=toQuote]').click());
            await waitFor(() => document.body.innerText.includes('۸۹٬۰۰۰') && !!document.querySelector('[data-go=methods3]'));
            await page.click('[data-go=methods3]');
            await page.click('[data-go=gateway]', {timeout:6000});
            await expect(page.locator('main')).toContainText('راهنمای پرداخت آزمایشی فروشگاه');
            const order = await page.locator('main [data-go^="openReq:"]').getAttribute('data-go');
            await pwa(() => { location.search += '&section=orders'; });
            await expect.poll(() => pwa(() => document.querySelector('main [data-go^="openReq:"]')?.dataset.go)
                .catch(() => null), {timeout:15000}).toBe(order);
            await pwa(() => document.querySelector('main [data-go^="openReq:"]').click());
            await expect.poll(() => pwa(() => !!document.querySelector('[data-go=gateway]'))).toBe(true);
            await both(() => { location.search = '?channel=primary'; });
            await afterNavigation(() => !!document.querySelector('.seller-nav [data-section=account]:enabled')?.offsetWidth
                && !document.querySelector('#seller-content[aria-busy=true]'));
            const click = label => both(name => [...document.querySelectorAll('button')].find(b => b.innerText.trim() === name).click(), label);
            await click('حساب');
            await waitFor(() => document.querySelector('[data-seller-space]:enabled')?.innerText.includes('درخواست نمایندگی'));
            await both(() => document.querySelector('[data-seller-space]').click());
            await waitFor(() => !!document.querySelector('textarea[name=description]') && !document.querySelector('#seller-content[aria-busy=true]'));
            console.log('ready');
            await read();
            await both(pass => {
                const form = document.querySelector('textarea[name=description]').form;
                form.elements.description.value = 'آزمایش درخواست مشترک';
                form.elements.password.value = pass;
                form.requestSubmit();
            }, password);
            await waitFor(() => document.body.innerText.includes('در انتظار بررسی') && !document.querySelector('#seller-content[aria-busy=true]'));
            expect(submissions).toBe(2);
            console.log('pending');
            await read();
            await click('حساب شخصی');
            await waitFor(() => document.querySelector('[data-seller-space]:enabled')?.innerText.includes('نمایندگی من'));
            await both(() => document.querySelector('[data-seller-space]').click());
            await waitFor(() => document.body.innerText.includes('نمایندهٔ عادی · فعال'));
            await waitFor(() => !!document.querySelector('[data-agent-op=preview]'));
            await both(() => {
                const field = document.querySelector('[data-shop-token]');
                field.closest('details').open = true;
                field.value = 'invalid-fixture';
                document.querySelector('[data-agent-op=activate]').click();
            });
            await waitFor(() => document.querySelector('[data-shop-token]').value === ''
                && !!document.querySelector('[data-shop-token]').closest('details').querySelector('[role=alert]').textContent);
            await both(() => {
                document.querySelector('[data-shop-token]').closest('details').open = false;
                const button = document.querySelector('[data-agent-op=preview]');
                button.parentElement.querySelector('input').value = '2';
                button.click();
            });
            await waitFor(() => document.body.innerText.includes('108,000') && document.body.innerText.includes('اعتبار کافی نیست'));
            if (process.env.YASB_AGENT_SCREEN) await page.screenshot({ path: process.env.YASB_AGENT_SCREEN });
        }, true);
    } finally {
        await browser.close();
        tls.close();
        tls.closeAllConnections();
    }
}
run().then(() => console.log('approved')).catch(error => { console.error(error); process.exit(1); });
