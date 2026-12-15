# CORE-052 — Complete installed-only verification across payment runtime writers

Role A1; ready only after protected SETUP-050 merge. Read merged dispatch/card, AGENTS.md, ARCHITECTURE-017/025/028/029 and Issue #50. Branch agent/a1/CORE-052.

## Exact scope
- M `src/Orders/Checkout/Settlement.php`
- M `src/Payments/Settlement/Confirmation.php`
- M `src/Payments/Fulfillment/Recovery.php`
- M `src/Cron/Services/CryptoCheck.php`
- M `src/Cron/Jobs/CroncardJob.php`
- A `scripts/tests/core-052-installed-payment-writers.php`
- A `docs/coordination/handoffs/CORE-052.md`
- M `src/Payments/Fulfillment/Schema.php`
- M `src/Payments/Fulfillment/Claims.php`
- M `src/Payments/Fulfillment/Store.php`
- M `src/Payments/Fulfillment/Settlement.php`
- M `scripts/tests/core-051-installed-payment-bootstrap.php`
- M `scripts/tests/core-050-paid-credential-boundaries.php`
- M `scripts/tests/core-044-rebecca-writer-integration.php`
- M `scripts/tests/core-049-rebecca-paid-presentation.php`
- M `scripts/tests/plat-038-staged-stock-boundaries.php`

## Outcome and acceptance
Resolve CORE-051 scope request 7716325915: replace runtime compatibility bootstrap at the remaining five files (both CryptoCheck sites) with the admitted installed-only verification contract, pinned inside the effect transaction where needed. Cold worker, incomplete/drifted or inaccessible installed journal/report/index must fail closed before financial, provider, claim, status or checkout effects; preserve exact operation identity, typed outcomes, leases, known single refund/credit and safe replay; no new schema or financial policy. Preserve explicit installer/maintenance DDL; do not remove existing compatibility API or edit outside scope. Native PHP8.2/8.4 MariaDB/MySQL actual entry coverage for checkout, confirmation, recovery, crypto and card cron, DML-only grant, denied DDL, incomplete tables, existing effects, positive and negative parity, query counts and timing. If a necessary schema helper or caller is outside scope, request exact expansion with failing evidence; no blind change. Coordinate read-only with PLAT-039; A3 owns Inventory and PaymentDelivery, no overlapping writes.

## Expanded capability mandate
Expanded complete lifecycle: consolidate installed-schema checks and transactional metadata pinning in the shared Schema/Store boundary; verify claim/begin/confirmation/settlement/recovery and cron writer consistency, original report identity, lease fencing, ledger/credit parity and no retry on unknown effect. Extend existing CORE-050/051 native fixtures alongside the new CORE-052 fixture, compare prior behavior and DML/DDL counts. Avoid duplicated per-caller logic. Keep existing install DDL separate and preserve no-new-schema policy. A3 owns service stock and paid delivery; A4 owns ManualCrypto and receipt/UI. Read other roles freely; coordinate interfaces against admitted contracts.

## SETUP-051 consolidated correction
Scope amendment: A1 alone owns the three regression fixtures listed above, including the transferred PLAT-038 fixture. Correct setup only: install existing definitions/index, bind actual original report/operation/lease as applicable; preserve original test assertions and no-DDL/unknown-effect/finance guards. Do not copy A3-only fixture code depending on unadmitted stock APIs. Independently demonstrate the existing assertion passes and verify the full suite. Also implement a backward-compatible internal transaction-local purchase eligibility seam for A3's paid dispatcher (e.g. optional callable parameter to gateFulfillment, default preserves admitted behavior). Invoke only for the owned purchase path after exact payment/report/journal/checkout locking before reserveDiscount/debit/credit/refund; pass locked payment/checkout/record and existing attempt phase; false/uncertain or exception returns typed review without effects. No user-controlled callback or provider I/O in transaction. Independent native test uses deterministic synthetic callback refusal/drift and legacy success. A1 must not depend on unadmitted PLAT-039 functions; post exact agreed signature to #50. Admit CORE-052 first with all six fresh checks, then A3 integrates against actual merged seam. Preserve existing legacy late-gateway and staged renewal handling. No policy changes.

## Delivery
One evolving PR per role for the full capability package, with concise acceptance checklist and evidence handoff (feature IDs, baseline/candidate behavior, remaining target gaps). Work independently from pinned admitted base, no interim PRs or routine waits. Run focused tests during implementation and all required checks on final head. Revise on concrete correctness, security, material performance or acceptance failures. Preserve PHP 8.2/8.4 and both DB families; deterministic positive/negative/boundary/parity and measured cost, real synthetic browser evidence for UI when applicable. Reuse admitted code and permitted pinned references with license/provenance; no unauthorized copying. No workflow edits, production data, live schema, deployment, provider calls, force or self-merge. Existing CORE-008/REL-008 blocked: do not retry/circumvent. No cosmetic changes to satisfy exact scope; ask A5 for a specific scope correction if genuinely needed. Do not mark an entire roadmap feature complete without its acceptance evidence. All six hosted checks required. Report actual rollback evidence and remaining blockers.
