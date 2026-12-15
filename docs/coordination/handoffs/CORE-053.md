# CORE-053 manual subscription lifecycle

Admitted base `7eae8d5aa10ce709b353fa464bebda87ca456425` (SETUP-052). The task changes the 11 paths in the merged dispatch.

## Daily use

- Manual issue and renewal keep the original order ID and return its existing result on replay. The order ownership check also applies after obtaining the writer lock. Confirmed and rejected rename results are available under the existing runtime contract while a later operation owns the service lease.
- The staged Rebecca renewal uses the original verified binding, decimal account ID and exact terms to complete read-only reconciliation. A rotated delivery link can be projected for that same verified ID. Legacy link corroboration and provider behavior remain in place. Legacy missing-ID discovery uses the existing bounded exact username lookup instead of taking the first matching row.
- A later legacy Rebecca alias absence leaves an uncertain issue in review after the observation window. A typed provider rejection still records a known failed issue.
- Telegram explicit Rebecca sharing requires a fresh verified link. It reads a claim-bound account by its original ID, respects a pending rename and rechecks the local association after observation. A missing installed claim on a previously claim-bound subscription leaves saved credentials and order history intact. Legacy alias-list corroboration can refresh a saved link when its fingerprint still matches. Other supported panels retain their existing cached delivery fallback.
- `ManualSaleProvisioning::deliverySnapshot` accepts the existing PDO, provider and immutable subscription ID, and returns the current subscription and snapshot. Unavailable Rebecca delivery raises the existing validation exception type. EXP-050 owns the web presentation and any use of this interface there.

## Evidence

[CORE-053 journey](../../../scripts/tests/core-053-v1-journey.php) enters the private Telegram conversation for issue and renewal, runs the existing rename service, and verifies observed recovery and explicit delivery against an authenticated loopback Rebecca fixture. It checks an exact decimal ID above the JavaScript safe integer range, a synthetic provider rejection, one manual issue and one renewal attempt, read-only recovery, repeated commands, changed delivery links, and a distinct historical debtor. Original order, price, receipt and wallet history remain exact across the journey.

On the admitted base, the same authorized renewal recovery with changed delivery link reads the correct account once but leaves the original order in review with no receipt. The candidate uses one authenticated GET to reconcile that journal and record one 5,017-toman receipt. The failure and replay controls create no duplicate receipt or provider mutation. Recovery timings are single loopback observations rather than a throughput estimate.

Regression coverage includes the existing Telegram issue, renewal and sharing path, exact-ID provider read fixtures, rename under a competing lease, actual staged writer integration and historical receipt/recovery amount limits. The SQL fixtures use disposable loopback schemas and exercise PHP 8.2/8.4 with MariaDB 11.4 and MySQL 8.0. No new application schema is required.

| Fixed stage | Evidence and remaining gates |
| --- | --- |
| C02/C03 | One receipt per delivered order, historical debtor and original price/payment histories preserved. Representative legacy reconciliation remains in REL-053. |
| F01/F03 | Same-ID issue, rename, renewal, recovery and credential delivery on the verified staged contract. Older compatible reads retain their exact-existing evidence requirements. Target capability and external adoption remain separate. |

Rollback restores the earlier application behavior and retains all original orders, receipts, pending journals and recorded identifiers. The interrupted-write fixtures preserve the original operation and establish read-only recovery before normal resumption. Production rollout still requires independent target evidence for by-ID and rename capabilities, verified panel bindings, any pending operations, and cross-channel acceptance. The task leaves the existing rename scope and authorization unchanged.
