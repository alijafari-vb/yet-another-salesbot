# PLAT-019 — User directory role and filter navigation (A09/A10)

Role A3; ready only after protected SETUP-017 merge. Branch agent/a3/PLAT-019. Read merged AGENTS.md, STABILIZATION-013 and Issue #50.

## Exact scope
- A `src/Admin/Users/UserDirectoryView.php`
- M `panel/users.php`
- A `scripts/tests/plat-019-user-directory-view.php`
- A `scripts/tests/plat-019-user-directory-view.cjs`
- A `docs/coordination/handoffs/PLAT-019.md`

## Outcome and acceptance
Deliver an actionable directory navigation improvement in existing users.php: distinguish global summary metrics from current filtered results, show active role/status/search context, offer individual clear controls and an explicit reset preserving the documented meaning of each existing filter, and make existing role and debt views easy to locate. Use only already available validated variables and existing routes; preserve original summary card targets, listing data, user links and permissions. Do not add balance/debt math, disclose any new user fields, change user roles or access, add queries or mutations, or implement tenant isolation. Test combinations, encoded search, empty/error, role gating, exact existing query behavior and no additional requests. Actual browser evidence including keyboard and responsive RTL/LTR light/dark. Partial A09/A10 operator navigation only.

## Delivery
Own routine implementation decisions within merged exact scope; one evolving branch/PR for the entire package, no intermediate PR or redundant checkpoint. Apply correctness, maintainability, measured performance, reliability, security/privacy, backward compatibility, accessible polished UI/UX. Benchmark relevant authorized pinned references from CORE-014/REL-014 handoffs; verify provenance/license, never copy unauthorized code/assets. Include actual end-to-end browser evidence and representative screenshots via existing permitted artifacts or reproducible fixtures, without new external uploads or separate PRs. Record actual tests, before/after evidence and limitations in same handoff. Preserve mandatory CI, no force/self-merge, no live data or deployment. CORE-008/REL-008 remain blocked; no retries or circumvention. Extra peer review only for material risk. If authorized path genuinely unnecessary, report scope adjustment rather than cosmetic edits.
