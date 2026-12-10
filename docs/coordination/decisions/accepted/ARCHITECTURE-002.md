# ARCHITECTURE-002 — bounded read-side integration and contract regression

Effective upon protected SETUP-022 merge. Baseline 8aadae8d13b331fac110dea0fd4abd4efc942693. BATCH-022 #135 admitted all four ARCHITECTURE-001 foundation slices after 20 source and five combined checks passed. A5 verified 60 ECMAScript boundary samples; agent PHP/DB/browser evidence not independently reproduced. Owner-approved ARCHITECTURE-001 remains the normative technical direction. This record scopes the next engineering work, not new business policy or blanket approval of remaining ADRs.

## Integration priorities
- Existing channel catalog read presentation uses a shared facade without changing queries, existing money/FX/role policy, visibility or output. Canonical quote evidence remains a separate internal read view; no conversion from unverified legacy values.
- Public brand adapter requires trusted explicit store binding and version evidence; existing public contract unchanged, unknown/inactive/unavailable/mismatch neutral. No external/public routing or inferred default identity. No publishing current private session data.
- Local transaction-owned inbox foundation and enduring contract parity tests using admitted Money, event and store classes. No remote effects or production schema changes.
- Reusable storefront asynchronous read controller with injected read source, stale-result guard and accessible recovery; actual synthetic browser regression through existing CI entrypoint, no new public route. Keep admitted API/wire and existing product stable.
- Common contracts remain exactly those in ARCHITECTURE-001. No cross-agent write dependency. Use pinned admitted code rather than unmerged peer changes; A5 coordinates later adapter parity. Report real blockers directly in Issue #50.

## Authorized slices
- CORE-026: CORE-010 read-side integration: shared catalog read presentation and canonical quote boundary
- REL-026: REL-020 integration: persistent shared contract regression and transactional consumer foundation
- PLAT-026: PLAT-010 read integration: explicit legacy brand publication adapter
- EXP-026: EXP-010 integrated storefront read journey: async adapter, context switch and hosted regression

One evolving PR for the substantial package; own routine implementation and revisions within exact scope. Preserve PHP 8.2/8.4 and both DB families. Use deterministic positive/negative, boundary, exact baseline parity and measured cost; real synthetic browser evidence for UI and permitted pinned references. Focused fixtures must fit existing CI disposable database contract, no skips or weakened tests. No workflow edits, production data, provider calls, live schema changes, deployment, force or self-merge. Existing CORE-008/REL-008 blocked; do not retry or circumvent. No unauthorized copying. Record actual evidence, limitations and rollback; do not claim full roadmap capability. Isolate remaining normative decisions rather than blocking independent work.

Still open: verified legacy/gateway monetary mapping, rounding/fees, pricing/refund/credit policy, physical IDs, production migration and deployment, framework/runtime choice, RPO/RTO, auth/session/recovery and domain provisioning, actual event vocabulary and delivery, real provider evidence. No retries of blocked tasks. Registry planning DAG unchanged; no full roadmap capability accepted by this scope.
