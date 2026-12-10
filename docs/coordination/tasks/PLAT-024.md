# PLAT-024 — Connection guide library discovery and content evidence (existing platform)

Role A3; ready only after protected SETUP-020 merge. Branch agent/a3/PLAT-024. Read merged AGENTS.md, STABILIZATION-016 and Issue #50.

## Exact scope
- A `src/Admin/Web/Pages/GuideDirectoryView.php`
- M `panel/guides.php`
- A `scripts/tests/plat-024-guide-directory.php`
- A `scripts/tests/plat-024-guide-directory.cjs`
- A `docs/coordination/handoffs/PLAT-024.md`

## Outcome and acceptance
Improve existing connection guide library only: explicit search, filtered total vs page counts, current-page local category or content-type discovery using existing displayed fields and presence of recorded media/download links, stable original order, clear reset and empty/read-error states. Presence is not verification of content or link availability. Preserve existing server search, pagination, edit identity/return links, access checks, form and revision contracts, and queries. No rendering hidden media URL/content in list, no fetching/opening media or checking links, no mutation or new data fields. Test synthetic real page and browser parity for encoded names, independent local filters and server search, no added requests, duplicate-like names, error/empty, role boundaries and mobile/desktop RTL/LTR themes. No real guides or mutations.

## Delivery
Own routine implementation decisions within merged exact scope; one evolving branch/PR for the entire package, no intermediate PR or redundant checkpoint. Apply correctness, maintainability, measured performance, reliability, security/privacy, backward compatibility, accessible polished UI/UX. Benchmark relevant authorized pinned references from CORE-014/REL-014 handoffs; verify provenance/license, never copy unauthorized code/assets. Include actual end-to-end browser evidence and representative screenshots via existing permitted artifacts or reproducible fixtures, without new external uploads or separate PRs. Record actual tests, before/after evidence and limitations in same handoff. Preserve mandatory CI, no force/self-merge, no live data or deployment. CORE-008/REL-008 remain blocked; no retries or circumvention. Extra peer review only for material risk. If authorized path genuinely unnecessary, report scope adjustment rather than cosmetic edits.
