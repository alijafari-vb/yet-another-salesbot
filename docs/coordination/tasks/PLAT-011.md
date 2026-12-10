# PLAT-011 — Public storefront binding and lifecycle contract proposal

Role A3; priority 1; ready only after protected SETUP-009 merge. Fresh latest integration/next; branch agent/a3/PLAT-011. Read merged AGENTS.md, STABILIZATION-005 and Issue #50.

## Exact scope
- A `docs/coordination/decisions/PLAT-011.md`

## Task and acceptance
Document a proposal for a store's public reference and lifecycle, explicit default/unknown/inactive states, compatibility with existing storefront branding metadata, and ownership of configuration/cache revision. Compare current source behavior and alternatives; provide synthetic examples, migration sequencing, rollback and acceptance criteria. Separate public metadata from session-dependent behavior. No runtime implementation, authentication changes, domain provisioning, data migration, or new architecture approval. Record unresolved owner choices; do not make them on the owner's behalf.

## Delivery
Record exact SHA, actual commands/results, source evidence, limitations and follow-up. Run trusted base scope guard and diff check; no cosmetic edits to meet guard. Publish one PR with READY_FOR_A5_REVIEW or BLOCKED and report unresolved items directly in Issue #50. No scope expansion, polling, self-merge or production deployment.
