# PLAT-006 — Typed tenant and store scope reference foundation

Role A3; priority 2; peer A4; A5 admission. Ready ONLY after SETUP-005 merges. Fresh latest integration/next; branch `agent/a3/PLAT-006`. Read FOUNDATION-001 and required artifacts, relevant source and ADRs. Exact scope in merged dispatch.json.

## Exact authorized diff
- A `src/Core/Scope/ScopeRef.php`
- A `scripts/tests/plat-006-scope-ref.php`
- A `docs/coordination/handoffs/PLAT-006.md`

No cosmetic changes; if required diff differs request A5 revised scope.

## Task and acceptance
Implement a small immutable explicit ScopeRef value object in Faoxima namespace, distinct named tenant-wide and store-scoped constructors, exact opaque nonempty identifiers with no implicit default/casts or accidental cross-kind equality, clear serialization of kind, tenant and optional store, equality and assertion of exact scope. Treat IDs as opaque canonical strings; physical UUID/BIGINT and public identity formats remain undecided. No ambient/global scope, grants, authorization, resolver, schema or actual tenant assignment. ScopeRef does NOT itself authorize access. Test wrong tenant/store, missing and malformed inputs, kind equality, immutable construction and roundtrip, PHP 8.2+. No shared autoloader changes. This is first small reusable contract from PLAT-001, not multi-tenant isolation or feature A06 completed.

## Delivery
Actual red/green where possible, commands/results incl failures, exact SHA, compatibility, rollback/residual risks. Synthetic isolated data only. Relevant existing tests, syntax, git diff --check and trusted scope check. Open one PR against integration/next, READY_FOR_A5_REVIEW or BLOCKED with evidence/recovery. Continue next independent eligible task immediately after publication; no wait/poll/self-merge.
