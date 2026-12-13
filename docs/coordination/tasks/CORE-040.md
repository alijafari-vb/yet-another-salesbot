# CORE-040 — V1/F01 Rebecca expiry and online display provenance

Role A1; ready only after protected SETUP-035 merge. Branch agent/a1/CORE-040. Read AGENTS.md, ARCHITECTURE-001 through 015 and Issue #50.

## Exact scope
- M `src/Services/Panels/PanelInspection.php`
- M `src/Api/Handlers/ServiceHandler.php`
- M `scripts/tests/core-039-rebecca-display-evidence.php`
- A `docs/coordination/handoffs/CORE-040.md`

## Outcome and acceptance
Extend the admitted Rebecca display-only source provenance with subscription_time_evidence_v1 as fixed in ARCHITECTURE-015. Inspect pinned Rebecca DTO and actual serialization/masking semantics; accept only demonstrably supported raw values, report ambiguity as unknown. Reuse exact account checks, existing cache lifetime and opt-in, exclude private evidence from snapshots. Preserve existing legacy response fields, traffic evidence, provider calls, DB/cache behavior, status derivation, expiry/refund/renewal/payment and authorization. Explicitly test absent/null/zero/invalid/positive expiry, raw online and offline ambiguity, wrong identity, old cache and saved-link fallback. Extend actual PHP handler fixture and export; compare prior wire captures after removing only new fields, queries and snapshot effects on PHP/DB matrix. No live provider access. Document pinned source semantics and limits.

## Delivery
One evolving PR per role for the full capability package, with concise acceptance checklist and evidence handoff (feature IDs, baseline/candidate behavior, remaining target gaps). Work independently from pinned admitted base, no interim PRs or routine waits. Run focused tests during implementation and all required checks on final head. Revise on concrete correctness, security, material performance or acceptance failures. Preserve PHP 8.2/8.4 and both DB families; deterministic positive/negative/boundary/parity and measured cost, real synthetic browser evidence for UI. Reuse admitted code and permitted pinned references with license/provenance; no unauthorized copying. No workflow edits, production data, live schema, deployment, provider calls, force or self-merge. Existing CORE-008/REL-008 blocked: do not retry/circumvent. No cosmetic changes to satisfy exact scope; ask A5 for a specific scope correction if genuinely needed. Do not mark an entire roadmap feature complete without its acceptance evidence.
