# CORE-015 — Order and operation presentation for existing admin lists

Base [`aad4ccc586f1c3d4ef754fab72808de138c13a9d`](https://github.com/alijafari-vb/yet-another-salesbot/commit/aad4ccc586f1c3d4ef754fab72808de138c13a9d) on `integration/next`. The [task card](../tasks/CORE-015.md) scopes this C02 increment to the Telegram directory, web invoice and operation pages, their presenter, the fixture and this handoff. The PR records the tested head.

## Behavior and compatibility

[OrderDisplay](../../../src/Orders/Presentation/OrderDisplay.php) converts raw kind, state and amount into plain-text labels and channel-specific markers. It carries the raw values through without creating an identity, looking up an order or validating any transition. Telegram retains its source-qualified identity. Web retains the invoice reference, operation ID and existing relocation/transfer references. Each renderer applies escaping at its output boundary. Existing ownership, filters, source queries, callback targets, delete eligibility and mutations stay with their existing owners. [Telegram directory](../../../src/Admin/Telegram/Handlers/AdminOrderDirectory.php) · [Purchase list](../../../panel/invoice.php) · [Operation list](../../../panel/service.php)

Intentional presentation changes:

- A paid purchase or operation now shows `پرداخت ثبت شده` in the relevant list/detail. Telegram uses a separate payment marker in the order directory. Existing receipt captions and actions retain their original presentation. Operations with explicit `done` or `completed` have completion wording, and unknown states stay neutral. A purchase with a known subscription state retains its existing label. The web operation list recognizes legacy wallet-renewal and open/review variants in the row display. Existing filter definitions are independent of these labels.
- Numeric amounts still use the legacy PHP `number_format` rounding and grouping. Explicit numeric zero is free on the web and displays as zero in Telegram. Missing or nonnumeric amounts are unknown on the web, which prevents a missing amount from appearing free and prevents invalid text from reaching `number_format`. The presenter preserves the original decimal string, including values above JavaScript's safe integer range, alongside the display label.
- Purchase and operation pages link to each other using their existing access checks. Purchases include a shortcut to the existing pending operations route. The selected tab uses `aria-current`, and the amount is visible on mobile summary rows. Text in the two operator IDs now uses HTML escaping and URL encoding at the respective output boundaries. The detail sheet, filter form and action controls retain their existing paths.

## Verification

PHP 8.2.36 and 8.4.28 passed lint on the five PHP paths, the CORE-015 regression, CORE-014 catalog presentation and subscription presentation. CORE-015 exercises six real Telegram callback renders with a captured transport and five real web views with seeded in-memory SQLite. It adapts the syntax of the existing Telegram union and date expressions for SQLite. The real web access guard, template, queries, paging and filters execute against fake records. The test router substitutes only the app configuration, ad-gate dependency and initial test session. It serves loopback GETs exclusively. This is presentation and local access-control evidence. It does not certify production collation, Telegram client behavior or financial mutations.

```sh
php -d error_reporting=E_ALL scripts/tests/core-015-order-presentation.php
php scripts/tests/core-014-catalog-presentation.php
php scripts/tests/subscription-presentation.php
```

On PHP 8.4.28, `--capture` ran from the base and candidate with the same fixture. All six Telegram callback arrays matched, with identical receipt and unknown-status detail output. Purchase/renewal detail changed the paid marker and wording. Extra and open lists changed the legend only. The web row order, selected delete IDs and reconciliation controls matched. Confirmed explicit zero, fractional rounding, missing amounts, escaped type/name/state, distinct purchase/renewal/receipt IDs, and staff read-only controls. The focused run includes a filtered web renewal view. The trusted base scope guard and `git diff --check` are recorded in the PR.

### Actual browser journey and screenshot reproduction

Chromium 156 / Playwright 1.62.1 ran the baseline and revised pages. Anonymous purchase access redirected to login. With a seeded admin session, the journey inspected the mobile purchase summary, opened a purchase detail sheet and dismissed it using Escape. It opened the existing pending operations page using keyboard activation of the new link, switched back to all operations, inspected a filtered paid renewal and returned to purchases. The staff session could read existing pages without receiving delete or reconciliation controls. The fixture blocks browser requests outside the loopback origin. No action was submitted.

Representative captured frames were `head-purchases-mobile.png` (390 × 1852) and `head-operations-desktop.png` (1280 × 1198), plus baseline frames at the same viewport widths. Reproduce the review images from the authorized regression file using PHP with `pdo_sqlite`, Node with Playwright, and Chromium. Run the server from the checkout root and use a new temporary directory.

```sh
sandbox=$(mktemp -d)
mkdir "$sandbox/sessions"
php scripts/tests/core-015-order-presentation.php --prepare-web "$sandbox/web"
php -d session.save_path="$sandbox/sessions" -S 127.0.0.1:38153 -t "$sandbox/web" scripts/tests/core-015-order-presentation.php
```

In a second terminal, this browser snippet exercises the candidate and writes the two review images to the current directory. For baseline screenshots, copy this fixture to the same path in a disposable checkout of the base, prepare and launch its web fixture on a separate port, and capture the same routes. The baseline uses the existing direct pending route and lacks the reciprocal tabs.

```js
// Run with Node and Playwright installed. Set CHROMIUM_BIN to use an installed Chromium.
const assert = require('node:assert/strict');
const { chromium } = require('playwright');

(async () => {
    const origin = 'http://127.0.0.1:38153';
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN });
    try {
        const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
        await context.route('**/*', route =>
            route.request().url().startsWith(origin + '/') ? route.continue() : route.abort());
        const page = await context.newPage();
        await page.goto(origin + '/fixture-session');
        const pending = page.locator('.fx-ops-tabs a[href="service.php?state=open"]');
        await pending.focus();
        const paid = page.locator('#invoiceTable tbody tr').filter({ hasText: '#41' });
        assert.match(await paid.locator('.invoice-amount').innerText(), /1,601/);
        await page.screenshot({ path: 'purchases-mobile.png', fullPage: true });
        await pending.press('Enter');
        await page.locator('.fx-ops-tabs a[aria-current="page"][href$="state=open"]').waitFor();
        assert.equal(await page.locator('#servicesTable tbody tr[data-detail-row]').count(), 2);
        await page.locator('.fx-ops-tabs a[href="service.php"]').click();
        await page.locator('#servicesTable tbody tr[data-detail-row]').nth(4).waitFor();
        await page.setViewportSize({ width: 1280, height: 960 });
        await page.screenshot({ path: 'operations-desktop.png', fullPage: true });
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
```

### Performance

Measured real fixture routes using PHP 8.4.28 and loopback HTTP, with a seeded owner session and the same five-row page size for both revisions. Numbers are medians of seven batches of 32 sequential requests, after one warm-up batch, alternating revision order. Ranges overlap. These are local fixture costs, including setup and rendering, and cannot establish throughput under production load.

| View | Base ms/request | Candidate ms/request | Base / candidate bytes |
| --- | ---: | ---: | ---: |
| Purchases | 2.644 (2.250–2.897) | 2.352 (1.818–2.515) | 72,075 / 72,588 |
| Operations | 2.194 (1.875–2.589) | 2.171 (1.759–3.041) | 70,469 / 70,477 |
| Pending operations | 2.038 (1.915–2.229) | 2.006 (1.869–3.586) | 65,478 / 65,561 |

## Reference comparison and rollback

- AmoBot's pinned MIT code separates admin order GET routes from retry and cancel POST routes and also has customer-scoped order endpoints. Shared display in this increment follows that separation and leaves every existing YASB mutation path with its original handler. [Source](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/routes/api.php#L187-L190) · [License](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE)
- ShopVPN's pinned source-available order view looks up a verified user's exact order and serves delivery material on its own route. Here the invoice/operation/receipt identities remain independent and no delivery material was added to the lists. [Source](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/web_store/routes.py#L439-L455) · [License](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE)
- MirzaBot's pinned AGPL-3.0 admin reports query invoice and renewal amounts separately, with metric-specific state rules. This change retains source-specific presentation and leaves reporting definitions outside the presenter. Reference code and assets were used for read-only comparison. [Source](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/admin.php#L330-L347) · [License](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/LICENSE)

A revert restores the prior renderer behavior without data recovery. This increment leaves the wider C02 and CORE-009 decisions open.
