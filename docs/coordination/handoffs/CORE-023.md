# CORE-023 — Discount and gift code recorded lifecycle

Base [d08dc2ddc8cbef0d99c88f4e277625ccacb47e5b](https://github.com/alijafari-vb/yet-another-salesbot/commit/d08dc2ddc8cbef0d99c88f4e277625ccacb47e5b) on `integration/next`. [Task card](../tasks/CORE-023.md)

## Operator behavior

Each list now gives expiry, total cap and recorded use the same presentation. Known positive expiry timestamps appear as a Jalali date and Tehran local time with seconds. A timestamp at or before the captured display time is marked elapsed. A stored expired status is also visible when the timestamp evidence is absent or different. A positive cap is shown as reached when recorded usage meets or exceeds it. These are statements about the data on screen. Redemption remains subject to each existing validator.

- Explicit zero and the stored legacy empty expiry field show no expiry. A present null expiry has the same meaning in the existing redemption paths and the gift editor persists null for this choice. Zero and the legacy empty cap show no cap. A stored null gift cap also shows no cap, following the atomic gift update's explicit null fallback.
- Missing columns and malformed, negative or unsupported values are unknown evidence. A null discount cap remains unknown. Missing or blank usage stays unknown even where an operational check defaults the counter to zero. Digit strings preserve large counts exactly, with no floating-point comparison or clamping. The date display accepts nonnegative timestamps in the supported four-digit UTC year range.
- Each summary counts only the current page. Expiry, reached cap and unknown evidence can overlap. The original totals continue to count the full filtered result. The summary contains only counts and labels. Each reset clears its own search, date and page and preserves the other list's validated context.

The presenter works over the already-loaded page rows. The display, filters and reset add no queries or mutation paths. Pricing, targeting, original links and edit/add/reset-usage/delete forms remain in the existing implementation. [Presenter](../../../src/Admin/Web/Pages/DiscountCodeView.php) · [Code lists](../../../panel/discounts.php) · [Discount expiry and cap checks](../../../src/Orders/Discounts/DiscountRules.php#L161-L171) · [Gift expiry and capacity](../../../src/Wallet/Gifts/Gifts.php#L36-L61) · [Gift editor persistence](../../../src/Admin/Web/Pages/DiscountsRequest.php#L350-L374) · [Recorded expiry job](../../../src/Cron/Jobs/DiscountExpireJob.php#L28-L57)

## Verification

PHP 8.2.36 and 8.4.28 passed lint on the three PHP paths and all five focused regressions below. Node syntax verification passed for the browser test. The tests used synthetic data and exercised the code lists without submitting a mutation.

```sh
php -d error_reporting=E_ALL scripts/tests/core-023-discount-code-view.php
php -d error_reporting=E_ALL scripts/tests/core-014-catalog-presentation.php
php -d error_reporting=E_ALL scripts/tests/core-018-catalog-coverage.php
php -d error_reporting=E_ALL scripts/tests/core-019-financial-request-review.php
php -d error_reporting=E_ALL scripts/tests/core-022-stock-shelf-view.php
node --check scripts/tests/core-023-discount-code-view.cjs
```

The SQLite fixture exercises the actual page, search/date handling, shared header and paginators. The seven cases cover both lists, independent and simultaneous pagination, custom dates, encoded searches, no matches, conflicting stored expiry metadata and unknown values. Fixed-clock checks cover the second before expiry, the exact expiry timestamp, the second after expiry, the cap boundary, missing fields and exact comparison of large legacy counters.

Copy the candidate PHP fixture to a disposable checkout of the base and run `php scripts/tests/core-023-discount-code-view.php --capture` in both revisions. The seven signatures matched byte for byte, including ordered SQL, all pre-existing links, unchanged row cells with edit action attributes, and all original form contracts. The capture normalizes per-session CSRF values while retaining field presence. Each scenario issued the same 12 statements, including the two existing count/result queries for each list. SHA-256 `6075abe8701cb9a74c029e60cdb020aa3e8fc5533ff98a78d69533f6d55cf8e6`.

### Browser and screenshots

Chromium 156 and Playwright 1.62.1 exercised the baseline and candidate at 1280 × 960 and 390 × 844 in light and dark themes. RTL uses the Persian page direction. The LTR checks switch the root direction for layout only. The journey covered login redirect, support/seller denial, visible expiry and count evidence, the existing desktop keyboard and mobile detail-sheet paths to edit, and both paginators. It also activated the independent resets by keyboard and confirmed that the other list retained its original search, date or page. The loopback fixture allows GET exclusively and browser traffic is limited to the fixture origin.

From the checkout root, prepare a new temporary directory and start the fixture with PHP and `pdo_sqlite`.

```sh
sandbox=$(mktemp -d)
mkdir "$sandbox/sessions"
php scripts/tests/core-023-discount-code-view.php --prepare-web "$sandbox/web"
php -d session.save_path="$sandbox/sessions" -S 127.0.0.1:38223 -t "$sandbox/web" scripts/tests/core-023-discount-code-view.php
```

With Playwright installed, run the browser check in another terminal. Use `CHROMIUM_BIN` to select an installed Chromium. For before screenshots, launch a base checkout with the copied fixture on port 38224 and run the candidate browser script with `CORE023_BASE=1`.

```sh
screens=$(mktemp -d)
CORE023_SCREENSHOTS="$screens" node scripts/tests/core-023-discount-code-view.cjs
CORE023_BASE=1 CORE023_SCREENSHOTS="$screens" node scripts/tests/core-023-discount-code-view.cjs
```

### Measurement

PHP 8.4.28 measured seven batches of 32 sequential requests after warm-up over synthetic loopback HTTP, alternating revision order. Times give median and range of batch averages, including fixtures, database statements and rendering. The default response added about 7.4 KiB of uncompressed markup with identical SQL. These timings describe the local fixture.

| View | Base ms/request | Candidate ms/request | Base / candidate bytes |
| --- | ---: | ---: | ---: |
| Both first pages | 2.328 (2.246–2.845) | 2.615 (2.414–3.506) | 154,347 / 161,900 |
| Both second pages | 2.324 (2.118–7.277) | 2.903 (2.313–4.814) | 134,239 / 140,595 |
| Discount search/date with second gift page | 2.211 (1.987–2.586) | 2.738 (2.577–3.334) | 125,479 / 131,288 |

## Authorized reference benchmark

- AmoBot's admin discount presenter returns time window, cap, uses and state alongside targeting. CORE-023 likewise surfaces time and counter evidence but serves it from existing stored fields, without an extra order usage query or a new unified eligibility state. [Pinned source](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Modules/Discounts/Services/DiscountCodes.php#L265-L286) · [MIT license](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE)
- ShopVPN's gift redemption separately checks stored status, the inclusive expiry boundary and receiver restrictions. The two YASB list summaries show the time and recorded counter evidence and leave those operational checks to each existing path. [Pinned source](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/db/gift_cards.py#L384-L405) · [Source-available license](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE)
- MirzaBot computes invoice and renewal rollups with different state predicates. In CORE-023 each summary similarly uses its own list's fields and visible rows. Its paginator remains the source of the full filtered count. [Pinned source](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/admin.php#L330-L347) · [AGPL-3.0 license](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/LICENSE)

The benchmark was source-only. A single revert removes the presentation and fixtures without data recovery. This is the existing code-management operator increment.
