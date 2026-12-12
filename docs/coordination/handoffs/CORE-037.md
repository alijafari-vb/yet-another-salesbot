# CORE-037 — Offline exact usage-charge preview

SETUP-032, pinned base `de41c534db2adf3d4cd09e0fd320e8203bf89f13`. The base supplied exact IRR Money, ratio arithmetic and a manual cost-price preview. This task adds a reusable usage-charge calculation and an offline CLI as direct C08 foundation evidence. [Task card](../tasks/CORE-037.md) · [ARCHITECTURE-012](../decisions/accepted/ARCHITECTURE-012.md)

## Run an isolated scenario

Supply the count in whole subunits, how many subunits make one priced unit, the price of that unit in whole IRR, and the rounding mode. For example, 1,536 MiB at 101 IRR per GiB with 1,024 MiB per GiB gives an exact intermediate charge of 151.5 IRR.

```sh
php scripts/usage-charge-preview.php \
  --quantity=1536 --scale=1024 --unit-price-irr=101 --rounding=half_even
```

```json
{
  "schema_version": 1,
  "state": "available",
  "reason": null,
  "preview": {
    "quantity_subunits": "1536",
    "subunits_per_unit": "1024",
    "unit_price": {"amount_minor": "101", "currency": "IRR", "currency_spec_version": 1},
    "rounding": "half_even",
    "charge": {"amount_minor": "152", "currency": "IRR", "currency_spec_version": 1}
  }
}
```

Selecting `floor` for the same inputs gives 151 IRR. Unit names in the example describe the operator's inputs. The CLI accepts counts and an explicit scale, without inferring which unit or convention they represent.

## Exact calculation and bounds

The calculation multiplies canonical IRR Money by the exact ratio `quantity / scale` and rounds once to whole IRR. The operator must choose one of `toward_zero`, `away_from_zero`, `floor`, `ceiling`, `half_away_from_zero`, or `half_even`. With nonnegative inputs, floor and toward zero coincide, as do ceiling and away from zero. At an exact half, half away from zero increases the amount and half even selects the even integer. [Admitted Money and ratio contract](CORE-032.md) · [Calculator](../../../src/Orders/Pricing/UsageChargePreview.php)

Each numeric field is a canonical ASCII integer string of 1–19 digits in the range from 0 to `9223372036854775807`. Scale must be positive. A zero quantity or zero price yields a zero amount after all inputs pass validation. ExactRatio keeps the intermediate product exact, even when it exceeds the final Money representation. The rounded amount must fit Money. A rational just above the upper limit can yield a valid floor and an out-of-range ceiling.

The CLI expects four distinct `--name=value` arguments, up to 64 bytes each. A report is one JSON object followed by a newline. Decimal strings preserve values beyond JavaScript's safe integer limit. A rejected report has a fixed reason code and a null preview, with no supplied values echoed. [CLI](../../../scripts/usage-charge-preview.php)

| Exit | Result |
| --- | --- |
| 0 | Computed JSON with state `available`. Standalone `--help` prints usage. |
| 2 | Rejected invocation, malformed field, zero scale or unsupported rounding. |
| 3 | Canonical numeric field outside the Money range or rounded charge outside the Money range. |

The pinned MIT-licensed AmoBot reference calculates proportional whole-toman shares using BCMath and an explicit ceiling for that operation. This scenario uses the admitted IRR Money representation and the operator's rounding selection. The comparison used source inspection. [AmoBot proportional calculation](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Support/Money.php#L91-L102) · [MIT license](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE)

## Evidence and remaining work

- [x] An independent native-integer oracle verifies 17,238 small comparisons across the six rounding modes. Eighteen named CLI cases verify exact output and cover prices above JavaScript's safe integer limit, wide intermediates, zeros and rounding at the Money boundary.
- [x] Subprocess tests cover help, argument order, missing or duplicate flags, malformed shapes and numeric overflow. The stable JSON for named results and rejections had identical SHA-256 digests on PHP 8.2.36 and 8.4.28. Both suites ran with `php -n` in read-only containers with networking disabled. [Focused regression](../../../scripts/tests/core-037-usage-charge-preview.php)
- [x] The CLI loads only the autoloader and calculation classes. It uses manually supplied synthetic data and stdout and has no billing or state-changing entry point.

The wide rational scenario took a median of 108.4 µs per call on PHP 8.2.36 and 105.4 µs on PHP 8.4.28. Timings use seven warmed batches of 1,000 calls and exclude PHP process startup. Replay with `php -n scripts/tests/core-037-usage-charge-preview.php --benchmark`.

C08 adoption requires authenticated and deduplicated usage evidence, a verified measurement-to-price unit mapping, versioned tariffs and rounding policy, and separately authorized billing and reconciliation. Reverting the four additive files removes this capability.
