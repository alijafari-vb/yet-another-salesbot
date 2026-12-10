# CORE-031 — C02/C03 shared recorded order evidence and operator follow-up context

Role A1; ready only after protected SETUP-026 merge. Branch agent/a1/CORE-031. Read AGENTS.md, ARCHITECTURE-001/002/003/004/005/006 and Issue #50.

## Exact scope
- A `src/Orders/Presentation/OrderEvidence.php`
- M `panel/invoice.php`
- M `panel/service.php`
- M `src/Admin/Telegram/Handlers/AdminOrderDirectory.php`
- A `scripts/tests/core-031-order-evidence.php`
- A `docs/coordination/handoffs/CORE-031.md`

## Outcome and acceptance
Deliver a shared read-only recorded order evidence projection used in actual web purchase/operation rows and Telegram admin detail. Distinguish source-specific purchase, operation and receipt records, recorded payment, explicit operation completion, subscription lifecycle, unresolved/unknown or review states; explain what evidence is missing rather than presenting a recorded state as verified settlement, fulfillment or safe retry. Use only already authorized selected rows and existing labels/fields; no new query, correlation by guessed identifiers, new links to private data, expanded role access, new financial action or replay. Keep current table row identity, filter/pagination, amounts, existing actions/CSRF and callback semantics. Preserve existing labels and provide concise useful operator context for nonterminal states, with neutral unknown fallback. Verify native fixture parity of original SQL and controls, real browser mobile/desktop and Telegram capture, state/kind/source cases, malformed/unknown and roles, no provider effects. In handoff propose concrete future commercial-policy decision options based on CORE-029 differences and source evidence, without implementing them.

## Delivery
One evolving PR for the substantial package; own routine implementation and revisions within exact scope. Preserve PHP 8.2/8.4 and both DB families. Use deterministic positive/negative, boundary, exact baseline parity and measured cost; real synthetic browser evidence for UI and permitted pinned references. Focused fixtures must fit existing CI disposable database contract, no skips or weakened tests. No workflow edits, production data, provider calls, live schema changes, deployment, force or self-merge. Existing CORE-008/REL-008 blocked; do not retry or circumvent. No unauthorized copying. Record actual evidence, limitations and rollback; do not claim full roadmap capability. Isolate remaining normative decisions rather than blocking independent work.
