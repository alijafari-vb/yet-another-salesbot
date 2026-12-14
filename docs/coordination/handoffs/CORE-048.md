# CORE-048 staged renewal ownership and serialized observation

Admitted base `bc7343bc5095e733e166ce1536ab1fcf85a1f2e9`. The stage uses existing invoice, fulfillment, service history, queue and renewal records. All leases and optional schema remain part of the existing contract.

| Path | Ownership and effect |
| --- | --- |
| Wallet and Mini App | Reservation holds the existing shared service lease before debit. Claiming the durable debit rechecks other effects. The renewal exempts only the validated wallet service row with the original invoice, actor, panel binding and provider ID. Reconciliation and local completion use that same row and the verified renewal or queue. |
| Paid renewal | Dispatch validates the renewal fulfillment type, exact payment, linked service order and prepared identity before excluding its payment journal. Queue replay validates its original funding source and row, then checks the other journals. |
| Reservation | Registration rechecks the existing leased invoice and exact source before inserting or reporting an existing reservation. The worker verifies its current processing token and original queue ID and reuses the already recorded provider operation after an interrupted write. A returned result needs both exact provider verification and the committed queue transition. |
| Admin and linked manual renewal | Admin renewal gets no exemption from wallet or payment records. Independent finalization matches the original admin context, bound invoice and verified operation, then checks other effects and performs by-ID readback before writing history. A linked manual renewal may exempt only its own existing manual order. |
| Status and monitor | The cron monitor reads by ID and projects from that same read under one service lease, with a binding recheck before saving. A stale local status, pending mutation or competing lease prevents projection. An ordinary cached observation returns the persisted local status where it can be validated. |

## Evidence

The [CORE-048 native fixture](../../../scripts/tests/core-048-rebecca-renewal-serialization.php) exercises actual wallet funding and renewal, a same-reference admin collision, competing refunds during the detached admin finalizer, restoration of optional claim storage, replay and the production cron monitor observation path. The [CORE-045 lifecycle fixture](../../../scripts/tests/core-045-rebecca-lifecycle.php) also exercises queue registration while a refund is open, a withdrawn claim table and a second queue token recovering the original unacknowledged mutation without another write. The [CORE-046 upstream fixture](../../../scripts/tests/core-046-rebecca-upstream-recovery.php) verifies paid fulfillment journal ownership and the [CORE-047 cross-writer fixture](../../../scripts/tests/core-047-rebecca-cross-writer.php) verifies stale cached observation refusal. Tests use authenticated HTTP on localhost and disposable native SQL.

On PHP 8.4 with MariaDB 11.4.14, 25 admin changes each presented the exact same reference as an existing wallet funding record. The pinned base accepted all 25 requests and sent 25 writes to the authenticated loopback provider. The candidate held all 25 before any provider mutation. Median service execution was 17.06 ms on the base and 11.03 ms on the candidate. The figure includes native SQL and applicable fixture HTTP. The case measures a contention boundary, with no production traffic.

## Remaining boundaries and rollback

- The paid caller still contains early product-unavailable refund and national-stock branches outside this scope. The prepared paid route, direct and queued dispatch, and their shared recovery checks are covered. The separate stock ownership and cross-panel move gates still apply.
- API, Telegram and admin views can still construct display-only results from their own observations. Their use of the shared saver cannot project an unleased staged result into the invoice. Full presentation serialization and direct/external provider administration require their own scope and acceptance. [Issue #50](https://github.com/alijafari-vb/yet-another-salesbot/issues/50#issuecomment-7712274645)
- Before rollback, isolate staged traffic. Preserve claim and lease records, pending queue and prepared payment/renewal journals, receipts and wallet history. Verify the original ID and persisted outcome before reopening a mutation. Historical staged queue records lacking stable claim proof require manual review. Deployment, adoption, live migration, general release, CORE-008 and REL-008 remain blocked.

| Fixed stage | Evidence |
| --- | --- |
| C02/C03 | Typed funding, paid and reservation ownership and independent admin history. The tests verify one wallet debit, one scoped mutation per effect and no repeated credit. |
| F01/F03 | Exact account and lease evidence protects registration, execution, readback and cron observation. Withdrawing claims or presenting stale local state retains unresolved work. |
| F05/F08 | Existing journal fields carry the typed record and recovery condition. No new schema. Populated rollback and target activation are separate acceptance. |
