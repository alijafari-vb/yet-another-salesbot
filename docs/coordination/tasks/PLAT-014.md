# PLAT-014 — Shared storefront brand presentation and realistic independent storefront prototype (PLAT-010 / PLAT-030 / A05 / B01)

Role A3; one substantial package; ready only after protected SETUP-012 merge. Branch agent/a3/PLAT-014. Read merged AGENTS.md, STABILIZATION-008 and Issue #50.

## Exact scope
- A `src/Core/Storefront/LegacyBrandPresentation.php`
- M `src/Api/Handlers/BrandHandler.php`
- M `app/index.php`
- A `scripts/tests/plat-014-brand-presentation.php`
- M `scripts/tests/fixtures/plat-013-storefront-preview.html`
- M `scripts/tests/plat-013-storefront-preview.cjs`
- A `docs/coordination/handoffs/PLAT-014.md`

## Outcome and acceptance
Consolidate genuinely equivalent legacy installation brand read/presentation logic between existing authenticated brand info and initial shell; preserve deliberate differences (trim/default accent/mode/forceDark), response shape, access checks, no-store, file behavior, logo state and existing fallback. Do not alter save/upload, auth, tenant selection, cache policy, public route, domain binding, provisioning, schema, permissions or production. Reuse the shared pure presentation primitives with synthetic fixtures, test actual output parity, missing/malformed settings and existing logo transitions. Evolve offline PLAT-013 prototype into cohesive storefront journey with synthetic catalog selection/details, unavailable and loading states and two visibly distinct brands, no real purchase or external requests. Include mobile and desktop RTL/LTR screenshots, actual browser and PHP tests. No adoption of unresolved resolver/lifecycle decisions. Explain next integration boundary in same handoff. Agent owns ordinary implementation decisions.

## Delivery
Own ordinary implementation decisions inside the merged exact scope; one evolving branch/PR for this entire package, no intermediate PR or redundant checkpoint. Apply correctness, maintainability, simplicity, measured performance, reliability, security/privacy, backward compatibility, accessible and polished UI/UX. Benchmark relevant authorized AmoBot, Shop Bot, Mirza and available project references; verify provenance/license, never copy unauthorized code/assets, report unavailable sources once without stopping. For user-facing work include representative actual screenshots and full browser journeys, not just component checks. Report actual tests, before/after evidence, limitations and material blockers in the same handoff. Preserve mandatory CI, no force/self-merge, no live data or deployment. No retry or circumvention of CORE-008/REL-008. Review by A5 at package completion, extra peer review only for material risk. If any authorized path is genuinely unnecessary, report scope adjustment rather than cosmetic edits.
