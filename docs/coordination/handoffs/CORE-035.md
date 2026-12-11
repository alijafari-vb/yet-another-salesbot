# CORE-035 — Product-admin cost and price scenarios

SETUP-030, pinned base `bec57576282d344779c9a045a0ea560a4a9ab5e9`. Direct C06 evidence under the [task card](../tasks/CORE-035.md) and [ARCHITECTURE-010](../decisions/accepted/ARCHITECTURE-010.md). The base product page showed catalog prices and editing tools. The candidate adds a manual scenario under the same gate as the existing catalog management controls.

## Operator workflow

On **لیست محصولات**, open **محاسبهٔ سناریوی هزینه و قیمت**. Enter direct cost and overhead as nonnegative whole tomans, select markup on cost or target gross margin on price, and enter the rate in basis points. Choose a positive whole-toman increment and activate **محاسبهٔ پیش‌نمایش**. ASCII, Persian and Arabic-Indic digits are accepted. Enter amounts without grouping separators. Changing an input clears the visible result until the next confirmation.

The result shows total entered cost, indicative price, the difference and the achieved gross margin. At a total cost of 1,250 toman, a 2,000-basis-point rate and a 100-toman increment produce the following scenarios.

| Basis | Indicative price | Difference | Achieved gross margin |
| --- | ---: | ---: | ---: |
| 20% markup on cost | 1,500 toman | 250 toman | 16.67% |
| 20% target margin on price | 1,600 toman | 350 toman | 21.88% |

The browser calculator has no form association or input defaults. It runs locally on confirmation with no request or application storage activity. The product page loads the deferred calculation script for product managers. The pre-existing product and price controls retain their original handling of submitted values. Staff still see the permitted catalog view. The result is a manual scenario. A profit figure requires verified costs and recorded sales.

## Calculation contract

The whole-toman ceiling is `922337203685477580`, derived from canonical IRR Money at 10 IRR per toman. Each input must fit that bound. Combined cost and the rounded price also must fit. Rates are 0–100,000 basis points for markup and 0–9,999 for target margin. These are input bounds for this tool.

For total cost `C`, rate `r` in basis points, and increment `s`, the unrounded scenario is `C × (10000+r)/10000` for markup or `C × 10000/(10000-r)` for margin. Choose the smallest multiple of `s` at or above the rational price. In PHP, the intermediate ceiling to one rial is exact for this purpose because every possible step is an integer multiple of ten rials. The browser uses BigInt to calculate the step ceiling directly. Both preserve amounts above JavaScript's safe integer range.

PHP returns the exact achieved ratio `(price - total) / price` and its display value in whole basis points, rounded to the nearest with ties upward. The browser displays the latter to hundredths of a percent. A zero price yields an undefined achieved margin. Zero costs and overhead can produce a zero scenario even with a positive rate and increment. [PHP calculation](../../../src/Orders/Pricing/CostPricePreview.php) · [Browser calculation](../../../panel/js/cost-price-preview.js)

The pinned AmoBot reference uses decimal toman strings and BCMath and gives percentage and prorating operations explicit rounding directions. CORE-035 reuses YASB's admitted Money and ExactRatio and exposes the unit of rounding to the operator for each scenario. The comparison used source inspection. [AmoBot money operations](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Support/Money.php#L81-L102) · [MIT license](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE)

## Acceptance and measured cost

- [x] PHP checked 1,200 independent cross-multiplication oracle cases and 31 named vectors including rounding boundaries, exact large values, malformed digits, overflow and undefined margin.
- [x] The existing native audience regression verified create and edit compatibility, administrator/support/seller permission distinctions and unchanged catalog rows after scenario calculation. Both focused fixtures and the existing CORE-018 coverage test passed on PHP 8.2 and 8.4 with MariaDB 11.4 and MySQL 8.0.
- [x] Seven pinned baseline and candidate product-route SQL traces matched exactly. The Chromium fixture used the actual product route and checked anonymous and staff visibility, valid and invalid previews, focus and touch sizing, numeric parity, catalog/create/clone/edit-link traces and the existing bulk client GET/POST payloads. Its bulk responses were synthetic. It verified zero requests, zero new stored entries and unchanged form data while previewing.
- [x] The product route was inspected in desktop and mobile layouts, RTL and LTR, light and dark. The browser test checks the calculator's computed direction and screenshots were captured from the synthetic fixture. With JavaScript disabled, the tool shows its browser requirement and keeps controls disabled.

Local PHP medians for large inputs were 99.5–105.6 µs per calculation, using seven warmed batches of 1,000 calls. In Chromium 156, confirmation and layout took a median of 0.4 ms and p95 of 0.6–1.0 ms across four viewports, using 70 warm samples per viewport. Sampled result-label contrast was 6.64:1 in dark and 7.16:1 in light mode.

The PHP fixture can emit its checked vectors with `php scripts/tests/core-035-cost-price-preview.php --json` and measure arithmetic with `--benchmark`. For the browser fixture, start CORE-018's `--prepare-web` and loopback router in each checkout. Use ports 43535 for the candidate and 43536 for the baseline, and point `CORE035_ORACLE` to the checked JSON from PHP. Run `node scripts/tests/core-035-cost-price-preview.cjs` with Playwright available. `CORE035_SCREENSHOTS` optionally selects a local screenshot directory. The repository's unchanged hosted workflows discover the PHP fixtures. The focused product browser run is separate.

Full C06 adoption requires approved cost sources, persisted and versioned formulas, and explicit commercial approval of rounding and price authority. Revert the eight-path change to remove the scenario. It has no migration or persisted scenario state.
