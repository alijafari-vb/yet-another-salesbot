# CORE-029 — Shared legacy purchase pricing stages

SETUP-025, milestone 14. Base 65e3f3cd876f4249cb9c01db0c468ef7aa16fd4b. The [task card](../tasks/CORE-029.md) and [ARCHITECTURE-005](../decisions/accepted/ARCHITECTURE-005.md) authorize the five delivered paths.

## Extraction

[PurchasePriceStages](../../../src/Orders/Pricing/PurchasePriceStages.php) exposes the common quote-check arithmetic and the personal discount stage. The Mini App retains its integer cast and clamps a nonzero discount to [0, 100] before calculating the purchase amount. Its fixed quote-check path still passes the cast integer without that purchase clamp. Telegram still gates on intval and passes the raw discount to quote checking and the purchase delta. It assigns that delta before subtracting and sending the existing discount message. Tests also preserve the original order of operand types reported when PHP rejects malformed multiplication.

Role resolution, FX context access, per-channel finalization, coupon eligibility and arithmetic, quote verification and storage, logging, queries, provider calls, writes, messages and transaction boundaries remain at their original call sites. In Mini App, coupon arithmetic uses DiscountRules after a personal-stage result and then FX finalizes. In Telegram the coupon-confirm path can use the amount carried by the previous step, and an FX reprice uses the existing finalize/apply/finalize sequence. The shared stage makes no call to an exchange rate source, database or payment service.

