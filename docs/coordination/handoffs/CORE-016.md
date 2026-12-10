# CORE-016 — Purchase and subscription operation overview

Base [acf0d134abad26c504bae8254801b6c386383824](https://github.com/alijafari-vb/yet-another-salesbot/commit/acf0d134abad26c504bae8254801b6c386383824) on `integration/next`. [Task card](../tasks/CORE-016.md)

## Operator behavior

Each existing admin list now labels its paginator total as the number of results in the current filtered list. The overview counts the rows on the displayed page. Every row belongs to one group. Empty pages show an empty state without status tiles.

- Purchases separate payment recorded, awaiting payment, awaiting delivery or review, known subscription lifecycle states, other known purchase states and unknown states. The subscription group includes both active and ended states. Its count makes no claim about delivery.
- Subscription operations separate processing, manual review, payment recorded, explicit completion, unsuccessful operations and unknown states. Only `done` and `completed` count as complete. The open shortcut uses the existing operational filter, with its own legacy predicates.
- Purchase shortcuts open the existing unpaid and pending filters. The operations shortcut switches between existing all and open views. Each shortcut applies to the whole filtered list, preserves other validated public filters and starts at page one. Private search results omit the shortcuts, including purchases found through a session lookup. The existing private search flow remains available through its original controls.

The presenter receives the rows already selected for the requesting operator and the existing filtered total. Its work grows linearly with page size, currently five rows. It issues no database queries. The lists continue to use their existing source identities, detail actions, legacy filters, role checks and deletion eligibility. [Presenter](../../../src/Orders/Presentation/OrderOverview.php) · [Purchase list](../../../panel/invoice.php) · [Operation list](../../../panel/service.php)

## Verification

PHP 8.2.36 and 8.4.28 passed lint on the seven PHP paths and ran these suites with `error_reporting=E_ALL`.

```sh
php -d error_reporting=E_ALL scripts/tests/core-016-order-overview.php
php -d error_reporting=E_ALL scripts/tests/core-015-order-presentation.php
php -d error_reporting=E_ALL scripts/tests/core-014-catalog-presentation.php
php -d error_reporting=E_ALL scripts/tests/subscription-presentation.php
```

The CORE-016 test covers 12 rendered scenarios using SQLite and the real list queries and templates. It verifies page boundaries, empty and unknown states, a paid purchase versus a subscription, operation completion, public and private lookups, Jalali date and type filters, administrator and staff controls, and the two existing list-specific statements per page.

For before/after comparison, copy both candidate order-presentation test files into a disposable checkout of the base. Run `php scripts/tests/core-016-order-overview.php --capture` at each root. Across all 12 scenarios, the ordered SQL statements and the HTML of `#invoiceTable` or `#servicesTable` matched exactly. Statement totals including the page header were six or seven per view. This fixture uses synthetic records and SQLite. It does not measure MySQL performance or live workload.

### Browser journey and screenshots

Chromium 156 and Playwright 1.62.1 exercised both revisions. The purchase route returned 303 without a session. The administrator checked mobile counts across two pages, opened the pending filter by keyboard, and verified private lookup behavior. The desktop operations view showed distinct review, payment and completion counts. A staff session switched from open to all while preserving type, public search and Jalali dates. The browser confirmed that role-gated deletion and reconciliation controls were absent for staff.

Representative frames were captured at 390 × 844 for purchases and 1280 × 960 for operations on both revisions. To reproduce them, start the synthetic loopback fixture from the checkout root with PHP and `pdo_sqlite`.

```sh
sandbox=$(mktemp -d)
mkdir "$sandbox/sessions"
php scripts/tests/core-015-order-presentation.php --prepare-web "$sandbox/web"
php -d session.save_path="$sandbox/sessions" -S 127.0.0.1:38163 -t "$sandbox/web" scripts/tests/core-015-order-presentation.php
```

Run the following with Node and Playwright. Set `CHROMIUM_BIN` to use an installed Chromium. For baseline frames, copy the candidate CORE-015 fixture into a disposable checkout of the base, launch it on port 38164, and set `CORE016_BASE=1` when running the snippet.

```js
const assert = require('node:assert/strict');
const { chromium } = require('playwright');

(async () => {
    const baseline = process.env.CORE016_BASE === '1';
    const origin = 'http://127.0.0.1:' + (baseline ? 38164 : 38163);
    const prefix = baseline ? 'base' : 'head';
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN });
    try {
        const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
        await context.route('**/*', route =>
            route.request().url().startsWith(origin + '/') ? route.continue() : route.abort());
        const page = await context.newPage();
        const capture = async name => {
            await page.evaluate(() => document.fonts.ready);
            await page.screenshot({ path: prefix + '-' + name + '.png', animations: 'disabled' });
        };
        await page.goto(origin + '/fixture-session');
        await page.locator('#invoiceTable tbody tr[data-detail-row]').nth(4).waitFor();
        await capture('purchases-mobile');
        const overview = page.locator('#order-overview');
        if (!baseline) {
            assert.match(await overview.innerText(), /۵ ردیف در این صفحه/);
            const pending = overview.locator('a[href="invoice.php?status=pending"]');
            await pending.focus();
            await pending.press('Enter');
            await page.locator('#invoiceTable .invoice-reference').filter({ hasText: '#order-pending' }).waitFor();
            assert.equal(await page.locator('#invoiceTable tbody tr[data-detail-row]').count(), 1);
        }
        await page.setViewportSize({ width: 1280, height: 960 });
        await page.goto(origin + '/panel/service.php');
        await page.locator('#servicesTable tbody tr[data-detail-row]').nth(4).waitFor();
        if (!baseline) {
            assert.equal(await overview.locator('[data-overview-group="completed"] dd').innerText(), '۱');
        }
        await capture('operations-desktop');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
```

### Performance

Local loopback HTTP on PHP 8.4.28 and SQLite measured seven batches of 32 sequential requests per route after warm-up, alternating revision order. Each entry gives the median of batch averages, followed by the range. Timings include fixture setup and rendering. The overview adds about 4 KiB of uncompressed markup per populated page, with identical SQL and overlapping local timing ranges.

| View | Base ms/request | Candidate ms/request | Base / candidate bytes |
| --- | ---: | ---: | ---: |
| Purchases | 2.214 (1.896–2.533) | 2.466 (2.422–5.025) | 81,482 / 85,610 |
| Operations | 2.259 (1.936–2.957) | 2.090 (1.866–2.450) | 79,152 / 83,112 |
| Pending operations | 1.685 (1.559–1.874) | 2.190 (1.752–2.742) | 74,236 / 78,205 |

## Authorized references and rollback

- AmoBot keeps admin order reads and retry/cancel routes separate. The overview links to existing GET filters and leaves transitions with their existing handlers. [Pinned source](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/routes/api.php#L187-L190) · [MIT license](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE)
- ShopVPN verifies the caller before retrieving an order and serves delivery material on a separate route. The overview consumes already authorized rows and excludes private references and delivery material from its links. [Pinned source](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/web_store/routes.py#L439-L455) · [Source-available license](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE)
- MirzaBot computes invoice and renewal aggregates with source-specific predicates. The overview uses source-specific status groups over the current page and keeps the existing paginator as the source for whole-list counts. [Pinned source](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/admin.php#L330-L347) · [AGPL-3.0 license](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/LICENSE)

The comparison used source and license inspection. A single revert removes the overview without data recovery. This package delivers the C02 read-side increment. The unified write model and unresolved business policies remain open.
