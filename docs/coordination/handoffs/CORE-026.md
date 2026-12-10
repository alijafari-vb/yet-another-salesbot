# CORE-026 — Catalog read integration and canonical quote evidence

SETUP-022, milestone 11. Base 69fa10670feec0491ee6edd937116d0b7837d263. The [task card](../tasks/CORE-026.md) and [ARCHITECTURE-002](../decisions/accepted/ARCHITECTURE-002.md) scope this change to six paths.

## Existing read paths

Mini App services GET and Telegram's product keyboard call separate typed entry points on [CatalogReadView](../../../src/Orders/Catalog/CatalogReadView.php). Both entry points compose the existing CatalogDisplayPrice and OfferPresentation over a selected row. The Mini App still passes its integer discount and exposes its legacy numeric casts. The non-strict Telegram caller retains its role coercion and passes the original discount. Telegram still calculates the price for a compact row and formats the grid price at the keyboard edge. Each channel owns its existing query, filtering, public fields, ordering and callbacks. The facade runs each existing per-row pricing call once and uses the existing FX, discount and finalization functions.

[Services handler](../../../src/Api/Handlers/ServicesHandler.php) · [Keyboard handler](../../../src/Telegram/Keyboard/CatalogKeyboard.php)

## Canonical quote read boundary

[QuoteReadView](../../../src/Orders/Quotes/QuoteReadView.php) takes an existing immutable QuoteSnapshot, a caller-supplied expected store scope and an explicit UTC observation instant. It checks scope first and preserves quote, offer and catalog revision refs, issue/expiry metadata, exact Money, and line ordering and terms. Evidence of reaching the recorded expiry is false before it, true at and after it, and null when expiry is unknown. A separate exact decimal Toman v1 string accompanies each amount. The projection omits internal tenant/store IDs and keeps the supplied total independent of the displayed lines.

Scope comparison and expiry describe evidence. Caller authorization, eligibility and new price determination remain with the future issuer and authorized read adapter. This internal view takes canonical snapshots only. Existing channel amounts retain their legacy provenance. A verified read source and explicit unit evidence are prerequisites for any future wiring.

## Verification

- The permanent test drives the unchanged CORE-014 capture of the real Mini App handler and Telegram keyboard, plus the CORE-017 legacy quote capture, and checks their complete byte digests against SETUP-022. PHP 8.2.36 and 8.4.28 both produced these baseline and candidate digests. The eight catalog responses cover ordinary and FX pricing with a signed token, different channel discounts, category/time and audience filters, stock, hidden price and panel cases, all three callback paths, and ordered output. CORE-014 also passed its 300 strict pricing comparisons. CORE-011, CORE-013, CORE-017, CORE-025, CORE-026 and syntax checks passed on both PHP versions.
- The canonical fixture verifies exact strings above JavaScript's safe integer range, signed and zero display amounts, mutated projection isolation, unknown expiry and the exact boundary, unchanged captured evidence after expiry, invalid UTC input and rejection for tenant/store mismatch or tenant-wide scope.
- The permanent test uses the existing disposable SQLite catalog capture and works with the hosted fixture glob without opening the workflow's allocated SQL schema. Reproduce with the commands below in base and candidate checkouts. In a separate local probe, PDO logged prepare, query and active exec calls after seeding. Both the ordered SQL strings and the response bytes matched for all cases. Three added API error cases produced identical responses.
- Repeated the 11-case probe on native MariaDB 11.4.14 and MySQL 8.0.46 with PHP 8.2.36 and 8.4.28. Each isolated container used the same synthetic schema and rows with native FIND_IN_SET. The baseline and candidate produced identical SQL strings, query counts and response bytes on both engines. Runtime bootstrap DDL was suppressed by the fixture shim used for both revisions.

| Capture from unchanged fixture | SHA-256 |
| --- | --- |
| CORE-014 --capture | bfecc29f4b0e6635996ecb937852053e892f244d0b5fd0b012574fe3e2e3e405 |
| CORE-017 --json | 4e6bb504ea088779072e4d85485c0a56cf1a2dd16e0fa408e58ebcdecd773b85 |

| PDO calls per fixture, base and candidate | Calls |
| --- | --- |
| Mini App grid / filtered / national stock / browser | 4 / 4 / 7 / 3 |
| Mini App missing country / unknown category / unknown panel | 1 / 3 / 2 |
| Telegram grid / grid without hiding / compact / national stock | 2 / 2 / 2 / 6 |

    php scripts/tests/core-014-catalog-presentation.php --capture > catalog.json
    php scripts/tests/core-017-quote-display.php --json > legacy-quote.json
    php scripts/tests/core-026-catalog-read-view.php --benchmark

## Browser evidence

Chromium 156 rendered the existing Mini App with the candidate's actual service-list JSON. In a disposable copy of scripts/tests/miniapp-subscriptions.cjs, substitute JSON.parse(JSON.parse(readFileSync(capturePath, 'utf8'))['api-browser']).obj for the ordinary services fixture, keeping the scenario-specific overrides. Run with CHROMIUM_BIN pointing to Chromium. The real offer shows 20 GB and 60 days, and the order summary shows the unchanged 50,000 toman. The journey covered mocked confirmation and delivery, custom selection, and the existing browser suite. The Telegram surface is verified at the keyboard JSON boundary. Local catalog and summary captures are under /workspace/scratch/core026-evidence/screens.

## Measured cost

PHP 8.4.28 on loopback with warmed PHP servers, seven measured batches of 30 requests per revision after one warm-up, alternating revision order. Each request includes synthetic SQLite setup, query and JSON. These are elapsed times for small synthetic lists. The ranges overlap and do not establish a production speedup.

| Catalog request | Base median (range), ms | Candidate median (range), ms |
| --- | --- | --- |
| Mini App FX grid | 0.969 (0.929–1.127) | 0.945 (0.881–1.110) |
| Telegram FX grid | 0.797 (0.708–0.956) | 0.703 (0.689–0.877) |
| Mini App no-FX browser listing | 0.803 (0.698–0.979) | 0.677 (0.621–1.019) |
| Telegram compact | 0.835 (0.705–0.960) | 0.861 (0.743–0.989) |

The two-line canonical projection took a median 2.322 µs on PHP 8.2.36 and 2.720 µs on PHP 8.4.28 over nine measured batches of 10,000 calls after one warm-up. That measurement covers scope, exact display and array construction in memory. PDO counts are exact for the measured fixtures.

## Pinned references and rollback

- AmoBot reuses web and bot checkout while validating a displayed amount at the checkout boundary. The YASB facade shares read presentation while each existing handler keeps its established contract. [Pinned source](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Modules/Store/Services/CustomerCheckout.php#L63-L76) · [MIT license](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE)
- ShopVPN's catalog projection carries price, stock and term fields independently. YASB's query and stock eligibility remain at the existing channel edge, with the facade receiving only selected rows. [Pinned source](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/web_store/routes.py#L95-L110) · [Source-available license](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE)

This comparison used source inspection. Revert the sole delivery commit to restore direct legacy calls and remove the new internal read view and fixture. Rollback requires no schema or data changes.
