# Disposable V1 staging rehearsal

Run this from an unconfigured Linux checkout of the exact candidate. Use a disposable MySQL or MariaDB instance listening on literal loopback port 3306, with an empty `faoxima_rel_046_installed_v1_workflow` database. The previous `faoxima_rel_045_v1_staging_rehearsal` anchor also remains supported. The tool checks the checkout configuration fingerprint, rejects app database and provider overrides, and stages committed source under a private temporary directory. PHP 8.2/8.4 with the project extensions, Git, tar, setsid, Node, Chromium and Playwright are needed for a full rehearsal. The tool uses installed browser dependencies.

The fixture controller needs `CREATE USER` and grantable table DDL/DML permissions on its anchor prefix and the exact native fixture schemas below. Use a separate fixture controller and keep its password in `FAOXIMA_TEST_DB_PASSWORD`. The installer has a generated account scoped to its schema. The shared workflow uses that schema with a separate account limited to SELECT, INSERT, UPDATE and DELETE. Full execution requires these names to be unused and the instance to show only the empty anchor and system databases.

- `faoxima_core_044_rebecca_writer_integration`
- `faoxima_core_045_rebecca_lifecycle`
- `faoxima_manual_sales`
- `faoxima_plat_032_rebecca_claim_review`

## Plan and execute

```sh
php scripts/v1-staging-rehearsal.php
```

The plan lists the check states with no database access. For explicit execution, set both fixture credential environment variables, then supply the independently selected commit, exact anchor and absolute browser dependency paths.

```sh
umask 077
export FAOXIMA_TEST_DSN='mysql:host=127.0.0.1;dbname=faoxima_rel_046_installed_v1_workflow;charset=utf8mb4'

php scripts/v1-staging-rehearsal.php --execute \
  --candidate=EXPECTED_COMMIT_SHA \
  --schema=faoxima_rel_046_installed_v1_workflow \
  --node=/absolute/node --chromium=/absolute/chromium \
  --playwright=/absolute/node_modules > rehearsal.json
```

| Check | Evidence |
| --- | --- |
| Installation and repeat upgrade | Native 89-table install, actual person/rename/claim commands, explicit 92/93/94 profiles, repeat upgrade of the populated 94-table schema, exact selected financial rows and pending journals |
| Shared installed workflow | On the same installed dataset, dispatch Mini App wallet purchase and renewal, issue an unpaid manual subscription through the admin page, create and assign distinct current owner and historical debtor, then record receipt. Compare wallet and settlement rows, stable provider claims, authenticated provider writes, duplicate submissions and repeat-install parity |
| Purchase | CORE-044 wallet, paid recovery and manual same-ID projection with native SQL and an authenticated loopback Rebecca fixture |
| Renewal | CORE-045 writes and recovery on the original ID, one wallet debit, queue activation and interrupted operations |
| Manual sales | Actual admin issuance, receipt, renewal, reconciliation and unresolved identity in the admitted manual-sales fixture. Historical debtor and payment/price parity also run in the installed-schema check |
| Historical review | PLAT-032 read-only claim and historical reconciliation, unknown, conflict and malformed evidence |
| Resumed payment | EXP-044 with the real Mini App client in Chromium and a loopback API fixture. Tests resume, renewal and recharge across four layouts |

The shared workflow exercises the real Mini App dispatcher and admin pages under synthetic buyer and administrator identities. Its loopback adapter establishes the synthetic identities. The admin pages still enforce their session, role and CSRF policies. The provider implements a stateful subset of the Rebecca HTTP contract and requires its fixture bearer. Wallet and manual settlement writes are produced by the application. Fixtures seed user, product, panel and admin prerequisites plus legacy historical rows for upgrade comparison. The four complementary native checks and the Chromium check use separate datasets from the same commit.

Run the shared installed profile without Node or Chromium with the same commit and anchor:

```sh
php scripts/v1-staging-rehearsal.php --execute --installed-only \
  --candidate=EXPECTED_COMMIT_SHA --schema=faoxima_rel_046_installed_v1_workflow > rehearsal.json
```

The V2 report identifies `full`, `installed_only` or `installation_only`. Exit 0 means the plan was printed or all seven checks passed, as indicated by `status`. Exit 1 means incomplete or failed. The two bounded profiles deliberately return `incomplete` when their checks pass and complementary checks are `not_run`. Missing browser dependencies, missing fixture success evidence and cleanup failure remain visible. Exit 2 means rejected input. The bounded profiles allow known test anchors retained by the existing CI job.

## Review and stop conditions

Compare the reported candidate and all stage exits with the chosen commit. Inspect `cleanup` and the financial and pending-operation parity evidence before relying on the report. An interrupted or failed run with incomplete cleanup calls for inspecting or replacing the disposable instance before reuse. Repeated execution creates fresh schemas and requires unused names. The tool owns only databases and accounts it successfully created.

Pass the same JSON as stdin to `scripts/release-readiness.php --operator-checklist --staging-rehearsal-stdin` together with the existing offline inventory and signed artifact arguments. The reader accepts both report versions and displays V2 installed evidence under `supplied_staging_rehearsal` as unverified operator input. The report leaves target compatibility, target restore, rollback decisions and owner approval to independent operational evidence.

An upgrade rehearsal must stop on schema drift, unresolved postconditions, mismatched balances, missing process evidence or uncertain cleanup. For a separate target decision, retain the previous bundle, durable claim and rename journals, and a verified artifact. Rehearse restoring to a separate empty destination and reconcile selected bytes and exact balances. DDL can commit before a later step fails. Keeping the guards until outstanding attempts are reconciled prevents blind provider retries during rollback. [Explicit schema maintenance](coordination/handoffs/REL-044.md) · [Restore acceptance](coordination/handoffs/REL-041.md)
