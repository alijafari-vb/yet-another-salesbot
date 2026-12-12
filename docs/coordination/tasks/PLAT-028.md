# PLAT-028 — A02 administrator agency inventory discovery

Role A3; ready only after protected SETUP-032 merge. Branch agent/a3/PLAT-028. Read AGENTS.md, ARCHITECTURE-001 through 012 and Issue #50.

## Exact scope
- A `scripts/tests/plat-028-agent-inventory-discovery.php`
- A `scripts/tests/plat-028-agent-inventory-discovery.cjs`
- M `src/Admin/Agents/AgentBotInventory.php`
- M `panel/agent_registry.php`
- M `scripts/tests/plat-027-agent-inventory.php`
- M `scripts/tests/plat-027-agent-inventory.cjs`
- A `docs/coordination/handoffs/PLAT-028.md`

## Outcome and acceptance
Extend installation-admin legacy inventory with bounded exact handle/recorded-owner search, filtered counts, canonical validation, duplicate flags across full inventory, pagination and no-filter parity. No new fields, credentials, exports, tenant authority, membership status, lifecycle, bot calls or writes. Parameterized bounded reads; reject invalid filters without broad fallback, deny before reads. Responsive Persian UI, empty/unavailable/reset and keyboard. Native SQL both engines and actual route browser with before/after query count/plan/cost. Not reseller-scoped management.

## Delivery
One evolving PR per role for the full capability package, with concise acceptance checklist and evidence handoff (feature IDs, baseline/candidate behavior, remaining target gaps). Work independently from pinned admitted base, no interim PRs or routine waits. Run focused tests during implementation and all required checks on final head. Revise on concrete correctness, security, material performance or acceptance failures. Preserve PHP 8.2/8.4 and both DB families; deterministic positive/negative/boundary/parity and measured cost, real synthetic browser evidence for UI. Reuse admitted code and permitted pinned references with license/provenance; no unauthorized copying. No workflow edits, production data, live schema, deployment, provider calls, force or self-merge. Existing CORE-008/REL-008 blocked: do not retry/circumvent. No cosmetic changes to satisfy exact scope; ask A5 for a specific scope correction if genuinely needed. Do not mark an entire roadmap feature complete without its acceptance evidence.
