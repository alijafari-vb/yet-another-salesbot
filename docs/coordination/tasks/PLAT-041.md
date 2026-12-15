# PLAT-041 — Final person, order and stock business reconciliation

Role A3; ready only after protected SETUP-053 merge. Branch agent/a3/PLAT-041. Read merged dispatch, AGENTS.md, ARCHITECTURE-017/031/032 and #50.

## Exact scope
- M `src/Admin/Reporting/ManualSalesPeople.php`
- M `src/Admin/Reporting/ManualSales.php`
- M `src/Admin/Reporting/RebeccaInventory.php`
- M `src/Admin/Reporting/RebeccaClaimReview.php`
- M `src/Services/Fulfillment/Inventory.php`
- M `src/Services/Fulfillment/InventoryProvisioning.php`
- M `src/Services/Fulfillment/Purchase.php`
- M `src/Services/Fulfillment/StockPresentation.php`
- M `scripts/tests/plat-040-v1-journey.php`
- M `scripts/tests/plat-039-installed-stock-boundary.php`
- M `scripts/tests/plat-034-manual-order-amount-boundaries.php`
- M `scripts/tests/plat-036-rebecca-effect-review.php`
- M `scripts/tests/core-014-catalog-presentation.php`
- A `scripts/tests/plat-041-v1-acceptance.php`
- A `docs/coordination/handoffs/PLAT-041.md`

SETUP-055 adds only the existing SQLite catalog fixture to correct ordinary fixture parity with installed stock eligibility. Preserve existing assertions, public captures, pricing comparisons and unsuitable-stock controls; no changes to production rules or other acceptance criteria.

## Outcome and acceptance
Final ordinary business acceptance of person > subscription > individual order, active/retained/assigned/unassigned exact financial projections, historical debtor vs current owner, receipts and price history, bounded inventory and purchase/stock behavior. Use existing synthetic data and native fixtures to compare independent original-row totals and original IDs across normal sale/renewal/receipt/archival and normal in-stock/known-empty flows. Validate final daily-use read contracts against stage-2 UI and installed legacy workflow; fix concrete ordinary functional defects only within scope, retain existing legacy parity and no new ownership, adoption, policy, storage/schema, external or target actions. No adversarial reproduction. A3 owns reporting and stock models, not core checkout, payment delivery, UI or migration. Document exact acceptance coverage and remaining genuine business decisions.

## Delivery
One evolving PR, no routine micro-waves. Read current merged dispatch/card and AGENTS.md; exact path/status scope; preserve tests and ordinary contracts, document any concrete correction. Native PHP8.2/8.4 × both supported DBs where relevant, real benign synthetic browser/SQL fixtures, all six hosted checks, handoff with exact head and evidence. No workflow/guard edits, self-merge, force, live target actions or bypass. No new business/financial/schema/storage/access policy, adoption or ownership change. If a disallowed portion is encountered stop it; no evasion or reassignment. Escalate only concrete scope/owner decision blockers; complete independent ordinary work. Final V1 planning stage is not release authorization or a guarantee of release. Owner standing direction 7732551607 applies.
