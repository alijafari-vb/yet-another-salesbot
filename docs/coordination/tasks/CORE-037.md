# CORE-037 — C08 exact usage-charge scenario calculator

Role A1; ready only after protected SETUP-032 merge. Branch agent/a1/CORE-037. Read AGENTS.md, ARCHITECTURE-001 through 012 and Issue #50.

## Exact scope
- A `src/Orders/Pricing/UsageChargePreview.php`
- A `scripts/usage-charge-preview.php`
- A `scripts/tests/core-037-usage-charge-preview.php`
- A `docs/coordination/handoffs/CORE-037.md`

## Outcome and acceptance
Offline deterministic exact usage-charge scenario with explicit synthetic quantities, scale, unit price and rounding choice. No default commercial policy. Define units, zero, overflow and reject malformed input. Reuse Money/ExactRatio, no floats. Bounded local CLI and stable JSON; no DB, identity, live usage/provider reads, billing, deductions, writes or automatic actions. Independent arithmetic oracle, boundaries, PHP 8.2/8.4 parity, cost and examples. C08 foundation only.

## Delivery
One evolving PR per role for the full capability package, with concise acceptance checklist and evidence handoff (feature IDs, baseline/candidate behavior, remaining target gaps). Work independently from pinned admitted base, no interim PRs or routine waits. Run focused tests during implementation and all required checks on final head. Revise on concrete correctness, security, material performance or acceptance failures. Preserve PHP 8.2/8.4 and both DB families; deterministic positive/negative/boundary/parity and measured cost, real synthetic browser evidence for UI. Reuse admitted code and permitted pinned references with license/provenance; no unauthorized copying. No workflow edits, production data, live schema, deployment, provider calls, force or self-merge. Existing CORE-008/REL-008 blocked: do not retry/circumvent. No cosmetic changes to satisfy exact scope; ask A5 for a specific scope correction if genuinely needed. Do not mark an entire roadmap feature complete without its acceptance evidence.
