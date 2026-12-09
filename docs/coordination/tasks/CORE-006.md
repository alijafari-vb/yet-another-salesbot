# CORE-006 — Exact integer arithmetic foundation, unconnected to legacy balances

Role A1; priority 2; peer A2; A5 admission. Ready ONLY after SETUP-005 merges. Fresh latest integration/next; branch `agent/a1/CORE-006`. Read FOUNDATION-001 and required artifacts, relevant source and ADRs. Exact scope in merged dispatch.json.

## Exact authorized diff
- A `src/Core/Money/ExactInteger.php`
- A `scripts/tests/core-006-exact-integer.php`
- A `docs/coordination/handoffs/CORE-006.md`

No cosmetic changes; if required diff differs request A5 revised scope.

## Task and acceptance
Implement small immutable/static typed PHP 8.2+ helper in Faoxima namespace with canonical signed decimal string parsing within symmetric signed 64-bit safe range, checked add/subtract/compare and integer conversion only on verified 64-bit runtime. No float, silent casts/overflow, coercion of scientific notation, whitespace, leading zero, negative zero or invalid strings. Choose explicit stable exception behavior; no BCMath new dependency. Contract is generic integer arithmetic, NOT currency/scale/rounding/refund policy; no change to legacy users, DB or API. Test boundaries, overflow/underflow, PHP_INT_MIN rejection as outside symmetric range, 2^53+1 exact, deterministic property cases against safely bounded independent expected values, JSON string round trip, PHP versions. Validate autoload or explicit test loading; if autoload cannot find module without change, report and do not edit shared loader. This is initial reusable foundation, not financial engine completion.

## Delivery
Actual red/green where possible, commands/results incl failures, exact SHA, compatibility, rollback/residual risks. Synthetic isolated data only. Relevant existing tests, syntax, git diff --check and trusted scope check. Open one PR against integration/next, READY_FOR_A5_REVIEW or BLOCKED with evidence/recovery. Continue next independent eligible task immediately after publication; no wait/poll/self-merge.
