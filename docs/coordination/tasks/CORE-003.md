# CORE-003 — Enforce checkout schema readiness at transaction entry

Role A1; priority 1; peer A2; A5 admission. Ready ONLY after SETUP-004 merges. Fresh latest integration/next; branch `agent/a1/CORE-003`. Read STABILIZATION-002, prior handoff and relevant source. No unrelated edits.

## Exact authorized diff
- M `src/Orders/Checkout/Checkout.php`
- A `scripts/tests/core-003-checkout-readiness.php`
- A `docs/coordination/handoffs/CORE-003.md`

Guard requires equality; do not fabricate edits. If changes differ, request exact revised scope. No other tracked changes.

## Task and acceptance
Evidence: merged CORE-002 fixes Schema::ensureSchema, but Checkout::tx at lines 38–64 ignores its false result and immediately invokes fn for a caller-owned transaction without checking schema. Inspect all callers and reproduce with the real class. Require successful readiness BEFORE entering any checkout transaction callback; when caller already owns a transaction, use metadata-only readiness (as CORE-002 implements), never commit/rollback caller transaction, preserve callback return/exceptions for valid schema and own transaction rollback. On non-ready schema do not call the callback or write financial state; use stable exception semantics compatible with existing catches. Do not alter refund/capture/reservation rules or optimize schema caching in this task. Tests: complete vs missing/wrong schema, active caller transaction marker preserved and rollback under caller control, invalid PDO, own transaction success/failure, both engines, no DDL within transaction, actual checkout callers/legacy regressions. If a necessary caller lies outside scope report exact blocker.

## Delivery
Actual before/after reproduction where feasible; commands and results including failures/skips, exact SHA and diff, evidence, compatibility, rollback and residual risks in handoff. For read-only inventory, record actual scratch tests and complete proposed path inventory. Use synthetic isolated fixtures; no production. Run relevant current tests, syntax, git diff --check and trusted scope check. Open one PR against integration/next, post READY_FOR_A5_REVIEW or BLOCKED with specific recovery. After publishing, check approved queue once and continue next independent ready task if eligible. Never wait for peer, poll, self-merge or change policy.
