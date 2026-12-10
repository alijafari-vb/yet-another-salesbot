# CORE-014 — Shared catalog and displayed-price pipeline (CORE-010 / C01)

Role A1; one substantial package; ready only after protected SETUP-012 merge. Branch agent/a1/CORE-014. Read merged AGENTS.md, STABILIZATION-008 and Issue #50.

## Exact scope
- A `src/Orders/Catalog/OfferPresentation.php`
- A `src/Orders/Pricing/CatalogDisplayPrice.php`
- M `src/Api/Handlers/ServicesHandler.php`
- M `src/Telegram/Keyboard/CatalogKeyboard.php`
- A `scripts/tests/core-014-catalog-presentation.php`
- A `docs/coordination/handoffs/CORE-014.md`

## Outcome and acceptance
Deliver a reusable catalog display pipeline used by BOTH existing Mini App and Telegram catalog listing paths, not an unused helper. Separate raw term provenance, computed display price and channel-specific formatting; consolidate genuinely equivalent calculations via existing pricing functions, explicitly retain differences in numeric coercion and discount behavior where necessary. Preserve current API response keys/types, callback identity, order, audience/stock/visibility gates, quote token, legacy units and display rounding; no purchase, settlement, payment, wallet, authorization, schema, provider or monetary policy edits. Preserve distinct channel visibility rather than silently unify it. Cover fixed catalog variants, role prices, discounts, FX and no-FX, missing/zero/unknown terms and representative legacy parity via deterministic synthetic fixtures. Compare before/after actual outputs and performance; explain genuinely unresolved semantics in same handoff. No new business policy or claim of C01 completion. Agent owns internal design and testing within exact scope.

## Delivery
Own ordinary implementation decisions inside the merged exact scope; one evolving branch/PR for this entire package, no intermediate PR or redundant checkpoint. Apply correctness, maintainability, simplicity, measured performance, reliability, security/privacy, backward compatibility, accessible and polished UI/UX. Benchmark relevant authorized AmoBot, Shop Bot, Mirza and available project references; verify provenance/license, never copy unauthorized code/assets, report unavailable sources once without stopping. For user-facing work include representative actual screenshots and full browser journeys, not just component checks. Report actual tests, before/after evidence, limitations and material blockers in the same handoff. Preserve mandatory CI, no force/self-merge, no live data or deployment. No retry or circumvention of CORE-008/REL-008. Review by A5 at package completion, extra peer review only for material risk. If any authorized path is genuinely unnecessary, report scope adjustment rather than cosmetic edits.
