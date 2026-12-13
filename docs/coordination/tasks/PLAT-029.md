# PLAT-029 — V1 administrator user directory data minimization and display correctness

Role A3; ready only after protected SETUP-036 merge. Branch agent/a3/PLAT-029. Read AGENTS.md, ARCHITECTURE-001 through 016 and Issue #50.

## Exact scope
- M `src/Admin/Users/UserDirectory.php`
- M `panel/users.php`
- M `scripts/tests/plat-019-user-directory-view.php`
- M `scripts/tests/plat-019-user-directory-view.cjs`
- A `scripts/tests/plat-029-user-directory-projection.php`
- A `docs/coordination/handoffs/PLAT-029.md`
- M `scripts/tests/admin-ux-workflows.php` (synthetic fixture only: add username, number, affiliatescount columns and explicit original INSERT column list; preserve original seed values and assertions)

## Outcome and acceptance
Improve the actual existing installation-admin users directory. Replace SELECT * in UserDirectory::page with explicit minimum projection verified from all current callers, including fields needed by existing rows, profile links and tests; no new personal information exposure, export, cross-tenant access or role policy. Verify existing access before directory data reads. Preserve current summary, role/status/account filter semantics, exact username/phone/id search, ordering, pagination and profile navigation. Correct null or malformed display values and consistently HTML-escape identifiers and text in the existing list; avoid changing underlying identity, stored balances or financial rules. Preserve legitimate existing display values and report exact financial formatting gaps separately rather than alter currency policy. Keep the existing neutral read error/retry path, distinct empty result, and responsive keyboard accessibility. Extend the admitted PLAT-019 real browser fixture for explicit projection, synthetic unused private sentinel exclusion, existing role parity and read-failure detection, valid and malformed display data, all four responsive direction/theme layouts. Add a native PHP fixture for minimum projected columns, query count, bounded output, prior filter/ordering parity and no unauthorized reads; run on both DB/PHP families, compare projected results with pinned baseline and measure material cost. No new endpoints, mutations, schema migrations, session/access changes or provider calls. If existing callers require other columns, request exact scope adjustment rather than break compatibility.

## Scope correction
After SETUP-037 merge, use the additional fixture path only as specified above. No weakening regression assertions. Resume existing work; no restart of other tasks.

## Delivery
One evolving PR per role for the full capability package, with concise acceptance checklist and evidence handoff (feature IDs, baseline/candidate behavior, remaining target gaps). Work independently from pinned admitted base, no interim PRs or routine waits. Run focused tests during implementation and all required checks on final head. Revise on concrete correctness, security, material performance or acceptance failures. Preserve PHP 8.2/8.4 and both DB families; deterministic positive/negative/boundary/parity and measured cost, real synthetic browser evidence for UI. Reuse admitted code and permitted pinned references with license/provenance; no unauthorized copying. No workflow edits, production data, live schema, deployment, provider calls, force or self-merge. Existing CORE-008/REL-008 blocked: do not retry/circumvent. No cosmetic changes to satisfy exact scope; ask A5 for a specific scope correction if genuinely needed. Do not mark an entire roadmap feature complete without its acceptance evidence.
