# PLAT-037 — Inventory and test existing-account writer coverage before adoption

Role A3; ready only after protected SETUP-048 merge. Read merged dispatch/card, AGENTS.md, ARCHITECTURE-017/025/026/027 and Issue #50. Branch agent/a3/PLAT-037.

## Exact scope
- A `scripts/tests/plat-037-rebecca-writer-coverage.php`
- A `docs/coordination/handoffs/PLAT-037.md`

## Outcome and acceptance
Read-only audit and executable disposable inventory/regression of all relevant existing-account writers: bulk and paid retry, trial issuance, stock and move, direct administration, standalone/cron and external interfaces. Trace actual entry points to exact panel/ID claim, common lease, durable unknown-effect journal, original-ID recovery and finance/debtor separation. Use source-grounded paths and native synthetic/loopback evidence for covered and uncovered cases, enumerate exact missing scopes and owner decisions; unknown/external paths remain unproved. Test concurrent writers and alias mismatch where existing harness permits; record actual reproduction rather than asserting coverage from grep. No runtime edits, adoption/transfer/stock activation, external calls or financial changes. Produce prioritized dependency-separated scope requests; no claims of adoption readiness.

## Delivery
One evolving PR per role for the full capability package, with concise acceptance checklist and evidence handoff (feature IDs, baseline/candidate behavior, remaining target gaps). Work independently from pinned admitted base, no interim PRs or routine waits. Run focused tests during implementation and all required checks on final head. Revise on concrete correctness, security, material performance or acceptance failures. Preserve PHP 8.2/8.4 and both DB families; deterministic positive/negative/boundary/parity and measured cost, real synthetic browser evidence for UI when applicable. Reuse admitted code and permitted pinned references with license/provenance; no unauthorized copying. No workflow edits, production data, live schema, deployment, provider calls, force or self-merge. Existing CORE-008/REL-008 blocked: do not retry/circumvent. No cosmetic changes to satisfy exact scope; ask A5 for a specific scope correction if genuinely needed. Do not mark an entire roadmap feature complete without its acceptance evidence. All six hosted checks required. Report actual rollback evidence and remaining blockers.
