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
    let dropWalletReply = false;
    let preparedPort;
    const tls = https.createServer({ key: fs.readFileSync('key.pem'), cert: fs.readFileSync('cert.pem') }, (req, res) => {
        if (req.headers.host !== host) return res.writeHead(404).end();
        const port = preparedPort ?? ports[req.url.includes('session=seller-apply') ? submissions++ % 2 : 0];
        const upstream = http.request({ hostname: '127.0.0.1', port, path: req.url, headers: req.headers, method: req.method },
            reply => {
                if (dropWalletReply && req.method === 'POST' && req.url === '/api/storefront.php?channel=primary' && reply.statusCode === 200) {
                    dropWalletReply = false;
                    reply.resume();
                    res.writeHead(502).end();
                } else {
                    reply.pipe(res.writeHead(reply.statusCode, reply.headers));
                }
            });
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
        await installed(browser, manifest, async (pwa, navigate) => {
            await expect.poll(() => pwa(async () => {
                const worker = await navigator.serviceWorker.ready;
                return worker.active?.state === 'activated' && matchMedia('(display-mode: standalone)').matches;
            }), {timeout:15000}).toBe(true);
            const both = (fn, arg) => Promise.all([page.evaluate(fn, arg), pwa(fn, arg)]);
            const waitFor = async fn => expect.poll(() => both(fn), { timeout: 15000 }).toEqual([true, true]);
            await waitFor(() => !!document.querySelector('[data-login=login] button[type=submit]:enabled'));
            // Navigate from outside each document so the command survives its destruction.
            const visit = url => Promise.all([page.goto(url), navigate(url)]);
            await visit(manifest + '&ui=design');
            await waitFor(() => !!document.querySelector('#auth [data-go=signup]'));
            await both(() => document.querySelector('#auth [data-go=signup]').click());
            await waitFor(() => !!document.querySelector('#auth input[autocomplete=new-password]'));
            expect(await pwa(() => matchMedia('(display-mode: standalone)').matches)).toBe(true);
            await visit(manifest);
            await waitFor(() => !!document.querySelector('[data-login=login] button[type=submit]:enabled'));
            await both(credentials => {
                const form = document.querySelector('[data-login=login]');
                form.elements.username.value = credentials.username;
                form.elements.password.value = credentials.password;
                form.requestSubmit();
            }, data);
            await waitFor(() => !!document.querySelector('.seller-nav [data-section=account]:enabled')?.offsetWidth
                && !document.querySelector('#seller-content[aria-busy=true]') && !document.querySelector('[data-login]'));
            // Open and confirm the real funding intent before purchasing from the wallet.
            await visit(manifest + '&ui=design');
            await page.locator('main [data-go=charge]').click();
            const funding = page.locator('#workspace3');
            await funding.locator('[name=sum]').fill('۱۴۰۰۰۰');
            await funding.locator('[data-intent=toCharge3]').click();
            const submitted = page.waitForResponse(response => response.url().endsWith('/api/storefront.php?channel=primary')
                && response.request().postDataJSON()?.phase === 'commit' && response.status() === 200);
            await funding.locator('[data-confirm]').click();
            const request = (await (await submitted).json()).obj.funding;
            expect(request.status).toBe('pending');
            await expect(funding).toContainText('در انتظار تأیید وصول بانکی');
            await pwa(() => document.querySelector('main [data-go=charge]').click());
            await expect.poll(() => pwa(() => document.querySelector('[aria-label="پیگیری شارژ"]')?.textContent.includes('شناسهٔ پیگیری'))).toBe(true);
            console.log('funding:' + request.id);
            await read();
            await funding.getByRole('button',{name:'استعلام دوباره'}).click();
            await expect(funding).toContainText('وصول تأیید شد');
            await visit(manifest + '&ui=design');
            await waitFor(() => !!document.querySelector('main [data-go=buy]'));
            await both(() => document.querySelector('main [data-go=buy]').click());
            await waitFor(() => document.body.innerText.includes('۱۰ گیگابایت') && !!document.querySelector('[data-go=toQuote]'));
            await both(() => document.querySelector('[data-go=toQuote]').click());
            await waitFor(() => document.body.innerText.includes('۸۹٬۰۰۰') && !!document.querySelector('[data-go=methods3]'));
            await page.click('[data-go=methods3]');
            await page.click('[data-go=gateway]', {timeout:6000});
            await expect(page.locator('main')).toContainText('راهنمای پرداخت آزمایشی فروشگاه');
            const order = await page.locator('main [data-go^="openReq:"]').getAttribute('data-go');
            await navigate(manifest + '&ui=design&section=orders');
            await expect.poll(() => pwa(() => document.querySelector('main [data-go^="openReq:"]')?.dataset.go), {timeout:15000}).toBe(order);
            await pwa(() => document.querySelector('main [data-go^="openReq:"]').click());
            await expect.poll(() => pwa(() => !!document.querySelector('[data-go=gateway]'))).toBe(true);
            await page.click('main [data-go="' + order + '"]');
            const walletPay = async (invoice, confirm) => {
                console.log(invoice);
                await read();
                await confirm();
                await waitFor(() => document.body.innerText.includes('در انتظار تحویل'));
                console.log('paid');
                await read();
                await visit(manifest + '&ui=design&section=orders&invoice=' + invoice);
                await waitFor(() => document.body.innerText.includes('سفارش تکمیل شد'));
            };
            await waitFor(() => !!document.querySelector('[data-go=pay3]'));
            await both(() => document.querySelector('[data-go=pay3]').click());
            await waitFor(() => document.querySelector('dialog[open]')?.innerText.includes('مانده پس از پرداخت'));
            const purchase = order.split(':')[1];
            const missingView = await page.evaluate(async invoice => (await fetch('/api/storefront.php?channel=primary', {
                method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({payFromWallet:invoice}),
            })).status, purchase);
            expect(missingView).toBe(403);
            await walletPay(purchase, async () => {
                dropWalletReply = true;
                await page.click('[data-go^="spend3:"]');
                await expect(page.locator('dialog[open]')).toContainText('پیگیری پرداخت');
                expect(dropWalletReply).toBe(false);
                await page.click('dialog[open] [data-go="' + order + '"]');
                await pwa(() => document.querySelector('[data-go^="spend3:"]').click());
            });

            await visit(manifest + '&ui=design');
            await expect.poll(() => pwa(() => !!document.querySelector('[data-go=renewFirst]'))).toBe(true);
            await pwa(() => document.querySelector('[data-go=renewFirst]').click());
            await expect.poll(() => pwa(() => !!document.querySelector('[data-go=toQuote]'))).toBe(true);
            await pwa(() => document.querySelector('[data-go=toQuote]').click());
            await expect.poll(() => pwa(() => !!document.querySelector('[data-go=methods3]'))).toBe(true);
            await pwa(() => document.querySelector('[data-go=methods3]').click());
            await expect.poll(() => pwa(() => !!document.querySelector('[data-go=pay3]'))).toBe(true);
            await pwa(() => document.querySelector('[data-go=pay3]').click());
            const renewal = await pwa(() => document.querySelector('[data-go^="spend3:"]').dataset.go.split(':')[1]);
            await page.goto(manifest + '&ui=design&section=orders&invoice=' + renewal);
            await walletPay(renewal, async () => {
                await pwa(() => document.querySelector('[data-go^="spend3:"]').click());
                await expect.poll(() => pwa(() => document.body.innerText.includes('در انتظار تحویل'))).toBe(true);
                await page.reload();
            });
            await visit(manifest);
            await waitFor(() => !!document.querySelector('.seller-nav [data-section=account]:enabled')?.offsetWidth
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
            const colorLogo = await page.evaluate(() => {
                const canvas = document.createElement('canvas');
                canvas.width = canvas.height = 24;
                const image = canvas.getContext('2d');
                image.fillStyle = '#5181bb';
                image.fillRect(0, 0, 24, 24);
                return canvas.toDataURL('image/png').split(',')[1];
            });
            const logoFile = { name: 'fixture-logo.png', mimeType: 'image/png', buffer: Buffer.from(colorLogo, 'base64') };
            // Before the managed reservation, the existing-bot flow still requires a valid proof.
            const legacy = page.locator('details').filter({ has: page.locator('[data-shop-token]') });
            await expect(legacy.locator('input')).toHaveCount(3);
            await legacy.locator('[data-shop-title]').fill('فروشگاه آزمایشی');
            await legacy.locator('[data-shop-logo]').setInputFiles(logoFile);
            await legacy.locator('[data-shop-token]').fill('invalid-fixture');
            const rejected = page.waitForResponse(response => response.url().includes('session=seller-agent')
                && response.request().postDataJSON()?.operation === 'activate');
            await legacy.locator('[data-agent-op=activate]').click();
            const failure = await rejected;
            expect(failure.status()).toBe(409);
            const attempt = failure.request().postDataJSON();
            expect(Object.keys(attempt).sort()).toEqual(['logo', 'operation', 'proof', 'title']);
            expect(attempt.proof).toBe(createHash('sha256').update('invalid-fixture').digest('hex'));
            expect(JSON.stringify(attempt).includes('invalid-fixture')).toBe(false);
            await page.getByRole('button', { name: 'بررسی وضعیت', exact: true }).click();
            await expect(legacy).toBeVisible();
            await both(() => {
                document.querySelector('[data-shop-token]').closest('details').open = false;
                const button = document.querySelector('[data-agent-op=preview]');
                button.parentElement.querySelector('input').value = '2';
                button.click();
            });
            await waitFor(() => document.body.innerText.includes('108,000') && document.body.innerText.includes('اعتبار کافی نیست'));
            if (process.env.YASB_AGENT_SCREEN) await page.screenshot({ path: process.env.YASB_AGENT_SCREEN });
            console.log('approved');

            const setupInfo = await read();
            preparedPort = setupInfo.preparedPort;
            const phone = await browser.newContext({
                viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true,
                storageState: await page.context().storageState(),
            });
            await phone.route('**/*', route => new URL(route.request().url()).origin === origin
                ? route.continue() : route.abort());
            try {
                const ownerPage = await phone.newPage();
                await ownerPage.goto(manifest + '&ui=design&section=account');
                await ownerPage.locator('[data-go=agency]').click();
                await ownerPage.getByRole('heading', { name: 'نمایندگی من', exact: true }).waitFor();
                await ownerPage.getByText('راه‌اندازی فروشگاه من', { exact: true }).click();
                const setup = ownerPage.locator('details[data-shop-managed]');
                await expect(setup.locator('input')).toHaveCount(2);
                await expect(setup.locator('[data-shop-token], input[type=password]')).toHaveCount(0);
                await setup.getByRole('button', { name: 'ادامه و تأیید در بات' }).click();
                await expect(setup.getByRole('alert')).toContainText('لوگو');
                await expect(setup).not.toContainText('توکن');
                await setup.getByLabel('نام فروشگاه').fill('فروشگاه آزمایشی');
                await setup.getByLabel('لوگو تا ۲ مگابایت').setInputFiles(logoFile);
                const welcome = await setup.locator('[data-shop-welcome]').textContent();
                expect(welcome).toBe('به فروشگاه آزمایشی خوش آمدید.');
                const previewLogo = setup.locator('[data-shop-logo-preview] canvas');
                await expect(previewLogo).toBeVisible();
                const logoImage = await previewLogo.evaluate(image => image.toDataURL());
                expect(await previewLogo.evaluate(image => Array.from(
                    image.getContext('2d').getImageData(0, 0, 1, 1).data))).toEqual([82, 130, 189, 255]);
                expect(await ownerPage.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
                const activation = ownerPage.waitForResponse(response => response.url().includes('session=seller-agent')
                    && response.request().postDataJSON()?.operation === 'activate');
                await setup.getByRole('button', { name: 'ادامه و تأیید در بات' }).click();
                const activationResponse = await activation;
                expect(activationResponse.status()).toBe(200);
                const body = activationResponse.request().postDataJSON();
                expect(Object.keys(body).sort()).toEqual(['logo', 'operation', 'title']);
                expect(body.title).toBe('فروشگاه آزمایشی');
                const confirmation = ownerPage.getByRole('link', { name: 'تأیید در بات' });
                await expect(confirmation).toBeVisible();
                const pending = await confirmation.getAttribute('href');
                expect(/^https:\/\/t\.me\/FixtureAgentBot\?start=bind_[a-f0-9]{32}$/.test(pending)).toBe(true);
                console.log(pending);

                const { store, manage, owner, customer, guide, guideTitle, welcome: botWelcome, managedAccount } = await read();
                expect(botWelcome).toBe(welcome);
                await ownerPage.getByRole('button', { name: 'بررسی وضعیت' }).click();
                await expect(ownerPage.getByRole('link', { name: 'ورود به مدیریت' }))
                    .toHaveAttribute('href', 'https://t.me/FixtureAgentBot?start=manage');
                await expect(ownerPage.getByRole('link', { name: 'مشاهدهٔ بات' }))
                    .toHaveAttribute('href', 'https://t.me/FixtureAgentBot');
                const launch = (url, proof) => url + '#' + new URLSearchParams({
                    tgWebAppData: proof, tgWebAppPlatform: 'weba', tgWebAppVersion: '8.0',
                });
                expect(new URL(store).origin).toBe(origin);
                expect(new URL(manage).origin).toBe(origin);
                const managedAccountBrandResponse = ownerPage.waitForResponse(response => {
                    const url = new URL(response.url());
                    return url.pathname === '/api/checkout-draft.php' && url.searchParams.get('view') === 'brand'
                        && url.searchParams.get('channel') === 'seller' && response.status() === 200;
                });
                await ownerPage.goto(launch(managedAccount + '&ui=design', owner));
                const managedAccountBrand = (await (await managedAccountBrandResponse).json()).obj;
                expect(managedAccountBrand.ownerPurchase).toBe(true);
                expect(managedAccountBrand.workspace).toContain('owner/manage');
                expect(managedAccountBrand.workspace).toContain('owner/settings');
                await expect(ownerPage.locator('.top .brand')).toHaveText('فروشگاه آزمایشی');
                await expect(ownerPage.locator('main')).toContainText('سفارش‌ها و شارژها');
                expect(new URL(ownerPage.url()).searchParams.has('legacy')).toBe(false);
                await expect(ownerPage.locator('.seller-store')).toHaveCount(0);
                const dashboard = ownerPage.locator('#workspace3 h1[data-slot=n4]');
                const slot = key => ownerPage.locator('#workspace3 > .screen-body [data-slot=' + key + ']');
                const back = ownerPage.locator('#workspace3').getByRole('button', { name: 'بازگشت', exact: true });
                const workspaceResponse = route => ownerPage.waitForResponse(response => {
                    const req = response.request();
                    return new URL(response.url()).searchParams.get('workspace') === '1' &&
                        req.method() === 'POST' && req.postDataJSON().route === route;
                });
                await ownerPage.locator('main [data-go=manage]').click();
                await expect(dashboard).toHaveText('مدیریت فروشگاه آزمایشی');
                await back.click();
                await expect(ownerPage.locator('main [data-go=manage]')).toBeVisible();

                expect(new URL(manage).searchParams.get('workspace')).toBe('owner/manage');
                const reads = [];
                const record = req => {
                    const q = new URL(req.url()).searchParams;
                    if (q.has('export') || ['offers','subscriptions'].includes(q.get('view'))) reads.push(req.url());
                };
                ownerPage.on('request', record);
                const loaded = workspaceResponse('owner/manage');
                await ownerPage.goto(launch(manage + '&ui=design', owner));
                const response = await loaded;
                expect(response.status()).toBe(200);
                expect(response.request().postDataJSON()).toEqual({ route: 'owner/manage', context: {}, phase: 'read' });
                const model = (await response.json()).obj;
                expect(model.layout).toBe('v32');
                await expect(dashboard).toHaveText(model.values.t1);
                await expect(slot('n7')).toHaveText(model.values.t2);
                await expect(slot('n7')).toHaveClass(model.states?.n7?.tone === 'gold' ? /gold/ : /green/);
                await expect(slot('n16')).toContainText(model.values.t4);
                await expect(slot('n32')).toHaveText(model.values.t10);
                await expect(ownerPage.locator('.top .brand canvas')).toBeVisible();
                await expect(ownerPage.locator('.seller-store')).toHaveCount(0);
                expect(await ownerPage.evaluate(() => innerWidth === 390 && document.documentElement.scrollWidth <= innerWidth)).toBe(true);
                if (process.env.YASB_OWNER_MANAGE_SCREEN) {
                    await ownerPage.screenshot({path: process.env.YASB_OWNER_MANAGE_SCREEN, fullPage: true});
                }
                const ownerViewLoaded = workspaceResponse('owner/ownerView');
                await slot('n8').click();
                const ownerViewResponse = await ownerViewLoaded;
                expect(ownerViewResponse.status()).toBe(200);
                const ownerViewModel = (await ownerViewResponse.json()).obj;
                expect(ownerViewModel.route).toBe('owner/ownerView');
                expect(ownerViewModel.ownerView.brand.name).toBe('فروشگاه آزمایشی');
                expect(ownerViewModel.ownerView.catalog.length).toBeGreaterThan(0);
                await expect(ownerPage.locator('dialog[open][data-screen="dealer/home"]')).toHaveCount(0);
                await expect(ownerPage.locator('#workspace3 .screen-body')).toBeVisible();
                await back.click();
                await expect(dashboard).toHaveText(model.values.t1);
                ownerPage.off('request', record);
                expect(reads).toEqual([]);
                if (managedAccountBrand.workspace.includes('owner/creditHub')) {
                    await slot('n15').click();
                    await expect(slot('n5')).toHaveText('اعتبار نمایندگی');
                    await back.click();
                    await expect(dashboard).toHaveText(model.values.t1);
                }
                await ownerPage.locator('.top .nav').getByRole('button', {name:'تنظیمات'}).click();
                await expect(dashboard).toHaveText('تنظیمات');
                for (const [route, key, heading] of [['owner/bank','n26','کارت و پشتیبانی'],
                    ['owner/localPolicy','n11','اختیارهای فروشگاه']]) {
                    if (!managedAccountBrand.workspace.includes(route)) continue;
                    await slot(key).click();
                    await expect(slot('n5')).toHaveText(heading);
                    await back.click();
                    await expect(dashboard).toHaveText('تنظیمات');
                }
                await back.click();
                await expect(dashboard).toHaveText(model.values.t1);
                if (model.actions.n38) {
                    await slot('n38').click();
                    await expect(ownerPage.locator('#workspace3 h1')).toHaveText('پلن‌ها');
                    await expect(ownerPage.locator('.seller-store')).toHaveCount(0);
                    await back.click();
                    await expect(dashboard).toHaveText(model.values.t1);
                }
                await slot('n27').click();
                await expect(ownerPage.locator('#workspace3 h1')).toHaveText('صف واریزها');
                for (const label of ['همه','نیازمند اقدام','شارژها','تکمیل‌شده']) {
                    await expect(ownerPage.locator('#workspace3').getByRole('button',{name:label,exact:true})).toBeVisible();
                }
                await expect(ownerPage.locator('.transfer-inbox')).toHaveCount(0);
                await back.click();
                await expect(dashboard).toHaveText(model.values.t1);
                const customerPreview = await phone.newPage();
                await customerPreview.goto(launch(store + '&view=customer', owner));
                await expect(customerPreview.locator('.seller-store')).toHaveCount(0);
                await expect(customerPreview.locator('#workspace3')).toHaveCount(0);
                await customerPreview.close();

                const visitor = await phone.newPage();
                await visitor.goto(launch(store, customer));
                await expect(visitor.locator('#seller-brand .brand-title')).toHaveText('فروشگاه آزمایشی');
                await expect(visitor.getByText(welcome, { exact: true })).toBeVisible();
                const savedLogo = visitor.locator('#seller-brand canvas');
                await expect(savedLogo).toBeVisible();
                expect(await savedLogo.evaluate(image => image.toDataURL())).toBe(logoImage);
                await visitor.goto(launch(manage + '&ui=design', customer));
                await expect(visitor.locator('main [role=alert]')).toHaveText('دسترسی ندارید.');
                await expect(visitor.locator('#workspace3')).toHaveCount(0);
                const rejected = await visitor.evaluate(async () => {
                    const channel = document.body.dataset.channel;
                    const response = await fetch('/api/checkout-draft.php?' + new URLSearchParams({channel,workspace:'1'}), {
                        method:'POST', headers:{'X-Telegram-Init-Data':window.Telegram.WebApp.initData,
                            'X-YASB-Checkout-Version':'1','X-YASB-Design':'3','Content-Type':'application/json'},
                        body:JSON.stringify({route:'owner/manage',context:{},phase:'read'}),
                    });
                    return response.status;
                });
                expect(rejected).toBe(403);
                const denied = visitor.waitForResponse(response => response.url().includes('card=inbox'));
                await visitor.goto(launch(store + '&section=transfer&legacy=1', customer));
                expect((await denied).status()).toBe(403);
                await expect(visitor.locator('.transfer-inbox')).toHaveCount(0);
                await expect(visitor.locator('[data-transfer=register]')).toHaveCount(0);
                const designGuide = await phone.newPage();
                await designGuide.goto(launch(store + '&ui=design', customer));
                await expect(designGuide.locator('.top .brand')).toHaveText('فروشگاه آزمایشی');
                await expect(designGuide.getByRole('heading', { name: welcome, exact: true })).toBeVisible();
                const designLogo = designGuide.locator('.top .brand canvas');
                await expect(designLogo).toBeVisible();
                expect(await designLogo.evaluate(image => image.toDataURL())).toBe(logoImage);
                await Promise.all([visitor.setViewportSize({ width: 320, height: 800 }),
                    designGuide.setViewportSize({ width: 390, height: 844 })]);
                await Promise.all([visitor.goto(launch(guide, customer)), designGuide.goto(launch(guide + '&ui=design', customer))]);
                for (const page of [visitor, designGuide]) {
                    await expect(page.getByRole('heading', { name: guideTitle, exact: true })).toBeVisible();
                    await expect(page.getByText('نسخهٔ جاری برنامه را باز کنید.', { exact: false })).toBeVisible();
                    await expect(page.getByRole('link', { name: 'دریافت برنامه' })).toHaveAttribute('href', 'https://guide.fixture.invalid/client');
                    await expect(page.getByRole('link', { name: 'پیوند نامعتبر' })).toHaveCount(0);
                    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
                    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
                }
                console.log('guide-opened');
                const { guideTitle: updatedTitle } = await read();
                for (const page of [visitor, designGuide]) {
                    await page.reload();
                    await expect(page.getByRole('heading', { name: updatedTitle, exact: true })).toBeVisible();
                    await expect(page.getByRole('heading', { name: guideTitle, exact: true })).toHaveCount(0);
                }
                console.log('guide-updated');
                await read();
                for (const page of [visitor, designGuide]) {
                    await page.reload();
                    await expect(page.getByText('راهنمای اتصال فعلاً غیرفعال است.', { exact: true })).toBeVisible();
                    await expect(page.getByRole('heading', { name: updatedTitle, exact: true })).toHaveCount(0);
                }
                console.log('shop-ready');
            } finally {
                await phone.close();
            }
        }, true);
    } finally {
        await browser.close();
        tls.close();
        tls.closeAllConnections();
    }
}
run().catch(error => { console.error(error); process.exit(1); });
