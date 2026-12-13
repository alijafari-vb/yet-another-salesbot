# CORE-041 — V1 manual renewal identity correction and Rebecca ID-read foundation

Role A1; ready only after protected SETUP-038 merge. Branch agent/a1/CORE-041. Read AGENTS.md, ARCHITECTURE-001 through 018 and Issue #50.

## Exact scope
- A `scripts/tests/core-041-rebecca-id-read.php`
- M `src/Admin/Reporting/ManualSaleProvisioning.php`
- M `src/Services/Panels/Drivers/Rebecca.php`
- M `scripts/tests/manual-sales.php`
- A `docs/coordination/handoffs/CORE-041.md`

## Outcome and acceptance
Reproduce reported manual renewal identity failure using admitted manual-sale fixture plus isolated synthetic Rebecca endpoint with old detail missing numeric ID. Fix exact account evidence consistently before renewal, after mutation and verification/reconciliation; preserve existing order IDs, locks, amount, payment, renewal plan, provider mutation semantics and all fail-closed controls. Reject duplicate or conflicting exact matches, mismatched panel or ID, malformed/unknown reads; no mutation or payment on unresolved identity. Add separately tested read-only Rebecca by-ID driver primitive based on pinned feature/user-id-username-rename and upstream contract, exact positive canonical decimal ID, validated returned ID and account evidence, distinguish unavailable vs absence/unsupported only where proven. No automatic mutation fallback, no rename implementation or change of global mutation routing in this slice. Keep existing username APIs and compatibility. Use real loopback driver fixture, native manual-sale regressions for existing ID, omitted ID, wrong ID, duplicate candidates, provider timeout and reconciliation, unchanged non-Rebecca behavior; compare order/payment/operation state and provider traces. Do not silently substitute username or links for recorded stable ID. Report unresolved deployment capability and precise next mutation scope.

## Delivery
One evolving PR per role for the full capability package, with concise acceptance checklist and evidence handoff (feature IDs, baseline/candidate behavior, remaining target gaps). Work independently from pinned admitted base, no interim PRs or routine waits. Run focused tests during implementation and all required checks on final head. Revise on concrete correctness, security, material performance or acceptance failures. Preserve PHP 8.2/8.4 and both DB families; deterministic positive/negative/boundary/parity and measured cost, real synthetic browser evidence for UI. Reuse admitted code and permitted pinned references with license/provenance; no unauthorized copying. No workflow edits, production data, live schema, deployment, provider calls, force or self-merge. Existing CORE-008/REL-008 blocked: do not retry/circumvent. No cosmetic changes to satisfy exact scope; ask A5 for a specific scope correction if genuinely needed. Do not mark an entire roadmap feature complete without its acceptance evidence.
