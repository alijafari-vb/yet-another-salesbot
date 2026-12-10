# CORE-009 — Catalog and quote display model

**Status: Proposed for A5 and owner review.** Source baseline is [`8e0109ff09ed7c0238382a4f877f2b5769050ab0`](https://github.com/alijafari-vb/yet-another-salesbot/commit/8e0109ff09ed7c0238382a4f877f2b5769050ab0) on `integration/next`. CORE-009 proposes a channel-neutral read projection for Telegram and the Mini App. The [task card](../tasks/CORE-009.md) and [STABILIZATION-004](accepted/STABILIZATION-004.md) authorize this document only. The money and channel contracts in [CORE-001](CORE-001.md) and [EXP-001](EXP-001.md) are proposals. [CORE-006](../handoffs/CORE-006.md) delivered a unit-agnostic exact-integer primitive.

## Current representations and channel differences

| Area | Telegram | Mini App |
| --- | --- | --- |
| Fixed catalog identity and labels | The regular keyboard displays traffic and duration, with a price column when the panel enables `showprice`. Its callback normally uses `code_product`, with a `pid:<row-id>` fallback for an empty code or oversized payload. History and delivery can use `PlanLabel::display`, with distinct fixed, custom and trial labels. [Keyboard](../../../src/Telegram/Keyboard/CatalogKeyboard.php#L63-L89) · [Label helper](../../../src/Services/Subscriptions/PlanLabel.php#L25-L69) | `services` exports `code_product` as `id`, raw `name_product` as `name`, and the note separately. Buy cards build a terms-based title and show the name as secondary text after stripping a recognized default prefix. Purchase lookup uses the code with location and audience constraints and `LIMIT 1`. The two references cannot be assumed to map one-to-one. [List](../../../src/Api/Handlers/ServicesHandler.php#L80-L102) · [Card](../../../app/assets/v1.3.5/pages/buy.js#L14-L31) · [Purchase lookup](../../../src/Api/Handlers/PurchaseHandler.php#L85-L114) |
| Terms and limits | `PlanLabel::terms` uses `Volume_constraint` or invoice `Volume`, interprets numeric zero as unlimited, and shows a dash for missing, negative or nonnumeric terms. It formats traffic to two decimal places. Explicit invoice `Volume_unit` takes precedence, with a trial-name fallback to MB. The trial name also selects hours. The purchase preview has separate zero handling, including an integer cast for non-Jovad volume that can render a fraction below one as unlimited. [Terms](../../../src/Services/Subscriptions/PlanLabel.php#L12-L22) · [Units](../../../src/Core/Support/Formatting.php#L77-L89) · [Preview](../../../src/Telegram/Handlers/PurchaseSelection.php#L432-L446) | The fixed catalog casts traffic to float and duration to integer with zero defaults, so a missing or malformed legacy term can appear unlimited. The buy UI uses Persian digits for terms, labels fixed terms as gigabytes and days, and prefers the symbolic user label over the IP guard label when both are available. The response carries separate IP, symbolic-user and HWID fields. The trial endpoint separately sends MB, hours and explicit unlimited flags. [List](../../../src/Api/Handlers/ServicesHandler.php#L80-L99) · [Rendering](../../../app/assets/v1.3.5/pages/buy.js#L14-L25) · [Card metadata](../../../app/assets/v1.3.5/pages/buy.js#L374-L385) · [Trial](../../../src/Api/Handlers/TestAccountHandler.php#L74-L96) |
| Custom selection | Role/panel configuration exposes custom purchase when enabled and supported. Selection carries traffic and duration in a `customvolume` token and builds a temporary product-like row. The resolver supports separate volume/time rates or duration-specific per-GB tariffs. [Menu](../../../src/Telegram/Handlers/PurchaseSelection.php#L79-L90) · [Selection](../../../src/Telegram/Handlers/PurchaseSelection.php#L372-L387) · [Resolver](../../../src/Orders/Pricing/CustomDuration.php#L55-L84) | `custom_price` returns range and tariff metadata, price and optionally an FX token. Its active zero-input configuration response has price `0` with no computed tariff. An inactive response has price `false`. A resolved selection can legitimately be free. The buy UI disables selection while recalculating and discards out-of-order results. [API](../../../src/Api/Handlers/CustomPriceHandler.php#L27-L78) · [UI](../../../app/assets/v1.3.5/pages/buy.js#L467-L519) |
| Price and evidence | The fixed grid applies the role price and optional FX adjustment, applies the user discount, finalizes, and displays a grouped Toman amount via PHP `number_format`. The purchase preview stores FX quote evidence by user and selection context when applicable. Confirmation checks the amount and context and may present an updated price. [Grid](../../../src/Telegram/Keyboard/CatalogKeyboard.php#L63-L85) · [Preview](../../../src/Telegram/Handlers/PurchaseSelection.php#L409-L418) · [Confirmation](../../../src/Telegram/Handlers/ConfirmPurchase.php#L145-L185) | The list exposes numeric `base_price` and `price` and reuses a panel/FX-context token across fixed rows. That token is optional and its expiry is an FX validation window. At purchase, the server resolves the product and calculates pricing again. The UI converts prices to JS `Number` and formats Toman using `en-US` grouping. An FX `409 price_changed` replaces the draft price/token and re-renders confirmation. [List](../../../src/Api/Handlers/ServicesHandler.php#L57-L89) · [FX token](../../../src/Orders/Pricing/ExchangePricing.php#L658-L693) · [Validation](../../../src/Api/Handlers/PurchaseHandler.php#L116-L149) · [Formatter](../../../app/assets/v1.3.5/utils.js#L45-L50) · [Refresh](../../../app/assets/v1.3.5/pages/buy.js#L712-L729) |
| Unavailable offers | The normal purchase menu filters inactive, audience-mismatched or user-hidden panels and skips empty manual stock. The product keyboard can filter `hide_panel`, audience and national stock. A stale selection that resolves to no product sends a generic verification message and returns the user home. [Panel menu](../../../src/Telegram/Keyboard/CatalogMenus.php#L27-L48) · [Product filter](../../../src/Telegram/Keyboard/CatalogKeyboard.php#L44-L60) · [Stale selection](../../../src/Telegram/Handlers/PurchaseSelection.php#L388-L407) | The country list excludes Jovad and filters active, eligible panels with manual stock and available creation capacity. `services` filters audience and national stock, and its query has no equivalent `hide_panel` predicate. The buy UI shows an empty state for no results. A stale selection can return product/panel 404 or a 409 for a disabled/full panel or depleted stock. [Countries](../../../src/Api/Handlers/CountriesHandler.php#L15-L49) · [Services](../../../src/Api/Handlers/ServicesHandler.php#L17-L70) · [Empty state](../../../app/assets/v1.3.5/pages/buy.js#L359-L369) · [Purchase gates](../../../src/Api/Handlers/PurchaseHandler.php#L66-L114) · [Stock](../../../src/Api/Handlers/PurchaseHandler.php#L436-L455) |

The schema stores product terms and base prices as text, with a row PK, nullable external code and role-price overrides. Invoice terms, displayed name and price are stored separately and may outlive the catalog row. FX pricing snapshots can contain floats, rates, rounding step and source metadata, and the FX builder returns null when there is no FX context. Telegram’s identity recorder can extend purchase evidence with the catalog row ID or custom marker. Mini App stores available pricing snapshots on invoice paths. Historical term, price and identity evidence therefore varies by path. The current rate, a current catalog match, an FX token or a localized label cannot fill a historical evidence gap. [Product DDL](../../../table.php#L1257-L1278) · [Invoice DDL](../../../table.php#L1321-L1346) · [Snapshot builder](../../../src/Orders/Pricing/ExchangePricing.php#L373-L397) · [Telegram capture](../../../src/Telegram/Handlers/ConfirmPurchase.php#L248-L256) · [Identity recorder](../../../src/Telegram/Support/ServiceProductIdentity.php#L30-L39) · [API capture](../../../src/Api/Handlers/PurchaseHandler.php#L181-L192) · [API persistence](../../../src/Api/Handlers/PurchaseHandler.php#L290-L299)

## Proposed read contract

Use two typed projections from the respective catalog and pricing sources. The catalog describes what a viewer may browse at the time of the read. The quote describes a particular resolved selection and the price evidence supplied by the existing server flow. A projection read performs no reservation, provider call, financial write or quote issuance. Channel code owns translation, HTML escaping, digit grouping, bidi handling and navigation.

| Shape | Proposed fields and invariants |
| --- | --- |
| Envelope | `schema_version` integer, `type` equal to `catalog` or `quote`, and `as_of` UTC RFC 3339 timestamp from the projection source. Scope and viewer authorization are resolved on the server. Private data is cache-isolated by authorized context and excluded from shared client caches. |
| Catalog | `offers[]` of `{offer_id, plan_id, location_id, category_ids, kind, label, duration, traffic, limits, availability, price_display}`. IDs are opaque strings. `plan_id` identifies the definition, `offer_id` identifies a scoped sellable/configurable entry, and `location_id` and `category_ids[]` reference scoped locations and categories. A rename or price edit preserves identity. Legacy code, panel name, callback and title are adapter inputs. Choose an immutable scoped mapping before rollout. `kind` is `fixed`, `custom` or `trial`. |
| Labels and terms | `label={key,name}`, with a stable localization key and optional authored plain-text name. `duration` and `traffic` each use `{mode,quantity,unit}`. `mode` is `finite`, `unlimited`, `configurable` or `unknown`. Only finite terms carry a positive decimal quantity string and a source-proven unit, for example `day`, `hour`, `legacy_gb` or `legacy_mb`. The other modes carry null quantity and unit. Custom offers carry separate optional `configuration` with typed min/max or allowed values and units for each axis. A resolved selection supplies its actual terms. Use legacy unit tags until the unit decision. |
| Capacity and availability | `limits` is a list of typed entries `{kind,state,count}` for enforced IP, enforced device and advertised user limits. State describes whether the policy is limited, unlimited, disabled or unknown. Only a known finite count carries a positive integer string. These limits and traffic describe the service. `availability={state,reason}` describes sellability (`available`, `unavailable`, `unknown`; reason is a safe stable code or null). Omit inaccessible entries before serialization. A visible but unavailable offer can convey `stock_empty`, `capacity_reached` or `temporarily_unavailable` where authorized. Availability is an observation without a stock hold. |
| Catalog price | `price_display={kind,amount,tariff}`. `kind` is `indicative`, `on_selection`, `hidden` or `unknown`. `amount` is present for an evidenced indicative price, including a genuine zero. `tariff` is nullable and, when exposed, carries an exact amount and its denominator unit. A hidden price omits both values (null on the wire). A catalog price conveys no promise of the total at purchase. |
| Quote | `quote={quote_ref,offer_id,selection,price,priced_at,expires_at,pricing_revision,status}`. `selection` contains resolved duration and traffic and the applicable connection limits. `price={total,components,provenance}`, with an exact evidenced total or null, optional server-supplied component amounts and provenance such as `server_snapshot`, `legacy_display` or `unknown`. Components use documented types such as `base`, `discount`, or `unit_tariff`, with a denominator for a tariff. Components carry known evidence only. `quote_ref`, `priced_at`, `expires_at` and `pricing_revision` are null where unavailable. An actual server-issued quote reference is opaque and scoped to the viewer and selection. `status` is `priced`, `refresh_required`, `unavailable` or `unknown`. A priced view can show an amount. Confirmation eligibility remains with the existing server flow, including scope, stock and freshness rechecks. |

Separate schema version from pricing revision. Use additive optional fields within v1 and deterministic fallback for unknown enum values. A semantic change to a quantity, price unit or amount representation requires explicit version negotiation. Unknown v1 enum values should degrade to an unknown display state with refresh/back available. Unsupported major versions should fall back to the supported legacy view or a refresh state. A legacy panel FX token remains an opaque compatibility value, never a quote reference or quote expiry synthesized by the adapter. If a replacement quote is issued, require fresh review of its terms and price before any user confirmation.

### Exact amount representation options

| Candidate | Trade-off |
| --- | --- |
| Decimal magnitude `{value,unit,unit_spec_version}` with e.g. `"12500.25"` and a documented legacy unit tag | Can carry a fractional amount or tariff without selecting a base unit. Every consumer needs the unit registry and scale rules, and the producer must prove the legacy unit and source precision. |
| Scaled integer `{amount_minor,currency,unit_spec_version}` with e.g. `"9007199254740993"` and registry-defined scale | Aligns with the CORE-001 shape and can reuse CORE-006 within its signed integer range. The currency, scale, financial bounds and conversion policy remain owner decisions. Tariffs or FX ratios can require separate exact decimal evidence. |

Both candidates use ASCII digits and canonical string syntax, with one representation of zero, no grouping, leading plus, exponent or unnecessary leading zeros. Decimal scale, permitted fraction digits, sign rules per field and maximum length must be documented. Totals and indicative prices are nonnegative. Locale formatting consumes exact strings and a known unit registry. Reading a legacy float and stringifying it cannot recover its original digits. If exact provenance is absent, mark the figure as `legacy_display` or `unknown` and keep it outside the authoritative exact field. Clients use the server total and show supporting evidence when available.

### Synthetic catalog example

The amount uses the decimal candidate to illustrate a possible shape. `legacy_toman` and `legacy_gb` label the sources in the example and carry no approved conversion rule.

```json
{
  "schema_version": 1,
  "type": "catalog",
  "as_of": "2026-01-15T10:00:00Z",
  "offers": [{
    "offer_id": "offer_demo_01",
    "plan_id": "plan_demo_04",
    "location_id": "location_demo_01",
    "category_ids": [],
    "kind": "fixed",
    "label": {"key": "plan.fixed", "name": "نمونه"},
    "duration": {"mode": "finite", "quantity": "30", "unit": "day"},
    "traffic": {"mode": "finite", "quantity": "0.5", "unit": "legacy_gb"},
    "limits": [{"kind": "advertised_users", "state": "limited", "count": "2"}],
    "availability": {"state": "available", "reason": null},
    "price_display": {
      "kind": "indicative",
      "amount": {"value": "12500.25", "unit": "legacy_toman", "unit_spec_version": 1},
      "tariff": null
    }
  }]
}
```

### Synthetic quote example

The example uses a server-issued reference and revision from a hypothetical future read source. A legacy response would leave either field null if the source cannot supply it.

```json
{
  "schema_version": 1,
  "type": "quote",
  "as_of": "2026-01-15T10:00:00Z",
  "quote": {
    "quote_ref": "quote_demo_02",
    "offer_id": "offer_demo_01",
    "selection": {
      "duration": {"mode": "finite", "quantity": "30", "unit": "day"},
      "traffic": {"mode": "finite", "quantity": "0.5", "unit": "legacy_gb"},
      "limits": [{"kind": "advertised_users", "state": "limited", "count": "2"}]
    },
    "price": {
      "total": {"value": "12500.25", "unit": "legacy_toman", "unit_spec_version": 1},
      "components": [],
      "provenance": "server_snapshot"
    },
    "priced_at": "2026-01-15T10:00:00Z",
    "expires_at": "2026-01-15T10:04:00Z",
    "pricing_revision": "revision_demo_03",
    "status": "priced"
  }
}
```

| Synthetic case | Expected behavior |
| --- | --- |
| Fixed `0.5` legacy GB for 30 days, authored name `نمونه` | Both channels retain a finite traffic value and a day duration even if their digits and punctuation differ. A symbolic limit of two users remains distinct from an enforced IP limit. |
| Legacy fixed row carries `Volume_constraint="0"` and `Service_time=null` | A verified legacy zero maps to unlimited traffic. The missing duration stays unknown. A trial with evidenced `500` MB and `3` hours retains both units. |
| Custom offer permits 10 legacy GB for 30 days and a server snapshot records total `"12500.25"` under an evidenced unit | The unconfigured offer has `on_selection` pricing. The resolved quote may show the exact total and a documented per-unit tariff independently. An active zero-input metadata response has no quote. A resolved authoritative total of `"0"` is displayed as zero. |
| A priced selection becomes stale or inventory runs out between reads | A price change yields `refresh_required`, with a newly rendered quote if available. A visible stock drop yields `unavailable`; an audience-hidden offer exposes neither its existence nor price. An older response cannot overwrite a newer selection. |
| Old invoice contains the plan name and price but lacks a trustworthy snapshot | Preserve evidenced invoice terms and approved legacy display text. A subsequently renamed or deleted catalog product leaves history readable. Exact total, revision and expiry stay unknown where evidence is missing. |

## Compatibility and adoption

1. Preserve existing Mini App routes, field names and types, cache/draft behavior, and Telegram callbacks and `pid:` parsing. Build the v1 adapter alongside them under a separately authorized task. For each read, translate legacy source fields before lossy numeric casts where the original values are available. Distinguish zero, absent and invalid values per source. Resolve a legacy code only under its existing authorization context. Ambiguous or stale lookups produce an unknown or unavailable view and a return to selection. Never infer identity by display name or pick a duplicate for v1.
2. Compare paired redacted fixture projections and document intentional differences with A4. Preserve order and visible plan names for each legacy path. Apply server-side visibility first, including existing channel restrictions. Resolve cross-channel policies for `showprice`, hidden products and provider reachability with the owner before changing visible behavior. Use local strings for labels and safe reason codes. Preserve explicit display of unavailability when omission would confuse a viewer returning to a previously visible selection.
3. Consider reader-only opt-in by channel after the contract, scope and implementation are approved. Mapping for old callbacks and drafts stays in place during the compatibility period. Rollback switches back to the legacy readers and clears version-specific cached display state. Quote, invoice and order references remain valid under their existing owners. This proposal itself can be reverted as a single documentation commit.

## Future acceptance criteria

- **Contract and parity.** Use paired Telegram and Mini App fixtures from the same authorized offer for fixed, custom and trial plans. Assert stable IDs across rename/price edit, labels with and without authored text, escaping in RTL, finite fractions, explicit unlimited, omitted values, malformed and negative terms. Cover explicit day/hour and MB/GB legacy sources, separate connection policies, and locale-independent numeric equality. Run value-normalization and read fixtures against both supported database engines when persistence is involved.
- **Money and provenance.** Run PHP and JS fixtures for zero, fractional decimal, `"9007199254740993"`, signed/unsigned bounds by field, missing unit, exponent/locale input and a legacy float with unknown exact provenance. Compare digits end to end. After policy approval, add golden fixtures for the currency registry, FX step/tie boundaries, tariff, discount order, stale rate and display rounding. Keep the final display amount traceable to the server snapshot and ensure historical rendering survives a newer tariff or a removed plan.
- **Availability and freshness.** Assert audience and location checks for lists and direct lookups, no disclosures across viewer or store, distinct empty list and transient uncertainty, stock/panel changes after list load, disabled custom offers, same-price/new-revision behavior, stale quote refresh, and out-of-order custom fetches. Include the legacy zero-input metadata and a genuine free quote as separate fixtures. Use a fixed test clock with expired, current and unknown-expiry evidence. Assert projection execution issues no writes, reservations or provider calls.
- **Compatibility.** Keep Telegram code and `pid:` callback fixtures, Mini App `services` and `custom_price` response fixtures, and old saved drafts working with the existing entry points. Cover duplicate/empty codes, unknown enum values, unsupported schema version, and fallback to the legacy reader. Require source-backed v1 parity for shared domain values with independent channel presentation assertions. Exercise rollback using the same read fixtures.

## Decisions for the owner

- **Units and bounds.** Select the canonical currency unit and registry, the supported display denominations and exact conversion evidence for historical rows, and permitted precision/ranges. Decide traffic base and naming (decimal vs binary), when hours or days apply, and legacy zero and trial mappings where source context is ambiguous. Decide which connection limits are shown and how they are described.
- **Rounding.** Decide mode, tie behavior, step and the stages for FX, tariff, discount and final totals. Decide display precision independently and how exact totals are presented when a display value is rounded.
- **Pricing and availability.** Decide role/default prices, precedence and visibility of FX, tariff, discount and other components, quote lifetime and reprice/review rules, valid-free treatment, stale-rate handling and stock/price visibility across channels. Confirm when unavailable offers are hidden or shown and whether current channel differences are intentional.

A5 can review the evidence and contract now. A3 input is requested on scoped identity and visibility. A4 input is requested on localization, stale/unavailable states and parity fixtures. A2 input is requested on repeatable database read fixtures and rollback coverage. Record accepted policy and exact implementation scope through merged governance before adopting a runtime contract.

## Verification

Local Python checks parse both synthetic JSON examples, compare the selected terms and exact amount strings, and validate source links and line anchors against the fetched base. Runtime contract, database, Telegram and browser behavior are future acceptance runs. The PR records the exact head, trusted target scope guard, diff check and observed local verification results. No live data or external product services were used.
