# CORE-011 — Legacy plan label compatibility fixtures

The source baseline is [`d4b01c7de0da112c39c4fadd9db9cf6024a304fc`](https://github.com/alijafari-vb/yet-another-salesbot/commit/d4b01c7de0da112c39c4fadd9db9cf6024a304fc) on `integration/next`. This delivery adds a synthetic PHP fixture and this handoff. The PR records the tested head. The [CORE-011 card](../tasks/CORE-011.md) authorizes these two additions. The [CORE-009 proposal](../decisions/CORE-009.md#proposed-read-contract) supplies the comparison.

## Observed legacy behavior

The fixture loads the application autoloader and checks all six public `PlanLabel` methods using fabricated catalog and invoice rows. It compares `terms`, `offer`, `generatedProductName`, `display`, `escapedDisplay` and `isCustom` against exact expectations. [Fixture](../../../scripts/tests/core-011-plan-label.php) · [PlanLabel](../../../src/Services/Subscriptions/PlanLabel.php)

| Synthetic evidence | Implication for future CORE-009 readers |
| --- | --- |
| Missing terms are shown as `—`. Numeric zero is unlimited. A null catalog volume uses the invoice volume, while empty-string and zero catalog values each take precedence over a populated invoice volume. Negative traffic and malformed duration produce unknown term labels. A fixed authored label can still display with both terms unavailable. [Term selection](../../../src/Services/Subscriptions/PlanLabel.php#L12-L29) · [Fixed label](../../../src/Services/Subscriptions/PlanLabel.php#L53-L56) | Retain source provenance and map absence, explicit zero and invalid inputs separately. The rendered label cannot reconstruct the source row or classify its limits. |
| Traffic `"1.235"` renders as `1.24 گیگ`. Positive traffic `"0.004"` and duration `"0.5"` render as the finite-looking strings `0 گیگ` and `0 روز`. Neither is the unlimited branch. [Formatting](../../../src/Services/Subscriptions/PlanLabel.php#L12-L22) | The proposed typed view can preserve an evidenced positive quantity. Owner decisions on valid precision and display rounding are still needed before treating either legacy label as a typed value. |
| Explicit `" mb "` is accepted after trim and case normalization. An unrecognized unit such as `"bytes"` falls back to GB for a regular row. The exact trial name `سرویس تست` falls back to MB and hours, and an explicit `GB` changes the traffic label only. A padded trial name takes the trial display branch but renders the same original values as `تست 250 گیگ 4 روز`, whereas the exact name renders `تست 250 مگ 4 ساعت`. [Unit fallback](../../../src/Core/Support/Formatting.php#L77-L84) · [Term and trial matching](../../../src/Services/Subscriptions/PlanLabel.php#L12-L22) · [Trial rendering](../../../src/Services/Subscriptions/PlanLabel.php#L38-L44) | CORE-009 proposes explicit source-proven units. Unknown unit tokens and inconsistent trial naming leave a provenance gap. Preserve current display compatibility until an owner-approved mapping identifies which older rows may be read as hours, days, MB or GB and where the typed reader must return unknown. |
| A nonempty product code takes precedence over snapshot/name hints. With no code, a recognized snapshot product marks a row custom. A known custom name can still mark a row custom when JSON is malformed, and a catalog ID suppresses that name fallback. A custom row can show a compact partial label. A trial with incomplete terms falls back to `تست`. [Custom classification and rendering](../../../src/Services/Subscriptions/PlanLabel.php#L38-L77) | Display heuristics may be retained for legacy history. They supply no immutable catalog identity for the proposed scoped reader. |
| Persian Unicode, the zero-width non-joiner and emoji survive HTML escaping. Angle brackets, ampersand and quotes become entities. An invalid UTF-8 byte is substituted in the escaped display. [Escape boundary](../../../src/Services/Subscriptions/PlanLabel.php#L7-L10) | Keep authored text and output-context escaping separate when proving adapter parity. |

The tests characterize existing behavior, including the two ambiguity cases. They leave the open unit, rounding and pricing decisions with the owner. Future contract fixtures should make provenance and raw value preservation observable before considering adapter adoption.

## Verification

Run from the checkout root. The read-only bind mount and disabled container network keep the fixture run independent of external services.

```sh
for version in 8.2 8.4; do
    docker run --rm --pull=never --network none \
        --mount "type=bind,src=$PWD,dst=/repo,readonly" -w /repo \
        "php:${version}-cli" sh -ec '
            php -l scripts/tests/core-011-plan-label.php &&
            php -d error_reporting=E_ALL scripts/tests/core-011-plan-label.php &&
            php scripts/tests/subscription-presentation.php
        ' || exit
done
```

| Runtime | Result |
| --- | --- |
| PHP 8.2.36 | Lint, 25 synthetic rows and 150 exact comparisons, and the existing subscription-presentation regression all passed. |
| PHP 8.4.28 | Lint, 25 synthetic rows and 150 exact comparisons, and the existing subscription-presentation regression all passed. |

The focused runs had no observed failures. The fixture covers PHP helper output for synthetic rows. Database record provenance, Telegram and Mini App rendering, stored quotes and payment behavior are outside this evidence. The PR records the trusted base scope guard and `git diff --check` for the published head. A revert removes the fixture and handoff without data recovery steps.
