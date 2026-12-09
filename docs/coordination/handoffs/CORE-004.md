# CORE-004 — Ambiguous payment identifiers in fulfillment

Base `afcb96b77be8b3b7402a6615472606ff203a74b5` on integration/next. The PR records the tested head. Authorized changes are M `src/Payments/Fulfillment/Store.php`, A `scripts/tests/core-004-payment-identity.php`, and A this handoff.

On the base, `Store::lockPayment()` locked the first match and the two Store mutations used `WHERE id_order = ?` for all matching reports. `table.php:1444` defines a case-insensitive report identifier and `table.php:3860` adds a nonunique prefix index. Store now looks for up to two matches under the column's existing collation in the caller's transaction. Empty or absent lookup returns null. Duplicate matches throw `payment_identity_ambiguous`, and mutations throw `payment_identity_missing` for an absent match. Each Store mutation rechecks under lock and targets only the report primary key. Status filters, the optional note, the paid/done transition and unique-row no-op counts are preserved.

Claims, fulfillment Settlement and Recovery operate inside `Store::tx()` and already handle thrown failures. This matters for `Settlement::transition()`, which updates its journal before calling Store and does not check the mutation count. The exception now rolls back the journal on an absent or ambiguous report. Checkout settlement, wallet credit, confirmation and crypto callers of `lockPayment()` already use an active transaction. The new fixture runs the real Claims, Settlement and Recovery on synthetic data and checks both reports and the journal.

```sh
FAOXIMA_TEST_DSN='mysql:host=127.0.0.1;dbname=faoxima_core_004_payment_identity;charset=utf8mb4' \
FAOXIMA_TEST_DB_USER=root FAOXIMA_TEST_DB_PASSWORD='<fixture-only password>' \
php scripts/tests/core-004-payment-identity.php
```

- PHP 8.3.37 with MySQL 8.0.46 and MariaDB 11.4.14. The same fixture failed 20 of 26 assertions on each base database (exit 255) and passed all 26 on each fixed database. It covers different owners and statuses under one identifier, case-equivalent identifiers, unique legacy matches, callback-owned transactions, rollback, and real fulfillment outcomes.
- The second connection timed out trying to insert a matching row during the indexed `REPEATABLE READ` lock. Inserting after release succeeded. Under `READ COMMITTED`, a matching insert committed after the initial lock, and the next Store mutation detected it and rejected the write.
- `crypto-hash`, `release-hardening`, `operation-recovery`, `subscription-audit-fixes`, `subscription-parity`, `subscription-refunds` and `ton-payment-verification` each passed on both engines. PHP lint, `git diff --check` and the trusted target scope guard passed. The wider PHP/browser matrix is covered by hosted CI.

## Remaining writers and recovery

- The tested reference configuration uses InnoDB and the engines' default `REPEATABLE READ`. Some callers still issue their own order-wide SQL after the Store lock, including Claims, checkout settlement, payment confirmation and crypto cron. A custom `READ COMMITTED` deployment can admit a new match between that lock and an external order-wide statement. Covering those writers at that isolation requires a separate authorized scope for their SQL. Other legacy writers, such as `CallbackClaims::claimOnline()`, `claimZarinpal()` and `PaymentExpirer`, can bypass this Store guard altogether.
- Payment creation still inserts into a nonunique column. The Mini App's `PaymentInitHandler::insertPaymentReport()` and the Telegram Card and Zarinpal handlers are examples. No database uniqueness, matching prevention after a lock is released, or automatic choice of a valid duplicate is provided. A future remediation needs canonical identity, an audit of direct writers and stored journal/report bindings, and reconciliation before enforcement.
- Duplicate reports need evidence-based reconciliation before retry. This patch makes no data or schema migration. Application rollback reopens the prior first-row selection and order-wide mutation behavior. No production or real gateway access was used.
