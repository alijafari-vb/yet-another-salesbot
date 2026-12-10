# CORE-011 — Legacy plan label compatibility fixtures

Role A1; priority 1; ready only after protected SETUP-009 merge. Fresh latest integration/next; branch agent/a1/CORE-011. Read merged AGENTS.md, STABILIZATION-005 and Issue #50.

## Exact scope
- A `scripts/tests/core-011-plan-label.php`
- A `docs/coordination/handoffs/CORE-011.md`

## Task and acceptance
Exercise existing PlanLabel read/display helpers with synthetic rows: fixed/custom/trial, missing vs zero, fractional traffic, explicit vs legacy units, unknown and malformed input, Unicode and escaped display. Capture actual current outputs; distinguish observation from intended policy. Do not invent historical units, redefine unlimited, alter prices or change product source. Identify discrepancies with CORE-009 as decision/evidence, not new implementation authorization. Run on available PHP 8.2/8.4 and report exact commands, limitations and any observed failure. Do not resume or reassign CORE-008.

## Delivery
Record exact SHA, actual commands/results, source evidence, limitations and follow-up. Run trusted base scope guard and diff check; no cosmetic edits to meet guard. Publish one PR with READY_FOR_A5_REVIEW or BLOCKED and report unresolved items directly in Issue #50. No scope expansion, polling, self-merge or production deployment.
