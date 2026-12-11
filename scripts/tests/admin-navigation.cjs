// Run with a loopback PHP/SQLite fixture, or use the existing external fixture variables.
const assert = require('node:assert/strict');
const { spawn } = require('node:child_process');
const { once } = require('node:events');
const { copyFile, mkdir, mkdtemp, rm, symlink, writeFile } = require('node:fs/promises');
const { createServer } = require('node:net');
const { tmpdir } = require('node:os');
const { join, resolve } = require('node:path');
const { gzipSync } = require('node:zlib');
const { chromium } = require('playwright');
const { testSettingsDiscovery } = require('./exp-028-settings-discovery.cjs');
const { testAdminPwa } = require('./exp-035-pwa.cjs');

async function runExternalFixture() {
    const { FAOXIMA_TEST_PANEL_URL: baseURL, FAOXIMA_TEST_PANEL_STATE: storageState } = process.env;
    assert.ok(baseURL && storageState, 'Set FAOXIMA_TEST_PANEL_URL (ending in /panel/) and FAOXIMA_TEST_PANEL_STATE.');
    const browser = await chromium.launch({executablePath: process.env.CHROMIUM_BIN || undefined});
    try {
        const page = await browser.newPage({baseURL, storageState, viewport: {width: 1280, height: 900}});
        const nav = page.locator('#panel-sidebar');
        const main = page.locator('#main-content');
        const group = name => nav.locator('summary').filter({hasText: name});
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));

        await page.goto('workspace.php');
        await group('مالی و پرداخت').click();
        assert.ok(await nav.locator('.panel-nav-children a[href="receipts.php"]').isVisible());
        await group('فروش و اشتراک‌ها').focus();
        await page.keyboard.press('Enter');
        assert.equal(await nav.locator('details[open]').count(), 1);
        assert.ok(await nav.locator('.panel-nav-children a[href="subscriptions.php"]').isVisible());

        const filter = main.getByRole('searchbox');
        await filter.fill('كد تخفیف');
        assert.equal(await main.locator('[data-tool-group]:visible').count(), 1);
        const pin = main.locator('[data-favorite="discounts.php"]');
        const initial = await pin.getAttribute('aria-pressed') === 'true';
        await pin.click();
        await page.reload();
        assert.equal(await nav.locator('.panel-favorites a[href="discounts.php"]').count(), initial ? 0 : 1);
        await filter.fill('تخفیف');
        await pin.click();
        await filter.fill('no-such-tool-12345');
        assert.equal(await main.locator('[data-tool-group]:visible').count(), 0);

        await page.setViewportSize({width: 375, height: 812});
        await page.goto('settings.php?section=app');
        const toggle = page.locator('#panel-menu-toggle');
        await toggle.click();
        assert.equal(await nav.getAttribute('aria-modal'), 'true');
        assert.equal(await nav.locator('details[open] a[aria-current="page"]').getAttribute('href'), 'settings.php');
        await nav.locator('[data-close-menu]').focus();
        await page.keyboard.press('Shift+Tab');
        assert.equal(await page.evaluate(() => document.activeElement.tagName), 'A');
        await page.keyboard.press('Tab');
        assert.ok(await nav.locator('[data-close-menu]').evaluate(node => node === document.activeElement));
        await page.keyboard.press('Escape');
        assert.ok(await toggle.evaluate(node => node === document.activeElement));
        for (const section of ['settings.php?section=app', 'finance.php?section=payments']) {
            await page.goto(section);
            const selector = main.locator('.panel-section-switch');
            assert.equal(await selector.evaluate(el => el.open), false);
            await selector.locator('summary').click();
            assert.ok(await selector.locator('a[aria-current="page"]').isVisible());
        }
        assert.deepEqual(errors, []);
        console.log('Admin submenus, tool search, persistent favorites, keyboard drawer and mobile settings passed.');
    } finally {
        await browser.close();
    }
}

