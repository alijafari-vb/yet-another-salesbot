# CORE-014 — Shared catalog and displayed-price pipeline

Base [`cf97ae52bb4d47614ae42da00fbeaaeedda5970a`](https://github.com/alijafari-vb/yet-another-salesbot/commit/cf97ae52bb4d47614ae42da00fbeaaeedda5970a) on `integration/next`. The [task card](../tasks/CORE-014.md) scopes this C01 increment to two live listing entry points, two shared modules, the regression fixture and this handoff. The PR records the tested head.

## Runtime behavior

- Mini App `services` and the Telegram catalog keyboard now capture the same five raw fields through `RawPlanTerms` and adapt them through `OfferPresentation`. Mini App keeps its existing numeric shape and uses catalog traffic only. Telegram delegates units, unlimited and unknown labels, and fractional display to the legacy `PlanLabel` helper. Its compact path now formats terms once per row. [Mini App](../../../src/Api/Handlers/ServicesHandler.php) · [Telegram](../../../src/Telegram/Keyboard/CatalogKeyboard.php) · [Term adapter](../../../src/Orders/Catalog/OfferPresentation.php)
- Both channels use `CatalogDisplayPrice` for role price, FX adjustment, discount and finalization. It reuses `PlanPrices` and `ExchangePricing`. Mini App reads the base price as a float, casts the adjusted amount before discount and uses the existing integer user discount. Telegram checks the integer part of the discount while applying the original value and formats the result as a grouped Toman label. Already-adjusted and absent-price rows keep the legacy bypass. Prices here are indicative listings. Checkout remains responsible for its own price evaluation and confirmation. [Price adapter](../../../src/Orders/Pricing/CatalogDisplayPrice.php) · [Existing pricing functions](../../../src/Orders/Pricing/ExchangePricing.php#L314-L371)
- Query and ordering rules, audience and stock checks, Telegram's optional `hide_panel` filter, callbacks, and Mini App FX token generation stay in their respective entry points. The existing difference in visibility remains observable in the fixture. The catalog query and the quote fingerprint continue using the same inputs. [Fixture](../../../scripts/tests/core-014-catalog-presentation.php)

## Compatibility and measured results

The fixture executes the actual Mini App handler and Telegram keyboard over disposable in-memory SQLite. It shims MySQL `FIND_IN_SET` and setup DDL only. Stock matching runs through the actual query against synthetic stock rows. It seeds the existing rate memo and freezes the existing FX token clock. The eight captures exercise FX and no-FX listings, category and duration filters, price visibility, audience and stock rejection, empty and oversized callbacks, and normal, fractional, unknown and unlimited terms. The fixture also compares 300 pricing results and PHP types against the previous algorithms across roles, FX settings, and discount variants, including values above JavaScript's safe integer range.

PHP 8.2.36 and 8.4.28 passed the CORE-014 fixture, the CORE-013 raw term and CORE-011 label regressions, and subscription presentation. Lint passed on both versions. All eight capture strings matched byte for byte between the base and candidate on PHP 8.4.28. SHA-256 of both captures was `bfecc29f4b0e6635996ecb937852053e892f244d0b5fd0b012574fe3e2e3e405`. Run the same fixture against the base checkout in capture mode by placing the fixture at `scripts/tests/core-014-catalog-presentation.php` in a disposable copy of the base. Compare that output with the candidate's using `cmp`.

```sh
php -l src/Orders/Catalog/OfferPresentation.php
php -l src/Orders/Pricing/CatalogDisplayPrice.php
php -l src/Api/Handlers/ServicesHandler.php
php -l src/Telegram/Keyboard/CatalogKeyboard.php
php -l scripts/tests/core-014-catalog-presentation.php
php -d error_reporting=E_ALL scripts/tests/core-014-catalog-presentation.php
php scripts/tests/core-014-catalog-presentation.php --capture > catalog-capture.json
php scripts/tests/core-013-raw-plan-terms.php
php scripts/tests/core-011-plan-label.php
php scripts/tests/subscription-presentation.php
```

Measured on PHP 8.4.28 in one disposable container. The stress fixture cloned the synthetic catalog rows 31 times with distinct row IDs, producing 96–128 visible offers per list. Telegram timings include query, gates, projection and keyboard JSON on a warm PDO fixture, with seven measured batches of 80 lists after warm-up. Mini App timings include seeded in-memory data setup, the handler and response over loopback HTTP, with seven batches of 40 requests and alternating base/candidate order. The statistics below are medians, with ranges in parentheses.

| Path | Base ms/list | Candidate ms/list | Response bytes on both |
| --- | ---: | ---: | ---: |
| Telegram FX price grid | 4.364 (3.798–5.533) | 3.269 (2.972–4.331) | 30,343 |
| Telegram compact without FX | 1.049 (1.032–1.151) | 1.026 (1.017–1.047) | 17,237 |
| Mini App FX | 7.378 (6.717–9.606) | 6.749 (5.961–9.928) | 71,434 |
| Mini App without FX | 2.535 (1.908–4.346) | 2.752 (2.364–4.056) | 35,274 |

The warm Telegram run measured 4 MiB peak PHP allocation on both revisions. The FX medians improved in this fixture. The no-FX Mini App median increased by 0.217 ms with overlapping ranges and includes fixture setup. These measurements cover local synthetic lists and exclude deployment, live provider, or production workload evidence.

## Browser journey

Ran the existing [Mini App browser regression](../../../scripts/tests/miniapp-subscriptions.cjs) in Chromium 156 with Playwright 1.62.1. In a disposable copy of that runner, replaced only its synthetic `services` response fixture with `JSON.parse(capture['api-browser']).obj` from the byte-identical PHP capture above. The journey loaded the candidate's catalog output, selected a fixed plan, verified the displayed terms and price in the order summary, confirmed under a mocked purchase endpoint, reached synthetic delivery, then reloaded and exercised custom selection. Existing mobile, RTL/LTR, keyboard focus and checkout regression assertions passed. The browser intentionally used the existing Mini App shell and API fixture for everything else.

Three actual 430 × 750 Chromium frames were captured in the review workspace under `/workspace/scratch/core014-evidence/screenshots/`.

| File | Journey state | SHA-256 |
| --- | --- | --- |
| `catalog.png` | RTL fixed offers with displayed terms and Toman price | `af2f2dff540fc58910a5d2145aa4b2891d5cb5116691063da7da90ac702f451e` |
| `order-summary.png` | Selected offer and displayed amount before confirmation | `8f56d9a4511c89adcaf34f02d902c90be3fe7656cc1b7b1d1c9cddac7a00d9ef` |
| `fixture-success.png` | Mocked checkout success and delivery | `59860e1d7c4f10f8aeec02065e5810bd3763db1a60b5f757de87940a83b05f18` |

For reproduction, set `CHROMIUM_BIN=/usr/bin/chromium`, point the browser runner's `services` fixture at that capture, and use `page.screenshot()` after the existing catalog wait, order-summary assertion, and delivery assertion. The Telegram surface was verified through exact keyboard JSON and callback tests. Real Telegram/WebView clients, live provider operations and production auth were outside this fixture.

## References and follow-up

- AmoBot's pinned MIT source routes web and bot checkout through a common service and explicitly handles a price shown to the user. This change uses the shared-service idea for narrower display calculations. Adopting AmoBot's checkout and price-binding policy would require separate authorization. [Source](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Modules/Store/Services/CustomerCheckout.php#L63-L87) · [License](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE)
- ShopVPN's pinned source-available reference exposes its public catalog separately from account flows. The comparable pattern here is separation of read display from actions, using the existing authenticated listing edges and their visibility rules. Mirza had no verified source and license in the accessible project references. All implementation and fixtures here are original to this repository. [ShopVPN source](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/web_store/routes.py#L155-L167) · [License](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE)
- This is the shared legacy display increment of C01. Source authority, exact amount and unit policies, display precision, and cross-channel visibility still depend on the existing CORE-009 owner decisions before a versioned catalog/quote contract. Reverting the package restores both prior listing implementations without data recovery. The PR records the trusted scope guard and diff check. [CORE-009 decisions](../decisions/CORE-009.md#decisions-for-the-owner)
