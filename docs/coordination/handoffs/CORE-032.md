# CORE-032 — Exact canonical pricing arithmetic

SETUP-027, milestone 16. Base 5b7ee7b3508c62e37df4c86903b6bbf89a939ee1. The [task card](../tasks/CORE-032.md) and [ARCHITECTURE-007](../decisions/accepted/ARCHITECTURE-007.md) authorize the four delivered paths.

## Arithmetic contract

[ExactRatio](../../../src/Core/Money/ExactRatio.php) accepts a signed numerator and a positive denominator as canonical decimal strings. The admitted ExactInteger bound applies to each component. The numerator may be zero and the denominator is between 1 and 9223372036854775807. Ratio JSON preserves the supplied component strings, including unreduced fractions such as 2/4. Multiplication and division return existing IRR v1 Money with its integer-string amount. Division uses the reciprocal and raises DivisionByZeroError for a zero ratio.

Each invocation supplies its rounding mode. The arithmetic first computes the magnitude quotient and remainder using decimal digits and small integer operations. The exact product may be wider than 64 bits. Apply rounding at the selected boundary and enforce the symmetric Money limit of ±9223372036854775807, including an increment that crosses it. A result of zero always serializes as "0".

| Mode | Direction | +2.5 / −2.5 |
| --- | --- | --- |
| toward_zero | Truncate magnitude | 2 / −2 |
| away_from_zero | Increase magnitude for any fraction | 3 / −3 |
| floor | Toward negative infinity | 2 / −3 |
| ceiling | Toward positive infinity | 3 / −2 |
| half_away_from_zero | To nearest integer, ties increase magnitude | 3 / −3 |
| half_even | To nearest integer, ties choose the even integer | 2 / −2 |

For example, half-even sends both −2.5 and −1.5 to −2. The quotient's parity determines the tie in either sign. Float, numeric integer, noncanonical string, nonpositive denominator and unsupported rounding inputs are rejected. The Money constructor and checked addition enforce the final amount bound.

## Synthetic comparison

[CanonicalPriceComparison](../../../src/Orders/Pricing/CanonicalPriceComparison.php) compares an ordered list of multiplicative adjustments. Each stage supplies a ratio and mode, and the caller also supplies the single-round mode. The staged path rounds to valid Money after each factor and reports a trace. The other path multiplies the full rational product before rounding once. The result includes a signed comparison of the two totals. An empty list is the identity with a valid explicit mode. The implementation uses a limit of eight factors per comparison or exact batch, bounding the wide numerator and denominator to at most 171 and 152 decimal digits respectively. A staged value outside the Money range raises overflow even when the single-round total fits.

| Synthetic input, canonical IRR | Staged | Single round |
| --- | --- | --- |
| 5 × 1/2 × 2/1, stage ties away from zero and final ties to even | 5 → 3 → 6 | 5 |
| Same ratios reversed | 5 → 10 → 5 | 5 |
| −5 × 1/2 × 2/1, same modes | −5 → −3 → −6 | −5 |

The comparison covers proportional factors and explicit rounding to a canonical minor unit. Fixed amount adjustments, step-based tariffs, eligibility and currency conversion are outside this model.

## Source and policy boundary

The synthetic ratios and modes are engineering inputs. Before replaying CORE-029 differences, establish a verified exact unit and precision per source, an authorized commercial order of operations and a policy for invalid data. Then test fractional personal rates and the stated clamp point, coupon precedence and reauthorization after display changes. For example, the CORE-029 fixture with 7.5% personal discount shows distinct legacy outcomes, and the custom FX coupon fixture shows a ten-unit gap. Once a trusted source provides canonical Money and accepted exact proportional inputs, the staged trace can show the first rounding point that diverges. Fixed-amount coupons and non-unit FX step rounding require a separately defined model and evidence. These steps leave the recorded legacy observations and transaction authority with their current handlers. [CORE-029 matrix](CORE-029.md#observed-channel-differences) · [CORE-031 decisions](CORE-031.md#commercial-policy-options-for-the-owner) · [CORE-027 provenance](CORE-027.md#fixed-price-provenance)

## Verification and cost

PHP 8.2.36 and 8.4.28 passed syntax, CORE-006 ExactInteger, CORE-025 Money/quote and the focused fixture. Each runtime checked 105,786 results against an independent native-integer quotient/remainder oracle over deliberately safe operands. The focused fixture also verifies exact JSON shape, large signed boundaries, signed ties, final increment overflow, wide intermediate products, multi-stage order, and malformed input. An additional local Python Fraction differential test matched 2,048 seeded wide inputs per runtime, including signed division, up to eight factors and out-of-range results.

    php scripts/tests/core-032-exact-pricing.php
    php scripts/tests/core-032-exact-pricing.php --benchmark

The test uses canonical in-memory input and makes zero database queries. It runs under the existing PHP fixture loop, including the jobs that provision MariaDB or MySQL. The math comparison has no browser surface.

Seven batches followed one warm-up per mode. Timings use 1,000 calls per sample for the first two modes and 40 for the worst-width synthetic fixture. Values are local PHP CLI time per call, with quote I/O and network outside the sample. The worst-width figure documents the cost of the deliberately bounded string arithmetic.

| Operation | PHP 8.2.36 median (range), µs | PHP 8.4.28 median (range), µs |
| --- | --- | --- |
| One ratio with wide product | 99.339 (96.843–102.472) | 96.199 (94.303–99.665) |
| Two-stage comparison | 21.524 (20.956–22.831) | 21.922 (21.361–23.096) |
| Eight factors, 171-digit product | 1907.298 (1830.016–2085.528) | 1850.420 (1808.258–1937.405) |

## Reference comparison and rollback

AmoBot uses decimal Toman strings and BCMath and names operation-specific directions for percentages and prorated shares. This YASB slice accepts the admitted IRR integer-string Money and puts rounding under the comparison caller's explicit control. The comparison used pinned source inspection. [Money normalization](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Support/Money.php#L7-L39) · [Percentage and share](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Support/Money.php#L81-L102) · [MIT license](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE)

Revert the delivery commit to remove the two helpers, fixture and handoff. This slice is consumed only by its regression test and benchmark, so rollback needs no schema or data changes.
