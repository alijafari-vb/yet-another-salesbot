# CORE-033 — Refund calculation evidence and exact comparison

SETUP-028, milestone 17. Base 0428edaf158d033255edaf58e486bc2cbce2a13a. The [task card](../tasks/CORE-033.md) and [ARCHITECTURE-008](../decisions/accepted/ARCHITECTURE-008.md) authorize the four delivered paths.

## Existing automatic amount

SubscriptionRefunds continues to own the quote clock, invoice and live-evidence guards, renewal and extra attribution, on-hold shortcut and bound availability. The selected price, casts and guard order remain at their existing sites. The helper computes the original traffic and time fractions, each clamped to [0, 1], then floors the original product in the original order. The usage cast still runs only for a positive traffic limit. Time retains the legacy fractional-day input and the original denominator of days times 86,400. The live path still uses its legacy PHP arithmetic, including the integer/float distinction after summing extras.

| Existing evidence | Observed handling |
| --- | --- |
| Rebecca data | Verified identity, positive typed usage and typed bounds precede automatic calculation. Missing, malformed or masked usage stays unknown even at expiry. For the finite expiry path the paid term must be numeric, finite and positive. |
| Stock and on hold | The existing stock check allows the on-hold shortcut. Live Rebecca on hold with no qualifying stock stays unknown for automatic use. |
| Manual and national | Manual invoice eligibility and manual approval retain their existing paths. National approval still rechecks the recorded invoice amount on its own path. |
| Renewal, extras and reservations | Only a verified reset renewal can replace the prior paid cycle for automatic calculation. Additive and reserved renewal evidence still requires review. Only extras attributed to the chosen invoice and cycle contribute. |
| Clock | The explicit-time API uses the supplied second. The quote uses the same minute bucket and actual-time non-Rebecca expiry check. For the synthetic half-time/half-traffic case the respective results remain 2500 and 2502. One second after the fixture's current instant, the unbucketed result remains 0 and the quote remains 2. |

