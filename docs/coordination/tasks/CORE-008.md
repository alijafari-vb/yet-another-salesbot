# CORE-008 — Reject ambiguous callback payment identities

Role A1; priority 2; A5 admission. Ready ONLY after protected SETUP-006 merge. Fresh latest integration/next; branch agent/a1/CORE-008. Read STABILIZATION-003 and admitted dependencies.

## Exact scope
- M `src/Payments/Settlement/CallbackClaims.php`
- A `scripts/tests/core-008-callback-identity.php`
- A `docs/coordination/handoffs/CORE-008.md`

- M `payment/zarinpal.php`
- M `payment/tronado.php`
- M `src/Payments/Gateways/Tronado/Settlement.php`

## Task and acceptance
Inspect actual PDO and mysqli callers of claimZarinpal, claimOnline, claimTronado, claimResumableOnline and settleDelivery. Carry the exact verified Payment_report row identity from Zarinpal authority lookup and Tronado callback lookup through claim, legacy/v2 settlement and delivery. Reject ambiguous lookup, stale/replaced identity and mismatched gateway/owner/amount before any state mutation or delivery. Audit all direct order-wide updates and fallback rereads within the four authorized source files; bind changes to the verified row, preserve both PDO/mysqli caller contracts and legitimate gateway verification/idempotency. Do not silently broaden to other gateways or change external callback response conventions. If another caller needs modification, post a scope request in Issue #50 before any out-of-scope write. Reject missing/ambiguous identifiers and stale or mismatched verified rows before mutation/delivery/cashback; do not let an ambiguous failed claim take the permissive resume path. Preserve unique legacy paid/resume/cancel behavior, caller transactions, existing gateway verification and dedupe evidence. Red/green real method fixtures on MySQL/MariaDB including case-equivalent duplicates, mixed statuses/owners, insertion race, no delivery/cashback on rejection and valid idempotent retry. If safe behavior requires changes outside these four source files, stop and request revised scope; no gateway network, migration, new uniqueness policy or invented financial rules.

## Delivery
Actual commands/results including failures, red/green where feasible, exact SHA, compatibility/rollback and residual risks in handoff. Synthetic isolated fixtures only. Run relevant regressions, lint/syntax, diff check and trusted base scope guard. Publish one PR with READY_FOR_A5_REVIEW or BLOCKED and recovery; immediately continue the next independent eligible task without waiting for review/merge. No scope expansion, self-merge, polling or production deployment.
