# CORE-056 — Recorded commercial evidence adapters for existing order and quote contracts

Role A1; ready only after protected SETUP-057 merge. Branch agent/a1/CORE-056. Read merged dispatch, AGENTS.md, ARCHITECTURE-033/034 and #50.

## Exact scope
- A `src/Orders/Accounting/CommercialRecordedEvidence.php`
- A `scripts/tests/core-056-recorded-commercial-evidence.php`
- A `docs/coordination/handoffs/CORE-056.md`

## Deliverable
Compose the admitted CORE-055 evidence inspectors with actual already-authorized quote, checkout, payment and journal source records from the existing runtime contracts. Provide a deterministic read-only adapter for exact original IDs, scope, dated observations and documented units; prove the mappings against actual synthetic native source rows, including fixed/custom quote, mixed funding, original payment reference, missing and contradictory rows, historical price revisions, refund observations and cost inputs only where independently evidenced. A missing or ambiguous source yields unknown/conflict, not a guessed stage or cost. Do not select new price authority, discount precedence, refund eligibility/destination or accounting recognition; do not mutate checkout, wallet or provider, change schema or add an endpoint. Deliver stable consumer examples for A3/A4, independent original-row oracle, repeat-read parity and applicable four native combinations. Include concrete unresolved authority choices with evidence; no invented costs.

## Acceptance
One evolving PR, substantive native regression and handoff, exact scope and all six hosted checks. Preserve all existing valuable behavior; independently complete safe subgoals. Record actual runs and unresolved evidence, no cosmetic edits. No self-merge, force, guard/workflow changes, production access, real data, new financial/authorization policy or release. Escalate only concrete missing scope or owner decisions. No claim of operational release from synthetic evidence.
