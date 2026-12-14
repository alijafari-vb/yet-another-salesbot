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

The shared workflow uses the actual Mini App verification and bearer authentication entry points, the administrator login form, and session-protected sales and people pages. The fixture generates a synthetic bot signing credential and separate admin and support passwords. The real Mini App issues tokens against the installed session table, and the real admin login rotates the session cookie. The provider implements a stateful subset of the Rebecca HTTP contract on loopback. Wallet and manual settlement writes are produced by the application. Fixtures seed user, product, panel and admin prerequisites plus legacy historical rows for upgrade comparison. The four complementary native checks and the Chromium check use separate datasets from the same commit.

Run the shared installed profile without Node or Chromium with the same commit and anchor:

```sh
php scripts/v1-staging-rehearsal.php --execute --installed-only \
  --candidate=EXPECTED_COMMIT_SHA --schema=faoxima_rel_046_installed_v1_workflow > rehearsal.json
```

The V2 report identifies `full`, `installed_only` or `installation_only`. Exit 0 means the plan was printed or all seven checks passed, as indicated by `status`. Exit 1 means incomplete or failed. The two bounded profiles deliberately return `incomplete` when their checks pass and complementary checks are `not_run`. Missing browser dependencies, missing fixture success evidence and cleanup failure remain visible. Exit 2 means rejected input. The bounded profiles allow known test anchors retained by the existing CI job.

## Review and stop conditions

Compare the reported candidate and all stage exits with the chosen commit. Inspect `cleanup` and the financial and pending-operation parity evidence before relying on the report. An interrupted or failed run with incomplete cleanup calls for inspecting or replacing the disposable instance before reuse. Repeated execution creates fresh schemas and requires unused names. The tool owns only databases and accounts it successfully created.

Pass the same JSON as stdin to `scripts/release-readiness.php --operator-checklist --staging-rehearsal-stdin` together with the existing offline inventory and signed artifact arguments. The reader accepts formats V1 through V5 and displays bounded evidence under `supplied_staging_rehearsal` as unverified operator input. The report leaves target compatibility, target restore, rollback decisions and owner approval to independent operational evidence.

An upgrade rehearsal must stop on schema drift, unresolved postconditions, mismatched balances, missing process evidence or uncertain cleanup. For a separate target decision, retain the previous bundle, durable claim and rename journals, and a verified artifact. Rehearse restoring to a separate empty destination and reconcile selected bytes and exact balances. DDL can commit before a later step fails. Keeping the guards until outstanding attempts are reconciled prevents blind provider retries during rollback. [Explicit schema maintenance](coordination/handoffs/REL-044.md) · [Restore acceptance](coordination/handoffs/REL-041.md)

## Populated update and rollback

Prepare the empty `faoxima_rel_047_installed_v1_rollback` anchor on a separate disposable loopback instance. Use the same pristine checkout, explicit candidate and controller credential variables. Allow the controller to grant table privileges including `TRIGGER` within this one anchor prefix. The rehearsal grants that privilege to its generated installer/restore account on the two owned schemas. It uses separate DML accounts for requests and recovery. The rehearsal treats server settings as read-only.

```sh
export FAOXIMA_TEST_DSN='mysql:host=127.0.0.1;dbname=faoxima_rel_047_installed_v1_rollback;charset=utf8mb4'

git rev-parse --is-shallow-repository
php scripts/v1-staging-rehearsal.php --execute --rollback-only \
  --candidate=EXPECTED_COMMIT_SHA \
  --prior-revision=11f3399cb6561b5e3c7787a46c18169b579d884d \
  --schema=faoxima_rel_047_installed_v1_rollback > rollback.json
```

The V5 rollback profile runs the shared 94-table installed workflow. It signs a separate Mini App login and submits an authenticated renewal. The loopback Rebecca fixture applies the write and interrupts verification, leaving the wallet intent and renewal journal pending. The provider trace and account state stay outside the restored database.

