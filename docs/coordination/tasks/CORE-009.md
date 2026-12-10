# CORE-009 — Catalog and quote read-model proposal

Role A1; priority 1; ready only after protected SETUP-008 merge. Fresh latest integration/next; branch agent/a1/CORE-009. Read merged AGENTS.md, STABILIZATION-004 and Issue #50.

## Exact scope
- A `docs/coordination/decisions/CORE-009.md`

## Task and acceptance
Draft a read-only proposal for a channel-neutral catalog and quote display model. Compare current Telegram and Mini App plan labels, durations, capacity, currency display, pricing snapshot and unavailable-product behavior using source references and synthetic examples. Specify stable field shapes, versioning, options for exact decimal strings, compatibility adapter and contract-test plan. Explicitly list owner decisions for units, rounding and pricing; do not select them, modify financial writers or implement payment/callback work. No live data or external requests. Deliver one proposal, not accepted architecture or source code.

## Delivery
Record exact SHA, source evidence, actual test commands/results where applicable, limitations and follow-up. Run trusted base scope guard and diff check; no cosmetic edits to meet guard. Publish one PR with READY_FOR_A5_REVIEW or BLOCKED and report unresolved items directly in Issue #50. No scope expansion, polling, self-merge or production deployment.
