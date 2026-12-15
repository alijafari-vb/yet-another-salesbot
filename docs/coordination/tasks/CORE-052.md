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

## Outcome and acceptance
Resolve CORE-051 scope request 7716325915: replace runtime compatibility bootstrap at the remaining five files (both CryptoCheck sites) with the admitted installed-only verification contract, pinned inside the effect transaction where needed. Cold worker, incomplete/drifted or inaccessible installed journal/report/index must fail closed before financial, provider, claim, status or checkout effects; preserve exact operation identity, typed outcomes, leases, known single refund/credit and safe replay; no new schema or financial policy. Preserve explicit installer/maintenance DDL; do not remove existing compatibility API or edit outside scope. Native PHP8.2/8.4 MariaDB/MySQL actual entry coverage for checkout, confirmation, recovery, crypto and card cron, DML-only grant, denied DDL, incomplete tables, existing effects, positive and negative parity, query counts and timing. If a necessary schema helper or caller is outside scope, request exact expansion with failing evidence; no blind change. Coordinate read-only with PLAT-039; A3 owns Inventory and PaymentDelivery, no overlapping writes.

## Delivery
One evolving PR per role for the full capability package, with concise acceptance checklist and evidence handoff (feature IDs, baseline/candidate behavior, remaining target gaps). Work independently from pinned admitted base, no interim PRs or routine waits. Run focused tests during implementation and all required checks on final head. Revise on concrete correctness, security, material performance or acceptance failures. Preserve PHP 8.2/8.4 and both DB families; deterministic positive/negative/boundary/parity and measured cost, real synthetic browser evidence for UI when applicable. Reuse admitted code and permitted pinned references with license/provenance; no unauthorized copying. No workflow edits, production data, live schema, deployment, provider calls, force or self-merge. Existing CORE-008/REL-008 blocked: do not retry/circumvent. No cosmetic changes to satisfy exact scope; ask A5 for a specific scope correction if genuinely needed. Do not mark an entire roadmap feature complete without its acceptance evidence. All six hosted checks required. Report actual rollback evidence and remaining blockers.
