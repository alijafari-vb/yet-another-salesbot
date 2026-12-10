# CORE-013 — Raw plan term provenance foundation

Base [`e16c73a2833070be2c41ca3166cdbe6e953a56e0`](https://github.com/alijafari-vb/yet-another-salesbot/commit/e16c73a2833070be2c41ca3166cdbe6e953a56e0) on `integration/next`. The [task card](../tasks/CORE-013.md) authorizes this handoff, the raw value helper and its synthetic test. The PR records the tested head.

## Contract and source evidence

The catalog schema uses `Volume_constraint`. Invoices use `Volume` and `Volume_unit`. Both carry `Service_time` and `name_product`. The legacy label helper can choose between the two traffic fields, format fractions, and infer a unit from the trial name. CORE-011 recorded small positive quantities displayed as zero and the GB/day fallback for a padded trial name. [Catalog schema](../../../table.php#L1257-L1266) · [Invoice schema](../../../table.php#L1321-L1332) · [Legacy term formatting](../../../src/Services/Subscriptions/PlanLabel.php#L12-L22) · [Legacy unit fallback](../../../src/Core/Support/Formatting.php#L77-L84) · [CORE-011](CORE-011.md#observed-legacy-behavior)

`RawPlanTerms::fromRow($row)->toArray()` snapshots only `Volume_constraint`, `Volume`, `Volume_unit`, `Service_time` and `name_product`, with original spelling and relative input order. Missing keys are omitted. Use `array_key_exists` to distinguish a present null from a missing key. Both traffic keys can be present at once, including either being null. The helper accepts scalar values and null as delivered by the caller. The output preserves distinctions such as `0`, `"0"`, `false`, a fractional decimal string, a padded name and an unrecognized unit token. Arrays, objects, closures and resources in one of the five fields raise `InvalidArgumentException` with the field name only. Extra keys are discarded. Later edits to the input, including through a PHP reference, and to an exported array leave the captured data intact. [Helper](../../../src/Services/Subscriptions/RawPlanTerms.php)

The export is a PHP array for internal use. Scalar acceptance preserves the input already in memory and conveys no validation of a quantity, encoding or unit. The helper does not assign a canonical traffic source, interpret unlimited, convert floats to exact decimals, format labels or calculate prices. The application bootstrap resolves the class by its existing namespace autoloader. There are no runtime consumers in this change. [Autoloader](../../../src/Core/Bootstrap/Autoloader.php#L11-L32) · [CORE-009 proposed contract](../decisions/CORE-009.md#proposed-read-contract)

## Verification

Run from the repository root with the PHP CLI images available.

```sh
for version in 8.2 8.4; do
    docker run --rm --pull=never --network none \
        --mount "type=bind,src=$PWD,dst=/repo,readonly" -w /repo \
        "php:${version}-cli" sh -ec '
            php -l src/Services/Subscriptions/RawPlanTerms.php &&
            php -l scripts/tests/core-013-raw-plan-terms.php &&
            php -d error_reporting=E_ALL scripts/tests/core-013-raw-plan-terms.php &&
            php scripts/tests/core-011-plan-label.php &&
            php scripts/tests/subscription-presentation.php
        ' || exit
done
```

| Runtime | Result |
| --- | --- |
| PHP 8.2.36 | Both lint checks, 120 scalar/null field-value round trips, 20 unsupported field-value rejections, additional float-bit and snapshot isolation checks, and both existing regressions passed. |
| PHP 8.4.28 | Same checks passed. |

The focused runs had no observed failures. The tests use synthetic PHP rows loaded through the existing bootstrap. They exercise value capture and legacy display output, with no database or channel integration evidence. The PR records the trusted base scope guard and `git diff --check`.

CORE-009 remains proposed. Source selection, unit provenance and display precision still need owner decisions before a runtime adapter is scoped. A revert removes the unused helper, fixture and handoff without data recovery.
