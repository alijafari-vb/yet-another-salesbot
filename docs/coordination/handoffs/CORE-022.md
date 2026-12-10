# CORE-022 — Inventory shelf discovery and recorded availability

Base [cbbf33630fe4eed0fe2617a8371dd2d89fb02ca6](https://github.com/alijafari-vb/yet-another-salesbot/commit/cbbf33630fe4eed0fe2617a8371dd2d89fb02ca6) on `integration/next`. [Task card](../tasks/CORE-022.md)

## Directory behavior

Search matches the displayed shelf, product and source names. It is case-insensitive, accepts Persian and Arabic forms of yeh and kaf, and matches all words across the displayed names. The local filters separately select the shelf's configured active/inactive state and positive, zero or unrecorded active inventory. Sorting puts the highest recorded active count first and puts missing counts after observed zero. Ties keep the original descending shelf ID order. Reset restores the default order and returns focus to search.

The directory labels recorded active configurations separately from shelf status and sellability. For example, a disabled shelf can carry a positive recorded count. When the legacy grouped query supplies no entry for a shelf, the panel shows missing evidence. The existing result does not distinguish an absent aggregate row for an empty shelf from a failed aggregate query, so either case remains unrecorded. A shelf with a grouped result and zero active configurations shows zero. An empty directory, unavailable inventory schema and no local matches each have their own message.

The view derives its labels from the existing result. The browser searches display text and reads only the existing shelf state and count. It moves the original cards to sort, preserves their management links and forms, and keeps them visible in their original order with JavaScript disabled. The pre-existing request still releases stale reservations before reading counts. Local search, filtering and ordering add no requests or database work. The selected-shelf detail, operation handlers and authorization are unchanged. [Presenter](../../../src/Admin/Web/Pages/StockShelfView.php) · [Stock page](../../../panel/stock.php)

## Verification

PHP 8.2.36 and 8.4.28 passed lint on the three PHP paths and four synthetic suites. Node syntax verification passed for the browser test.

```sh
php -d error_reporting=E_ALL scripts/tests/core-022-stock-shelf-view.php
php -d error_reporting=E_ALL scripts/tests/core-014-catalog-presentation.php
php -d error_reporting=E_ALL scripts/tests/core-018-catalog-coverage.php
php -d error_reporting=E_ALL scripts/tests/core-019-financial-request-review.php
node --check scripts/tests/core-022-stock-shelf-view.cjs
```

The SQLite fixture runs the warehouse page, original stock loaders and shared header. It adapts the schema metadata probe and freezes the existing reservation cutoff for stable comparisons. Inventory rows use empty configuration content and subscription fields. Cases cover positive, zero and missing counts, count-query failure, a disabled shelf with recorded active inventory, empty inventory, missing schema, unknown shelf ID, config details and the existing status filter. The stale reservation case exercises the existing maintenance statement and a surviving current reservation.

Copy the candidate PHP fixture to a disposable checkout of the base and run `php scripts/tests/core-022-stock-shelf-view.php --capture` in both revisions. The seven signatures matched byte for byte, including ordered SQL statements, original directory card identities and fields, original links, form contracts and canonicalized detail cards. The only capture normalization is the ephemeral CSRF value, with its presence tested. SHA-256 `2d74a3e7f9dab48ac55a01a80bb4e943ad39268594848491bc0923a077bb6fdd`. The two revisions issued the same 13 statements in the populated directory, 15 in the shelf detail, and 10 when the inventory schema was missing. These include the shared header and pre-existing maintenance.

### Browser and screenshots

The Chromium 156 and Playwright 1.62.1 journey exercised the application at 1280 × 960 and 390 × 844, in light and dark themes. RTL uses the original Persian page. LTR switches the document direction inside the fixture to exercise logical layout. The journey covered login redirect, support/seller denial, keyboard navigation and reset, combining search and filters, exact tie ordering, opening the original shelf link and seeing its existing configuration controls. It retained the original directory order and management navigation with JavaScript disabled. The candidate had zero requests during the local controls journey after the shared header's independent startup request finished. The loopback fixture allows GET only and blocks requests outside the fixture origin.

From the checkout root, prepare a new temporary directory and start the fixture with PHP and `pdo_sqlite`.

```sh
sandbox=$(mktemp -d)
mkdir "$sandbox/sessions"
php scripts/tests/core-022-stock-shelf-view.php --prepare-web "$sandbox/web"
php -d session.save_path="$sandbox/sessions" -S 127.0.0.1:38221 -t "$sandbox/web" scripts/tests/core-022-stock-shelf-view.php
```

With Playwright installed, run the browser check in another terminal. Use `CHROMIUM_BIN` to select an installed Chromium. For the before screenshots, launch a base checkout with the copied fixture on port 38222 and run the candidate browser script with `CORE022_BASE=1`.

```sh
screens=$(mktemp -d)
CORE022_SCREENSHOTS="$screens" node scripts/tests/core-022-stock-shelf-view.cjs
CORE022_BASE=1 CORE022_SCREENSHOTS="$screens" node scripts/tests/core-022-stock-shelf-view.cjs
node scripts/tests/core-022-stock-shelf-view.cjs --benchmark
```

### Measurement

PHP 8.4.28 measured seven batches after warm-up over synthetic loopback HTTP, alternating revision order. Each batch used 32 requests for the small directory and detail, or 12 for the 500-shelf directory. Times are medians and ranges of batch averages, including fixtures, database statements and rendering. The ranges overlap and do not estimate live server performance.

| View | Base ms/request | Candidate ms/request | Base / candidate bytes |
| --- | ---: | ---: | ---: |
| Six shelves | 2.616 (2.219–3.763) | 2.616 (2.180–8.791) | 123,501 / 131,839 |
| Selected shelf detail | 2.775 (1.878–3.370) | 2.416 (2.005–4.072) | 126,289 / 126,301 |
| 500 shelves | 22.213 (19.864–29.645) | 22.592 (18.275–28.213) | 2,302,151 / 2,303,326 |

On the real 500-shelf fixture, Chromium measured a 29.2 ms median for alternating text search and clear, and 25.2 ms for toggling sort and restoring default order. Each median used 31 in-page events and included synchronous grid layout. These are local browser measurements.

## Authorized reference benchmark

- ShopVPN's catalog combines auto-provisioning with an explicit available-config count and can hide sold-out products. CORE-022 keeps recorded counts, shelf state and the sellability decision separate. A missing count never changes the customer catalog. [Pinned source](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/web_store/routes.py#L89-L116) · [Source-available license](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE)
- AmoBot checks whether the selected plan is on sale on the requested server at checkout. Here the directory remains an operator view of stored evidence and leaves the existing order and allocation checks to their original handlers. [Pinned source](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Modules/Store/Services/CustomerCheckout.php#L63-L87) · [MIT license](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE)
- MirzaBot tallies different invoice states with distinct predicates. Similarly, this directory preserves the existing per-state count meaning and uses the active count alone for the discovery order. [Pinned source](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/admin.php#L330-L347) · [AGPL-3.0 license](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/LICENSE)

The benchmark was source-only. A single revert removes the discovery changes without recovery work. This is a C02 operator increment.
