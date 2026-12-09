# CORE-004 — Fail closed on ambiguous payment identifiers in fulfillment Store

Role A1; priority 2; peer A2; A5 admission. Ready ONLY after SETUP-004 merges. Fresh latest integration/next; branch `agent/a1/CORE-004`. Read STABILIZATION-002, prior handoff and relevant source. No unrelated edits.

## Exact authorized diff
- M `src/Payments/Fulfillment/Store.php`
- A `scripts/tests/core-004-payment-identity.php`
- A `docs/coordination/handoffs/CORE-004.md`

Guard requires equality; do not fabricate edits. If changes differ, request exact revised scope. No other tracked changes.

## Task and acceptance
Evidence: Store::lockPayment selects first id_order row under lock while setPaymentStatus and markPaidDone update all matching rows; Payment_report historically has nonunique identifiers and mixed legacy statuses. Trace actual callers in Claims, Settlement and recovery first. Implement narrowly scoped fail-closed protection for ambiguous or absent payment identity: do not pick arbitrary row, do not update multiple rows, do not silently return success for duplicate. Preserve exact existing success/no-op semantics for a unique legitimate row. Use row-locking and row identity to avoid check-then-write races; require existing transaction where essential and prove compatibility; do not make unsupported claim that duplicate inserts are impossible without DB constraint. If callers outside Store must be changed to keep semantics safe, stop and request revised scope rather than guessing. No unique-index migration, deletion, guessed reconciliation, new money unit, balance changes or gateway behavior. Actual tests with duplicate rows including different customers/status, case/collation ambiguities if relevant, one row valid status transitions, rollback, concurrent attempt under supported isolation, no unintended updates; run Claims and settlement fixtures on MySQL/MariaDB. Record remaining other writers and duplicate creation paths, separate remediation.

## Delivery
Actual before/after reproduction where feasible; commands and results including failures/skips, exact SHA and diff, evidence, compatibility, rollback and residual risks in handoff. For read-only inventory, record actual scratch tests and complete proposed path inventory. Use synthetic isolated fixtures; no production. Run relevant current tests, syntax, git diff --check and trusted scope check. Open one PR against integration/next, post READY_FOR_A5_REVIEW or BLOCKED with specific recovery. After publishing, check approved queue once and continue next independent ready task if eligible. Never wait for peer, poll, self-merge or change policy.
