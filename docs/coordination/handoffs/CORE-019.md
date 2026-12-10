# CORE-019 — Financial request review navigation and triage

Base [dfe7bc2a7218d5f8a5f4281cb07946071b9f3e41](https://github.com/alijafari-vb/yet-another-salesbot/commit/dfe7bc2a7218d5f8a5f4281cb07946071b9f3e41) on `integration/next`. [Task card](../tasks/CORE-019.md)

## Operator workflow

The existing financial request archive now names the destination under each row's identifier. Bank receipt management, Forapp matching, payment history, subscription refunds and national-network refunds keep their original link targets and identifiers. The legacy `carttocart_pv` case still opens payment history even when the row appears under the receipt filter. Waiting rows without a web destination retain the administrator bot hint. Other rows without a web destination show an explicit no-web-path label.

The review panel counts destinations on the current page. Both refund kinds count under the same web review destination, while their row labels distinguish the two paths. The original totals continue to cover the full filtered result. Empty pages retain the shortcuts and show an empty message. The receipt, subscription refund and national-network refund shortcuts open existing archive filters and preserve validated search, date and status values. They change the selected type and restart at page one. The filter drawer, pager, forms and existing link destinations remain available.

The presenter works over the already-loaded page in one pass without database queries or network calls. The archive's existing access check, CSRF, deletion controls, eligibility and POST handling remain with the original code. Destination labels describe existing paths and convey no settlement or refund-eligibility decision. [Presenter](../../../src/Admin/Web/Pages/FinancialRequestReviewView.php) · [Archive](../../../panel/cancelService.php)

## Acceptance evidence

PHP 8.2.36 and 8.4.28 passed lint on the three PHP paths and these synthetic regressions. Node syntax verification also passed for the Playwright script.

```sh
php -d error_reporting=E_ALL scripts/tests/core-019-financial-request-review.php
php -d error_reporting=E_ALL scripts/tests/core-016-order-overview.php
php -d error_reporting=E_ALL scripts/tests/core-018-catalog-coverage.php
node --check scripts/tests/core-019-financial-request-review.cjs
```

The existing `core-005-refund-evidence.php` (39 assertions) and `subscription-refunds.php` also passed on PHP 8.4.28 with MariaDB 11.4.14 in two disposable databases on an isolated Docker network. Those tests exercised local synthetic provider and refund workflows.

The SQLite fixture uses the actual archive request, page index and header with synthetic sessions. It adapts the schema metadata probe, text collation, binary matching syntax, timestamp conversion and positional range parameters for SQLite. It runs eight cases covering both pages, all three shortcuts, encoded search and custom Jalali dates, unknown filter values, unknown and missing records, and empty results. The trace counts include the shared shell and reference reads. Each view retains two index statements and the same 9–12 total statements as the base.

To repeat the before/after comparison, copy the candidate PHP fixture to a disposable checkout of the base and run `php scripts/tests/core-019-financial-request-review.php --capture` in both revisions. The capture records original SQL, ordered row identities, non-destination cell content, legacy link URLs, form methods and controls, CSRF field presence and deletion tokens. All eight signatures matched byte for byte. SHA-256 `0a1f1447b38e1de0561dd6348b4ac639e7bcdedda36d6d7c7b6cee31b799476a`.

### Browser and screenshots

The Chromium 156 and Playwright 1.62.1 journey verified the real archive on desktop and mobile in dark and light themes. RTL uses the actual Persian page. LTR sets the document direction in the browser to check layout. The journey checked anonymous login redirection, support and seller denial, desktop selection confined to eligible rows, page navigation, missing paths, empty state and keyboard activation of the refund filter. It intercepted the resulting refund review GET in Playwright and verified the exact destination and ID. The fixture accepts loopback GETs exclusively and blocks outside browser requests. Payment and refund action handlers are outside these tests.

Launch a disposable synthetic web fixture from the checkout root with PHP and `pdo_sqlite`.

```sh
sandbox=$(mktemp -d)
mkdir "$sandbox/sessions"
php scripts/tests/core-019-financial-request-review.php --prepare-web "$sandbox/web"
php -d session.save_path="$sandbox/sessions" -S 127.0.0.1:38191 -t "$sandbox/web" scripts/tests/core-019-financial-request-review.php
```

With Node and Playwright installed, run the browser check in another terminal. Set `CHROMIUM_BIN` to use an installed Chromium. For baseline images, start the copied PHP fixture from the base checkout on port 38192 and run the candidate browser script with `CORE019_BASE=1`.

```sh
screens=$(mktemp -d)
CORE019_SCREENSHOTS="$screens" node scripts/tests/core-019-financial-request-review.cjs
CORE019_BASE=1 CORE019_SCREENSHOTS="$screens" node scripts/tests/core-019-financial-request-review.cjs
```

### Measurement

PHP 8.4.28 measured seven batches of 32 sequential requests per route after one warm-up, alternating revision order over loopback HTTP. Times give the median and range of batch averages, including database fixtures and rendering. The ranges overlap. The page adds about 4–5 KiB of uncompressed markup with the same SQL. These timings describe the local fixture.

| View | Base ms/request | Candidate ms/request | Base / candidate bytes |
| --- | ---: | ---: | ---: |
| First page | 3.491 (3.092–3.804) | 3.375 (3.122–8.588) | 83,893 / 88,536 |
| Second page | 2.944 (2.428–4.867) | 2.757 (2.558–4.142) | 81,906 / 86,554 |
| Receipt, search and status | 3.284 (3.124–4.261) | 3.424 (3.155–4.174) | 75,602 / 79,649 |

## Authorized reference benchmark

- AmoBot splits admin order list and detail GET routes from retry and cancel POST routes. The archive follows the same navigation boundary and retains the original handlers for decisions and mutations. [Pinned source](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/routes/api.php#L187-L190) · [MIT license](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE)
- ShopVPN resolves the verified caller's order before serving it and keeps delivery material on a separate route. Here the original archive controls access and the original review handlers retain their identity and authorization checks. [Pinned source](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/web_store/routes.py#L439-L455) · [Source-available license](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE)
- MirzaBot computes invoice and renewal rollups with source-specific conditions. CORE-019 counts the existing review destinations from the displayed page. The full result total comes from the original index. [Pinned source](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/admin.php#L330-L347) · [AGPL-3.0 license](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/LICENSE)

The comparison was source-only. A single revert removes the presentation and fixture changes without data recovery. This is the C04/C02 operator increment. Commercial and release decisions remain open.
