# CORE-033 — C04 refund calculation evidence and exact comparison

Role A1; ready only after protected SETUP-028 merge. Branch agent/a1/CORE-033. Read AGENTS.md, ARCHITECTURE-001/002/003/004/005/006/007/008 and Issue #50.

## Exact scope
- A `src/Services/Fulfillment/RefundAmountCalculation.php`
- M `src/Services/Fulfillment/SubscriptionRefunds.php`
- A `scripts/tests/core-033-refund-calculation.php`
- A `docs/coordination/handoffs/CORE-033.md`

## Outcome and acceptance
Extract the pure remaining-time/traffic arithmetic from actual automatic refund amount calculation into a shared helper, preserving exact legacy casts, clamp, on-hold, zero/unknown, rounding and PHP scalar/error behavior. Keep identity/evidence gates, renewal attribution, SELECT order, quote clock, transaction/claim/settlement/notification and provider actions at original sites; no changes to approval authority or refund amount. Separately implement a synthetic exact comparison for caller-supplied canonical Money, verified whole-second time/traffic bounds and explicit rounding using admitted ExactRatio. No conversion of legacy price or fractional term into canonical amounts without provenance, no automatic policy switch. Compare actual baseline and candidate automaticAmount/automaticQuote and relevant approve traces with existing disposable fixture conventions and no remote side effects; include Rebecca unknown/known evidence, stock/manual/national, reset/additive/reserved renewal, extras, expiry boundary, large/fractional/malformed inputs and exact return/error parity. Quantify exact-versus-legacy differences only on explicitly verified synthetic inputs, document remaining decisions and measured cost.

## Delivery
One evolving PR; own routine implementation and revisions within exact scope. Preserve PHP 8.2/8.4 and both DB families. Use deterministic positive/negative, boundary, exact baseline parity and measured cost; real synthetic browser evidence for UI and permitted pinned references. Focused fixtures must fit existing CI disposable database contract, no skips or weakened tests. No workflow edits, production data, provider calls, live schema changes, deployment, force or self-merge. Existing CORE-008/REL-008 blocked; do not retry or circumvent. No unauthorized copying. Record actual evidence, limitations and rollback; do not claim full roadmap capability.
