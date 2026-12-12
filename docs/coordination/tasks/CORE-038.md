# CORE-038 — V1/C02/C03 pending-payment read failure correctness

Role A1; ready only after protected SETUP-033 merge. Branch agent/a1/CORE-038. Read AGENTS.md, ARCHITECTURE-001 through 013 and Issue #50.

## Exact scope
- M `src/Api/Handlers/PendingPaymentsHandler.php`
- M `contracts/legacy/miniapp-catalog-account.openapi.json`
- M `scripts/tests/rel-035-miniapp-read-contract.php`
- M `scripts/tests/rel-035-miniapp-read-contract.cjs`
- A `docs/coordination/handoffs/CORE-038.md`

## Outcome and acceptance
Fix the verified defect where a failed primary pending-payment read is returned as HTTP 200 empty. Return a neutral explicit 503 via existing Response contract for failed primary reads (including invalid nonarray result if reachable); legitimate empty stays byte-compatible. Keep all existing success payloads, ordering, owner scope, limits, statuses, method behavior and read-only route semantics. No changes to payment decisions, gateway calls, credentials, retry/settlement, auth, policy, ancillary optional enrichment or live data. Inventory callers read-only before changing error contract; document any compatibility blocker rather than widen scope. Update existing OpenAPI 503 description/example and native dispatcher conformance, browser transport conformance for error and genuine empty; reuse EXP-033 browser regression for account wallet independence and explicit retry, without editing that fixture. Compare baseline and candidate other five actions, successful pending cases, denied access and query counts; no new requests or write paths.

## Delivery
One evolving PR per role for the full capability package, with concise acceptance checklist and evidence handoff (feature IDs, baseline/candidate behavior, remaining target gaps). Work independently from pinned admitted base, no interim PRs or routine waits. Run focused tests during implementation and all required checks on final head. Revise on concrete correctness, security, material performance or acceptance failures. Preserve PHP 8.2/8.4 and both DB families; deterministic positive/negative/boundary/parity and measured cost, real synthetic browser evidence for UI. Reuse admitted code and permitted pinned references with license/provenance; no unauthorized copying. No workflow edits, production data, live schema, deployment, provider calls, force or self-merge. Existing CORE-008/REL-008 blocked: do not retry/circumvent. No cosmetic changes to satisfy exact scope; ask A5 for a specific scope correction if genuinely needed. Do not mark an entire roadmap feature complete without its acceptance evidence.
