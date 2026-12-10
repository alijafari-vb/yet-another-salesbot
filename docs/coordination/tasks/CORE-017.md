# CORE-017 — Executable shared quote presentation contract (C01/C02)

Role A1; one substantial package; ready only after protected SETUP-015 merge. Branch agent/a1/CORE-017. Read merged AGENTS.md, STABILIZATION-011 and Issue #50.

## Exact scope
- A `src/Orders/Catalog/QuoteDisplaySnapshot.php`
- A `src/Orders/Catalog/QuoteDisplayLine.php`
- A `src/Orders/Catalog/QuoteDisplayPreview.php`
- A `scripts/tests/core-017-quote-display.php`
- A `docs/coordination/handoffs/CORE-017.md`

## Outcome and acceptance
Implement a reusable, immutable, pure display-only quote snapshot and ordered lines, exercised with synthetic catalog rows from Telegram and Mini App adapters. Preserve exact original raw terms, typed amounts and explicit units/provenance where known; distinguish unavailable, unknown, free, finite and indicative display without assigning new commercial semantics. Explicitly separate quoted display from a confirmed order. Require explicit fixture revision/time context, reject contradictory or incomplete fixture identity rather than inventing values. No new money conversion, rounding, rate, discount, expiry, entitlement, settlement, payment, checkout, provider, DB, authorization or production runtime adoption; no real user data. Use existing RawPlanTerms, OfferPresentation, CatalogDisplayPrice and ExactInteger only where their current semantics fit; no authoritative computation or new policy. Test actual synthetic adapter outputs, ambiguous/zero/fractional terms, malformed and stale fixture data, stable serialization, different source roles, PHP8.2/8.4 and previous regressions. Document a concrete adoption plan with remaining owner decision table and dependencies, not full C01/C02 acceptance.

## Delivery
Own ordinary implementation decisions inside the merged exact scope; one evolving branch/PR for the entire package, no intermediate PR or redundant checkpoint. Apply correctness, maintainability, measured performance, reliability, security/privacy, backward compatibility, accessible polished UI/UX. Benchmark relevant authorized pinned references from CORE-014/REL-014 handoffs; verify provenance/license, never copy unauthorized code/assets. Include actual end-to-end browser evidence and representative screenshots via existing permitted artifacts or reproducible fixtures, without new external uploads or separate PRs. Record actual tests, before/after evidence and limitations in same handoff. Preserve mandatory CI, no force/self-merge, no live data or deployment. CORE-008/REL-008 remain blocked; no retries or circumvention. Extra peer review only for material risk. If authorized path genuinely unnecessary, report scope adjustment rather than cosmetic edits.
