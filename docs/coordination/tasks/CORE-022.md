# CORE-022 — Inventory shelf discovery and recorded availability (C02)

Role A1; ready only after protected SETUP-018 merge. Branch agent/a1/CORE-022. Read merged AGENTS.md, STABILIZATION-014 and Issue #50.

## Exact scope
- A `src/Admin/Web/Pages/StockShelfView.php`
- M `panel/stock.php`
- A `scripts/tests/core-022-stock-shelf-view.php`
- A `scripts/tests/core-022-stock-shelf-view.cjs`
- A `docs/coordination/handoffs/CORE-022.md`

## Outcome and acceptance
Improve the existing shelf directory using its already loaded shelves and recorded inventory counts: searchable shelf/product/source display names, local active/inactive and recorded-stock filters, stable ordering by recorded available count, and clear separate empty/missing evidence states. Distinguish recorded active inventory from verified sellability; preserve all inventory count semantics, shelf identities, management links, exact existing form contracts, role restrictions, configuration details and existing queries. No new inventory allocations, writes, probes, data fields or stock/price policy. No configuration credentials in new UI, fixtures, logs or screenshots. Test on real page with synthetic data, unchanged SQL/forms/links, local filtering with zero requests, no-JS behavior, keyboard, mobile/desktop RTL/LTR light/dark. Partial operator increment.

## Delivery
Own routine implementation decisions within merged exact scope; one evolving branch/PR for the entire package, no intermediate PR or redundant checkpoint. Apply correctness, maintainability, measured performance, reliability, security/privacy, backward compatibility, accessible polished UI/UX. Benchmark relevant authorized pinned references from CORE-014/REL-014 handoffs; verify provenance/license, never copy unauthorized code/assets. Include actual end-to-end browser evidence and representative screenshots via existing permitted artifacts or reproducible fixtures, without new external uploads or separate PRs. Record actual tests, before/after evidence and limitations in same handoff. Preserve mandatory CI, no force/self-merge, no live data or deployment. CORE-008/REL-008 remain blocked; no retries or circumvention. Extra peer review only for material risk. If authorized path genuinely unnecessary, report scope adjustment rather than cosmetic edits.