const fixtureConfig = String.raw`<?php
final class NavigationFixturePdo extends PDO {
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        // Adapt the production settings reader's column introspection to the disposable SQLite fixture.
        if ($query === 'SHOW COLUMNS FROM setting') $query = "SELECT name FROM pragma_table_info('setting')";
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}
$pdo = new NavigationFixturePdo('sqlite::memory:');
$pdo->exec("CREATE TABLE admin (id_admin TEXT, username TEXT, rule TEXT, password_hash TEXT, iplogin TEXT, last_ticket_seen INTEGER)");
$pdo->exec("INSERT INTO admin VALUES ('101','fixture-owner','administrator','synthetic',NULL,0),
    ('102','fixture-support','support','synthetic',NULL,0), ('103','fixture-seller','seller','synthetic',NULL,0),
    ('104','fixture-administrator','administrator','synthetic',NULL,0)");
$pdo->exec("CREATE TABLE marzban_panel (type TEXT); INSERT INTO marzban_panel VALUES ('rebecca')");
$pdo->exec("CREATE TABLE invoice (time_sell INTEGER, status TEXT, name_product TEXT)");
$pdo->exec("CREATE TABLE support_message (id INTEGER, id_user TEXT, status TEXT)");
$pdo->exec("CREATE TABLE setting (Bot_Status TEXT, antispam_msg_count INTEGER, antispam_seconds INTEGER,
    antispam_mute_seconds INTEGER, id_support TEXT, forced_miniapp_mode TEXT, receipt_topic_reporting TEXT, Channel_Report TEXT);
    INSERT INTO setting VALUES ('botstatuson', 42, 63, 120, 'fixture-private-contact', '1', '0', '-100123456789');
    CREATE TABLE PaySetting (NamePay TEXT, ValuePay TEXT);
    INSERT INTO PaySetting VALUES ('minbalancezarinpal', '12000'), ('minbalance', '{\"f\":1000,\"n\":2000,\"n2\":3000}'),
        ('zarinpalstatus', 'onzarinpal'), ('api_plisio', 'fixture-private-token'), ('helpcart', '537'),
        ('Cartstatus', 'oncard'), ('autoconfirmcart', 'onauto'), ('digistatus', 'offdigi'), ('minbalancedigitaltron', '75000'),
        ('chashbackzarinpal', '5');
    CREATE TABLE card_number (id INTEGER, cardnumber TEXT, namecard TEXT, is_active INTEGER, created_at TEXT);
    CREATE TABLE card_whitelist (card_id INTEGER);
    CREATE TABLE crypto_wallets (id INTEGER, currency TEXT, network TEXT, label TEXT, wallet_address TEXT, wallet_memo TEXT,
        enabled INTEGER, verification_mode TEXT);");
$adminnumber = '101';
`;

