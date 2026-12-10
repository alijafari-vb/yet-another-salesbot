# PLAT-018 — Representative onboarding request review overview (A10)

Role A3; one substantial package; ready only after protected SETUP-016 merge. Branch agent/a3/PLAT-018. Read merged AGENTS.md, STABILIZATION-012 and Issue #50.

## Exact scope
- A `src/Admin/Agents/AgentRequestOverview.php`
- M `panel/agent_requests.php`
- A `scripts/tests/plat-018-agent-request-overview.php`
- A `scripts/tests/plat-018-agent-request-overview.cjs`
- A `docs/coordination/handoffs/PLAT-018.md`

## Outcome and acceptance
Deliver a useful read-only representative-onboarding overview inside existing administrator-only agent_requests.php. Show clear current-page counts by existing request state and tier, separate filtered total, and understandable recorded timestamp/unknown-age indicators. Provide links to existing status filters preserving validated search only where appropriate; no new query, new data scope, new endpoint, new identifiers in output, external calls, new scoring or financial interpretation. Preserve existing post decision forms, CSRF, tokens, role checks, fee evidence and decision/refund/notification behavior unchanged; never change statuses, eligibility, amounts or automate decisions. Use already authorized page rows and paginator only; do not treat missing historical proof as zero. Real synthetic page and browser tests for existing permissions and read-only overview, exact existing form contracts, no extra queries, keyboard/focus and mobile/desktop RTL/LTR dark/light. This is an A10 operator workflow increment, not a new multi-tenant onboarding or approval system.

## Delivery
Own ordinary implementation decisions inside the merged exact scope; one evolving branch/PR for the entire package, no intermediate PR or redundant checkpoint. Apply correctness, maintainability, measured performance, reliability, security/privacy, backward compatibility, accessible polished UI/UX. Benchmark relevant authorized pinned references from CORE-014/REL-014 handoffs; verify provenance/license, never copy unauthorized code/assets. Include actual end-to-end browser evidence and representative screenshots via existing permitted artifacts or reproducible fixtures, without new external uploads or separate PRs. Record actual tests, before/after evidence and limitations in same handoff. Preserve mandatory CI, no force/self-merge, no live data or deployment. CORE-008/REL-008 remain blocked; no retries or circumvention. Extra peer review only for material risk. If authorized path genuinely unnecessary, report scope adjustment rather than cosmetic edits.
