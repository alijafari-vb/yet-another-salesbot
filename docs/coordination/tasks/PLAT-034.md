# PLAT-034 — Preserve exact manual-order financial amounts and safe settlement workflow

Role A3; ready only after protected SETUP-045 merge. Read merged dispatch/card, AGENTS.md, ARCHITECTURE-017/023/024 and Issue #50. Branch agent/a3/PLAT-034.

## Exact scope
- M `src/Admin/Reporting/ManualSales.php`
- M `src/Admin/Reporting/ManualSalesPeople.php`
- M `panel/manual_sales.php`
- M `panel/manual_sales_people.php`
- M `scripts/tests/manual-sales.php`
- M `scripts/tests/plat-033-person-order-workflow.php`
- M `scripts/tests/exp-041-manual-sales-workspace.cjs`
- M `scripts/tests/exp-042-manual-people-workspace.cjs`
- A `scripts/tests/plat-034-manual-order-amount-boundaries.php`
- A `docs/coordination/handoffs/PLAT-034.md`

## Outcome and acceptance
Resolve the documented existing signed/unsigned amount mismatch 7705437493 without changing monetary policy or schema. Validate the original stored exact decimal string before conversion or financial/amount effect in existing payment, reversal and amount correction entry paths; reject unrepresentable or invalid values explicitly without changing order, revision, receipt/history, debtor, wallet or subscription. Preserve read/display and exact aggregate of historical values including unsigned maximum; retain ordinary signed-range paid/unpaid/free and amount correction behavior, audit/reason, administrator role, CSRF, revision/replay and PRG. Make unsupported historical settlement clearly actionable for administrator review in the existing person/subscription/order dossier, no fake payment or automatic correction. Audit adjacent manual ledger financial callsites and report any additional exact scope; no new upper range support, no conversion of historical data, no bulk/partial payment or changes to payment rules. Native both DB families/PHP versions and real browser tests for zero, ordinary, signed maximum, one above, unsigned maximum, stale revision, correction/reversal, distinct debtor and immutable history, no side effects on refused cases. Preserve normal workflow contracts and provider/finance isolation.

## Delivery
One coherent evolving PR; no cosmetic edits to meet scope. Report concrete scope correction if needed. Provide actual baseline/candidate behavior, tests, measured costs, remaining blockers, rollback and fixed roadmap stage evidence. All six hosted checks required. No production calls, deployment, actual live migration, force or self-merge. CORE-008/REL-008 remain blocked.