const fixtureRouter = String.raw`<?php
use Faoxima\Admin\Security\WebAccess;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Admin\Web\Support\PanelNavigation;
$requestPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$path = preg_replace('~^/shop(?=/panel/)~', '', $requestPath);
if ($path === '/ready') { echo 'ready'; return; }
if (preg_match('~^/panel/(manifest\.webmanifest|pwa\.js|sw\.js|pwa-icon\.svg)$~D', $path, $entry)) {
    $file = __DIR__ . $path;
    if (!is_file($file)) { http_response_code(404); return; }
    header('Content-Type: ' . match ($entry[1]) {
        'manifest.webmanifest' => 'application/manifest+json', 'pwa-icon.svg' => 'image/svg+xml', default => 'text/javascript',
    });
    readfile($file);
    return;
}
if (preg_match('~^/panel/(css|js|logo|fonts)/[a-zA-Z0-9._/-]+$~D', $path)
    && !in_array('..', explode('/', $path), true) && is_file(__DIR__ . $path)) return false;
if (!preg_match('~^/panel/[a-zA-Z0-9_]+\.php$~D', $path)) { http_response_code(404); return; }
$_SERVER['SCRIPT_NAME'] = $requestPath;
$page = strtolower(basename($path));
if (in_array($page, ['workspace.php', 'login.php', 'logout.php'], true)) { require __DIR__ . $path; return; }
require __DIR__ . '/src/bootstrap.php';
Csrf::fx_session_start();
require __DIR__ . '/config.php';
if ($page === 'fixture_login.php') {
    $role = $_GET['role'] ?? 'owner';
    $name = in_array($role, ['owner', 'support', 'seller', 'administrator'], true) ? 'fixture-' . $role : 'fixture-owner';
    PanelAccess::authenticate(WebAccess::findByUsername($pdo, $name));
    $_SESSION['__faoxima_schema_ok'] = true;
    header('Location: workspace.php', true, 303);
    return;
}
if ($page === 'fixture_expire.php') {
    $_SESSION['panel_last_seen'] = 1;
    header('Location: workspace.php', true, 303);
    return;
}
require __DIR__ . '/panel/lib/ad_boot.php';
if (in_array($page, ['settings.php', 'finance.php'], true)) { require __DIR__ . $path; return; }
if ($page === 'ad_api.php') {
    header('Content-Type: application/json');
    echo '{"ok":true}';
    return;
}
if ($page === 'index.php' && ($_GET['ajax'] ?? '') === 'search') {
    header('Content-Type: application/json');
    $q = trim($_POST['q'] ?? '');
    if ($q === 'fixture-error') { http_response_code(503); echo '{"ok":false}'; return; }
    if ($q === 'fixture-denied') { echo '{"ok":false}'; return; }
    if ($q === 'fixture-slow') usleep(650000);
    $tools = PanelNavigation::search(PanelAccess::current(), $adminnumber, $q);
    $groups = $tools ? [['type' => 'navigation', 'label' => 'صفحه‌های پنل', 'items' => $tools]] : [];
    if ($q === '۱۲۳' || $q === 'fixture-slow') {
        $groups[] = ['type' => 'invoices', 'label' => 'سفارش‌های خرید', 'items' => [
            ['title' => 'سفارش ساختگی ۱۲۳', 'sub' => 'نتیجهٔ آزمایشی', 'url' => 'invoice.php?q=order%3Afixture-123'],
        ]];
    }
    echo json_encode(['ok' => true, 'groups' => $groups], JSON_UNESCAPED_UNICODE);
    return;
}
if (PanelNavigation::area($page) === null && $page !== 'index.php') { http_response_code(404); return; }
?><!doctype html><html lang="fa" dir="rtl" data-theme="dark"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="css/theme.css?v=contrast1"><script src="js/theme.js?v=contrast1" defer></script></head>
<body><div id="container"><?php require __DIR__ . '/panel/header.php'; ?>
<main id="main-content"><div class="wrapper card"><h1><?= htmlspecialchars(PanelNavigation::title($page), ENT_QUOTES, 'UTF-8') ?></h1>
<p>صفحهٔ مقصد در محیط آزمایشی</p></div></main></div></body></html>
`;

