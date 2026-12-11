# CORE-032 — Exact canonical pricing arithmetic and explicit rounding comparison

Role A1; ready only after protected SETUP-027 merge. Branch agent/a1/CORE-032. Read AGENTS.md, ARCHITECTURE-001/002/003/004/005/006/007 and Issue #50.

## Exact scope
- A `src/Core/Money/ExactRatio.php`
- A `src/Orders/Pricing/CanonicalPriceComparison.php`
- A `scripts/tests/core-032-exact-pricing.php`
- A `docs/coordination/handoffs/CORE-032.md`

## Outcome and acceptance
Provide exact bounded rational multiplication/division for admitted Money values with explicitly supplied rounding modes, never implicit rounding or float conversion. Define mathematical modes clearly (including signed ties), reject malformed or out-of-range operands and overflow of final result, handle intermediate products wider than 64 bits. Build a pure synthetic comparison of caller-supplied ordered adjustment stages versus single final rounding using explicit already-canonical amounts and ratios. No default commercial policy, legacy unit mapping, live handler change, quote issuance, coupon eligibility, FX sourcing or external calls. Use independent integer-oracle fixtures, signed limits, zero, ties, intermediate overflow with valid result, malformed operands, stage order, exact canonical serialization; test both PHP versions, measure cost. Document how the CORE-029 differences can be evaluated once owner approves verified sources and policies; do not infer those policies.

## Delivery
One evolving PR; own routine implementation and revisions within exact scope. Preserve PHP 8.2/8.4 and both DB families. Use deterministic positive/negative, boundary, exact baseline parity and measured cost; real synthetic browser evidence for UI and permitted pinned references. Focused fixtures must fit existing CI disposable database contract, no skips or weakened tests. No workflow edits, production data, provider calls, live schema changes, deployment, force or self-merge. Existing CORE-008/REL-008 blocked; do not retry or circumvent. No unauthorized copying. Record actual evidence, limitations and rollback; do not claim full roadmap capability.
