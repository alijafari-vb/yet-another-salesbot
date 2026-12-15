# CORE-053 — Manual subscription lifecycle and stable identity for daily use

Role A1; ready only after protected SETUP-052 merge. Branch agent/a1/CORE-053. Read merged dispatch, AGENTS.md, ARCHITECTURE-017/030/031 and #50.

## Exact scope
- M `src/Admin/Reporting/ManualSaleProvisioning.php`
- M `src/Admin/Reporting/ManualSubscriptionRename.php`
- M `src/Admin/Telegram/Handlers/ManualSaleConversation.php`
- M `src/Services/Panels/Drivers/Rebecca.php`
- M `scripts/tests/manual-sales.php`
- M `scripts/tests/core-041-rebecca-id-read.php`
- M `scripts/tests/core-043-manual-subscription-rename.php`
- M `scripts/tests/core-044-rebecca-writer-integration.php`
- M `scripts/tests/plat-035-manual-historical-recovery.php`
- A `scripts/tests/core-053-v1-journey.php`
- A `docs/coordination/handoffs/CORE-053.md`

## Outcome and acceptance
Complete the ordinary existing manual sale, renewal, rename, recovery and delivery workflow as one coherent capability. Use the existing immutable local subscription and verified scoped decimal provider ID contracts; username remains mutable. Cover existing bound accounts and unambiguous supported compatibility behavior only, with synthetic provider responses. Preserve exact original order, historical debtor, payment and price records across rename/renewal, known failures, incomplete identity and repeat commands. Keep uncertain operations in review, no new financial rules, inferred ownership, adoption writer, live provider, or changes to account authorization. Verify positive and ordinary failure journeys through actual manual use cases and Telegram, legacy parity, PHP8.2/8.4 × both DBs, and document remaining target compatibility limitations. Coordinate read-only with A3 and A4, using admitted interfaces. A1 owns provisioning/rename/driver and Telegram manual conversation; A3 owns person and ledger projections, A4 owns web surfaces.

## Delivery
One coherent evolving PR per role, finish independent subgoals and focus on real daily-use capability rather than micro tasks. Read admitted code/AGENTS.md and exact merged task card. Preserve existing behavior and test expectations unless a documented authorized correction requires change; no cosmetic edits to fill scope. Exact path/status, PHP8.2/8.4 and both DB families where relevant, real synthetic fixtures, all six hosted checks, handoff with feature stage, actual before/after evidence and remaining gaps. No workflow/guard changes, live customer data, live migration/deploy/release, new financial/schema/storage/access policy, adoption or ownership change, force/self-merge. Existing CORE-008/REL-008 remain blocked; no bypass. Ask A5 only for a concrete blocker/necessary exact scope correction. Owner standing direction 7732551607 applies. Stage 2 is a planning package, not a guarantee of V1 release.
