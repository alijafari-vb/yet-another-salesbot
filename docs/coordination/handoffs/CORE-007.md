# CORE-007 — Bind claim writes to the locked payment

Base `63e81f6ef871ff944cfc212b055922569f74eefd`. Scope is M `src/Payments/Fulfillment/Claims.php`, A `scripts/tests/core-007-claim-row-identity.php` and A this handoff. The PR records the tested head.

On the base, `Claims::claim()` locked a report through Store, wrote the fulfillment journal, then changed every status-matching report under the order identifier. The case-insensitive nonunique order index admits concurrent matches at READ COMMITTED. The claim now refuses a journal already bound to another report, rechecks the locked primary key after writing the journal, and updates only that primary key. The update also rejects a matching duplicate visible to the statement. Status, timestamp, optional note, eligibility and zero-affected-row behavior are preserved. Failure rolls back the journal and yields the existing `error/db_error` result without a claim token. Legacy journal rows without a report binding can still be claimed when otherwise eligible.

```sh
FAOXIMA_TEST_DSN='mysql:host=127.0.0.1;dbname=faoxima_core_007_claim_row_identity;charset=utf8mb4' \
FAOXIMA_TEST_DB_USER=root FAOXIMA_TEST_DB_PASSWORD='<fixture-only password>' \
php scripts/tests/core-007-claim-row-identity.php
```

With PHP 8.4.28 and both MySQL 8.0.46 and MariaDB 11.4.14, 4 of 12 assertions failed on the base and all 12 passed after the change. The fixture runs the real claim with a second committing connection at READ COMMITTED. It inserts a collating duplicate after journal insertion and just before report mutation. It also checks stale replacement, mismatched journal binding, eligible and ineligible claims, rollback on zero affected rows, and no delivery or ledger credit on rejected identity.

`core-004-payment-identity`, `crypto-hash`, `release-hardening` and `operation-recovery` passed on both engines. The initial local crypto worker invocation lacked the parent's PDO configuration and failed its start barrier. The rerun passed with shared CLI configuration. PHP lint, diff check and the trusted target scope verifier passed.

The change makes no data migration. A later duplicate insert can still succeed without a uniqueness constraint, and direct order-wide writers in callback, confirmation, checkout settlement, and crypto paths remain independently scoped. Reconcile conflicting reports and historical journal bindings before resuming the claim. Application rollback reopens the order-wide update. All testing used disposable local databases.
