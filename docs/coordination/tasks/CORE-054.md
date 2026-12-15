# CORE-054 — Final integrated order and subscription acceptance

Role A1; ready only after protected SETUP-053 merge. Branch agent/a1/CORE-054. Read merged dispatch, AGENTS.md, ARCHITECTURE-017/031/032 and #50.

## Exact scope
- M `src/Admin/Reporting/ManualSaleProvisioning.php`
- M `src/Admin/Reporting/ManualSubscriptionRename.php`
- M `src/Admin/Telegram/Handlers/ManualSaleConversation.php`
- M `src/Services/Fulfillment/PaymentDelivery.php`
- M `src/Orders/Checkout/Settlement.php`
- M `src/Payments/Settlement/Confirmation.php`
- M `src/Payments/Fulfillment/Recovery.php`
- M `scripts/tests/manual-sales.php`
- M `scripts/tests/core-053-v1-journey.php`
- M `scripts/tests/core-052-installed-payment-writers.php`
- M `scripts/tests/core-050-paid-credential-boundaries.php`
- M `scripts/tests/core-044-rebecca-writer-integration.php`
- A `scripts/tests/core-054-v1-acceptance.php`
- A `docs/coordination/handoffs/CORE-054.md`

## Outcome and acceptance
Final ordinary product acceptance for manual sale, renewal, rename, purchase/payment/renewal, delivery, known failure and recovery under the existing contracts. Build a single coherent synthetic journey with exact order/receipt/price/debtor records and immutable subscription ID, compare independently sourced expected amounts and resulting records, preserve existing supported provider variants, demonstrate ordinary repeated user actions do not duplicate recorded effects, and exercise existing native regression fixtures. Correct concrete ordinary functional defects within the approved paths only, preserving existing financial semantics and authority; no new feature expansion, new storage/schema/policy, live provider, exploitation or adversarial reproduction. Distinguish unsupported or unresolved cases, record stop/go evidence and actual remaining release-critical items rather than inventing additional tasks. A1 owns these core paths, not inventory/reporting or UI. Coordinate expected outputs with A3/A4, use admitted interfaces.

## Delivery
One evolving PR, no routine micro-waves. Read current merged dispatch/card and AGENTS.md; exact path/status scope; preserve tests and ordinary contracts, document any concrete correction. Native PHP8.2/8.4 × both supported DBs where relevant, real benign synthetic browser/SQL fixtures, all six hosted checks, handoff with exact head and evidence. No workflow/guard edits, self-merge, force, live target actions or bypass. No new business/financial/schema/storage/access policy, adoption or ownership change. If a disallowed portion is encountered stop it; no evasion or reassignment. Escalate only concrete scope/owner decision blockers; complete independent ordinary work. Final V1 planning stage is not release authorization or a guarantee of release. Owner standing direction 7732551607 applies.
