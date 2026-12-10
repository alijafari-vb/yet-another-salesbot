# PLAT-017 — Executable offline multi-store directory and binding contract prototype (A05/A06/B01)

Role A3; one substantial package; ready only after protected SETUP-015 merge. Branch agent/a3/PLAT-017. Read merged AGENTS.md, STABILIZATION-011 and Issue #50.

## Exact scope
- A `src/Core/Storefront/StoreBindingFixture.php`
- A `src/Core/Storefront/StoreDirectoryFixture.php`
- A `src/Core/Storefront/StoreDirectoryPreview.php`
- A `scripts/tests/plat-017-store-directory.php`
- M `scripts/tests/fixtures/plat-013-storefront-preview.html`
- M `scripts/tests/plat-013-storefront-preview.cjs`
- A `docs/coordination/handoffs/PLAT-017.md`

## Outcome and acceptance
Build a pure in-memory fixture directory pairing explicitly supplied synthetic public store references, exact ScopeRef and versioned brand/catalog snapshots. Demonstrate two independent storefronts with overlapping local IDs, distinct references, revision changes, neutral unavailable/draft/unknown preview and no cross-store fallback. Use named fixture inputs only, no real domain routing, resolver deployment, identity/authentication/session/authorization changes, database, network, cache, persistent registry, provisioning, tenant migration or actual lifecycle policy. Prototype proposed options in PLAT-011 without treating them as accepted; explicit default policy remains undecided. Integrate with existing PHP-generated offline storefront preview so directory choice actually supplies the selected projection, clear previous store state, support keyboard and mobile/desktop RTL/LTR light/dark. Validate exact scope and revision invariants, invalid/missing/duplicate fixture reference and distinct brands, zero network, real browser journeys and reviewable screenshots. Record precise owner decisions needed for runtime integration. Do not claim production tenant isolation.

## Delivery
Own ordinary implementation decisions inside the merged exact scope; one evolving branch/PR for the entire package, no intermediate PR or redundant checkpoint. Apply correctness, maintainability, measured performance, reliability, security/privacy, backward compatibility, accessible polished UI/UX. Benchmark relevant authorized pinned references from CORE-014/REL-014 handoffs; verify provenance/license, never copy unauthorized code/assets. Include actual end-to-end browser evidence and representative screenshots via existing permitted artifacts or reproducible fixtures, without new external uploads or separate PRs. Record actual tests, before/after evidence and limitations in same handoff. Preserve mandatory CI, no force/self-merge, no live data or deployment. CORE-008/REL-008 remain blocked; no retries or circumvention. Extra peer review only for material risk. If authorized path genuinely unnecessary, report scope adjustment rather than cosmetic edits.