async function localFixture(source) {
    const root = await mkdtemp(join(tmpdir(), 'admin-navigation-'));
    let php;
    let stopped;
    const dispose = async () => {
        if (stopped) {
            php.kill('SIGTERM');
            await stopped;
        }
        await rm(root, {recursive: true, force: true});
    };
    try {
        await mkdir(join(root, 'panel'));
        await mkdir(join(root, 'sessions'));
        await mkdir(join(root, 'shop'));
        await Promise.all([
            ...['src', 'version', 'jdf.php'].map(path => symlink(join(source, path), join(root, path))),
            symlink(join(root, 'panel'), join(root, 'shop', 'panel')),
            ...['css', 'js', 'logo', 'fonts', 'lib'].map(path => symlink(join(source, 'panel', path), join(root, 'panel', path))),
            ...['workspace.php', 'header.php', 'settings.php', 'finance.php', 'login.php', 'logout.php']
                .map(file => copyFile(join(source, 'panel', file), join(root, 'panel', file))),
            ...['pwa.js', 'sw.js', 'manifest.webmanifest', 'pwa-icon.svg']
                .map(file => copyFile(join(source, 'panel', file), join(root, 'panel', file)).catch(error => {
                    // The pinned pre-PWA fixture is also used to compare old pages.
                    if (source === resolve(join(__dirname, '../..')) || error.code !== 'ENOENT') throw error;
                })),
            writeFile(join(root, 'config.php'), fixtureConfig),
            writeFile(join(root, 'router.php'), fixtureRouter),
            writeFile(join(root, 'function.php'), '<?php // No provider functions in the fixture.'),
            writeFile(join(root, 'botapi.php'), '<?php // No bot network in the fixture.'),
        ]);
        const probe = createServer().listen(0, '127.0.0.1');
        await once(probe, 'listening');
        const {port} = probe.address();
        await new Promise((ok, fail) => probe.close(error => error ? fail(error) : ok()));
        const origin = 'http://127.0.0.1:' + port;
        php = spawn(process.env.FAOXIMA_PHP || 'php', [
            '-d', 'session.save_path=' + join(root, 'sessions'), '-S', '127.0.0.1:' + port, '-t', root, join(root, 'router.php'),
        ], {stdio: ['ignore', 'ignore', 'pipe']});
        let log = '';
        let startError;
        php.stderr.on('data', chunk => { log = (log + chunk).slice(-6000); });
        php.on('error', error => { startError = error; });
        stopped = once(php, 'close').catch(() => {});
        const deadline = Date.now() + 20_000;
        while (Date.now() < deadline) {
            if (startError || php.exitCode !== null) break;
            const response = await fetch(origin + '/ready', {signal: AbortSignal.timeout(500)}).catch(() => null);
            if (response?.ok) return {baseURL: origin + '/panel/', dispose, log: () => log};
            await new Promise(ok => setTimeout(ok, 100));
        }
        throw new Error('Loopback PHP fixture did not start. ' + (startError || log));
    } catch (error) {
        await dispose();
        throw error;
    }
}

async function fixturePage(browser, baseURL, role, width, dir, theme) {
    const page = await browser.newPage({baseURL, viewport: {width, height: 900}, reducedMotion: 'reduce', colorScheme: theme});
    await page.route('**/*', route =>
        new URL(route.request().url()).origin === new URL(baseURL).origin ? route.continue() : route.abort());
    await page.addInitScript(({dir, theme}) => {
        localStorage.setItem('faoxima_theme', theme);
        document.addEventListener('DOMContentLoaded', () => { document.documentElement.dir = dir; }, {once: true});
    }, {dir, theme});
    await page.goto('fixture_login.php?role=' + role);
    await page.locator('#main-content').waitFor();
    return page;
}

async function takeEvidence(page, folder, name) {
    if (!folder) return;
    await mkdir(folder, {recursive: true});
    await page.evaluate(() => document.fonts.ready);
    await page.screenshot({path: join(folder, name + '.png'), animations: 'disabled'});
}

