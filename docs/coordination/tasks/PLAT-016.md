# PLAT-016 — Executable store-scoped public presentation contract and integrated storefront preview (A05/A06/B01)

Role A3; one substantial package; ready only after protected SETUP-014 merge. Branch agent/a3/PLAT-016. Read merged AGENTS.md, STABILIZATION-010 and Issue #50.

## Exact scope
- A `src/Core/Storefront/StorePublicSnapshot.php`
- A `src/Core/Storefront/StorefrontCatalogSnapshot.php`
- A `src/Core/Storefront/StorefrontPreviewModel.php`
- A `scripts/tests/plat-016-storefront-snapshot.php`
- M `scripts/tests/fixtures/plat-013-storefront-preview.html`
- M `scripts/tests/plat-013-storefront-preview.cjs`
- A `docs/coordination/handoffs/PLAT-016.md`

## Outcome and acceptance
Build original pure presentation value objects for the proposed public store and catalog snapshot, driven by explicitly supplied synthetic ScopeRef store identities and public-only allowlisted display fields. Preserve exact scope, separate public reference and internal identity, do not implement resolver, authorization, binding lookup, tenant migration, cache, storage, live DB, public route or production integration. Treat draft/unavailable as neutral in fixture only; no new lifecycle or pricing policy. Feed the offline storefront preview with actual PHP-generated synthetic projections for two distinct stores with overlapping local product identifiers; verify complete catalog-to-details journey, mismatched-scope rejection, unknown and unavailable preview, no customer, session, credential or price-authority data. Synthetic PHP-to-browser contract evidence, mobile/desktop RTL/LTR light/dark reviewable captures, test performance and clear proposed-versus-accepted boundaries. No new public runtime endpoint until material owner decisions and accepted dependencies.

## Delivery
Own ordinary implementation decisions inside the merged exact scope; one evolving branch/PR for the entire package, no intermediate PR or redundant checkpoint. Apply correctness, maintainability, measured performance, reliability, security/privacy, backward compatibility, accessible polished UI/UX. Benchmark relevant authorized pinned references from CORE-014/REL-014 handoffs; verify provenance/license, never copy unauthorized code/assets. Include actual end-to-end browser evidence and representative screenshots via existing permitted artifacts or reproducible fixtures, without new external uploads or separate PRs. Record actual tests, before/after evidence and limitations in same handoff. Preserve mandatory CI, no force/self-merge, no live data or deployment. CORE-008/REL-008 remain blocked; no retries or circumvention. Extra peer review only for material risk. If authorized path genuinely unnecessary, report scope adjustment rather than cosmetic edits.
