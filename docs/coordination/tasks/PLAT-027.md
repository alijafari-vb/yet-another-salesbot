# PLAT-027 — A01/A02/A10 agency bot registry foundation and actual admin inventory

Role A3; ready only after protected SETUP-031 merge. Branch agent/a3/PLAT-027. Read AGENTS.md, ARCHITECTURE-001 through 011 and Issue #50 (roadmap baseline v1).

## Exact scope
- A `src/Core/Agency/BotRegistryEntry.php`
- A `src/Core/Agency/BotRegistryRepository.php`
- A `src/Admin/Agents/AgentBotInventory.php`
- A `panel/agent_registry.php`
- M `panel/agent_requests.php`
- A `scripts/tests/fixtures/plat-027-bot-registry-schema.sql`
- A `scripts/tests/plat-027-bot-registry.php`
- A `scripts/tests/plat-027-agent-inventory.php`
- A `scripts/tests/plat-027-agent-inventory.cjs`
- A `docs/coordination/handoffs/PLAT-027.md`

## Outcome and acceptance
A3 returns to platform/agency ownership. Deliver two connected but explicitly separate evidence surfaces: (1) immutable canonical store-scoped bot registry record with caller-supplied opaque bot identity and revision, no secrets or inferred identity, exact tenant/store/record comparisons, fixture-only caller-owned transactional persistence and exact scoped lookup, duplicate/conflict handling with native lock/read failures and concurrent insert/rollback tests. No physical ID generation, live table migration, Telegram webhook/provisioning, bot tokens, commercial lifecycle or new tenant authority. Do not pretend legacy botsaz rows have a proven scope binding. (2) actual administrator-only read-only inventory reached from existing agent_requests.php, using bounded paginated projection of legacy botsaz id/id_user/username/time only and optional known recorded user role evidence where exact join is provable. Select explicit non-secret columns; never query/render bot_token, admin_ids, setting, hide_panel or arbitrary config; no filesystem probing, remote calls, token operations or management actions. Clearly label recorded registry membership vs observed active status, duplicate/ambiguous ownership and unknown fields; no claim that a record proves working webhook or active membership. Exact identity validation and safe display of malformed data, no implicit tenant inference. Existing agent-request actions/permissions/CSRF/POST and queries unchanged other than static link. Browser actual route with administrator/guest/staff, empty/malformed/duplicate/unavailable cases, pagination, responsive accessible RTL/LTR themes, SQL count/plans and latency, no secret columns in queries or output, no provider effects. Both engines, PHP 8.2/8.4. Short next-step plan for trusted binding, reseller admin/auth and lifecycle; no new policy or deployment.

## Delivery
One evolving PR per role for the full capability package, with concise acceptance checklist and evidence handoff (feature IDs, baseline/candidate behavior, remaining target gaps). Work independently from pinned admitted base, no interim PRs or routine waits. Run focused tests during implementation and all required checks on final head. Revise on concrete correctness, security, material performance or acceptance failures. Preserve PHP 8.2/8.4 and both DB families; deterministic positive/negative/boundary/parity and measured cost, real synthetic browser evidence for UI. Reuse admitted code and permitted pinned references with license/provenance; no unauthorized copying. No workflow edits, production data, live schema, deployment, provider calls, force or self-merge. Existing CORE-008/REL-008 blocked: do not retry/circumvent. No cosmetic changes to satisfy exact scope; ask A5 for a specific scope correction if genuinely needed. Do not mark an entire roadmap feature complete without its acceptance evidence.
