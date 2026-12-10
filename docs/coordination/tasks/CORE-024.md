# CORE-024 — Report context and drill-down continuity (C05/D05 adjacent)

Role A1; ready only after protected SETUP-020 merge. Branch agent/a1/CORE-024. Read merged AGENTS.md, STABILIZATION-016 and Issue #50.

## Exact scope
- A `src/Admin/Reporting/ReportViewContext.php`
- M `panel/reports.php`
- A `scripts/tests/core-024-report-context.php`
- A `scripts/tests/core-024-report-context.cjs`
- A `docs/coordination/handoffs/CORE-024.md`

## Outcome and acceptance
Improve existing reporting workflow, not financial computation: explicitly show resolved report kind, time range, group and dimension, and distinguish aggregate view from paginated evidence records. Preserve existing links/CSV semantics and scope, and provide context-preserving return from record view using already validated filters and existing routes. Separate unavailable and empty results; no misleading zero for missing evidence. Cohorts must remain aggregate-only; no new detail/export or user data. Preserve all amount, currency, rate, count and trend calculations, SQL, date validation, permissions, existing downloads and response contracts. No new query, reporting metric, monetary policy, or production export. Synthetic real-page/browser parity including all applicable tabs, filters and record paging, aggregate-only denial, empty/error, keyboard, mobile/desktop RTL/LTR light/dark. Partial reporting increment, not profit accounting or cohort completion.

## Delivery
Own routine implementation decisions within merged exact scope; one evolving branch/PR for the entire package, no intermediate PR or redundant checkpoint. Apply correctness, maintainability, measured performance, reliability, security/privacy, backward compatibility, accessible polished UI/UX. Benchmark relevant authorized pinned references from CORE-014/REL-014 handoffs; verify provenance/license, never copy unauthorized code/assets. Include actual end-to-end browser evidence and representative screenshots via existing permitted artifacts or reproducible fixtures, without new external uploads or separate PRs. Record actual tests, before/after evidence and limitations in same handoff. Preserve mandatory CI, no force/self-merge, no live data or deployment. CORE-008/REL-008 remain blocked; no retries or circumvention. Extra peer review only for material risk. If authorized path genuinely unnecessary, report scope adjustment rather than cosmetic edits.
