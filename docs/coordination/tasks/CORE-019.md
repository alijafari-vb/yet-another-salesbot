# CORE-019 — Financial request review navigation and clear triage (C04/C02)

Role A1; ready only after protected SETUP-017 merge. Branch agent/a1/CORE-019. Read merged AGENTS.md, STABILIZATION-013 and Issue #50.

## Exact scope
- A `src/Admin/Web/Pages/FinancialRequestReviewView.php`
- M `panel/cancelService.php`
- A `scripts/tests/core-019-financial-request-review.php`
- A `scripts/tests/core-019-financial-request-review.cjs`
- A `docs/coordination/handoffs/CORE-019.md`

## Outcome and acceptance
Improve the existing financial request archive into a practical review workflow: explicit review destination labels per existing row kind and status, quick links to the existing receipt and refund filters with correct existing validated filter semantics, and clear current-page counts by available review destination (including no existing web review path). Reuse the current row fields and destinations, preserve table ordering, all current links, forms, deletion eligibility, role boundaries and search/date/status/pagination behavior. Do not infer settlement, refund eligibility or new monetary values; no changes to payment or refund handlers, mutation logic, data queries or external calls. Synthetic page and browser tests prove unchanged SQL, form contracts and destination identity; test missing/unknown cases, keyboard, mobile, desktop, RTL/LTR and light/dark. Partial C04/C02 operator increment only.

## Delivery
Own routine implementation decisions within merged exact scope; one evolving branch/PR for the entire package, no intermediate PR or redundant checkpoint. Apply correctness, maintainability, measured performance, reliability, security/privacy, backward compatibility, accessible polished UI/UX. Benchmark relevant authorized pinned references from CORE-014/REL-014 handoffs; verify provenance/license, never copy unauthorized code/assets. Include actual end-to-end browser evidence and representative screenshots via existing permitted artifacts or reproducible fixtures, without new external uploads or separate PRs. Record actual tests, before/after evidence and limitations in same handoff. Preserve mandatory CI, no force/self-merge, no live data or deployment. CORE-008/REL-008 remain blocked; no retries or circumvention. Extra peer review only for material risk. If authorized path genuinely unnecessary, report scope adjustment rather than cosmetic edits.
