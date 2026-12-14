# CORE-048 — Close renewal registration, execution and finalization under typed staged ownership

Role A1; ready only after protected SETUP-046 merge. Read merged dispatch/card, AGENTS.md, ARCHITECTURE-017/024/025 and Issue #50. Branch agent/a1/CORE-048.

## Exact scope
- M `src/Services/Panels/PanelRenewal.php`
- M `src/Services/Renewal/AdministrativeSettlement.php`
- M `src/Services/Renewal/ProviderRenewal.php`
- M `src/Services/Renewal/ReservationExecution.php`
- M `src/Services/Renewal/ReservationRecovery.php`
- M `src/Services/Renewal/ReservationOrders.php`
- M `src/Services/Renewal/WalletRenewal.php`
- M `src/Services/Subscriptions/SubscriptionInvoice.php`
- M `src/Services/Subscriptions/RebeccaAccountClaims.php`
- M `src/Cron/Services/ServiceMonitor.php`
- M `src/Services/Subscriptions/SubscriptionStatus.php`
- M `scripts/tests/core-047-rebecca-cross-writer.php`
- M `scripts/tests/core-046-rebecca-upstream-recovery.php`
- M `scripts/tests/core-045-rebecca-lifecycle.php`
- A `scripts/tests/core-048-rebecca-renewal-serialization.php`
- A `docs/coordination/handoffs/CORE-048.md`

## Outcome and acceptance
Complete actual staged renewal registration, execution and independent admin finalization using the exact typed source, record and operation identity, as requested 7706734600. Eliminate bare-reference exemptions; acquire/verify existing service lease and run common pending-effect catalog before queue insertion, funding and dispatch or local finalization. Serialize by-ID observation and projection in actual scoped status/monitor paths; never use a stale cached snapshot to claim success. Preserve same-ID resume, unknown outcome and exact one-debit/one-credit semantics, legacy provider and existing queue/admin policies, no new schema or request DDL. Native SQL and authenticated loopback actual wallet/admin/paid/queued paths; prove valid queue and finalize, same-ref competing records, concurrent rotation/refund/manual writer, provider timeout and readback, withdrawn claims, stale status observation, legacy parity. Trace remaining callsites outside scope and report exact enablement blockers. ManualSaleProvisioning belongs exclusively to A3 in this wave; do not edit it. No adoption, stock/move ownership, external provider administration or production enablement.

## Delivery
One coherent evolving PR; no cosmetic edits to meet scope. Report concrete scope correction if needed. Provide actual baseline/candidate behavior, tests, measured costs, remaining blockers, rollback and fixed roadmap stage evidence. All six hosted checks required. No production calls, deployment, actual live migration, force or self-merge. CORE-008/REL-008 remain blocked.
