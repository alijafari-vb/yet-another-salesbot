# CORE-002 — Migration readiness and reservation preservation

A1, branch `agent/a1/CORE-002`, based on integration/next at `1561c86f1e0b6b8124dfd2de65dc49d625fcf31f`. The pull request records the full tested head SHA.

## Verified defects and fixes

- On the base, `table.php:1154` attempted to add `invoice.pricing_snapshot` before the invoice table existed. The FX catch swallowed that failure, and the fresh DDL at base `table.php:1322` omitted the column. The installer returned success on its first pass with the column missing. The fresh definition now includes nullable `TEXT`. The post-invoice step adds and re-reads the column on upgrades and propagates an incompatible definition or a failed upgrade.
- The base had unconditional reservation updates in `table.php:3915` and `src/Orders/Checkout/Schema.php:77`. The installer and the lazy runtime path both released active and expired synthetic reservations and cleared their expiry. Both updates are gone. The installer and runtime now share the checkout readiness path, with lifecycle operations retaining responsibility for reservation state changes.
- On the base, a process-wide readiness flag hid a failed upgrade on another PDO, and an open transaction made an existing incomplete table look ready. The current path validates the selected database on every call. With an open transaction it reads schema metadata only. Outside a transaction it can create the table, add the three historical additive columns, or add a missing reservation index. It checks all required checkout column names, the reservation column definitions, InnoDB and the full ordered, visible reservation index. An incompatible existing definition requires explicit repair.
- `installer/includes/migration_runner.php:52–65` already maps an uncaught migration failure to exit 1 and `RX_INSTALL_RESULT` with `ok: false`. Two forced failures exercise this protocol through the real runner.

## Reproduction and results

Run from an unconfigured checkout using an empty disposable database named `faoxima_core_002_*` on the default MySQL port. The fixture uses disposable accounts and a second database. Use an isolated test server with fixture-only privileges for these operations.

```sh
FAOXIMA_TEST_DSN='mysql:host=127.0.0.1;dbname=faoxima_core_002_migration_readiness;charset=utf8mb4' \
FAOXIMA_TEST_DB_USER=root FAOXIMA_TEST_DB_PASSWORD='<fixture-only password>' \
php scripts/tests/core-002-migration-readiness.php
```

The test invokes the real runner, compares full checkout rows (including wallet and expiry values), preserves an existing invoice and a saved snapshot, and uses an InnoDB marker to prove the caller transaction can still roll back. A SELECT-only account induces a genuine DDL permission error. The fixture also tests an empty second schema on the same connection, a wrong-order index, a missing index in a transaction, and a signed expiry column. External HTTP was blocked and the databases ran on an isolated container network.

- The final fixture failed 16 of 25 assertions on the base in both MySQL 8.0.46 and MariaDB 11.4.14 with PHP 8.3.37. The same fixture passed all 25 assertions on the fix. The base failures included both reservation resets, stale readiness, the missing index and false installer success.
- The PHP 8.3.37 regression loop under `scripts/tests/*.php` passed all 25 invocations per engine, including the focused fixture, the five market-rate modes, subscription audit fixes, subscription parity, refunds, operation recovery and release hardening. The focused fixture also passed all 25 assertions on MariaDB 11.4.14 with PHP 8.2.36 and 8.4.28.
- `php -l` passed on 1,102 project PHP files outside `vendor/` with PHP 8.3.37 and on the three task PHP files with PHP 8.2.36 and 8.4.28. `bash -n` passed for `install.sh` and `docker/entrypoint.sh`. Local verification covered `git diff --check` and the target's `tools/coordination/verify_scope.py` against the exact BASE, HEAD and branch. Browser regressions are covered by the hosted workflow.
- A local warm-path sample of 300 checks on one PDO per engine measured median/p95 of 0.493/0.857 ms on MariaDB 11.4.14 and 1.598/3.028 ms on MySQL 8.0.46. The old process-wide cache was below the sample's 0.001 ms reporting precision after warm-up. These timings measure schema checks on the fixture network. An initial information-schema join took a 24.434 ms median on MariaDB, so the final query reads metadata for the selected table directly.

## Compatibility and operational recovery

- No checkout data rewrite or new expiry, capture, settlement or refund semantics. Supported PHP jobs can discover the test through the current CI fixture loop. The ready path adds two metadata reads per check. Install or upgrade credentials need the existing DDL privileges. Readiness on a complete schema requires metadata visibility.
- Successful MySQL and MariaDB DDL may persist even when a later migration step fails. Inspect the failed postcondition, correct permissions or the incompatible definition, and rerun. Use a single installer during maintenance to avoid competing DDL. Keep the compatible additive column and index during application rollback. Rolling back to a revision with the reservation reset reintroduces the data-loss path when schema initialization runs. Recover holds released by earlier revisions only by reconciling against trusted checkout and financial history. The migration cannot reconstruct prior expiry or payment state.
- A2 can rely on the current runner error protocol. Wider installer atomicity, the separate wallet schema cache and checkout callers such as `Checkout::tx()` that discard its readiness boolean need separately authorized review. No production, lock-contention or release-window testing was performed.

## Exact scope

- M `table.php`
- M `src/Orders/Checkout/Schema.php`
- A `scripts/tests/core-002-migration-readiness.php`
- A `docs/coordination/handoffs/CORE-002.md`
