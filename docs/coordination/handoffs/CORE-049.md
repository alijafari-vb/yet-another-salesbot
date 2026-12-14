# CORE-049 paid renewal preflight and staged service presentation

Admitted base `22c28e2952027ec5a2f9990c2b9ee7847126a561`. Scope is the 13 paths admitted by SETUP-047.

| Path | Result |
| --- | --- |
| Paid renewal with missing product | While holding the existing invoice change lock and Rebecca writer lease, the caller checks the exact payment claim, actor, invoice, funding order, linked checkout when present, pending effects and authenticated provider ID. Product absence is confirmed with the catalog's existing eligibility predicates. The existing typed wallet credit and terminal fulfillment state commit in one transaction. |
| Prior uncertain or conflicting work | A prepared or reconciling payment, prior same-payment renewal operation, queue entry or competing staged journal holds for review. A provably fresh unavailable-product refusal can still use the existing refund path. A staged national-stock renewal fails before stock, provider write or refund effects. |
| Mini App, Telegram and admin details | The exact by-ID read, local state check and compare-and-set projection share the existing service lease. The API skips its legacy Redis and alias fallback on this path. Telegram quick-view opens the service detail. Busy, stale and unverified observations expose only scoped local status with the existing unavailable or retry treatment. |
| Admin lists and service search | Pages use batched confirmed claims to validate persisted IDs and usage, with zero staged provider requests. Numeric search keeps invoice owner, location and pagination predicates. A staged panel's alias-only online feed shows as unavailable while legacy feeds retain their existing contract. |

## Evidence

The [CORE-049 native fixture](../../../scripts/tests/core-049-rebecca-paid-presentation.php) calls the paid renewal handler and the actual API builder, Telegram route, admin snapshot, list and search. Its payment vectors use the `unpaid` service order and `awaiting_payment` checkout states used by Mini App and Telegram. The provider accepts only the fixture bearer credential over loopback. Vectors include a one-credit fresh refusal and replay, earlier uncertain provider effect, competing refund, incorrect durable actor or checkout binding, returned numeric-ID mismatch, national-stock refusal, an alias resolving to a different account, a poisoned persisted snapshot, a busy writer and a wrong Telegram actor. The fixture rejects request DDL. The [CORE-046 upstream fixture](../../../scripts/tests/core-046-rebecca-upstream-recovery.php) exercises the continuing paid and admin renewal paths. The [CORE-048 serialization fixture](../../../scripts/tests/core-048-rebecca-renewal-serialization.php) checks stale monitor and presentation snapshots. The [CORE-039/040 wire fixture](../../../scripts/tests/core-039-rebecca-display-evidence.php) retains legacy Redis, provider trace and response assertions. The [service search fixture](../../../scripts/tests/service-search.php) covers legacy roles, filters, usage and pagination.

### Loopback comparison

The same fixture was run against the admitted runtime and candidate with PHP 8.4 and MariaDB 11.4.14. Each row measures 25 calls including native SQL and applicable authenticated HTTP. A single representative run illustrates the direction of the costs. Display includes repeated lease acquisition, current binding verification and guarded projection.

| Scenario | Admitted base | Candidate |
| --- | --- | --- |
| Prior uncertain renewal with missing product | 25 credits, zero HTTP requests, 344.85 ms total | Zero credits, zero HTTP requests, 534.78 ms total |
| API details where the alias resolves to a different account | 25 alias GETs, incorrect link, 5.85 ms median | 25 by-ID GETs, exact link, 18.47 ms median |

## Remaining boundaries and rollback

- The separate QR and configuration routes, the image card helper and Rebecca's alias-based IP enrichment need their own scoped exact-context checks. Staged detail omits those independently resolved observations. Admin online visibility for staged accounts needs a verified feed contract. [Scope request](https://github.com/alijafari-vb/yet-another-salesbot/issues/50#issuecomment-7713295122)
- Checkout gate denials in the upstream `PaymentDelivery` dispatcher can resolve before the renewal handler. Stock and move gates, historical adoption, external provider administration and checkout failure recovery have separate workflows. Retain all typed journals and receipts for unresolved paid work. A pending manual review should be reconciled against the original provider ID before any later financial effect.
- Before rollback, isolate staged presentation and renewal traffic. Preserve claim and lease records, invoice snapshots, checkout and payment state, queue and renewal journals, receipts and wallet history. Verify original ID, prior provider effect and funding disposition before resuming the service. No deployment, live migration, adoption or release is included. CORE-008 and REL-008 remain blocked.

| Fixed stage | Evidence |
| --- | --- |
| C02/C03 | Durable payment and original funding proof, one credit for a known fresh refusal, unresolved earlier effects held for review. |
| F01/F03 | Verified exact account identity and leased projection across API, Telegram and admin details. Batch reads and scoped stale responses preserve local ownership. |
| F05/F08 | Existing schema and journals, explicit interrupted-effect and replay checks, legacy wire parity and rollback requirements. |
