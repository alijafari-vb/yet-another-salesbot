# PLAT-035 — Complete safe historical manual-order recovery and exact Telegram ledger workflow

Role A3; ready only after protected SETUP-046 merge. Read merged dispatch/card, AGENTS.md, ARCHITECTURE-017/024/025 and Issue #50. Branch agent/a3/PLAT-035.

## Exact scope
- M `src/Admin/Reporting/ManualSaleProvisioning.php`
- M `src/Admin/Reporting/ManualSales.php`
- M `src/Admin/Telegram/Handlers/ManualSaleConversation.php`
- M `panel/manual_sales.php`
- M `panel/manual_sales_people.php`
- M `scripts/tests/manual-sales.php`
- M `scripts/tests/plat-034-manual-order-amount-boundaries.php`
- M `scripts/tests/plat-033-person-order-workflow.php`
- M `scripts/tests/exp-041-manual-sales-workspace.cjs`
- A `scripts/tests/plat-035-manual-historical-recovery.php`
- A `docs/coordination/handoffs/PLAT-035.md`

## Outcome and acceptance
Complete remaining historical recovery amount preflight and Telegram exact display requested 7706734449. Trace every manual issue, verify, renewal/recovery, finalize and financial writer entry; prove exact persisted amount and eligibility before provider mutation or delivery/receipt projection for operations that require signed-range financial effects. Preserve already-paid historical state, no silent cast, no invented settlement, no automatic correction or new range/schema. Unknown result remains review with original exact order and stable account proof; retain existing CORE-047 shared lease and pending-effect behavior and PLAT-034 writePayment equality. Web and Telegram show full exact decimal amount, accurate outstanding/settled history, safe review explanation and no impossible action; keep ordinary role/CSRF/revision/PRG and provider/finance contracts. Test real native SQL and authenticated loopback before and after interrupted provider effects, historical unsigned maximum and signed-range boundaries, exact amount and debtor separation, one receipt and no duplicate provider mutation, existing paid/unpaid/free and renewal paths, actual web/Telegram fixtures and browser regression. No new business rules or production data; A3 exclusively owns manual provisioning this wave; coordinate read-only with A1.

## Delivery
One coherent evolving PR; no cosmetic edits to meet scope. Report concrete scope correction if needed. Provide actual baseline/candidate behavior, tests, measured costs, remaining blockers, rollback and fixed roadmap stage evidence. All six hosted checks required. No production calls, deployment, actual live migration, force or self-merge. CORE-008/REL-008 remain blocked.
