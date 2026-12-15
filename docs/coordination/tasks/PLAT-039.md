# PLAT-039 — Inventory installed readiness and paid stock effect boundary

Role A3; ready only after protected SETUP-050 merge. Read merged dispatch/card, AGENTS.md, ARCHITECTURE-017/025/028/029 and Issue #50. Branch agent/a3/PLAT-039.

## Exact scope
- M `src/Services/Fulfillment/Inventory.php`
- M `src/Services/Fulfillment/PaymentDelivery.php`
- A `scripts/tests/plat-039-installed-stock-boundary.php`
- A `docs/coordination/handoffs/PLAT-039.md`
- M `src/Services/Fulfillment/InventoryProvisioning.php`
- M `src/Services/Fulfillment/Purchase.php`
- M `src/Services/Fulfillment/StockPresentation.php`
- M `src/Telegram/Handlers/ConfirmPurchase.php`
- M `src/Telegram/Handlers/ConfirmBulkPurchase.php`
- M `src/Api/Handlers/PurchaseHandler.php`
- M `scripts/tests/plat-037-rebecca-writer-coverage.php`
- M `scripts/tests/core-014-catalog-presentation.php`

## Outcome and acceptance
Follow admitted PLAT-038 and CORE-050/051: trace stock bootstrap calls (lookup/reserve/deliver/log/release and others) and upstream paid purchase dispatch. Keep legacy nonstaged stock contract and explicit existing installer/maintenance behavior; ordinary installed requests must not attempt existing stock DDL, and incomplete/incompatible schema must stop before new stock, financial or provider effects. Reuse verified existing schema definitions; no new tables/columns or policy. Staged Rebecca stock or uncertain prior payment effects hold exact original invoice for review, do not blindly refund, adopt, convert, move or repeat. Native real paid dispatch and inventory entry controls under DML-only grants, cold/partial/incompatible schema, prior uncertain and replay, legacy successful allocation and known refund/financial parity across both PHP and DB families; measure traces and latency. If safe removal requires separate installer/helper/entry changes outside scope, request minimum paths and evidence. Do not edit CORE-052 Checkout Settlement or other shared writer; preserve existing legacy regression fingerprints. External writers and ownership remain separate decisions.

## Expanded capability mandate
Expanded end-to-end capability: cover lookup, reserve, deliver, release, logging, conversion refusal, existing stock assignment and upstream paid entry plus Telegram single/bulk and API; harmonize typed unavailable/held result before fresh debit or stock/provider mutation. Extend admitted PLAT-037 tests and migrate your PLAT-038 additions into PLAT-039 for cold DML-only and partial schema, actual delivery and replay, legacy ordering/fingerprint, per-order stock/ledger and original identity. Preserve staged restrictions and no ownership/adoption or schema policy. Never alter expected legacy hash to hide regression. A1 owns payment fulfillment internals and Checkout Settlement.

## SETUP-051 consolidated correction
Scope amendment: A1 exclusively owns scripts/tests/plat-038-staged-stock-boundaries.php to repair installed schema and lease fixtures. Preserve your old PR head 82f8ba0b01f7c936749489d3eac5a58f5865642f as evidence; remove that path from your active diff (restore to current base), migrate your genuine added partial-schema/trace/handler coverage into the authorized PLAT-039 fixture (not duplicated cosmetic changes). Address hosted CORE-014 catalog stock regression: legacy synthetic SQLite fixture lacks the real MySQL installed schema/metadata. Preserve catalog assertions and use a representative native stock schema fixture or narrowly scoped fixture adapter for read-only metadata contract; do not make production validation pass for unsupported DBs or weaken strict checks, do not change expected offer/price/ordering to mask failure. Coordinate typed internal purchase eligibility seam with A1, prepare independent stock work and local combined candidate while CORE-052 is reviewed; no overlapping writes and no claim actual drift fixed until actual A1 seam is merged and PLAT-039 synchronized. Then wire paid preflight into locked boundary with exact locked payment/checkout/record (no stale reread), verify/pin invoice, panel and installed stock definition in same transaction, no provider I/O. Require actual drift schedule zero new checkout/ledger/stock/provider effects, preserve legitimate legacy mixed debit and known single refund; all six fresh checks, real matrix. Do not merge before CORE-052 and this gate closes.

## Delivery
One evolving PR per role for the full capability package, with concise acceptance checklist and evidence handoff (feature IDs, baseline/candidate behavior, remaining target gaps). Work independently from pinned admitted base, no interim PRs or routine waits. Run focused tests during implementation and all required checks on final head. Revise on concrete correctness, security, material performance or acceptance failures. Preserve PHP 8.2/8.4 and both DB families; deterministic positive/negative/boundary/parity and measured cost, real synthetic browser evidence for UI when applicable. Reuse admitted code and permitted pinned references with license/provenance; no unauthorized copying. No workflow edits, production data, live schema, deployment, provider calls, force or self-merge. Existing CORE-008/REL-008 blocked: do not retry/circumvent. No cosmetic changes to satisfy exact scope; ask A5 for a specific scope correction if genuinely needed. Do not mark an entire roadmap feature complete without its acceptance evidence. All six hosted checks required. Report actual rollback evidence and remaining blockers.
