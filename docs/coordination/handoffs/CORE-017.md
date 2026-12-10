# CORE-017 — Executable quote display contract

Base [391dde77335c546a73078e83ccb72cd227e87bbb](https://github.com/alijafari-vb/yet-another-salesbot/commit/391dde77335c546a73078e83ccb72cd227e87bbb) on `integration/next`. [Task card](../tasks/CORE-017.md)

## Contract

A snapshot describes one synthetic observation of an ordered catalog selection for an explicit source channel, role, catalog revision and capture time. The caller supplies the fixture reference and as-of time. A snapshot rejects empty or duplicate offer references, an empty or unordered input list, unknown channels and roles, future observations, and any line whose revision, channel, role or capture time differs from the snapshot. An older revision or mixed capture time cannot be treated as the requested revision. An intentional historical capture at its own revision remains valid. No wall clock, age threshold or commercial expiry is involved.

Each line preserves the original `RawPlanTerms` fields, with missing keys distinct from explicit null, zero and empty values. It keeps the observed amount, its original type, unit where evidenced, availability and provenance. The v1 JSON tags scalar types. Integers travel as decimal strings, keeping digits above the JavaScript safe-integer limit. Decimal strings retain scale and spelling. Floats retain the observed PHP value using the supported CLI defaults, which cannot recover digits already lost upstream. Term fields have a fixed wire order and line order follows the source. Non-finite numbers and invalid UTF-8 are rejected before serialization. The schema deliberately uses `kind: quote_display` and contains no confirmed order, charge total, callback, FX token or action identifier.

| Display state | Evidence |
| --- | --- |
| Unavailable | The fixture explicitly marks the offer unavailable. The HTML preview omits the amount. |
| Unknown | The amount is missing or malformed, or its provenance is unknown. The raw scalar remains available in the synthetic snapshot. |
| Indicative | A nonnegative number from a legacy display, or a numeric fixture observation with no explicit unit. Legacy zero remains indicative. |
| Free | The fixture explicitly gives a unit and a zero observation with `fixture_explicit` provenance. |
| Finite | The fixture explicitly gives a unit and a positive observation with `fixture_explicit` provenance. |

Classification reads only evidence. Plain decimal strings are classified without a float cast, including tiny positive fractions. Grouped, negative, exponent and whitespace-padded strings stay unchanged as evidence with unknown display. There is no conversion or rounding. The fixture labels the actual legacy price as indicative despite a known display unit. Existing pricing and offer helpers run only in the synthetic regression to verify adapter output. `ExactInteger` serves canonical arithmetic and has a narrower grammar than these raw observations, so it remains outside this snapshot. [Snapshot](../../../src/Orders/Catalog/QuoteDisplaySnapshot.php) · [Line](../../../src/Orders/Catalog/QuoteDisplayLine.php) · [Offline preview](../../../src/Orders/Catalog/QuoteDisplayPreview.php)

## Acceptance evidence

Lint and all of the following passed with PHP 8.2.36 and 8.4.28. The tests used synthetic data, SQLite for existing adapter fixtures and network-disabled PHP containers.

```sh
php -d error_reporting=E_ALL scripts/tests/core-017-quote-display.php
php -d error_reporting=E_ALL scripts/tests/core-006-exact-integer.php
php -d error_reporting=E_ALL scripts/tests/core-011-plan-label.php
php -d error_reporting=E_ALL scripts/tests/core-013-raw-plan-terms.php
php -d error_reporting=E_ALL scripts/tests/core-014-catalog-presentation.php
php -d error_reporting=E_ALL scripts/tests/core-015-order-presentation.php
php -d error_reporting=E_ALL scripts/tests/core-016-order-overview.php
php -d error_reporting=E_ALL scripts/tests/subscription-presentation.php
```

The test drives the actual Mini App services handler and Telegram keyboard through the existing CORE-014 capture path. The customer Mini App result reports 50,000 toman for the shared synthetic product. The reseller Telegram adapter observed a float of 30833.4875 toman before formatting and the real keyboard emitted its historical 30,833 toman label. The snapshot keeps the pre-format observation and both channels' shared raw terms. The fixture asserts a second Mini App product remains in order and rejects the actual Mini App row whose offer code is empty. It exercises all five display states, omitted and ambiguous terms, explicit and legacy zero, fractions, large integer digits, mutable input references, stale/mixed contexts and malformed inputs.

The eight legacy adapter captures matched byte for byte before and after the change on PHP 8.4.28 using `php scripts/tests/core-014-catalog-presentation.php --capture` in each revision. CORE-017 `--json` matched byte for byte on both PHP versions, as did `--preview`.

### Offline browser evidence

Chromium 156 and Playwright 1.62.1 rendered the actual HTML emitted from the synthetic adapter tests. Review frames reproduce the desktop view and a 390 px mobile view. The browser checks legible state labels, exact wide digits, the unavailable price's absence, escaped hostile fixture text, responsive card flow and absence of action controls. Playwright reads the local HTML into an offline browser context. Generate the HTML from the checkout root and run the snippet with Node and Playwright. Set `CHROMIUM_BIN` to use an installed Chromium.

```sh
php -d error_reporting=E_ALL scripts/tests/core-017-quote-display.php --preview > quote-display.html
```

```js
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { chromium } = require('playwright');

(async () => {
    const html = readFileSync(process.argv[2] ?? 'quote-display.html', 'utf8');
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN });
    try {
        for (const [name, width, height] of [['desktop', 1280, 960], ['mobile', 390, 844]]) {
            const context = await browser.newContext({ viewport: { width, height }, offline: true });
            const page = await context.newPage();
            await page.setContent(html);
            await page.getByRole('heading', { name: 'Quote display preview' }).waitFor();
            assert.equal(await page.getByRole('heading', { name: /Mini App Customer/ }).count(), 2);
            assert.equal(await page.getByRole('heading', { name: /Telegram Reseller/ }).count(), 1);
            assert.deepEqual(await page.locator('.offers').last().locator('.state').allTextContents(), [
                'Recorded amount', 'Explicit zero · free display', 'Indicative amount', 'Amount unknown', 'Offer unavailable',
            ]);
            assert.equal(await page.getByText('9007199254740993', { exact: true }).count(), 1);
            assert.equal(await page.getByText('87654321', { exact: true }).count(), 0);
            assert.equal(await page.getByText('<script>alert(1)</script>', { exact: true }).count(), 1);
            assert.equal(await page.locator('script, a, button, input, form').count(), 0);
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
            const cards = page.locator('.offers').first().locator('.offer');
            const [first, second] = [await cards.nth(0).boundingBox(), await cards.nth(1).boundingBox()];
            assert.ok(width === 390 ? first.y < second.y : first.y === second.y);
            await page.evaluate(() => document.fonts.ready);
            await page.screenshot({ path: `quote-display-${name}.png`, fullPage: true, animations: 'disabled' });
            await context.close();
        }
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
```

### Performance

`php scripts/tests/core-017-quote-display.php --benchmark` measures in-memory capture and JSON serialization for five lines and 1,862 JSON bytes. One warm-up batch and nine measured batches of 3,000 iterations ran per version. PHP 8.2.36 had a 16.753 µs median (15.796–28.221 µs) per snapshot and PHP 8.4.28 had a 17.568 µs median (16.673–26.972 µs). Processing grows with the number and size of captured lines. The benchmark excludes subprocesses, storage and browser rendering. Legacy runtime overhead is zero because the candidate has no runtime consumers.

## Authorized reference benchmark

Compared pinned source behavior at the display, context and order boundaries. The references were inspected under their pinned licenses and no external source or assets were imported.

| Reference | Observed behavior | CORE-017 contract |
| --- | --- | --- |
| AmoBot | Web and bot share checkout. A supplied `expected_amount` can gate confirmation, while retry behavior uses idempotency. | Reuses the separation between displayed evidence and order confirmation. This fixture has no amount commitment or retry semantics. |
| ShopVPN | Public catalog projects stock separately from price, duration days and provisioned gigabytes under the main store route. | Keeps explicit availability and retains raw legacy terms and typed amount evidence. It defers unit normalization and runtime store binding. |
| MirzaBot | Invoice and renewal rollups have independent status predicates and cast amounts to floats for display. | Retains the captured type and source. Numeric strings keep their full digits while existing float observations carry no claim of decimal exactness. |

[AmoBot source](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Modules/Store/Services/CustomerCheckout.php#L63-L87) · [MIT license](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE)

[ShopVPN source](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/web_store/routes.py#L87-L118) · [Source-available license](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE)

[MirzaBot source](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/admin.php#L330-L347) · [AGPL-3.0 license](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/LICENSE)

## Adoption and remaining owner decisions

| Gate | Owner decision and dependency | Acceptance before adoption |
| --- | --- | --- |
| Exact money | Base unit, canonical scalar form and range, decimal precision, rounding boundaries, FX/discount ordering and fees. [CORE-001](../decisions/CORE-001.md) | Compare exact server amounts in PHP and JS for boundary integers, decimals, zero, rate revisions and discount/tie cases. |
| Terms and catalog identity | Authoritative source and units for capacity and duration, test-hour cadence, zero/unlimited sentinels, fallback aliases and missing or contradictory identity. [CORE-009](../decisions/CORE-009.md) | Run legacy row fixtures through both channel adapters. Reject ambiguous source bindings and retain duration, traffic and eligibility parity for supported catalog roles. |
| Viewer, store and public reference | Define store binding, scoped lookup, audience parity and neutral handling of unavailable or unknown public lookups. [PLAT-001](../decisions/PLAT-001.md) · [PLAT-011](../decisions/PLAT-011.md) | Prove same-store scope, foreign and stale reference handling and no silent fallback in each authorized display channel. |
| Quote and order lifecycle | Decide server quote reference, price authority, freshness/expiry and confirmation rules before binding a display to a write. [CORE-001](../decisions/CORE-001.md) · [CORE-009](../decisions/CORE-009.md) | Prove the existing order flow revalidates price, selection, stock and scope, and handles repricing and duplicate confirmation under the adopted policy. |

First record the owner decisions in the relevant approved policy artifacts. Then scope a separate read-only shadow adapter in each existing channel with source and role parity, visible differences and a reversible switch. Scope any confirmation or order integration separately after the display acceptance checks. CORE-017 is a C01/C02 prototype with no runtime adoption. Reverting the single commit removes the classes and fixtures without data recovery.
