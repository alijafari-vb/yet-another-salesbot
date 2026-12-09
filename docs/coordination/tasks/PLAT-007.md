# PLAT-007 — Reject ambiguous signed Telegram query fields

Role A3; priority 1; A5 admission. Ready ONLY after protected SETUP-006 merge. Fresh latest integration/next; branch agent/a3/PLAT-007. Read STABILIZATION-003 and admitted dependencies.

## Exact scope
- M `src/Api/Runtime/Auth.php`
- A `scripts/tests/plat-007-auth-query.php`
- A `docs/coordination/handoffs/PLAT-007.md`

## Task and acceptance
Inspect parse_str normalization and signaturePayload for ambiguous decoded keys, repeated fields, bracket syntax and line-delimiter ambiguity. Fail closed on ambiguous/malformed raw query forms before verification; retain supported canonical signed fields, unknown unambiguous fields, UTF-8/percent/plus decoding, empty values, supported array input where safe and both contact signature modes, TTL and token shape. Do not invent a new signed protocol; document array boundary and compatibility, block if legitimate SDK input cannot be distinguished. Real synthetic signed red/green regression, no live Telegram or keys. No session schema or linking changes.

## Delivery
Actual commands/results including failures, red/green where feasible, exact SHA, compatibility/rollback and residual risks in handoff. Synthetic isolated fixtures only. Run relevant regressions, lint/syntax, diff check and trusted base scope guard. Publish one PR with READY_FOR_A5_REVIEW or BLOCKED and recovery; immediately continue the next independent eligible task without waiting for review/merge. No scope expansion, self-merge, polling or production deployment.
