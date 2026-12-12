# CORE-039 — V1/F01 Rebecca display traffic evidence provenance

Role A1; ready only after protected SETUP-034 merge. Branch agent/a1/CORE-039. Read AGENTS.md, ARCHITECTURE-001 through 014 and Issue #50.

## Exact scope
- A `scripts/tests/core-039-rebecca-display-evidence.php`
- M `src/Services/Panels/PanelInspection.php`
- M `src/Api/Handlers/ServiceHandler.php`
- A `docs/coordination/handoffs/CORE-039.md`

## Outcome and acceptance
Add the fixed additive display-only traffic_evidence_v1 contract from ARCHITECTURE-014 to the existing Rebecca service detail read. Preserve legacy fields byte/semantic parity aside from the additive field; use exact requested user identity and existing validated driver evidence. Positive validated usage only; masked wire zero stays unknown. Quota positive typed integer known, explicit nullable unbounded only per pinned Rebecca contract; omitted, malformed or ambiguous zero unknown. Derive remaining only from two known values with nonnegative clamp, not legacy coerced fields. Old cached remote shapes without provenance and saved-link fallback produce unknown evidence; never infer freshness from cache time. Do not modify driver, cache policy, provider calls, auth, persistence, refund, renewal, settlement, status or action eligibility. Test actual adapter/handler read with isolated synthetic loopback, cache/fallback identity cases and unchanged legacy responses/queries/effects, PHP and DB matrix as applicable; document remaining provider/expiry/online gaps.

## Delivery
One evolving PR per role for the full capability package, with concise acceptance checklist and evidence handoff (feature IDs, baseline/candidate behavior, remaining target gaps). Work independently from pinned admitted base, no interim PRs or routine waits. Run focused tests during implementation and all required checks on final head. Revise on concrete correctness, security, material performance or acceptance failures. Preserve PHP 8.2/8.4 and both DB families; deterministic positive/negative/boundary/parity and measured cost, real synthetic browser evidence for UI. Reuse admitted code and permitted pinned references with license/provenance; no unauthorized copying. No workflow edits, production data, live schema, deployment, provider calls, force or self-merge. Existing CORE-008/REL-008 blocked: do not retry/circumvent. No cosmetic changes to satisfy exact scope; ask A5 for a specific scope correction if genuinely needed. Do not mark an entire roadmap feature complete without its acceptance evidence.
