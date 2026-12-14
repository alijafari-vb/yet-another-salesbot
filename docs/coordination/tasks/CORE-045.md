# CORE-045 — Close shared Rebecca writer boundaries and preserve stable identity

Role A1; ready only after protected SETUP-043 merge. Read merged dispatch, AGENTS.md, ARCHITECTURE-017/021/022 and Issue #50. Branch agent/a1/CORE-045.

## Exact scope
- M `src/Services/Subscriptions/RebeccaAccountClaims.php`
- M `src/Services/Panels/ManagePanel.php`
- M `src/Services/Panels/PanelProvisioning.php`
- M `src/Services/Panels/PanelLifecycle.php`
- M `src/Services/Panels/PanelRenewal.php`
- M `src/Services/TestAccounts/TestAccountPolicy.php`
- M `src/Admin/Telegram/Handlers/CronAndServiceLimits.php`
- M `src/Services/Fulfillment/InventoryProvisioning.php`
- M `src/Api/Management/InvoiceManagement.php`
- M `src/Services/Subscriptions/SubscriptionTransfer.php`
- M `src/Services/Subscriptions/SubscriptionRelocation.php`
- M `src/Services/Renewal/ProviderRenewal.php`
- M `src/Services/Renewal/ReservationExecution.php`
- M `src/Services/Subscriptions/SubscriptionCleanup.php`
- M `src/Cron/Services/TestServiceCleaner.php`
- M `src/Services/Fulfillment/SubscriptionRefunds.php`
- M `src/Telegram/Handlers/ServiceDelivery.php`
- M `src/Admin/Telegram/Handlers/AccountFlagsAndDiscountStart.php`
- A `scripts/tests/core-045-rebecca-writer-boundaries.php`
- A `scripts/tests/core-045-rebecca-lifecycle.php`
- A `docs/coordination/handoffs/CORE-045.md`

## Outcome and acceptance
Complete the common stable-ID writer boundary on the admitted optional claim schema, not just another inventory. Trace actual callers of createUser/Modifyuser/RemoveUser/extend/reset/revoke/status, direct driver calls and all local attach/projection paths, with actual source on pinned target. Cover trial/admin trial, stock, management create/import, transfer/relocation, renewal and cleanup/refund/removal/status; integrate exact panel+canonical ID/claim and lock/order/postcondition where existing semantics allow. At a shared staged panel no independent unsafe write or local ownership projection may bypass claim; explicitly reject before any external or financial side effect when a caller cannot prove its identity/intent. Do not blanket reject valid legacy behavior to simulate completion. Preserve existing other-provider/absent-schema behavior except prior admitted ambiguity guards; preserve financial terms, trial/stock quotas, refund policy and existing ownership rules. No automatic transfer or reassignment, alias adoption, direct provider-admin ownership assumption, new schema shape, DDL on request, callback changes or production enablement. Keep CORE-044 table contract stable for A2/A3; if schema evolution or an out-of-scope caller is indispensable, request exact amendment with evidence while finishing independent work. Native SQL and loopback HTTP actual entry-path tests for valid and denied operations, competing writers, alias collisions, ID precision, stale claims, partial commits/timeout, one debit/one mutation and no unsafe fallback/retry. Verify stock/trial semantics and legacy provider parity. Report exhaustive actual writer coverage, remaining external/direct-provider exclusion and whether shared-panel enablement can even be considered; adoption remains disabled in this wave.

## Delivery
One coherent evolving PR; no cosmetic edits to meet scope. Report concrete scope correction if needed. Provide actual baseline/candidate behavior, tests, measured costs, remaining blockers, rollback and fixed roadmap stage evidence. All six hosted checks required. No production calls, deployment, actual live migration, force or self-merge. CORE-008/REL-008 remain blocked.
