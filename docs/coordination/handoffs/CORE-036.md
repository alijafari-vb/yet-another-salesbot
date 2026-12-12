# CORE-036 — Administrator wallet accounting evidence

SETUP-031, pinned base `d9c5ad90fb4475b9fb52d32da333bb9b6fb260dd`. This provides direct C05 report evidence under the [task card](../tasks/CORE-036.md), [ARCHITECTURE-011](../decisions/accepted/ARCHITECTURE-011.md) and [roadmap baseline](https://github.com/alijafari-vb/yet-another-salesbot/issues/50#issuecomment-7638456944).

## Operator workflow

In **گزارش‌ها و تحلیل**, choose **شواهد گردش کیف پول** and select a preset or a custom Tehran calendar period. The page shows the exact exclusive end of observation with a machine-readable timestamp. The report starts at the selected first midnight and ends before the earlier of the next midnight after the selected last day and the server's observation clock. Custom periods support at most 366 calendar days.

- The report shows recorded credits and debits as positive totals, net movement as a signed total, and the number of source rows. It displays the source's recorded legacy units, using exact Persian grouping without currency conversion.
- Category totals use CORE-034's fixed labels. Unrecognized or differently cased stored labels count under **سایر دسته‌ها**. The report does not query customer records or retrieve descriptions, order references or individual wallet movements.
- A missing balance-after is NULL. A malformed balance-after falls outside the signed INT range of the legacy balance column. A movement with an unknown direction or a nonpositive amount contributes to the malformed count. Valid movements still count when their balance-after evidence is incomplete.
- The UI distinguishes a known empty range from partial evidence. An absent or incompatible source, an exhausted statement time budget or a range exceeding the row limit withholds all totals. The operator can narrow the period after a limit response.

The existing report route authenticates and authorizes administrators before invoking the new reader. The new tab accepts temporal scope and rejects forged record, export and POST requests. Existing report tabs, record links and payment CSV keep their established paths and behavior.

## Source and query budget

The base included the detailed legacy wallet tab and the separate disposable-restore CLI. The new tab uses the report route with the live application's existing PDO connection and two additional read statements, one metadata check and one atomic aggregation SELECT. It checks the admitted InnoDB columns and native `wallet_ledger.created_at` TIMESTAMP. The application-configured fixed offset permits a direct timestamp range. Other session zones use the existing exact epoch expression, which preserves the instant across local clock changes. The report reads the user table's schema only, to recognize the balance-after bounds used by CORE-034.

Amounts are aggregated in native DECIMAL arithmetic and kept as canonical decimal strings. The query admits at most 100,001 qualifying rows, including a sentinel that causes all totals to be withheld above 100,000. A one-second statement budget on both database families also bounds sparse-period scans. The admitted schema lacks a date-leading index. The timeout therefore remains relevant even when very few rows qualify. No schema change is needed.

The offline loader retains its read-only grant check and consistent read-only transaction. Both paths use the CORE-034 report result contract. The admin label map reproduces CORE-034's private category list inside the authorized scope. A native parity case exercises all categories and checks full result equality against the offline loader on a genuine SELECT-only account. [CORE-034 contract](CORE-034.md) · [Legacy source shape](../../../src/Payments/Fulfillment/WalletSchema.php)

The pinned MIT-licensed AmoBot reference uses ordered balance-after entries with a dedicated writer. Its latest-entry rule relies on that source model. YASB's evidence remains descriptive across existing wallet writers and uses the legacy timestamp and recorded movement. Full C05 adoption requires verified source coverage, a chart of accounts, posting and reconciliation policies, and approval of cost and profit recognition. [AmoBot ledger](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Core/Database/Ledger.php#L11-L61) · [MIT license](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE)

## Acceptance and measured cost

- [x] Native fixtures cover boundary rows, both timezone paths, empty/partial/unavailable states, malformed values, exact signed strings, timeout, row cap, CLI parity, and unchanged recorded rows.
- [x] The independent integer oracle includes a category over JavaScript's safe integer bound and totals above signed 64-bit. The 10-row fixture's exact credits, debits and net are `18455751272964292607`, `27670116110564327423`, and `-9214364837600034816`.
- [x] Both focused suites passed on PHP 8.2 and 8.4 with MariaDB 11.4 and MySQL 8.0. The native driver reports a timeout state in both engines when an otherwise qualifying query is delayed beyond its budget.
- [x] Chromium 156 exercised the actual administrator reports route with keyboard navigation and filtering in four responsive light/dark and RTL/LTR layouts. All 15 denied, invalid or forged requests issued zero wallet reads. Sampled result-label contrast was 6.64:1 in dark and 7.16:1 in light mode. Payment CSV bytes and SQL matched the pinned base. The focused browser fixture uses synthetic native data and runs separately from the unchanged hosted workflows.
- [x] A paired CORE-024 replay matched 22 existing report route signatures and three CSV responses, excluding the new navigation link. The comparison covered status, SQL, links, forms, metrics and tables.

The shared synthetic workload contains 100,000 matching rows and 33 rows outside the selected day. Medians use five warmed loopback samples per database/PHP pair. The legacy column does six report reads and includes its existing grouping and trend queries. The new tab does two report reads and projects accounting totals and evidence gaps.

| Engine and PHP | Legacy wallet tab, ms | Accounting tab, ms |
| --- | ---: | ---: |
| MariaDB 11.4.14, PHP 8.2.36 | 348.6 | 205.7 |
| MariaDB 11.4.14, PHP 8.4.28 | 344.3 | 220.7 |
| MySQL 8.0.46, PHP 8.2.36 | 427.0 | 237.9 |
| MySQL 8.0.46, PHP 8.4.28 | 468.5 | 249.3 |

The paired plans use an `ALL` scan on the admitted ledger schema in both engines. The new query scans the ledger once and groups the bounded derived table. MariaDB estimates 100,033 base rows and 100,001 derived rows. MySQL estimates 100,033 base rows and 11,112 derived rows, with 100,000 matching rows observed in execution. No new index was used for these timings.

For native replay, run `php scripts/tests/core-036-wallet-accounting-report.php` in the same disposable database convention as CI. Pass `--benchmark` for the volume case and EXPLAIN output. For browser replay, provision the dedicated fixture database and its `_absent` companion, run `--init-web`, then use `--prepare-web <fresh-directory>` against each checkout. Start the script as the PHP loopback router with those document roots. Set `CORE036_CHECKOUT` to the checkout to serve when the fixture script lives in a separate candidate directory. The Playwright test reads the two fixture query-trace paths through `CORE036_TRACE` and `CORE036_BASE_TRACE` and defaults to ports 43636 and 43637. Optional screenshots go under `CORE036_SCREENSHOTS`.

Reverting the scoped change removes the tab and its tests. The report has no schema migration or stored report state.
