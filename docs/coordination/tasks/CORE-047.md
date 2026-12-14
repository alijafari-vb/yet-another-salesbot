# CORE-047 — Unify exact-ID management controls and cross-writer pending effects

Role A1; ready only after protected SETUP-045 merge. Read merged dispatch/card, AGENTS.md, ARCHITECTURE-017/023/024 and Issue #50. Branch agent/a1/CORE-047.

## Exact scope
- M `src/Api/Management/InvoiceManagement.php`
- M `src/Services/Subscriptions/SubscriptionInvoice.php`
- M `src/Services/Subscriptions/SubscriptionStatus.php`
- M `src/Services/Subscriptions/SubscriptionAccess.php`
- M `src/Services/Subscriptions/RebeccaAccountClaims.php`
- M `src/Services/Subscriptions/SubscriptionTransfer.php`
- M `src/Services/Subscriptions/SubscriptionCleanup.php`
- M `src/Services/Fulfillment/SubscriptionRefunds.php`
- M `src/Admin/Reporting/ManualSaleProvisioning.php`
- M `src/Admin/Reporting/ManualSubscriptionRename.php`
- M `src/Services/Fulfillment/WalletExtensions.php`
- M `src/Services/Fulfillment/ServiceExtensions.php`
- M `src/Services/Renewal/WalletRenewal.php`
- M `src/Services/Renewal/ReservationRecovery.php`
- M `scripts/tests/core-046-rebecca-extension-status.php`
- M `scripts/tests/core-046-rebecca-upstream-recovery.php`
- M `scripts/tests/core-045-rebecca-writer-boundaries.php`
- A `scripts/tests/core-047-rebecca-cross-writer.php`
- A `docs/coordination/handoffs/CORE-047.md`

## Outcome and acceptance
Complete the remaining common management status journal and pending-operation catalog from CORE-046's exact scope request 7705160930. Management status must use the same durable attempt, lease and original by-ID verification as standalone/cron status; preserve management-specific role, precondition and response contracts. Trace actual callers of pendingMutation and the manual/invoice writer lease, ensure pending/uncertain staged add-on, renewal, control/rotation, rename, transfer, cleanup and refund effects block competing side effects or local success projection; distinguish the exact owned operation being resumed from unrelated operations and avoid deadlocks or duplicate leases. Include manual subscription backed by bot invoice where existing exact identity is proved; never infer or merge identities from alias. Cover management and real caller entry points in native SQL and authenticated loopback: timeout after mutation, stale local state and claim binding, optional schema withdrawal, mismatched actor, competing writers, successful exact readback, legacy parity, no extra debit/credit or provider mutation. Preserve existing claim schema, journal format compatibility, financial policy and provider semantics; no new callbacks, request DDL, adoption or target calls. Do not invent stock or cross-panel durable ownership protocol. Deliver explicit remaining writer/external administration inventory, measured evidence and enablement gate. No production enablement.

## Delivery
One coherent evolving PR; no cosmetic edits to meet scope. Report concrete scope correction if needed. Provide actual baseline/candidate behavior, tests, measured costs, remaining blockers, rollback and fixed roadmap stage evidence. All six hosted checks required. No production calls, deployment, actual live migration, force or self-merge. CORE-008/REL-008 remain blocked.
