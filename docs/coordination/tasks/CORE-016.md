# CORE-016 — Actionable purchase and operation overview in existing admin views (C02)

Role A1; one substantial package; ready only after protected SETUP-014 merge. Branch agent/a1/CORE-016. Read merged AGENTS.md, STABILIZATION-010 and Issue #50.

## Exact scope
- A `src/Orders/Presentation/OrderOverview.php`
- M `src/Admin/Web/Pages/InvoiceRequest.php`
- M `src/Admin/Web/Pages/ServiceRequest.php`
- M `panel/invoice.php`
- M `panel/service.php`
- M `scripts/tests/core-015-order-presentation.php`
- A `scripts/tests/core-016-order-overview.php`
- A `docs/coordination/handoffs/CORE-016.md`

## Outcome and acceptance
Deliver new actionable read-only operator overview on the existing purchase and subscription-operation pages: clearly distinguish recorded payment, delivery/completion, pending/manual review, and unknown states using existing source-specific display semantics. Provide counts and links to existing applicable filters, derived from already authorized query scope, with explicit current-page versus entire filtered-result meaning. Prefer reuse of already loaded rows and exact existing counts; if new aggregate queries are needed, use precisely the existing authorized predicates and bound inputs, no wider scope, no new endpoint, no schema, no receipt/payment/wallet/fulfillment/refund/mutation/auth changes, no new business status or price policy. Maintain existing filter navigation, dates, search privacy, permission checks, deletion eligibility and detail actions. Include genuinely useful workload indicators, responsive clear UI and deterministic synthetic page/DB/browser tests against both current roles and legacy result semantics. Measure queries and performance; avoid inflated totals or counting paid as delivered. No claim of full unified C02 write model.

## Delivery
Own ordinary implementation decisions inside the merged exact scope; one evolving branch/PR for the entire package, no intermediate PR or redundant checkpoint. Apply correctness, maintainability, measured performance, reliability, security/privacy, backward compatibility, accessible polished UI/UX. Benchmark relevant authorized pinned references from CORE-014/REL-014 handoffs; verify provenance/license, never copy unauthorized code/assets. Include actual end-to-end browser evidence and representative screenshots via existing permitted artifacts or reproducible fixtures, without new external uploads or separate PRs. Record actual tests, before/after evidence and limitations in same handoff. Preserve mandatory CI, no force/self-merge, no live data or deployment. CORE-008/REL-008 remain blocked; no retries or circumvention. Extra peer review only for material risk. If authorized path genuinely unnecessary, report scope adjustment rather than cosmetic edits.
