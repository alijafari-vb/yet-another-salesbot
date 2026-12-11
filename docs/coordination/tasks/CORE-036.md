# CORE-036 — C05 administrator wallet accounting evidence report

Role A1; ready only after protected SETUP-031 merge. Branch agent/a1/CORE-036. Read AGENTS.md, ARCHITECTURE-001 through 011 and Issue #50 (roadmap baseline v1).

## Exact scope
- A `src/Admin/Reporting/WalletAccountingReport.php`
- M `src/Admin/Reporting/PanelReport.php`
- M `src/Admin/Reporting/ReportViewContext.php`
- M `panel/reports.php`
- M `panel/css/admin-workspace.css`
- M `scripts/tests/admin-workspace.php`
- A `scripts/tests/core-036-wallet-accounting-report.php`
- A `scripts/tests/core-036-wallet-accounting-report.cjs`
- A `docs/coordination/handoffs/CORE-036.md`

## Outcome and acceptance
Deliver a real, administrator-only, aggregate wallet accounting evidence tab in the existing admin reports, reusing CORE-034 category allowlist, exact recorded-movement semantics and signed decimal arithmetic without weakening the offline CLI's read-only grant requirement. Selected bounded period and explicit exclusive observation cutoff; exact positive credits/debits, signed net recorded movement, counts by allowlisted category, unknown labels collapsed, missing/malformed balance-after and movement evidence, known empty vs unavailable vs partial/over-limit. Use existing legacy schema and timestamp provenance, no inferred unit conversion, no per-customer data, raw descriptions, order IDs, arbitrary categories or personal details. Exact grouping/formatting of large decimal strings (do not use current float display for this tab). Admin authorization before any new reads, no export/record drilldown, new writes or policy. Bound aggregate work, withhold totals if row bound exceeded, no partial totals presented as complete. Use existing read-only evidence patterns, preserve all old tabs, payment CSV and role/action/POST behavior. Native tests on both engines, independent exact oracle including >JS safe integer and aggregate >64-bit, period boundaries/invalid values/unknown categories, SQL budget and paired plans/timing, actual route and keyboard across responsive themes/directions, forged access/export denied. Clearly label recorded legacy units, no opening/closing balance, full reconciliation, cost, profit or authoritative accounting claim. Remaining C05 adoption requires verified sources, chart of accounts and policies.

## Delivery
One evolving PR per role for the full capability package, with concise acceptance checklist and evidence handoff (feature IDs, baseline/candidate behavior, remaining target gaps). Work independently from pinned admitted base, no interim PRs or routine waits. Run focused tests during implementation and all required checks on final head. Revise on concrete correctness, security, material performance or acceptance failures. Preserve PHP 8.2/8.4 and both DB families; deterministic positive/negative/boundary/parity and measured cost, real synthetic browser evidence for UI. Reuse admitted code and permitted pinned references with license/provenance; no unauthorized copying. No workflow edits, production data, live schema, deployment, provider calls, force or self-merge. Existing CORE-008/REL-008 blocked: do not retry/circumvent. No cosmetic changes to satisfy exact scope; ask A5 for a specific scope correction if genuinely needed. Do not mark an entire roadmap feature complete without its acceptance evidence.
