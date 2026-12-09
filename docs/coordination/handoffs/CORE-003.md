# CORE-003 — Checkout schema readiness at transaction entry

Base `afcb96b77be8b3b7402a6615472606ff203a74b5` on integration/next. The PR records the exact base and tested head. Authorized changes are M `src/Orders/Checkout/Checkout.php`, A `scripts/tests/core-003-checkout-readiness.php`, and A this handoff.

On the base, `Checkout::tx()` called the callback immediately in a caller-owned transaction and ignored a failed readiness check when opening its own transaction. The gate now runs before either entry path and throws the existing `RuntimeException('checkout_schema_unavailable')` convention. The existing `pdo_unavailable` error, callback return/exception propagation and transaction ownership are preserved. CORE-002's readiness routine only reads metadata when the PDO already has an active transaction. With no active transaction, its existing additive repairs still run before beginning the callback's transaction.

The six checkout callers and three settlement callers already catch `Throwable` around transaction entry and retain their existing error paths. The fixture exercises the live `Checkout::select()` route, verifies persisted checkout amounts on rejection, and proves transaction ownership using an InnoDB balance marker. It covers invalid PDO, missing table or column, wrong index, schema repair outside the transaction, callback return, and original exception identity with caller-owned and helper-owned transactions.

```sh
FAOXIMA_TEST_DSN='mysql:host=127.0.0.1;dbname=faoxima_core_003_checkout_readiness;charset=utf8mb4' \
FAOXIMA_TEST_DB_USER=root FAOXIMA_TEST_DB_PASSWORD='<fixture-only password>' \
php scripts/tests/core-003-checkout-readiness.php
```

PHP 8.3.37 with MySQL 8.0.46 and MariaDB 11.4.14. The same fixture failed 9 of 19 assertions on each base database (exit 255) and passed all 19 on the fix. `subscription-audit-fixes`, `subscription-parity`, `subscription-refunds` and `operation-recovery` each passed on both engines. Both touched PHP files passed `php -l`. `git diff --check` and the trusted target scope guard passed. An initial container launch failed for lack of disk space. These results came from successful retries in the reused local fixture runner. The rest of the matrix is covered by hosted CI.

No schema migration or reconciliation step is introduced. If readiness fails, inspect the CORE-002 postconditions, repair outside the financial transaction, then retry. Rolling back the application change would reopen the callback bypass. No product or external provider calls were made against live data. The readiness check adds metadata reads to caller-owned transactions and cannot eliminate a concurrent schema change between preflight and callback entry. Run migrations while financial traffic is quiescent.
