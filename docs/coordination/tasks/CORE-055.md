# CORE-055 — V2 commercial evidence: pricing, refund attribution and cost/margin

Role A1; ready only after protected SETUP-056 merge. Branch agent/a1/CORE-055. Read merged dispatch, AGENTS.md, ARCHITECTURE-033, #50 and listed dependencies.

## Exact deliverables under current guard
- A `src/Orders/Pricing/CommercialPriceTrace.php`
- A `src/Orders/Accounting/CommercialRefundEvidence.php`
- A `src/Orders/Accounting/CommercialCostEvidence.php`
- A `scripts/tests/core-055-commercial-evidence.php`
- A `docs/coordination/handoffs/CORE-055.md`

## Outcome and acceptance
Deliver a cohesive deterministic commercial evidence library covering C01–C06, reusable across channels, not a series of small reporting tasks. Reuse admitted Money/ExactRatio, QuoteSnapshot, PurchasePriceStages, CanonicalPriceComparison, RefundAmountCalculation, CostPricePreview and journal/recorded-wallet evidence where appropriate. Price trace: compare fixed/custom inputs, discount/FX stages, accepted quote, original checkout/payment and observed amount; show the first divergent stage and distinguish unknown source/unit/revision from verified equality. Refund attribution: present original funded cycle and renewal/extra attribution, observed time/traffic evidence, ambiguous or missing cases and already-recorded settlement references; do not authorize any refund, credit or new eligibility rule. Cost and margin: compare independently supplied exact recorded inputs, known zero vs unavailable cost, effective-date/unit provenance, known fee and price evidence; provide deterministic preview and explicit missing basis, never post accounting entries or switch the price engine. Build one comprehensive acceptance fixture with fixed/custom, FX/coupon, stale quote, external/wallet, renewal/refund and missing/contradictory inputs; compare exact values against independent expected results. Provide stable typed documented contracts with source/unit/state/provenance, exceptions and examples for A3/A4. Existing writers, rounding/price authority, refund destinations, accounting recognition, live costs and settlement policies are not changed. No upstream dependency edits, new provider actions or production access. Owner decisions can be recorded as choices rather than stopping this evidence library.

## Candidate wider scope (not currently authorized)
Pricing, Quotes, Checkout, Orders/Accounting, existing refund calculation and Wallet/Ledger modules and adjacent CORE-025/027/029/031–036/054 regressions are candidates for the later optional allowlist, subject to ownership separation from A3 and approved transition. They are NOT authorized by this card.

## Delivery
Complete the coherent package in one evolving PR, not micro-waves. No cosmetic changes or speculative writes. Use the existing synthetic/local fixtures and native PHP 8.2/8.4 × relevant DB combinations where appropriate; actual browser/SQL where applicable; all six hosted checks and exact source evidence. Report unknown evidence and any concrete blocker with minimal needed recovery; continue independent authorized work. No self-merge, force, guard/workflow edits, live actions or bypass. Existing access, financial and release rules remain. Owner direction 7740778026 applies; optional scope mechanism is not yet active.
