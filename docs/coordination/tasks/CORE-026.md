# CORE-026 — CORE-010 read-side integration: shared catalog read presentation and canonical quote boundary

Role A1; ready only after protected SETUP-022 merge. Branch agent/a1/CORE-026. Read AGENTS.md, ARCHITECTURE-001/002 and Issue #50.

## Exact scope
- A `src/Orders/Catalog/CatalogReadView.php`
- M `src/Api/Handlers/ServicesHandler.php`
- M `src/Telegram/Keyboard/CatalogKeyboard.php`
- A `src/Orders/Quotes/QuoteReadView.php`
- A `scripts/tests/core-026-catalog-read-view.php`
- A `docs/coordination/handoffs/CORE-026.md`

## Outcome and acceptance
Connect existing Mini App services GET and Telegram catalog keyboard to one reusable read-side presentation facade over existing OfferPresentation/CatalogDisplayPrice, preserving channel-specific outputs exactly: existing raw values, rounding and FX calculations, order, SQL and visibility/agent/stock checks, callback identity, request/response and error behavior. Do not combine pricing calls, change role/default/filter semantics or expose new fields. No extra reads; move only already-shared presentation logic into typed channel-specific facade entrypoints (respect weak legacy scalar semantics). Separately build internal display projection of an existing canonical QuoteSnapshot with expected ScopeRef; exact Money and explicit expiry evidence, no new pricing, conversion from legacy float or inferred units, checkout or write authorization. Reuse actual core-014/core-017 fixture capture for byte-equivalent existing API/Telegram output, include role/FX/discount/stock/callback fallback and hidden-price parity, canonical large integer and scope mismatch, CPU/query cost and limits. New quote view remains internal until verified read source; do not claim canonical legacy price.

## Delivery
One evolving PR for the substantial package; own routine implementation and revisions within exact scope. Preserve PHP 8.2/8.4 and both DB families. Use deterministic positive/negative, boundary, exact baseline parity and measured cost; real synthetic browser evidence for UI and permitted pinned references. Focused fixtures must fit existing CI disposable database contract, no skips or weakened tests. No workflow edits, production data, provider calls, live schema changes, deployment, force or self-merge. Existing CORE-008/REL-008 blocked; do not retry or circumvent. No unauthorized copying. Record actual evidence, limitations and rollback; do not claim full roadmap capability. Isolate remaining normative decisions rather than blocking independent work.
