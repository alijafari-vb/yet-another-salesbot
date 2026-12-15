# CORE-054 — Integrated order and subscription acceptance

The before/after comparison uses admitted SETUP-053 `f375bc50ffa403eeb6cfc1484bf4cc8d966e7d39`. [Task card](../tasks/CORE-054.md) · [Approved V1 acceptance](../decisions/accepted/ARCHITECTURE-032.md)

## Final acceptance

- Manual issue, rename, renewal, recovery and private Telegram delivery run in one disposable schema and use the exact same scoped Rebecca ID, `9007199254740993`. The original issue and renewal record 4,312 and 5,017 toman once each. The original issue's historical debtor remains distinct from the current subscription owner. Rename and renewal preserve the original order, receipt and price records. A known pre-commit issue rejection leaves the order failed and yields zero receipts. Unavailable Rebecca delivery withholds the saved link. The existing Marzban compatibility path records one 23,000-toman receipt and replays the original order without a second provider mutation.
- The same schema hosts a separate customer checkout flow. The original customer subscription, `acceptance-service`, uses exact provider ID `9007199254740997`. A 2,317-toman purchase, funded by 2,000 external plus 317 wallet, deliberately loses its first confirmed read after the provider acknowledges creation. Recovery uses one authenticated exact-ID GET, completes the same invoice and delivers to the customer once. A 1,641-toman renewal, funded by 1,200 external plus 441 wallet, applies one PUT to that original provider ID. Repeated confirmation and dispatch preserve the original payment report, checkout, journal, amount, purchase history and quote. The customer's explicit delivery reads the renewed link by the same ID.
- A known wallet shortfall keeps the unpaid subscription unchanged and credits only the verified external portion, 701 toman. Repeating the operation leaves one credit and zero provider calls. The final customer wallet reconciles independently from its 100,000 opening balance to 99,943. Both manual receipts remain separate from this ledger.

## Corrected behavior

| Ordinary behavior | Admitted base | Candidate |
| --- | --- | --- |
| Repeated confirmation while receipt fulfillment is in progress | An ordinary repeat rewrote `processing` to `paid` and reported another transition. | The original `processing`, `reconciling` or `manual_review` report and its journal retain their state. The DML-only fixture observed zero writes on the repeat. A fresh confirmation still records the payment and journals the claim. |
| Staged Rebecca renewal after external confirmation | The bound renewal stopped at `rebecca_checkout_funding_changed` with a valid `paid` report and no completed delivery. | The gate accepts an existing confirmed report when the owned journal names that exact report ID. Existing checkout, quote, owner, lease, binding and provider requirements still apply. The test records one debit and one renewal mutation and preserves the exact original price and receipt records. |

## Verification

- [Integrated SQL and loopback journey](../../../scripts/tests/core-054-v1-acceptance.php) compares the original report, checkout, journal, subscription, historical manual receipt/debtor, customer invoice price, renewal quote and wallet debits and credits against fixture inputs. All payment and provider traffic is synthetic.
- The focused matrix covers the new journey, the standalone manual journey, installed payment writers, paid delivery/credit boundaries, Rebecca writer integration, manual sales and upstream renewal recovery. The existing authenticated rename workspace passed in Chromium with the real PHP route and disposable native SQL. The existing Mini App payment-resume Chromium fixture passed its separate synthetic API cases for purchase, renewal and wallet top-up in four layouts.
- Purchase recovery used one authenticated GET in 42.42 and 52.39 ms on MariaDB 11.4.14 with PHP 8.2.36 and 8.4.28 respectively. The equivalent MySQL 8.0.46 observations were 52.07 and 46.88 ms. These individual fixture measurements include the recovery lease and normal local completion.

## Release decision evidence

| Gate | State |
| --- | --- |
| C02/C03 order, receipt, exact money and recovery | The scoped integrated test exercises exact original record relationships and repeat commands. Existing owner and historical debtor semantics are preserved. |
| F01/F03 verified subscription identity and delivery | Bound Rebecca accounts and the existing Marzban compatibility fixture pass their respective scenarios. Deployed provider capabilities and legacy installations still require verified target evidence. |
| Production release | Requires target runtime, real environment capability, representative reconciliation and rollback evidence through REL-054 and owner authorization. Durable receipt dispatch/storage/access, external account adoption and CORE-008/REL-008 remain separate unresolved gates. |

A code rollback restores the prior confirmation and checkout gating. Preserve the original reports, journals, checkout rows and wallet ledger entries. Review any paid, incomplete staged renewals under the existing recovery procedure before resuming the authorized writer.
