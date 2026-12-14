# PLAT-038 — Fail closed at staged stock purchase entry and settlement boundaries

Role A3; ready only after protected SETUP-049 merge. Read merged dispatch/card, AGENTS.md, ARCHITECTURE-017/025/027/028 and Issue #50. Branch agent/a3/PLAT-038.

## Exact scope
- M `src/Services/Fulfillment/Purchase.php`
- M `src/Services/Fulfillment/InventoryProvisioning.php`
- M `src/Telegram/Handlers/ConfirmBulkPurchase.php`
- M `src/Telegram/Handlers/ConfirmPurchase.php`
- M `src/Api/Handlers/PurchaseHandler.php`
- A `scripts/tests/plat-038-staged-stock-boundaries.php`
- A `docs/coordination/handoffs/PLAT-038.md`

## Outcome and acceptance
Address PLAT-037 P0 request 7715073574: gate staged Rebecca national-stock direct settlement and actual bulk, single and Mini App entry points before fresh wallet debit, stock reservation, provider mutation or misleading success. Direct helpers must independently fail closed for staged or unverified identity as appropriate; prior uncertain funded/reserved effects stay held for exact original invoice review, never blindly refund, adopt, convert or retry. Preserve nonstaged stock and ordinary purchase flows, exact payment/debtor history and existing typed paid refusal rules from CORE-050. No new stock ownership, move policy, financial rules, schema or request DDL; if upstream paid dispatch or other shared writer needs change, request distinct scope (do not edit A1 files). Native PHP/DB matrix with actual entry point or clearly scoped fixture, bulk partial failure, single/API, competing lease, stale alias, prior effect, legacy success, exact stock/wallet/provider trace parity and measured cost; document unresolved external writer/ownership gates. No live calls.

## Delivery
One evolving PR per role for the full capability package, with concise acceptance checklist and evidence handoff (feature IDs, baseline/candidate behavior, remaining target gaps). Work independently from pinned admitted base, no interim PRs or routine waits. Run focused tests during implementation and all required checks on final head. Revise on concrete correctness, security, material performance or acceptance failures. Preserve PHP 8.2/8.4 and both DB families; deterministic positive/negative/boundary/parity and measured cost, real synthetic browser evidence for UI when applicable. Reuse admitted code and permitted pinned references with license/provenance; no unauthorized copying. No workflow edits, production data, live schema, deployment, provider calls, force or self-merge. Existing CORE-008/REL-008 blocked: do not retry/circumvent. No cosmetic changes to satisfy exact scope; ask A5 for a specific scope correction if genuinely needed. Do not mark an entire roadmap feature complete without its acceptance evidence. All six hosted checks required. Report actual rollback evidence and remaining blockers.