async function captureComparison(browser, baseURL, folder, stage) {
    for (const [width, dir, theme] of [[390, 'rtl', 'dark'], [1280, 'rtl', 'light']]) {
        const page = await fixturePage(browser, baseURL, 'owner', width, dir, theme);
        const requests = [];
        await page.waitForLoadState('networkidle');
        const assets = await page.evaluate(() => performance.getEntriesByType('resource')
            .filter(entry => /\.(css|js|woff2)(\?|$)/.test(entry.name)).length);
        const index = await page.locator('#panelToolIndex').evaluateAll(nodes => nodes[0]?.textContent || '');
        const indexBytes = index ? gzipSync(index, {level: 9}).length : 0;
        const track = request => requests.push(request);
        page.on('request', track);
        const heading = page.locator('header.app-header');
        if (width < 600) await page.locator('#hdrSearchMob').click();
        await heading.locator('#hdrSearchInput').fill('تنظیمات پرداخت');
        await heading.locator('#hdrSearchResults a[href="finance.php"]').waitFor();
        await takeEvidence(page, folder, `exp015-${stage}-${width}-${theme}-search`);
        await page.locator('#hdrSearchInput').press('Escape');
        await page.locator('[data-tool-filter]').fill('كد تخفیف');
        await page.locator('#main-content a[href="discounts.php"]').waitFor();
        await takeEvidence(page, folder, `exp015-${stage}-${width}-${theme}-directory`);
        const searchPosts = requests.filter(request => request.method() === 'POST' && request.url().includes('ajax=search')).length;
        console.log(`Visual ${stage} ${width}px ${theme} ${dir}: ${assets} initial style/script/font entries, ${searchPosts} lookup POSTs, ${indexBytes} gzip bytes of index.`);
        page.off('request', track);
        await page.goto('productedit.php');
        if (width < 993) await page.locator('#panel-menu-toggle').click();
        await page.locator('#panel-sidebar a[href="product.php"][aria-current="location"]').waitFor();
        await takeEvidence(page, folder, `exp015-${stage}-${width}-${theme}-sidebar`);
        await page.close();
    }
}

function isFocused(locator) {
    return locator.evaluate(element => element === document.activeElement && element.matches(':focus-visible'));
}

