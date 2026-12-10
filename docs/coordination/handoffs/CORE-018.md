# CORE-018 — Admin catalog coverage and audience review

Base [8d98ba30fe556463ea08973085e10a2b50256faf](https://github.com/alijafari-vb/yet-another-salesbot/commit/8d98ba30fe556463ea08973085e10a2b50256faf) on `integration/next`. [Task card](../tasks/CORE-018.md)

## Operator behavior

The product list shows its existing whole-filtered-list total next to the catalog title. The coverage panel counts only the products on the displayed page. Each product can contribute to multiple saved buyer groups. The group cards describe all recognized audience metadata on those rows, including when a role filter is active. The existing role navigation applies to the whole list, retains the current search and starts at page one. Empty results show the page count and an empty description.

- Each group shows saved audience coverage and the number of records with a readable dedicated price, readable base price or unknown price evidence. The presenter uses `PlanPrices` for audience and override interpretation. Explicit zero counts under its recorded price source. Omitted overrides use the existing base fallback. An absent, malformed, negative or non-finite selected amount is unknown in the panel. Separate row counts flag missing recognized audiences and unreadable override metadata for review. The table continues to use its original pricing renderer.
- Category and location coverage count distinct CSV references found in the already-loaded category remarks and panel names. Missing fields and rows with at least one unmatched token have separate counts. An exact `/all` location is counted separately and is never expanded to the number of panels. A category alias can be valid in another adapter, so unmatched means absent from the loaded reference list. These metrics describe stored configuration and make no stock or sellability claim.

The new panel is a pure projection of already authorized results and reference lists. It adds no queries or form actions. Existing search, role, paging, editing, clone, create, ordering, bulk pricing and deletion paths remain with the original handlers. [Projection](../../../src/Orders/Catalog/CatalogCoverage.php) · [Product list](../../../panel/product.php)

## Verification

Lint on the four PHP paths and the focused regressions below passed on PHP 8.2.36 and 8.4.28. `product-audiences.php` additionally passed on PHP 8.4.28 with MariaDB 11.4.14 in an isolated fresh database. It covers the actual create/edit behavior, customer and reseller visibility, and preservation of explicit zero and inherited base prices after an edit.

```sh
php -d error_reporting=E_ALL scripts/tests/core-018-catalog-coverage.php
php -d error_reporting=E_ALL scripts/tests/core-014-catalog-presentation.php
php -d error_reporting=E_ALL scripts/tests/core-016-order-overview.php
php -d error_reporting=E_ALL scripts/tests/core-017-quote-display.php
php -d error_reporting=E_ALL scripts/tests/subscription-presentation.php
php -d error_reporting=E_ALL scripts/tests/product-audiences.php # Set FAOXIMA_TEST_DSN to an empty disposable database.
```

The SQLite fixture runs the real product request, product query and shared header with synthetic sessions. It adapts the schema metadata probe and MySQL's `FIND_IN_SET` to SQLite. The seven cases cover a two-page result, staff and administrator visibility and actions, all three commercial group filters, encoded search, empty results, legacy audience and amount metadata, category aliases, literal zero references, and the all-panels sentinel. To compare revisions, copy the candidate `scripts/tests/core-018-catalog-coverage.php` into a disposable checkout of the base and run it with `--capture` in both checkouts. All seven ordered statement traces and their `#productsTable` HTML matched byte for byte. There were two list-specific statements and 10–11 total statements per view, including the shared header and reference reads.

### Browser and screenshots

Chromium 156 and Playwright 1.62.1 ran the baseline and candidate at 1280 × 960 and 390 × 844. RTL uses the actual page direction. The LTR checks switch the root direction in the browser to exercise the logical layout. Light and dark themes use the actual theme loader. The journey checked anonymous redirect, the five-row and one-row pages, keyboard activation of a role filter with encoded search, staff control gating and empty results. The candidate tested the status panel's width and the metric label contrast against its card background at WCAG AA's 4.5:1 threshold. This fixture does not test a translated LTR storefront or the execution of mutations.

Start the loopback fixture from the checkout root with PHP, `pdo_sqlite`, and a fresh temporary directory. For the base, copy the candidate fixture into a disposable checkout of the base and start it on port 38182.

```sh
sandbox=$(mktemp -d)
mkdir "$sandbox/sessions"
php scripts/tests/core-018-catalog-coverage.php --prepare-web "$sandbox/web"
php -d session.save_path="$sandbox/sessions" -S 127.0.0.1:38181 -t "$sandbox/web" scripts/tests/core-018-catalog-coverage.php
```

Run the following with Node and Playwright from the desired screenshot directory. Set `CHROMIUM_BIN` to use an installed Chromium. Set `CORE018_BASE=1` for the baseline.

```js
const assert = require('node:assert/strict');
const { chromium } = require('playwright');

(async () => {
    const baseline = process.env.CORE018_BASE === '1';
    const origin = 'http://127.0.0.1:' + (baseline ? 38182 : 38181);
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN });
    try {
        for (const [mode, width, height, theme, direction] of [
            ['desktop', 1280, 960, 'dark', 'rtl'], ['mobile', 390, 844, 'light', 'rtl'],
            ['desktop-ltr', 1280, 960, 'light', 'ltr'], ['mobile-ltr', 390, 844, 'dark', 'ltr'],
        ]) {
            const context = await browser.newContext({ viewport: { width, height } });
            await context.route('**/*', route =>
                route.request().url().startsWith(origin + '/') ? route.continue() : route.abort());
            await context.addInitScript(theme => localStorage.setItem('faoxima_theme', theme), theme);
            const anonymous = await context.request.get(origin + '/panel/product.php', { maxRedirects: 0 });
            assert.equal(anonymous.status(), 303);
            const page = await context.newPage();
            await page.goto(origin + '/fixture-session');
            await page.locator('#productsTable tr[data-detail-row]').nth(4).waitFor();
            await page.waitForFunction(theme => document.documentElement.dataset.theme === theme, theme);
            if (direction === 'ltr') {
                await page.evaluate(() => { document.documentElement.dir = 'ltr'; });
            }
            const coverage = page.getByRole('region', { name: 'پوشش کاتالوگ' });
            const capture = baseline ? page.locator('.product-catalog') : coverage;
            if (!baseline) {
                await coverage.waitFor();
                assert.match(await coverage.innerText(), /۵ محصول در این صفحه/);
                const metric = (role, key) => coverage.locator(`[data-coverage-tier="${role}"] [data-metric="${key}"]`).innerText();
                assert.equal(await metric('n', 'override'), '۱');
                assert.equal(await metric('n2', 'unknown'), '۱');
                assert.equal(await coverage.locator('[data-coverage-reference="category"] [data-metric="matched"]').innerText(), '۲');
                assert.equal(await coverage.evaluate(el => el.scrollWidth <= el.clientWidth), true);
                const label = coverage.locator('.catalog-coverage__tier dt').first();
                const contrast = await label.evaluate(el => {
                    const get = color => color.match(/[\d.]+/g).slice(0, 3).map(v => {
                        const t = Number(v) / 255;
                        return t <= .04045 ? t / 12.92 : ((t + .055) / 1.055) ** 2.4;
                    }).reduce((sum, value, i) => sum + value * [.2126, .7152, .0722][i], 0);
                    const fg = get(getComputedStyle(el).color);
                    const bg = get(getComputedStyle(el.closest('.catalog-coverage__tier')).backgroundColor);
                    return (Math.max(fg, bg) + .05) / (Math.min(fg, bg) + .05);
                });
                assert.ok(contrast >= 4.5, 'Tier metric labels meet AA contrast');
            }
            await page.evaluate(() => document.fonts.ready);
            if (!baseline) await coverage.evaluate(el => el.scrollIntoView({ block: 'start' }));
            await capture.screenshot({ path: `${baseline ? 'base' : 'head'}-${mode}.png`, animations: 'disabled' });
            await page.locator('.mdt-pager a[href$="p=2"]').first().click();
            await page.locator('.product-id').filter({ hasText: '#6' }).waitFor();
            assert.match(await page.locator('.product-count').innerText(), /۶ محصول/);
            if (!baseline) assert.match(await coverage.innerText(), /۱ محصول در این صفحه/);
            await page.goto(origin + '/fixture-session?role=staff');
            await page.goto(origin + '/panel/product.php?q=Gamma+%26&role=n&p=99');
            await page.locator('.product-id').filter({ hasText: '#3' }).waitFor();
            const link = page.locator('.product-role-filter a[href="product.php?q=Gamma+%26&role=n2"]');
            await link.focus();
            assert.equal(await link.evaluate(el => document.activeElement === el), true);
            await link.press('Enter');
            await page.waitForURL(url => url.searchParams.get('role') === 'n2' && !url.searchParams.has('p'));
            assert.equal(new URL(page.url()).searchParams.get('q'), 'Gamma &');
            assert.equal(await page.locator('#productsTable input[name="ids[]"], #productsTable a[href^="productedit.php"]').count(), 0);
            await page.goto(origin + '/panel/product.php?q=absent');
            assert.equal(await page.locator('#productsTable .mdt-empty-row').count(), 1);
            if (!baseline) assert.equal(await coverage.locator('[data-coverage-tier]').count(), 0);
            await context.close();
            console.log((baseline ? 'base' : 'head') + ' ' + mode + ' passed');
        }
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
```

### Performance

PHP 8.4.28 measured seven batches of 32 sequential requests per route after warm-up, alternating revision order over loopback HTTP. Times are median and range of batch averages, including fixtures, database queries and rendering. The ranges overlap and the result does not represent live performance. A populated page adds about 5 KiB of uncompressed markup. The coverage helper alone took a median of 12.260 µs (12.041–15.393 µs) on PHP 8.4.28 and 14.122 µs (13.077–18.494 µs) on PHP 8.2.36 for the five-row sample, using `--benchmark`.

| View | Base ms/request | Candidate ms/request | Base / candidate bytes |
| --- | ---: | ---: | ---: |
| First page | 2.794 (2.409–5.820) | 2.990 (2.387–3.116) | 133,332 / 138,827 |
| Second page | 2.764 (2.129–4.682) | 2.634 (2.464–4.024) | 108,783 / 113,810 |
| Search and role | 2.605 (2.455–3.212) | 2.632 (2.442–2.842) | 108,183 / 113,566 |

## Authorized reference benchmark

- ShopVPN projects catalog category membership, price, duration and stock as separate fields. CORE-018 similarly separates category and location references from price sources, with no inference about stock. [Pinned source](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/web_store/routes.py#L89-L116) · [Source-available license](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE)
- MirzaBot computes invoice and renewal rollups with different status predicates. The comparison informed explicit metric scope, with the existing paginator as the source for whole-list counts and a separate page-bound projection for metadata. [Pinned source](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/admin.php#L330-L347) · [AGPL-3.0 license](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/LICENSE)
- AmoBot documents the boundary between the amount shown in the catalog and checkout price validation. CORE-018 counts evidence about configured price sources. The existing checkout still establishes the purchase price. [Pinned source](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Modules/Store/Services/CustomerCheckout.php#L63-L87) · [MIT license](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE)

The pinned source and licenses were inspected for comparison. No external code or assets were imported. A single revert removes the panel, style and fixture without data recovery. This is the C01 admin read-side increment. Catalog and quote policy decisions remain open. [CORE-009 decisions](../decisions/CORE-009.md)