Use an ordinary full checkout for prior-code evidence. The only admitted prior is BATCH-042 at the exact SHA above. The tool checks that the commit is a local ancestor of the candidate. It verifies the pinned Git tree and runtime manifest, the archive commit header and compressed bytes, and the content and executable modes of the 1,967 extracted files. It then runs the prior invoice, renewal-key and Rebecca identity readers on the real pending operation inside a read-only transaction. Checkpoint comparisons verify that this compatibility probe leaves the source schema, rows, triggers and provider trace unchanged. The recovery worker checks the same extracted files before loading prior code. `prior_revision_evidence` records the tree, manifest and archive digests, byte and file counts, and archive and compatibility timings. The compressed digest identifies the bytes in that run. Git or gzip versions can affect compression.

The signed SQL artifact captures all 94 tables, their rows, schema and trigger definitions before the simulated failure. The candidate installer runs again against the populated source. A test-only post-update fault changes the synthetic balance and fails the financial gate. Restoration starts in a fresh schema using the exact original trigger definer and database collation. The test checks the detached signature, SQL digest, trigger metadata, one audit event, and exact data parity. It then runs renewal reconciliation and wallet recovery on the restored destination. Reconciliation must read the original provider ID and leave the ledger and provider write counts unchanged.

| Condition | Report |
| --- | --- |
| Verified archive, compatible pending data and successful recovery under prior code | `prior_revision_evidence.state: verified` and `checks.installed_rollback.state: passed` |
| Pin omitted, commit missing locally or checkout shallow | `rollback_prior_revision_not_selected`, `rollback_prior_revision_missing` or `rollback_prior_checkout_shallow`. With valid triggers, the tool still restores data and runs recovery under the candidate, reporting `data_restore: verified` and `code_rollback: unavailable`. |
| Wrong pin, unproven ancestry, bad archive or incompatible data | Wrong pin is rejected before fixture allocation. Ancestry, archive or compatibility failures stop before signed backup or restore. |
| Restricted MySQL with binary logging on and untrusted trigger creators | Error 1419 is detected before code staging, backup or restore. The rollback check is `unavailable` and prior evidence is `not_run`. Use a separate trigger-enabled disposable instance for the positive case. |

The rehearsal does not fetch prior objects or change server settings. Use `php scripts/tests/rel-049-prior-revision-evidence.php` in the same checkout to exercise the Git selection and archive controls without a database.

The `rollback_only` profile returns exit 1 and overall `incomplete` when its checks succeed because the complementary fixtures were skipped. Inspect `installed_rollback`, `prior_revision_evidence` and `cleanup` for the precise result. Keep the previous bundle, signed artifact and durable provider journals for independent target validation. The measured timings cover the disposable rehearsal. Target backup age, recovery time and authorization still require separate evidence.


## Authenticated installed workflow

Use the empty `faoxima_rel_048_installed_auth_workflow` anchor with the disposable loopback account, pristine checkout and explicit candidate. This profile needs the project PHP extensions and uses native HTTP requests.

```sh
export FAOXIMA_TEST_DSN='mysql:host=127.0.0.1;dbname=faoxima_rel_048_installed_auth_workflow;charset=utf8mb4'

php scripts/v1-staging-rehearsal.php --execute --authenticated-only \
  --candidate=EXPECTED_COMMIT_SHA --schema=faoxima_rel_048_installed_auth_workflow > authenticated.json
```

The V4 report records signed `initData` validation, durable hashed bearer lookup, real administrator login and logout, and the financial/provider effect checks. The loopback server routes allowlisted requests to the actual PHP entry points and applies a separate private fixture boundary. The application sees generated credentials and synthetic identities. The fixture uses an empty required-channel list and disables outbound reporting through its disposable data. Keep the fixture on the explicitly isolated instance.

The negative checks cover tampered, expired and foreign-bot signatures, missing, expired and tampered bearer tokens, foreign ownership, bad passwords, anonymous and lower-role sessions, invalid and cross-session CSRF tokens, a foreign origin, and old or logged-out session cookies. Purchase, renewal and receipt replay use the original request references and compare stored financial rows and the provider trace before and after each request. The rehearsal measures business replay effects under the existing auth contract. Telegram delivery, WebView behavior and TLS/session behavior on the target deployment require separate operational evidence.

The authenticated profile deliberately returns overall `incomplete` because the complementary suites are `not_run`. Inspect `checks.installed_workflow`, `authentication` and `cleanup` for the actual result. The full and rollback profiles also use the real entry points for their shared installed workflow. The full and installed profiles still produce V2, authentication produces V4, and rollback produces V5. Previously recorded V3 receipts still load.