async function testDiscovery(browser, baseURL) {
    for (const [width, dir, theme, role] of [
        [320, 'rtl', 'dark', 'owner'], [390, 'ltr', 'light', 'support'],
        [1024, 'ltr', 'dark', 'support'], [1440, 'rtl', 'light', 'owner'],
    ]) {
        const page = await fixturePage(browser, baseURL, role, width, dir, theme);
        const admin = role === 'owner';
        const nav = page.locator('#panel-sidebar');
        const header = page.locator('#hdrSearch');
        const input = header.locator('#hdrSearchInput');
        const local = header.getByRole('radio', {name: 'ابزارها و تنظیمات'});
        const remote = header.getByRole('radio', {name: 'جست‌وجوی سراسری'});
        const links = header.locator('#hdrSearchResults a:not(.hdr-search__res--setting)');
        const status = header.getByRole('status');
        const filter = page.locator('#directory-search');
        const results = page.locator('#panel-tool-results');
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        assert.equal(await header.getByRole('radio', {includeHidden: true}).count(), 2, 'The header exposes a separate local tools mode');
        assert.deepEqual(await page.locator('html').evaluate(el => [el.dir, el.dataset.theme]), [dir, theme]);
        const entries = await page.locator('#panelToolIndex').evaluate(node => JSON.parse(node.textContent));
        const allowed = await nav.locator('.panel-nav-children .sidebar-menu a').evaluateAll(nodes => nodes.map(a => a.getAttribute('href')));
        assert.deepEqual(entries.map(entry => entry.url), allowed);
        assert.equal(allowed.includes('finance.php'), admin);
        assert.equal(allowed.includes('settings.php'), admin);
        assert.equal(entries.find(entry => entry.url === 'operators.php').title, admin ? 'حساب‌های مدیریتی' : 'حساب من');
        await page.waitForLoadState('networkidle');
        const requests = [];
        const countRequests = request => requests.push(request);
        page.on('request', countRequests);
        if (width < 600) await page.locator('#hdrSearchMob').click();
        else await input.focus();
        assert.ok(await header.locator('#hdrSearchPopup').evaluate(el => {
            const rect = el.getBoundingClientRect();
            return rect.left >= 0 && rect.right <= innerWidth && document.documentElement.scrollWidth <= innerWidth;
        }));
        assert.equal(await local.isChecked(), true);
        await input.fill('كِيبـورد');
        assert.equal(await links.count(), admin ? 1 : 0);
        assert.equal((await status.textContent()).split(' · ')[0], admin ? '۱ ابزار پیدا شد.' : 'ابزاری با این عبارت پیدا نشد.');
        if (admin) {
            assert.equal(await links.first().getAttribute('href'), 'layout.php');
            assert.match(await links.first().innerText(), /چیدمان حساب/);
            assert.ok(await links.first().evaluate(el => {
                const title = el.querySelector('strong').getBoundingClientRect();
                const description = el.querySelector('span').getBoundingClientRect();
                return title.bottom <= description.top && el.scrollWidth <= el.clientWidth;
            }));
            await input.press('ArrowDown');
            assert.equal(await isFocused(links.first()), true);
            await links.first().press('ArrowUp');
            assert.equal(await isFocused(input), true);
        }
        await input.fill('گُذَرواژه');
        assert.equal(await links.first().getAttribute('href'), 'operators.php');
        const passwordMatches = await links.evaluateAll(nodes => nodes.map(node => node.getAttribute('href')));
        await input.press('Escape');
        assert.equal(await header.locator('#hdrSearchPopup').isVisible(), false);
        const searchTrigger = width < 600 ? page.locator('#hdrSearchMob') : input;
        assert.equal(await isFocused(searchTrigger), true);
        await filter.fill(admin ? 'كدِ تخفيف' : 'پشتیبانی');
        const target = admin ? 'discounts.php' : 'tickets.php';
        const visibleRow = results.locator(`[data-tool-url="${target}"]`);
        assert.ok(await visibleRow.isVisible());
        const pin = visibleRow.locator('[data-favorite]');
        await pin.press('Enter');
        assert.equal(await pin.getAttribute('aria-pressed'), 'true');
        assert.equal(await isFocused(pin), true);
        await filter.fill('نام ناموجود xyz');
        assert.equal(await results.locator('[data-tool-group]:visible').count(), 0);
        assert.match(await page.locator('[data-tool-status]').innerText(), /ابزاری با این عبارت/);
        await filter.press('Escape');
        assert.equal(await filter.inputValue(), '');
        assert.equal(await isFocused(filter), true);
        assert.deepEqual(requests, [], 'Static search, keyboard navigation and pins stay local');
        page.off('request', countRequests);
        const parity = await page.request.post('index.php?ajax=search', {
            form: {q: 'گُذَرواژه', _csrf: await input.getAttribute('data-search-csrf')},
        });
        assert.equal(parity.ok(), true);
        assert.deepEqual((await parity.json()).groups[0].items.map(item => item.url), passwordMatches);

        if (width < 600) await page.locator('#hdrSearchMob').click();
        else await input.focus();
        const globalPosts = [];
        page.on('request', req => {
            if (req.url().includes('ajax=search')) globalPosts.push(req);
        });
        await remote.check();
        assert.equal(await input.inputValue(), '');
        assert.equal(globalPosts.length, 0);
        await input.fill('۱۲۳');
        await input.press('Enter');
        await links.getByText('سفارش ساختگی ۱۲۳').waitFor();
        assert.equal(globalPosts.length, 1);
        assert.equal(globalPosts[0].method(), 'POST');
        assert.equal(new URL(globalPosts[0].url()).searchParams.has('q'), false);
        const payload = new URLSearchParams(globalPosts[0].postData());
        assert.equal(payload.get('q'), '۱۲۳');
        assert.equal(payload.get('_csrf'), await input.getAttribute('data-search-csrf'));
        await input.fill('fixture-error');
        await input.press('Enter');
        await status.filter({hasText: /انجام نشد/}).waitFor();
        await input.fill('fixture-denied');
        await input.press('Enter');
        await status.filter({hasText: /در دسترس نیست/}).waitFor();
        await input.fill('fixture-slow');
        const started = page.waitForRequest(req => (req.postData() || '').includes('fixture-slow'));
        const aborted = page.waitForEvent('requestfailed', {predicate: req => (req.postData() || '').includes('fixture-slow')});
        await input.press('Enter');
        await started;
        assert.match(await status.textContent(), /در حال جست/);
        await local.check();
        await aborted;
        assert.equal(await input.inputValue(), 'گُذَرواژه');
        assert.equal(await links.first().getAttribute('href'), 'operators.php');
        assert.equal(await links.getByText('سفارش ساختگی ۱۲۳').count(), 0);

        await page.reload();
        assert.equal(await nav.locator(`.panel-favorites a[href="${target}"]`).count(), 1);
        await page.goto(admin ? 'productedit.php' : 'operators.php');
        const toggle = page.locator('#panel-menu-toggle');
        if (width < 993) {
            await toggle.press('Enter');
            assert.equal(await nav.getAttribute('aria-modal'), 'true');
            assert.ok(await page.locator('#main-content').evaluate(el => el.inert));
            const close = nav.locator('[data-close-menu]');
            await close.press('Shift+Tab');
            const last = await nav.evaluate(el => {
                const active = document.activeElement;
                return el.contains(active) && active !== el.querySelector('[data-close-menu]') ? active.outerHTML.slice(0, 170) : '';
            });
            assert.ok(last, `Drawer did not wrap backwards at ${width}px ${dir}`);
            await page.keyboard.press('Tab');
            assert.equal(await isFocused(close), true, `Drawer did not wrap forwards at ${width}px ${dir} from ${last}. Focus is ` +
                await nav.evaluate(() => document.activeElement.outerHTML.slice(0, 170)));
            await page.keyboard.press('Escape');
            assert.equal(await isFocused(toggle), true);
            assert.equal(await page.locator('#main-content').evaluate(el => el.inert), false);
        }
        const current = admin ? 'product.php' : 'operators.php';
        assert.equal(await nav.locator(`details[open] .sidebar-menu a[href="${current}"]`).getAttribute('aria-current'), admin ? 'location' : 'page');
        if (admin) {
            await page.goto('workspace.php?area=settings');
            await filter.fill('hjkkl');
            assert.equal(await results.locator('[data-tool-group]:visible').count(), 0);
            await filter.fill('تم پنل');
            const appearance = results.locator('[data-tool-url="appearance.php"]');
            assert.ok(await appearance.isVisible());
            await appearance.getByRole('link').press('Enter');
            await page.waitForURL('**/appearance.php');
        } else {
            assert.equal((await page.goto('workspace.php?area=finance')).status(), 404);
            assert.equal((await page.goto('finance.php')).status(), 403);
        }
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
        assert.deepEqual(errors, []);
        await page.close();
    }
    console.log('Admin discovery passed 4 role/layout journeys, global POST and stale-result checks, drawer focus and favorites.');
}

