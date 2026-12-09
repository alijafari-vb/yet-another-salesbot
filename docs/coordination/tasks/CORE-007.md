# CORE-007 — Bind fulfillment claim writes to the locked payment row

Role A1; priority 1; A5 admission. Ready ONLY after protected SETUP-006 merge. Fresh latest integration/next; branch agent/a1/CORE-007. Read STABILIZATION-003 and admitted dependencies.

## Exact scope
- M `src/Payments/Fulfillment/Claims.php`
- A `scripts/tests/core-007-claim-row-identity.php`
- A `docs/coordination/handoffs/CORE-007.md`

## Task and acceptance
Replace claim's order-wide Payment_report UPDATE with a locked-row identity write, preserving at_updated, note, state, eligibility, no-op/affected-row contract, transaction ownership and journal rollback. Recheck identity immediately before mutation where appropriate. Detect stale/mismatched identity without selecting a duplicate. Demonstrate red/green against real Claims::claim on synthetic MySQL and MariaDB, including READ COMMITTED second-connection insertion, duplicate collation, legitimate unique claim, no delivery/credit on rejected claim and rollback. Do not edit Store, schema, callbacks or other writers; report residual race outside this scope.

## Delivery
Actual commands/results including failures, red/green where feasible, exact SHA, compatibility/rollback and residual risks in handoff. Synthetic isolated fixtures only. Run relevant regressions, lint/syntax, diff check and trusted base scope guard. Publish one PR with READY_FOR_A5_REVIEW or BLOCKED and recovery; immediately continue the next independent eligible task without waiting for review/merge. No scope expansion, self-merge, polling or production deployment.
