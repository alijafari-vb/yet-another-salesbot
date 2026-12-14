# CORE-051 — Remove request-time fulfillment bootstrap DDL on installed payment paths

Role A1; ready only after protected SETUP-049 merge. Read merged dispatch/card, AGENTS.md, ARCHITECTURE-017/025/027/028 and Issue #50. Branch agent/a1/CORE-051.

## Exact scope
- M `src/Payments/Fulfillment/Schema.php`
- M `src/Payments/Fulfillment/Claims.php`
- M `scripts/tests/core-050-paid-credential-boundaries.php`
- A `scripts/tests/core-051-installed-payment-bootstrap.php`
- A `docs/coordination/handoffs/CORE-051.md`

## Outcome and acceptance
Reproduce the existing cold-start ensureSchema call from Claims::claim/begin (request 7715157735). Separate read-only installed schema verification from explicit existing installation/maintenance DDL; do not introduce new tables, columns or migration policy. Establish exact existing table/index/column requirements with no DDL from ordinary installed payment requests, including a fresh worker and denied DDL privileges. Fail closed on absent, incomplete, drifted or inaccessible schema before wallet, checkout, provider or settlement effects; do not silently repair in request path or weaken lease/typed claim. Preserve existing explicit installer behavior and legacy payment contract; if callers or installer outside scope need changes, record exact scope request rather than edit. Exercise actual claim/begin and paid dispatcher, replay, competing claim, wrong identity, missing/partial table, fresh process and permission denial on PHP 8.2/8.4 with both native DBs. Compare DDL/DML traces, financial/provider parity and latency, document safe rollback and remaining schema writers.

## Delivery
One evolving PR per role for the full capability package, with concise acceptance checklist and evidence handoff (feature IDs, baseline/candidate behavior, remaining target gaps). Work independently from pinned admitted base, no interim PRs or routine waits. Run focused tests during implementation and all required checks on final head. Revise on concrete correctness, security, material performance or acceptance failures. Preserve PHP 8.2/8.4 and both DB families; deterministic positive/negative/boundary/parity and measured cost, real synthetic browser evidence for UI when applicable. Reuse admitted code and permitted pinned references with license/provenance; no unauthorized copying. No workflow edits, production data, live schema, deployment, provider calls, force or self-merge. Existing CORE-008/REL-008 blocked: do not retry/circumvent. No cosmetic changes to satisfy exact scope; ask A5 for a specific scope correction if genuinely needed. Do not mark an entire roadmap feature complete without its acceptance evidence. All six hosted checks required. Report actual rollback evidence and remaining blockers.