async function runLocalFixture() {
    const source = resolve(process.env.FAOXIMA_NAV_SOURCE || join(__dirname, '../..'));
    const before = process.env.FAOXIMA_NAV_CAPTURE === 'before';
    const fixture = await localFixture(source);
    let browser;
    try {
        browser = await chromium.launch({executablePath: process.env.CHROMIUM_BIN || undefined});
        if (process.env.EXP035_PWA_ONLY === '1') {
            await testAdminPwa(browser, fixture.baseURL);
            return;
        }
        if (!before) {
            if (!process.env.FAOXIMA_SETTINGS_ONLY) await testDiscovery(browser, fixture.baseURL);
            await testSettingsDiscovery((...args) => fixturePage(browser, fixture.baseURL, ...args));
            if (!process.env.FAOXIMA_SETTINGS_ONLY && !process.env.FAOXIMA_NAV_SOURCE) await testAdminPwa(browser, fixture.baseURL);
        }
        if (before || process.env.FAOXIMA_NAV_SCREENSHOTS) {
            await captureComparison(browser, fixture.baseURL, process.env.FAOXIMA_NAV_SCREENSHOTS, before ? 'before' : 'after');
        }
    } catch (error) {
        console.error(fixture.log());
        throw error;
    } finally {
        if (browser) await browser.close();
        await fixture.dispose();
    }
}

const run = process.env.FAOXIMA_TEST_PANEL_URL || process.env.FAOXIMA_TEST_PANEL_STATE ? runExternalFixture : runLocalFixture;
run().catch(error => { console.error(error); process.exitCode = 1; });
