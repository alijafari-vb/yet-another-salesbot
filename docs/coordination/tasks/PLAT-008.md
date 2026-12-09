# PLAT-008 — Validate config selection before provider access

Role A3; priority 2; A5 admission. Ready ONLY after protected SETUP-006 merge. Fresh latest integration/next; branch agent/a3/PLAT-008. Read STABILIZATION-003 and admitted dependencies.

## Exact scope
- M `src/Api/Handlers/ConfigFileHandler.php`
- A `scripts/tests/plat-008-config-selection.php`
- A `docs/coordination/handoffs/PLAT-008.md`

## Task and acceptance
Inspect all current config_file callers. Reject explicitly malformed/overflow/negative/array index and invalid download type before invoice/provider payload materialization; distinguish absent defaults from malformed input. Preserve valid zero-based selection, legacy omitted fields and supported config/file/client formats; never fall back to another config for invalid explicit index/type. Keep ownership checks, grant format, signing, TTL and authenticated flows unchanged. Execute endpoint-level synthetic regression proving malformed requests cannot invoke provider, valid requested selection and denied foreign access; cover boundary and missing cases, no real provider. If client contract change is necessary, report and stop rather than editing out of scope. Resource-bound/revocable grants are a separate coordinated design.

## Delivery
Actual commands/results including failures, red/green where feasible, exact SHA, compatibility/rollback and residual risks in handoff. Synthetic isolated fixtures only. Run relevant regressions, lint/syntax, diff check and trusted base scope guard. Publish one PR with READY_FOR_A5_REVIEW or BLOCKED and recovery; immediately continue the next independent eligible task without waiting for review/merge. No scope expansion, self-merge, polling or production deployment.
