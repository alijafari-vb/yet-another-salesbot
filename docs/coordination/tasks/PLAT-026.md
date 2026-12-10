# PLAT-026 — PLAT-010 read integration: explicit legacy brand publication adapter

Role A3; ready only after protected SETUP-022 merge. Branch agent/a3/PLAT-026. Read AGENTS.md, ARCHITECTURE-001/002 and Issue #50.

## Exact scope
- A `src/Core/Storefront/LegacyPublicBrandAdapter.php`
- A `src/Core/Storefront/StorePublicationBinding.php`
- A `scripts/tests/plat-026-legacy-public-brand.php`
- A `docs/coordination/handoffs/PLAT-026.md`

## Outcome and acceptance
Create a reusable read-only adapter from already-supplied existing LegacyBrandPresentation API-compatible display data to PublicStoreMetadata using an independently supplied trusted StoreContext, public reference, explicit binding/brand revisions and lifecycle state. No inferred identity from legacy installation name, path, session or default; exact binding/revision validation and neutral on invalid/unknown/unavailable/mismatch. Accept only fields permitted by ARCHITECTURE-001 and explicitly valid initials/theme/name/locale; omit private fields, existing image URLs and admin/session data, no asset lookup or new DB reads. If required display provenance is missing or incompatible, neutral rather than silently synthesizing published brand. Do not register public endpoint, change BrandHandler or existing shell output, mint persistent IDs, access real settings, migrate tenants or alter permissions. Test using actual LegacyBrandPresentation synthetic fixtures and existing public contract: two independently bound stores, stale revisions, inactive/draft/retired, unknown, invalid text, unsupported logo, old payload parity and no private fields. Export reproducible public envelope fixture for A4/A2 future integration; benchmark.

## Delivery
One evolving PR for the substantial package; own routine implementation and revisions within exact scope. Preserve PHP 8.2/8.4 and both DB families. Use deterministic positive/negative, boundary, exact baseline parity and measured cost; real synthetic browser evidence for UI and permitted pinned references. Focused fixtures must fit existing CI disposable database contract, no skips or weakened tests. No workflow edits, production data, provider calls, live schema changes, deployment, force or self-merge. Existing CORE-008/REL-008 blocked; do not retry or circumvent. No unauthorized copying. Record actual evidence, limitations and rollback; do not claim full roadmap capability. Isolate remaining normative decisions rather than blocking independent work.
