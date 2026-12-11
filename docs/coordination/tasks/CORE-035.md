# CORE-035 — C06 cost-based price scenario calculator in actual product administration

Role A1; ready only after protected SETUP-030 merge. Branch agent/a1/CORE-035. Read AGENTS.md, ARCHITECTURE-001 through 010 and Issue #50 (roadmap baseline v1).

## Exact scope
- A `src/Orders/Pricing/CostPricePreview.php`
- M `panel/product.php`
- M `panel/css/product-pricing.css`
- A `panel/js/cost-price-preview.js`
- M `scripts/tests/product-audiences.php`
- A `scripts/tests/core-035-cost-price-preview.php`
- A `scripts/tests/core-035-cost-price-preview.cjs`
- A `docs/coordination/handoffs/CORE-035.md`

## Outcome and acceptance
Deliver a reusable exact commercial calculation and actual usable authorized product-admin price scenario calculator, not merely a fixture. Operator explicitly enters nonnegative whole-toman cost and overhead (no inferred provider/legacy cost), chooses markup on cost or target gross margin on price, enters bounded basis points (margin strictly below 100%), explicitly chooses positive whole-toman rounding increment and confirms preview. Compute exact rational candidate rounded upward to that chosen increment; show entered total cost, indicative price, difference, achieved gross margin if defined, and distinguish markup versus margin. The rounding choice applies ONLY to this manual simulation; no adopted pricing policy. Use canonical Money/ExactRatio or independently checked exact integer arithmetic with explicit toman conversion, checked bounds and no float. Browser local BigInt preview must match PHP oracle exact outputs, no extra GET/POST, storage or auto-fill of existing product form, no DB/schema/authority changes. Administrator gate must match existing product management permission, not broaden staff visibility. Handle zero/undefined margin, tiny costs, high rates, precision, overflow and malformed values, Persian digits, keyboard and light/dark RTL/LTR responsive UI. Preserve existing create/clone/edit/bulk pricing actions, payloads, queries and role gates exactly. Native fixture and real browser route with independent rational oracle, baseline traces, accessibility and performance. Explain that this is a scenario, not actual profit or an authoritative sale price; final C06 adoption requires cost provenance, persisted formulas and policy approval.

## Delivery
One evolving PR per role for the whole capability package, with acceptance checklist and short evidence handoff (feature IDs, baseline/candidate behavior, remaining target gaps). Work independently against the pinned admitted base. No interim PRs or routine peer waits. Run focused tests during implementation and all required checks on the final candidate; revise only on concrete correctness, security, material performance or acceptance failures. Preserve PHP 8.2/8.4 and both DB families; deterministic positive/negative/boundary/parity and measured cost, real synthetic browser evidence for UI. Reuse admitted code and permitted pinned references with license/provenance; no unauthorized copying. No workflow edits, production data, live schema, deployment, provider calls, force or self-merge. Existing CORE-008/REL-008 blocked: do not retry/circumvent. No cosmetic changes to satisfy exact scope; ask A5 for a specific scope correction if genuinely needed. Do not mark a whole feature complete without its acceptance evidence.
