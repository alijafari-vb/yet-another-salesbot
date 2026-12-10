# CORE-029 — C01 shared legacy purchase pricing stages and channel parity

Role A1; ready only after protected SETUP-025 merge. Branch agent/a1/CORE-029. Read AGENTS.md, ARCHITECTURE-001/002/003/004/005 and Issue #50.

## Exact scope
- A `src/Orders/Pricing/PurchasePriceStages.php`
- M `src/Api/Handlers/PurchaseHandler.php`
- M `src/Telegram/Handlers/ConfirmPurchase.php`
- A `scripts/tests/core-029-purchase-price-stages.php`
- A `docs/coordination/handoffs/CORE-029.md`

## Outcome and acceptance
Centralize existing purchase arithmetic into a shared pure pricing-stage adapter used by actual Mini App and Telegram purchase handlers. Preserve each channel's existing role/FX application, quote-check display, discount handling (including differences in clamp/cast/order), coupon precedence, finalization and returned PHP scalar types exactly. Only replace pure expressions; keep all eligibility, queries, discount validation/logging, FX token checks/storage, provider/payment/fulfillment calls, messages and transaction boundaries at their original call sites and in original order. Cover fixed and custom products, FX and non-FX, zero/fractional/extreme/malformed amounts and discounts, coupon/no coupon, stale quote and reprice. Capture baseline and candidate from real handler paths with synthetic dependencies and no remote side effects; compare output, ordered calls and exact numeric types. Produce a quantified divergence matrix and precise remaining owner decisions; never silently normalize differing channel results or infer legacy units. No new canonical quote issuance, policy or production data changes.

## Delivery
One evolving PR for the substantial package; own routine implementation and revisions within exact scope. Preserve PHP 8.2/8.4 and both DB families. Use deterministic positive/negative, boundary, exact baseline parity and measured cost; real synthetic browser evidence for UI and permitted pinned references. Focused fixtures must fit existing CI disposable database contract, no skips or weakened tests. No workflow edits, production data, provider calls, live schema changes, deployment, force or self-merge. Existing CORE-008/REL-008 blocked; do not retry or circumvent. No unauthorized copying. Record actual evidence, limitations and rollback; do not claim full roadmap capability. Isolate remaining normative decisions rather than blocking independent work.
