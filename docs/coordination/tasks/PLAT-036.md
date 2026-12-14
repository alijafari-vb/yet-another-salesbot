# PLAT-036 — Integrate exact identity and unresolved-effect review for manual and external subscriptions

Role A3; ready only after protected SETUP-047 merge. Read merged dispatch/card, AGENTS.md, ARCHITECTURE-017/025/026 and Issue #50. Branch agent/a3/PLAT-036.

## Exact scope
- M `src/Admin/Reporting/RebeccaInventory.php`
- M `src/Admin/Reporting/RebeccaClaimReview.php`
- M `src/Admin/Reporting/RebeccaInventoryAdoption.php`
- M `panel/rebecca_inventory.php`
- M `panel/manual_sales.php`
- M `panel/manual_sales_people.php`
- M `scripts/tests/plat-031-rebecca-inventory.php`
- M `scripts/tests/plat-031-rebecca-inventory-workspace.php`
- M `scripts/tests/plat-031-rebecca-inventory-workspace.cjs`
- M `scripts/tests/plat-032-rebecca-claim-review.php`
- M `scripts/tests/plat-033-person-order-workflow.php`
- A `scripts/tests/plat-036-rebecca-effect-review.php`
- A `docs/coordination/handoffs/PLAT-036.md`

## Outcome and acceptance
Complete actionable administrator reconciliation of external accounts and historical local orders without enabling adoption. Integrate exact panel/ID claim, recorded manual/invoice owner, independent debtor, order/payment/renewal/rename and unresolved journal evidence into existing bounded inventory/claim and manual dossier routes, distinguish known observed vs absent/unverified/conflicting/retired and unresolved operations, never infer from alias or auto repair. Show precise evidence and safe existing review links for missing claim or old orders; no sensitive links/token/provider payloads. Query exact scoped IDs with bounded pagination and read-only local queries; remote reads only existing explicit inventory read action, no mutation or new provider call on local review. Missing/partial optional schema fail closed; no new write actions, adoption/transfer/stock/financial rules or request DDL. Actual PHP/native both engines and browser RTL tests with large IDs, mismatched panel/owner/alias, old unproved historical order, exact pending operation vs unrelated reference, historical debtor and amount, role and query/response cost. Report concrete remaining adoption writer closure gate, do not present a read-only review as completed adoption.

## Delivery
One coherent evolving PR; no cosmetic edits to meet scope. Report concrete scope correction if needed. Provide actual baseline/candidate behavior, tests, measured costs, remaining blockers, rollback and fixed roadmap stage evidence. All six hosted checks required. No production calls, deployment, actual live migration, force or self-merge. CORE-008/REL-008 remain blocked.
