# CORE-046 — Close upstream financial preflight and same-ID recovery paths

Role A1; ready only after protected SETUP-044 merge. Read merged dispatch/card, AGENTS.md, ARCHITECTURE-017/022/023 and Issue #50. Branch agent/a1/CORE-046.

## Exact scope
- M `src/Services/Fulfillment/WalletExtensions.php`
- M `src/Services/Fulfillment/ServiceExtensions.php`
- M `src/Services/Fulfillment/Renewal.php`
- M `src/Services/Renewal/ReservationRecovery.php`
- M `src/Services/Renewal/AdministrativeSettlement.php`
- M `src/Services/Renewal/WalletRenewal.php`
- M `src/Services/Renewal/ProviderRenewal.php`
- M `src/Services/Subscriptions/SubscriptionStatus.php`
- M `src/Services/Subscriptions/SubscriptionAccess.php`
- M `src/Services/Subscriptions/ExtraPurchase.php`
- M `src/Services/Subscriptions/RebeccaAccountClaims.php`
- M `src/Services/Panels/PanelExtras.php`
- M `src/Services/Panels/PanelRenewal.php`
- M `src/Cron/Runtime/CronBatches.php`
- M `src/Cron/Services/GiftCampaign.php`
- M `src/Cron/Services/ServiceMonitor.php`
- M `src/Telegram/Handlers/ExternalRenewal.php`
- M `scripts/tests/core-045-rebecca-lifecycle.php`
- M `scripts/tests/core-045-rebecca-writer-boundaries.php`
- A `scripts/tests/core-046-rebecca-upstream-recovery.php`
- A `scripts/tests/core-046-rebecca-extension-status.php`
- A `docs/coordination/handoffs/CORE-046.md`

## Outcome and acceptance
Complete the upstream staged Rebecca financial and recovery boundaries identified in Issue #50 comment 7692009921 and CORE-045. Before any new debit, paid local projection, status acceptance, rotation, gift or add-on provider mutation, prove the exact existing invoice/manual ownership, panel and original provider ID under compatible lease and operation journal, including actual WalletExtensions reserve/apply/reconcile and ServiceExtensions paid prepare/apply/recovery, renewal recovery and paid fulfillment, external/admin/wallet renewal, standalone status/access, cron and gift callers. Reuse existing operation semantics, persist attempt before mutating, exact by-ID readback, typed rejection versus uncertainty, no duplicate debit/credit or alias success fallback. Keep legacy non-staged behavior and other providers unchanged, preserve price/quota/refund/ownership rules, no new charge policy, request DDL, callback changes or claim schema change. If a valid positive path cannot be safely represented, refuse before effects and report exact remaining scope and user-visible limitation rather than fake success. Do not design new stock owner or cross-panel move semantics; separate architecture decision needed, retain explicit staged denial. Cover actual native SQL and authenticated loopback paths: insufficient funds, stale owner/session, alias reuse, high IDs, competing lock, lost response and replay, refund and financial parity, paid/manual review, cron false-success, valid legacy calls, same-ID recovery. Extend existing fixture assertions without weakening. Inventory all remaining direct/external writers with concrete capability and enablement boundaries. No adoption or production enablement.

## Delivery
One coherent evolving PR; no cosmetic edits to meet scope. Report concrete scope correction if needed. Provide actual baseline/candidate behavior, tests, measured costs, remaining blockers, rollback and fixed roadmap stage evidence. All six hosted checks required. No production calls, deployment, actual live migration, force or self-merge. CORE-008/REL-008 remain blocked.
