# CORE-008 — Reject ambiguous callback payment identities

Role A1; priority 2; A5 admission. Ready ONLY after protected SETUP-006 merge. Fresh latest integration/next; branch agent/a1/CORE-008. Read STABILIZATION-003 and admitted dependencies.

## Exact scope
- M `src/Payments/Settlement/CallbackClaims.php`
- A `scripts/tests/core-008-callback-identity.php`
- A `docs/coordination/handoffs/CORE-008.md`

## Task and acceptance
Inspect actual PDO and mysqli callers of claimZarinpal, claimOnline, claimTronado, claimResumableOnline and settleDelivery. Narrow this file's direct payment mutations and resume/delivery decisions to one verified report identity. Reject missing/ambiguous identifiers and stale or mismatched verified rows before mutation/delivery/cashback; do not let an ambiguous failed claim take the permissive resume path. Preserve unique legacy paid/resume/cancel behavior, caller transactions, existing gateway verification and dedupe evidence. Red/green real method fixtures on MySQL/MariaDB including case-equivalent duplicates, mixed statuses/owners, insertion race, no delivery/cashback on rejection and valid idempotent retry. If safe behavior requires changes outside this file, stop and request revised scope; no gateway network, migration, new uniqueness policy or invented financial rules.

## Delivery
Actual commands/results including failures, red/green where feasible, exact SHA, compatibility/rollback and residual risks in handoff. Synthetic isolated fixtures only. Run relevant regressions, lint/syntax, diff check and trusted base scope guard. Publish one PR with READY_FOR_A5_REVIEW or BLOCKED and recovery; immediately continue the next independent eligible task without waiting for review/merge. No scope expansion, self-merge, polling or production deployment.
