# PLAT-040 — Person, subscription and order dossier with exact read-only reconciliation

Role A3; ready only after protected SETUP-052 merge. Branch agent/a3/PLAT-040. Read merged dispatch, AGENTS.md, ARCHITECTURE-017/030/031 and #50.

## Exact scope
- M `src/Admin/Reporting/ManualSalesPeople.php`
- M `src/Admin/Reporting/ManualSales.php`
- M `src/Admin/Reporting/RebeccaInventory.php`
- M `src/Admin/Reporting/RebeccaClaimReview.php`
- M `scripts/tests/plat-030-manual-sales-people.php`
- M `scripts/tests/plat-032-rebecca-claim-review.php`
- M `scripts/tests/plat-034-manual-order-amount-boundaries.php`
- M `scripts/tests/plat-036-rebecca-effect-review.php`
- M `scripts/tests/plat-031-rebecca-inventory.php`
- A `scripts/tests/plat-040-v1-journey.php`
- A `docs/coordination/handoffs/PLAT-040.md`

## Outcome and acceptance
Complete daily-use backend projections for persons, subscriptions, individual orders, exact paid/outstanding totals and historical debtor versus current owner. Preserve unassigned, archived, uncertain and failed records with correct inclusion rules and explicit states; ensure filtering/search and stable identifiers, bounded read-only external inventory and existing review links. Reconcile global/person/subscription/order totals against existing authoritative rows without introducing editable totals or changing settlement semantics. Exercise multiple owners/orders, reassignment, price/receipt history, large decimal values, legacy missing mappings, ambiguous provider binding, pagination and existing normal actions in synthetic native fixtures. Keep existing APIs compatible; A4 can use existing stable contracts, record additive read-only projections only where needed and provide fixture evidence. No adoption, move/stock ownership, schema changes, new financial policy, account inference or live provider action. A3 owns these reporting models, not UI or migration.

## Delivery
One coherent evolving PR per role, finish independent subgoals and focus on real daily-use capability rather than micro tasks. Read admitted code/AGENTS.md and exact merged task card. Preserve existing behavior and test expectations unless a documented authorized correction requires change; no cosmetic edits to fill scope. Exact path/status, PHP8.2/8.4 and both DB families where relevant, real synthetic fixtures, all six hosted checks, handoff with feature stage, actual before/after evidence and remaining gaps. No workflow/guard changes, live customer data, live migration/deploy/release, new financial/schema/storage/access policy, adoption or ownership change, force/self-merge. Existing CORE-008/REL-008 remain blocked; no bypass. Ask A5 only for a concrete blocker/necessary exact scope correction. Owner standing direction 7732551607 applies. Stage 2 is a planning package, not a guarantee of V1 release.
