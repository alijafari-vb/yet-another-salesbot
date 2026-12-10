# CORE-024 — Report context and drill-down continuity

Base [79800a3bcc328b14c041e6d9ad6e6816a93a1bf6](https://github.com/alijafari-vb/yet-another-salesbot/commit/79800a3bcc328b14c041e6d9ad6e6816a93a1bf6) on `integration/next`. [Task card](../tasks/CORE-024.md)

## Operator behavior

The report context shows the resolved report, date range in Tehran, grouping, kind and selected dimension. Sales distinguishes plan and location grouping. Manual sales shows the resolved booked, collected or unpaid view. Cohorts show their existing registration bucket granularity. A rejected filter has no applied-range label.

Record views name their scope and display the page count alongside the existing pager. The return link drops record mode, scope and page while retaining the resolved report, dates, kind, dimension and applicable sales grouping or manual-sales view. It is also available on empty record views and after load errors for an already validated record request. The original close, filter, drill-down, destination, pagination and CSV URLs remain available.

The UI separates an unavailable source, a load error, a valid empty result and an empty record scope. The existing manual-sales unavailable fallback exposes an empty kind map, while all available modes supply fixed kind labels even with zero records. The page uses that distinction to show dashes and an unavailable message. The underlying CSV behavior is preserved, including its legacy response for the manual-sales fallback. Cohorts remain aggregate-only, including rejection of direct requests for records and both CSV types. Existing aggregate, amount, rate, trend and evidence computation stay in the reporting loaders. [Context](../../../src/Admin/Reporting/ReportViewContext.php) · [Reports page](../../../panel/reports.php) · [Report loader](../../../src/Admin/Reporting/PanelReport.php#L85-L145) · [Manual source labels](../../../src/Admin/Reporting/PanelReport.php#L295-L314)

## Verification

The initial hosted fixture expected two explicitly prepared socket databases. The regression jobs instead provision one empty database per test at `127.0.0.1` through `FAOXIMA_TEST_DSN`. The revised fixture accepts the exact CORE-024 CI database contract and refuses a nonempty schema before seeding. It tests the unavailable sources on the incomplete schema, then adds the source tables to the same disposable database and runs the rest of the cases. The fixture creates no database itself. Standalone browser reproduction retains its two socket schemas. Each report connection begins a read-only transaction after fixture setup. [A5 revision request](https://github.com/alijafari-vb/yet-another-salesbot/pull/127#issuecomment-7599069407)


The revised loopback fixture passed all 22 HTML cases and three CSV checks on MariaDB 11.4.14 with PHP 8.2.36 and 8.4.28 and on MySQL 8.0.46 with PHP 8.4.28. PHP lint passed on the three PHP paths. Both versions also passed CORE-018, CORE-019 and CORE-023 regressions. Node syntax verification passed for the browser script.

The fixture uses the real report page and loaders with synthetic records only. The standalone comparison uses two disposable schemas over a local Unix socket. Its 22 HTML cases include all seven report tabs, product and location grouping, manual-sales modes, validated Jalali and Gregorian ranges, encoded dimensions, record scopes, the second record page, unavailable sources, an empty range, an empty record scope, invalid filters and cohort denials. Three additional cases compare the exact aggregate, record and scoped-member CSV bytes, including BOM. The fixture records only the SQL statements and synthetic markup. Its intentional unavailable activity case produces the existing missing-table diagnostic.

Copy the candidate PHP fixture to a disposable checkout of the base. With the fixture database configured, run `php scripts/tests/core-024-report-context.php --capture` in both revisions. The signatures matched byte for byte, including ordered SQL statements, original links, filter forms, available report metrics, cohort metrics, record/table data and CSV bodies. The unavailable manual-sales card values are intentionally excluded from the parity signature and asserted as dashes in the candidate. Existing sales summary and record requests issued 14 and 16 statements respectively. Cohort reports issued seven statements including the original shared header, and the denied cohorts issued only the original five shell statements. SHA-256 `56e3e9a037772c13e0a302e36ebce3a826fa543032bbe002963682f80567f387`.

### Browser and screenshots

Chromium 156 and Playwright 1.62.1 exercised the baseline and candidate at 1280 × 960 and 390 × 844, with light and dark themes. RTL uses the Persian page direction. The LTR checks switch the root direction for layout only. The journey checked login redirect, support/seller denial, all report tabs, keyboard drill-down and return, page-two records and their source links, exact return filters, direct cohort record denial, and the empty and unavailable states. All browser traffic was limited to the loopback fixtures, and the fixture accepts GET only.

Create two fresh disposable MariaDB databases with names beginning `core024_` and configure the local socket, schema and fixture-only credentials. Seed both once from the candidate checkout.

```sh
export CORE024_DSN='mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=core024_fixture;charset=utf8mb4'
export CORE024_UNAVAILABLE_DSN='mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=core024_unavailable;charset=utf8mb4'
php scripts/tests/core-024-report-context.php --init
php -d error_reporting=E_ALL scripts/tests/core-024-report-context.php
sandbox=$(mktemp -d)
mkdir "$sandbox/sessions"
php scripts/tests/core-024-report-context.php --prepare-web "$sandbox/web"
php -d session.save_path="$sandbox/sessions" -S 127.0.0.1:38225 -t "$sandbox/web" scripts/tests/core-024-report-context.php
```

With Playwright installed, run the browser check in another terminal. Use `CHROMIUM_BIN` to select an installed Chromium. For before screenshots, launch a base checkout with the copied fixture on port 38226 against the same seeded databases and run the candidate browser script with `CORE024_BASE=1`.

```sh
screens=$(mktemp -d)
CORE024_SCREENSHOTS="$screens" node scripts/tests/core-024-report-context.cjs
CORE024_BASE=1 CORE024_SCREENSHOTS="$screens" node scripts/tests/core-024-report-context.cjs
```

### Measurement

PHP 8.4.28 and MariaDB 11.4.14 measured seven batches of 32 sequential requests per route after warm-up over synthetic loopback HTTP, alternating revision order. Times give median and range of batch averages, including report queries and rendering. These figures describe the local fixture.

| View | Base ms/request | Candidate ms/request | Base / candidate bytes |
| --- | ---: | ---: | ---: |
| Subscription sales summary | 21.744 (18.934–31.534) | 21.216 (19.977–28.958) | 75,035 / 77,035 |
| Filtered sales record page two | 23.600 (13.041–27.014) | 15.917 (14.105–36.100) | 78,578 / 81,252 |
| Cohort summary | 4.242 (3.810–6.283) | 4.203 (3.998–13.561) | 68,806 / 70,545 |

The batch ranges overlap. The new context added about 1.7–2.6 KiB of uncompressed markup with the same SQL.

## Authorized reference benchmark

- AmoBot exposes distinct GET list and detail routes for orders and uses separate POST routes for retry and cancellation. The report's summary and evidence routes likewise retain their read contracts and existing access checks. [Pinned source](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/routes/api.php#L187-L190) · [MIT license](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE)
- ShopVPN resolves the verified caller's order before returning detail and treats delivery material as a separate route. CORE-024 keeps cohort aggregates separate from identifiable evidence and uses only the existing authorized record routes for other reports. [Pinned source](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/web_store/routes.py#L439-L455) · [Source-available license](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE)
- MirzaBot computes invoice and renewal rollups with different state predicates. CORE-024 exposes the existing YASB report and grouping context while retaining its respective metric predicates and amounts. [Pinned source](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/admin.php#L330-L347) · [AGPL-3.0 license](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/LICENSE)

The benchmark was source-only. A single revert removes the presentation and fixtures without data recovery. This is a reporting navigation increment.
