# CORE-034 — Balanced journal and recorded wallet review

SETUP-029, base `7360178f9f7e6677431e622728a22c4e47fff672`. The two deliverables provide direct C05 evidence for the [roadmap baseline](https://github.com/alijafari-vb/yet-another-salesbot/issues/50#issuecomment-7622697830) under the [task card](../tasks/CORE-034.md) and [ARCHITECTURE-009](../decisions/accepted/ARCHITECTURE-009.md). The base had exact store-scoped quote evidence and a legacy wallet ledger. The candidate adds a journal contract with a disposable storage fixture and an offline review of the legacy records.

## Journal contract

An entry has exact tenant and store IDs, an opaque entry ID, an opaque reference and a list of 2–64 nonzero postings. IDs are exact UTF-8 bytes, up to 191 bytes each, with separator and control characters excluded. Postings carry versioned canonical IRR money, signed as a decimal string within the existing symmetric signed range. Repeated accounts and postings stay in order as distinct occurrences. Validation adds the opposite sign while the residual is nonzero, keeping every partial sum bounded even for an entry with all the largest positive amounts listed before the matching negatives.

The InnoDB fixture stores one canonical JSON byte sequence per binary tenant/store/entry key. Append requires a caller-owned transaction and exact matching scope. An identical sequence is a duplicate. A reordered posting list or changed reference under the same key is a conflict. After a duplicate-key error, a current locking read compares the winning bytes. Native lock, isolation and read failures reach the caller, which owns transaction retry. Read revalidates the embedded scope, entry key, currency, balance and canonical encoding. The quote test copies an admitted synthetic quote's opaque ID as a reference. A quote establishes the quoted terms. A separate payment or settlement record would be needed to establish money movement.

## Review a local restored snapshot

Use PHP with `pdo_mysql` and an already-restored, authorized, disposable MySQL or MariaDB instance on the same machine. Confirm the selected listener and schema belong to that restore before running the CLI. The restore should be quiescent. Provision a separate account with direct `SELECT` on the restore's `wallet_ledger` and `user` tables. Set `FAOXIMA_WALLET_REVIEW_PASSWORD` through the local shell environment.

```sh
php scripts/wallet-accounting-review.php --help
php scripts/wallet-accounting-review.php --disposable-restore \
  --snapshot=wallet_review_copy --user=wallet_reviewer
```

The default endpoint is `127.0.0.1:3306`. Use `--port=N` for another local port or `--socket=/absolute/path` for a Unix socket. The CLI loads only the autoloader and its evidence reader. It checks grants, then runs the schema and aggregation reads in a consistent read-only transaction and rolls it back. It checks the source attributes used by the report against the InnoDB baseline, including the ledger's credit/debit enum, signed BIGINT amount, nullable signed BIGINT balance-after, VARCHAR(50) category, and the user's VARCHAR ID and signed INT balance. Other source shapes yield `unsupported_snapshot_schema`. [Wallet schema](../../../src/Payments/Fulfillment/WalletSchema.php) · [User schema](../../../table.php#L403-L445)

Version 1 returns a JSON object with `state`, `reason`, `summary` and a category list sorted by label. The summary and each category include total row count, credits and debits as positive legacy-unit decimal strings, and net as a signed decimal string. Unknown category values roll into `other`. An unrecognized direction or nonpositive amount increments `malformed_movement` and stays outside the money totals. A NULL balance-after increments `missing_balance_after`. A balance-after outside the source balance column's signed INT range increments `malformed_balance_after`. These counts are independent and can overlap. The reader does not load user rows or reveal database names, customer IDs, descriptions, order references, raw category labels outside the allowlist, passwords or database diagnostics.

| Exit | JSON state | Operator meaning |
| --- | --- | --- |
| 0 | `available` | Valid recorded totals with zero detected gaps. An empty source returns zero totals. `--help` also exits 0 and prints usage. |
| 1 | `partial` | Recorded totals with gaps identified in the counters. |
| 2 | `unavailable` | Invalid arguments. |
| 3 | `unavailable` | Connection, read-only grant, shape, aggregation bound, arithmetic, read or cleanup failure. Summary is null and categories are empty. |

The row budget defaults to 100,000 and can be lowered with `--max-rows`. The query inspects at most the budget plus one row and withholds all totals when the source exceeds the budget. The maximum absolute result fits in 24 decimal digits for this schema and bound. The tool aggregates the signed recorded rows in native DECIMAL arithmetic and emits decimal strings. The source and totals in this report establish observed movement only. Opening or closing balances, chronology, settlement, currency conversion, revenue, profit and ledger completeness require separate evidence and policy.

## Acceptance and measured cost

- [x] Exact balance, signed range, count and reference bounds, repeat/order preservation, immutable inputs, byte-identical replay and strict corrupt-row rejection.
- [x] Actual native transactions verify atomic commit and rollback with a caller's companion write, invisible uncommitted rows, concurrent same-key duplicate/conflict and takeover after rollback, engine lock/read failures and scope mismatch.
- [x] The CLI starts as a separate process against restored synthetic SQL from the admitted wallet definition. A direct SELECT-only account is used. Known malformed and large cases match an independent exact oracle. Native permission and transaction checks reject writes. Source rows are re-read after the review to confirm their contents. Missing or unsupported source, connection and cleanup failures, row budget and safe output have regression coverage.
- [x] The tools are covered by native fixture tests on PHP 8.2 and 8.4 with MariaDB 11.4 and MySQL 8.0. The admitted workflow discovers both fixture scripts.

A successful wallet review uses three read statements, including the grants check, plus transaction setup and rollback. The output has at most 20 category records. A journal append or find uses one data statement, with one additional current read for a duplicate key. The 622-byte and 26,293-byte journal fixture timings use seven warmed loopback samples of 200 calls each, outside commit and rollback. Wallet timings use five warmed runs at 100,000 rows, including CLI startup and transaction cleanup.

| Native fixture | 622 B append / duplicate / find, µs | 26,293 B append / duplicate / find, µs | Wallet CLI, 100,000 rows, ms |
| --- | ---: | ---: | ---: |
| MariaDB 11.4.14, PHP 8.2.36 | 118.6 / 258.7 / 165.5 | 368.1 / 501.8 / 559.5 | 280.3 |
| MariaDB 11.4.14, PHP 8.4.28 | 61.7 / 162.8 / 108.1 | 291.9 / 463.9 / 551.0 | 273.7 |
| MySQL 8.0.46, PHP 8.2.36 | 103.9 / 191.6 / 115.6 | 486.1 / 415.5 / 489.3 | 382.2 |
| MySQL 8.0.46, PHP 8.4.28 | 100.3 / 208.3 / 176.8 | 563.8 / 630.4 / 557.9 | 358.3 |

The 100,000-row fixture reported `922337203685477580700000` as its exact recorded net and produced 529 bytes of JSON. Both fixtures accept `--benchmark` when run against their isolated empty test schemas.

The pinned MIT-licensed AmoBot reference uses a locking read for an up-to-date authorized append and ties retry to ownership of the outer database transaction. Its source defines the latest line as balance authority under a single wallet writer. The current YASB evidence describes records from several writers, and real C05 adoption needs source coverage, a reviewed chart of accounts, posting and reconciliation rules, and accepted cost and revenue recognition before a balance or profit figure can be established. No reference code was copied. [AmoBot ledger](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Core/Database/Ledger.php#L11-L61) · [AmoBot wallet writer](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Modules/Users/Services/WalletService.php#L19-L25) · [MIT license](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE)

The candidate has no runtime entry-point wiring or migration. Before admission, rollback consists of discarding the task head and disposable fixture. After admission, removing its nine additive paths removes the capability and fixtures.
