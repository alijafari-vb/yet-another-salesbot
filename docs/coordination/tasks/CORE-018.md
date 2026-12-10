# CORE-018 — Admin catalog coverage and audience review (C01)

Role A1; one substantial package; ready only after protected SETUP-016 merge. Branch agent/a1/CORE-018. Read merged AGENTS.md, STABILIZATION-012 and Issue #50.

## Exact scope
- A `src/Orders/Catalog/CatalogCoverage.php`
- M `panel/product.php`
- M `panel/css/product-pricing.css`
- M `scripts/tests/product-audiences.php`
- A `scripts/tests/core-018-catalog-coverage.php`
- A `docs/coordination/handoffs/CORE-018.md`

## Outcome and acceptance
Deliver a new read-only catalog coverage panel in the existing authorized product list. Summarize the already-loaded page's offered customer/reseller tiers, price override versus inherited display and available category/location references, with explicit current-page counts separate from the existing filtered list total. Flag missing/unknown display metadata only where supported by raw data; do not treat an omitted override, zero or unknown as a new price/availability decision. Reuse PlanPrices and existing catalog presentation logic; no new query, endpoint, data permission, price/FX/discount/checkout rule, stock/visibility change or mutation behavior. Preserve all existing edit/create/delete/bulk actions and role filters. Link only existing authorized catalog filters; test existing raw rows, roles, malformed legacy metadata, page/search boundaries and no added DB queries. Actual rendered browser evidence and accessible RTL/LTR mobile/desktop light/dark. This is a practical read-side catalog tool, not full C01.

## Delivery
Own ordinary implementation decisions inside the merged exact scope; one evolving branch/PR for the entire package, no intermediate PR or redundant checkpoint. Apply correctness, maintainability, measured performance, reliability, security/privacy, backward compatibility, accessible polished UI/UX. Benchmark relevant authorized pinned references from CORE-014/REL-014 handoffs; verify provenance/license, never copy unauthorized code/assets. Include actual end-to-end browser evidence and representative screenshots via existing permitted artifacts or reproducible fixtures, without new external uploads or separate PRs. Record actual tests, before/after evidence and limitations in same handoff. Preserve mandatory CI, no force/self-merge, no live data or deployment. CORE-008/REL-008 remain blocked; no retries or circumvention. Extra peer review only for material risk. If authorized path genuinely unnecessary, report scope adjustment rather than cosmetic edits.
