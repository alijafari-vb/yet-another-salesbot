# PLAT-033 — Integrated person-subscription-order management workflow

Role A3; ready only after protected SETUP-044 merge. Read merged dispatch/card, AGENTS.md, ARCHITECTURE-017/022/023 and Issue #50. Branch agent/a3/PLAT-033.

## Exact scope
- M `panel/manual_sales.php`
- M `panel/manual_sales_people.php`
- M `src/Admin/Reporting/ManualSalesPeople.php`
- M `scripts/tests/exp-041-manual-sales-workspace.php`
- M `scripts/tests/exp-041-manual-sales-workspace.cjs`
- M `scripts/tests/exp-042-manual-people-workspace.php`
- M `scripts/tests/exp-042-manual-people-workspace.cjs`
- M `scripts/tests/plat-030-manual-sales-people.php`
- A `scripts/tests/plat-033-person-order-workflow.php`
- A `docs/coordination/handoffs/PLAT-033.md`

## Outcome and acceptance
Deliver the owner-approved person > subscriptions > orders workflow from actual manual sales subscription/order detail and person dossier, not another isolated inventory screen. Integrate explicit existing initial person binding and individual historical delivered-order debtor assignment into the ordinary admin manual sale/renewal/debt-registration navigation (after existing operation completion only); use existing ManualSalesPeople methods and exact stable local IDs, one-time server-bound preview/confirmation with administrator/CSRF checks and safe PRG. Make it practical to create/select a person, attach multiple independently selected subscriptions, drill to each order and existing individual paid/unpaid settlement and return to the same dossier. Expose current person separately from historic debtor and outstanding vs settled order amounts; authoritative exact totals and unassigned/conflict/retired evidence, no automatic linkage from alias/name/phone/Telegram/current owner. Do not change provisioning, existing settlement/deletion rules, payment amounts, historical debtor assignments, ownership transfer, partial/bulk payments, or introduce new policy. No provider or financial mutation through new binding actions, no request DDL, no live data. Preserve optional-schema-unavailable behavior and prior UI/auth/wire contracts. Native and actual browser tests both engines, responsive RTL, stale/replay/concurrent/conflicting bindings, large exact amounts, mixed orders, settled/unsettled and source row parity. Link to existing authorized inventory review without enabling adoption. Independently demonstrate full real admin workflow on admitted base.

## Delivery
One coherent evolving PR; no cosmetic edits to meet scope. Report concrete scope correction if needed. Provide actual baseline/candidate behavior, tests, measured costs, remaining blockers, rollback and fixed roadmap stage evidence. All six hosted checks required. No production calls, deployment, actual live migration, force or self-merge. CORE-008/REL-008 remain blocked.