Approval keeps its existing request locking, amount revalidation, provider binding, claim restoration, settlement, cleanup and caller authorization. The extraction adds no query or remote operation. [Automatic methods and evidence gates](../../../src/Services/Fulfillment/SubscriptionRefunds.php#L292) · [Approval](../../../src/Services/Fulfillment/SubscriptionRefunds.php#L465) · [Rebecca evidence](CORE-005.md)

## Synthetic exact comparison

RefundAmountCalculation::compareVerified accepts existing IRR v1 Money, two independently verified bounds and an explicit ExactRatio rounding mode. A bound supplies canonical integer strings for remaining and total in the same unit, with 0 ≤ remaining ≤ total and total positive. Time is supplied in whole seconds. A caller may explicitly supply null for a verified unbounded dimension. The comparison multiplies the two exact fractions and rounds once. For comparison evidence it evaluates native division and legacy floor over the same supplied mathematical inputs with no legacy data conversion. The returned legacy approximation is a PHP integer observation and the signed comparison is exact versus that observation. The approximation requires the admitted 64-bit PHP runtime.

| Explicit synthetic input in canonical IRR | Exact floor | Legacy approximation | Exact minus legacy |
| --- | ---: | ---: | ---: |
| 1000 × 2/3 traffic × 3/7 time | 285 | 285 | 0 |
| 100 × 29/100 traffic × 1 | 29 | 28 | 1 |
| 9007199254740995 × 1/2 traffic × 1 | 4503599627370497 | 4503599627370498 | −1 |
| 9223372036854775807 × 1 × 1 | 9223372036854775807 | −9223372036854775808 | 18446744073709551615 |

The last row shows native float-to-integer overflow at the mathematical limit. It is an analysis fixture outside the current approval ceiling of 2147483647. Applying ceiling to the first synthetic input yields 286. The comparison preserves Money serialization and leaves rounding selection explicit.

## Verification and cost

The permanent test uses the existing CI loopback database naming and credential contract. It requires a fresh disposable schema. It invokes actual automaticAmount, automaticQuote and approve with deterministic clocks, native SQL and stubbed provider observations. Captures include the exact return values or PHP error class and message, original ordered SQL, bound values, transactions, provider stub calls, request state and ledger effects. Coverage includes 37 paired amount and quote scenarios and eight approval attempts. The real approval fixture covers known, unknown and lost Rebecca evidence, review on changed quote, blocked reservation, local stock, national and manual cases. All provider reads and removals are fixture stubs.

To reproduce baseline parity, copy the candidate test into a separate checkout at 0428eda and run the test with --capture against a fresh database for each version. The first line is the trace JSON. The second is the SHA-256 over PHP serialization, preserving all scalar types. Run the fixture without arguments to assert the pinned hashes and exercise the exact comparison. Supply FAOXIMA_TEST_DB_USER and FAOXIMA_TEST_DB_PASSWORD via the disposable CI environment.

| Baseline evidence | SHA-256 |
| --- | --- |
| Trace JSON, excluding the trailing newline | 7dd12af9f371c75ce8ac9410f6a13d97c46c10b2d73d9aed2bffdef0d70f050f |
| PHP types and ordered trace | f6cd77c534c5aa74838722b6356ba49872fb249c372cc7cc08487f82f73f1abf |

    FAOXIMA_TEST_DSN='mysql:host=127.0.0.1;dbname=faoxima_core_033_refund_calculation;charset=utf8mb4' php scripts/tests/core-033-refund-calculation.php

The optional --benchmark mode measures the extracted and baseline expressions and the synthetic comparison separately, over seven batches of 3000 calls after one warm-up. DB access and provider effects are outside these arithmetic samples.

| Runtime and fixture engine | Baseline inline, µs/op median (range) | Extracted legacy, µs/op median (range) | Synthetic comparison, µs/op median (range) |
| --- | --- | --- | --- |
| PHP 8.2.36 / MariaDB 11.4.14 | 0.160 (0.149–0.194) | 0.227 (0.205–0.269) | 35.332 (33.743–37.942) |
| PHP 8.4.28 / MariaDB 11.4.14 | 0.130 (0.126–0.135) | 0.192 (0.188–0.220) | 34.646 (34.215–40.276) |
| PHP 8.2.36 / MySQL 8.0.46 | 0.153 (0.143–0.167) | 0.208 (0.198–0.233) | 33.476 (33.136–37.663) |
| PHP 8.4.28 / MySQL 8.0.46 | 0.141 (0.118–0.250) | 0.202 (0.171–0.516) | 35.904 (33.935–38.148) |

PHP 8.2.36 and 8.4.28 matched the pinned baseline hashes on both native engines. The existing subscription-refunds and CORE-005 suites passed on all four combinations, including all 39 CORE-005 assertions. The fixture refused an unrelated DSN before connecting and a nonempty native schema before seeding. The separate exact-arithmetic regression passed on PHP 8.4.

## Remaining decisions and reference comparison

A future cutover needs verified unit, precision and refundable amount by source, exact time and traffic evidence including an explicit unbounded state, and owner-approved rules for reset, carried and reserved terms, extras, proportional basis, rounding point and ties. It also needs an authorization and quote freshness decision and readback parity through the ledger. The existing channels should continue using the legacy result until those proofs and approvals exist. [Canonical math](CORE-032.md) · [Legacy amount provenance](CORE-027.md)

AmoBot reads orders for a quote and re-reads them under a lock for deletion. It derives remaining-term and traffic periods from recorded resets and reads an explicit refund basis and fee policy. That reference demonstrates why evidence selection and transaction ownership are separate from proportional arithmetic. CORE-033 preserves YASB's existing attribution and settlement behavior. [Quote versus locked calculation](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Modules/Subscriptions/Services/RefundQuotes.php#L52-L65) · [Policy and period inputs](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Modules/Subscriptions/Services/RefundQuotes.php#L101-L117) · [MIT license](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE)

Reference comparison was source-only. To roll back, revert the delivery commit. The change requires no data or schema rollback.