[Mini App pricing](../../../src/Api/Handlers/PurchaseHandler.php#L116) · [Telegram pricing](../../../src/Telegram/Handlers/ConfirmPurchase.php#L146) · [Legacy unit provenance](CORE-027.md#fixed-price-provenance)

## Observed channel differences

The following are synthetic values at the Mini App final-product boundary or Telegram invoice bind before driver casting. Quotes around numbers denote strings. Values are legacy observations with their original PHP types. Twenty-four paired cases produced 63 handler invocations, including eight Mini App retries and seven Telegram retries. Eleven cases reached both boundaries with identical value and type, six with different numeric values, and two with equal numeric value and different type. Only Telegram reached the boundary in one case. Neither reached it in four cases. These counts compare the two channels, while base-versus-candidate parity held separately within every channel.

| Paired case | Mini App | Telegram | Difference or evidence |
| --- | --- | --- | --- |
| Fixed role override, zero, extreme and negative legacy amount | "865.5", "0", "9007199254740993", "-100.5" | Same strings | Neither channel coerces these fixture values when the personal stage is skipped. |
| Fixed 7.5% personal on "1000.5" | 930.465 float | 925.4625 float | Telegram is lower by 5.0025. |
| Fixed 0.5% and malformed discount text | "1000.5" | "1000.5" | Both nonzero gates skip. A numeric-prefix "7bad" instead produces 930.465 in both, with warnings in Telegram. |
| Fixed −7.5% personal | 1000.5 float | 1075.5375 float | Telegram is higher by 75.0375. Mini App still performs arithmetic after clamping to zero. |
| Fixed 125.5% personal | 0.0 float | −255.12750000000005 float | Telegram permits a negative intermediate before later boundaries. |
| Fixed percent coupon, no FX | 875.4375 float | "800.25" | Telegram carries the supplied previous-step amount in this fixture, 75.1875 lower. |
| Fixed free coupon, no FX | 0.0 float | "0" | Equal amount with different types. |
| Fixed coupon with personal discount, no FX | 422 | 740.23125 float | Mini App rejects; Telegram applies 7.5% to its carried amount of "800.25". With malformed carried amount, Telegram raises a TypeError. |
| Fixed FX with an amount coupon | 409 showing 1510 int, then 1470 int | Reprice showing 1470, then 1470 int | First Mini App fixed quote-check display is before the coupon. Reconfirmed amounts match. |
| Fixed FX with stale quote | 409 showing 1510 int, then 1510 int | Reprice showing 1510, then 1510 int | Expired signed token and expired stored quote were seeded on the first attempt. |
| Fixed FX coupon with personal discount | 409 showing 1410 int, then 422 | Coupon revalidation rejects on first attempt | The coupon-rejection decision follows a distinct quote stage. |
| Custom 7.5%, no FX | 372.465 float | 370.4625 float | Telegram is lower by 2.0025. Its reprice message displays rounded 370. |
| Custom amount coupon, no FX | 378.0 float | "378" | Equal numeric value with different types. |
| Custom FX amount coupon | 580 int | 590 int | Telegram is higher by 10. Legacy intermediate round and finalization order differs. |

Other covered cases preserve both matching FX outcomes and the malformed-amount failures. The fixture records last pricing values, quote payloads/messages and ordered side-effect calls. It does not create invoices in a real deployment.

## Decisions for the owner before convergence

1. Set the accepted personal discount type, precision, permitted range, invalid-value behavior and clamp point. The current zero gate, negative clamp and malformed numeric-prefix behavior affect both amount and type.
2. Define whether a personal discount excludes a coupon at each stage, the precedence for valid combinations, and whether a previous Telegram step can carry an amount or must submit a reference for server repricing. Fixed and custom quote stages need a common decision on when to surface coupon-adjusted price and whether confirming that displayed total is binding.
3. Establish trusted source units and precision before conversion, then decide when amount adjustment, coupon discount, FX step and final display rounding apply, including rounding mode and ties. Preserve the existing quote context/freshness checks until an explicit replacement policy is authorized. An immutable canonical quote can carry verified evidence once those decisions exist. Eligibility and order commitment retain their separate authority.

## Verification and cost

The permanent fixture runs both real purchase handlers against local synthetic data. Real role, custom, FX and discount pricing code executes, with stored quote and discount statements running on the fixture database. Core panel/product lookup, provider reads, Telegram messages, invoice transport and Mini App response emission use instrumented local dependencies. The Mini App stops after final product construction at a mocked outstanding-order response. Telegram stops after calculation and at mocked invoice/snapshot boundaries before fulfillment. SQL preparation is recorded with whitespace normalized, with parameter values and scalar types preserved. The SQLite fallback translates the existing upsert and lock helpers for the fixture. The CI path runs on its own empty native loopback schema, rejects other DSNs and requires no workflow change.

Place the regression file in a disposable checkout of 65e3f3c and run both revisions with --capture. The first line is trace JSON and the second is a hash over the PHP-serialized trace. The pinned JSON hash excludes the newline.

| Baseline evidence | SHA-256 |
| --- | --- |
| Trace JSON | 7f35ff7374915bb62c8616437192eec1a3d9094b02a9d0eca8233ef1d054b553 |
| PHP types and ordered trace | 41bf01e83c202d57ba108eb6b77418c6f1e70d55e347ca676ddf149ee8da85ef |

PHP 8.2.36 and 8.4.28 both passed syntax, CORE-014/026 and the full exact capture comparison on SQLite. The same baseline/candidate bytes and PHP types matched on MariaDB 11.4.14 and MySQL 8.0.46 with both PHP versions, and the fixture rejected a nonempty native schema in every combination. Chromium rendered the candidate's actual fixed-FX price_changed payload in the existing Mini App and sent the refreshed token with the next purchase request. The browser reused the existing regression runner, with the first purchase for its synthetic user changed to return the recorded 409 response. Delivery and remote requests were mocked. Local reprice capture is under /workspace/scratch/core029-evidence.

The in-memory measurement alternates base and candidate in the same PHP container, seven measured batches of five full captures after one warm-up. It includes process startup, fixture SQL, handlers and trace serialization. The ranges overlap and this measurement cannot isolate the cost of the new method calls. SQL prepare and execute traces match exactly across revisions.

| PHP | Base median (range), ms per capture | Candidate median (range), ms per capture |
| --- | --- | --- |
| 8.2.36 | 45.413 (33.117–52.199) | 41.967 (37.710–58.858) |
| 8.4.28 | 44.917 (40.944–86.581) | 42.067 (35.922–49.041) |

## Pinned comparison and rollback

- AmoBot reuses web and bot checkout and verifies the optional displayed amount at checkout. In this YASB slice the common stage is limited to already-shared arithmetic while the proven differences remain visible. [Pinned source](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Modules/Store/Services/CustomerCheckout.php#L63-L78) · [MIT license](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE)
- ShopVPN exposes a price for listing alongside an original price, duration and stock. CORE-029 separately measures the quote-check display and subsequent purchase price under the actual YASB handler flows. [Pinned source](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/web_store/routes.py#L95-L110) · [Source-available license](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE)

Reference comparison was source-only. Revert the delivery commit to put the expressions back into their respective handlers. This rollback requires no data or schema changes.
