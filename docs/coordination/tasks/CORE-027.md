# CORE-027 — CORE-010 checkout read projection and legacy amount provenance

Role A1; ready only after protected SETUP-023 merge. Branch agent/a1/CORE-027. Read AGENTS.md, ARCHITECTURE-001/002/003 and Issue #50.

## Exact scope
- A `src/Orders/Checkout/CheckoutPreview.php`
- M `src/Orders/Checkout/Checkout.php`
- A `scripts/tests/core-027-checkout-preview.php`
- A `docs/coordination/handoffs/CORE-027.md`

## Outcome and acceptance
Extract existing Checkout::preview presentation into a pure reusable projection over the already-fetched checkout row and wallet state, preserving exact existing types, keys, arithmetic, rounding, edge behavior, errors and query count. Keep the existing method and callers unchanged; no changes to select/confirm/open/payment/write paths or wallet policy. This is shared existing behavior, not a new financial authority. Add deterministic base-versus-candidate byte/type parity from real checkout fixtures, boundary/negative/insufficient balance and amount cases, PHP 8.2/8.4 and existing DB fixture compatibility. In handoff trace fixed-price catalog to checkout persisted amount and display through exact source links, label unit and type evidence and gaps; no inferred units, Money conversion or canonical quote issuance. Benchmark and explain a proposed future canonical integration boundary; no new policy.

## Delivery
One evolving PR for the substantial package; own routine implementation and revisions within exact scope. Preserve PHP 8.2/8.4 and both DB families. Use deterministic positive/negative, boundary, exact baseline parity and measured cost; real synthetic browser evidence for UI and permitted pinned references. Focused fixtures must fit existing CI disposable database contract, no skips or weakened tests. No workflow edits, production data, provider calls, live schema changes, deployment, force or self-merge. Existing CORE-008/REL-008 blocked; do not retry or circumvent. No unauthorized copying. Record actual evidence, limitations and rollback; do not claim full roadmap capability. Isolate remaining normative decisions rather than blocking independent work.
