# CORE-050 upstream paid checkout and staged credential delivery

Admitted base `58b74bc88e9f70ad73e8bfc1feabcd656b7b21b2`. SETUP-048 authorizes these 11 paths.

| Path | Behavior |
| --- | --- |
| Paid checkout before renewal | A staged checkout links the exact persisted payment claim, unpaid or pending quote, invoice actor, checkout, panel binding and provider ID. The existing writer lease spans the by-ID observation and checkout transaction. A previous payment target, renewal operation, queue entry or competing journal prevents a new checkout effect. An already-funded checkout can resume into the typed renewal flow under its existing recovery rules. |
| Fresh known denial or wallet shortfall | The existing refund and wallet-credit rules apply after verification. A fresh denial commits the refund result and terminal fulfillment state together. A fresh shortfall uses the existing transactional wallet credit. Replays produce no repeated credit. The dispatcher maps its fresh phase to Renewal's existing apply phase so a known missing product continues through the approved CORE-049 refund check. Staged late gateway credit without typed checkout evidence holds for review. |
| Telegram QR, links, configuration and cards | The credential read binds the exact actor, invoice, panel and numeric ID under the existing writer lease. The response is read-only. An unavailable observation carries no credential and bypasses cached, stock and alias fallbacks. Direct configuration links can render. Unverified file downloads and alias-only IP observations are withheld. Legacy routes retain their existing wire and delivery behavior. |

## Evidence

The [CORE-050 native fixture](../../../scripts/tests/core-050-paid-credential-boundaries.php) runs the actual payment dispatcher and Telegram routes with authenticated loopback and synthetic credentials. It verifies a fresh denial and replay, wallet shortfall and replay, missing-product refund through the dispatcher, legacy refund, wrong payment actor and panel, competing writer, prior uncertain effect, wrong returned numeric ID, unavailable exact read, QR and card images, config selection and pagination, and no staged alias IP evidence. The [CORE-046 upstream fixture](../../../scripts/tests/core-046-rebecca-upstream-recovery.php) checks successful paid renewal through the dispatcher and continuing recovery. The [CORE-039/040 wire fixture](../../../scripts/tests/core-039-rebecca-display-evidence.php) covers 89 legacy cases, including the authenticated alias IP response.

On PHP 8.4 with MariaDB 11.4.14, 25 prior-uncertain wallet shortfalls credited 25 times on the admitted runtime and zero times on the candidate. Both runs made zero provider requests. Elapsed totals were 413.38 ms and 340.13 ms. In a separate series of 25 QR deliveries, both runtimes made one GET per attempt. The base used the wrong alias link and the candidate used the original by-ID link. Median host execution including image generation was 565.41 ms and 573.63 ms. Transport was captured locally so these timings exclude Telegram network delivery.

## Boundaries and rollback

- The existing fulfillment bootstrap initializes metadata on cold start before the checkout gate. Native fixtures install the schema during setup and deny DDL during dispatch. A separate installed-only bootstrap change needs explicit scope. [Request to A5](https://github.com/alijafari-vb/yet-another-salesbot/issues/50#issuecomment-7715157735)
- A future provider contract is needed for ID-bound IP readings and supplemental downloadable configuration. The verified invoice routes do not show those unverified details. General existing-account adoption, external administration, stock ownership and cross-panel moves have separate gates.
- Before rollback, isolate staged paid and credential entry points. Preserve the invoice and provider claims, quote, checkout, receipt, wallet and fulfillment journals. Reconcile the original provider ID and payment disposition before resuming held work. Deployment, release and real-provider acceptance remain separate.

| Fixed stage | Evidence |
| --- | --- |
| C02/C03 | Exact original funding checks, no credit for prior uncertain effects, and one typed credit or refund for a known fresh refusal. |
| F01/F03 | Verified by-ID credentials and image paths, safe unavailability and role checks, with legacy user-facing and IP evidence retained. |
| F05/F08 | Existing tables and journals, replay and competing-writer checks, bounded local measurement and rollback requirements. |
