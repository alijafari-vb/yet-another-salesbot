# CORE-028 — CORE-010 canonical quote storage and exact scoped readback

Role A1; ready only after protected SETUP-024 merge. Branch agent/a1/CORE-028. Read AGENTS.md, ARCHITECTURE-001/002/003/004 and Issue #50.

## Exact scope
- A `src/Orders/Quotes/QuoteSnapshotRepository.php`
- A `scripts/tests/fixtures/core-028-quote-schema.sql`
- A `scripts/tests/core-028-quote-repository.php`
- A `docs/coordination/handoffs/CORE-028.md`

## Outcome and acceptance
Build a bounded immutable quote persistence/readback primitive over the admitted QuoteSnapshot/Money/ScopeRef contracts, exercised only with explicitly synthetic canonical inputs and a disposable fixture schema. Caller owns transaction and server-derived scope/authorization; preserve exact canonical amount strings and all quote fields, independent store scope, immutable identity, exact duplicate versus conflicting bytes, and reject malformed stored data. Document fixture-only key representation and bounds; no final physical ID or schema policy. Test actual native MySQL/MariaDB commit/rollback, concurrent same-identity attempts, conflict, exact large values, incorrect scope, malformed/unknown data, no float conversion, and end-to-end QuoteReadView projection. No legacy amount promotion, new price calculations, quote expiry policy, route, integration into live checkout, production DDL or provider writes. Record measured overhead and next verified source/authority boundary.

## Delivery
One evolving PR for the substantial package; own routine implementation and revisions within exact scope. Preserve PHP 8.2/8.4 and both DB families. Use deterministic positive/negative, boundary, exact baseline parity and measured cost; real synthetic browser evidence for UI and permitted pinned references. Focused fixtures must fit existing CI disposable database contract, no skips or weakened tests. No workflow edits, production data, provider calls, live schema changes, deployment, force or self-merge. Existing CORE-008/REL-008 blocked; do not retry or circumvent. No unauthorized copying. Record actual evidence, limitations and rollback; do not claim full roadmap capability. Isolate remaining normative decisions rather than blocking independent work.
