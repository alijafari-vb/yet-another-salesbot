# PLAT-009 — Storefront metadata and branding contract proposal

Role A3; priority 1; ready only after protected SETUP-008 merge. Fresh latest integration/next; branch agent/a3/PLAT-009. Read merged AGENTS.md, STABILIZATION-004 and Issue #50.

## Exact scope
- A `docs/coordination/decisions/PLAT-009.md`

## Task and acceptance
Draft a read-only proposal for public storefront metadata and branding display (store name, locale/direction, theme token mapping, contact/support display, logo asset reference, versioning, default values). Compare existing bot and Mini App branding configuration from source. Use synthetic tenant/store identifiers and mock payloads only. Explain dependency on a future approved resolver without implementing or changing authorization, account linking, tenant routing, domain verification or storage/migration. List owner choices and acceptance criteria; no new dependencies or source edits. This is a proposal, not accepted architecture.

## Delivery
Record exact SHA, source evidence, actual test commands/results where applicable, limitations and follow-up. Run trusted base scope guard and diff check; no cosmetic edits to meet guard. Publish one PR with READY_FOR_A5_REVIEW or BLOCKED and report unresolved items directly in Issue #50. No scope expansion, polling, self-merge or production deployment.
