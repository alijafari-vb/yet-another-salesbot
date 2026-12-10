# CORE-025 — Canonical Money and immutable quote evidence

SETUP-021, milestone 10. Base 9dd87b06807476f9d6ddad1bc73b9fe7eb7f3c76. The six added paths implement the bounded, application-independent contract in [ARCHITECTURE-001](../decisions/accepted/ARCHITECTURE-001.md). Existing quote display can carry legacy observations under its own provenance. Canonical Money creation requires an already verified IRR amount.

## Contract

- Money uses exactly the object below, with an integer version and the currency spec fixed to IRR v1. The amount is an ASCII signed decimal string in the inclusive range −9223372036854775807 through 9223372036854775807. IRR has exponent zero. Zero is spelled "0". The parser rejects extra or missing fields, unknown currencies or versions, numeric JSON amounts and noncanonical strings. Checked addition, subtraction and comparison delegate to ExactInteger after comparing the currency and version.
- IrrDisplay::tomanV1 returns an ungrouped decimal string. Dividing by 10 by digit position preserves sign and the exact nonzero fractional digit. For example, −1 rial displays as "-0.1" toman and 9007199254740993 rial as "900719925474099.3" toman. Locale formatting belongs to the reader. The display string carries no authorization or canonical input provenance.

    {"amount_minor":"9007199254740993","currency":"IRR","currency_spec_version":1}

QuoteSnapshot is an internal v1 object with exactly these nine fields. Factories parse PHP arrays with decoded scalar types, and JSON serialization emits stable field order. The quote contains internal scope identifiers and is suitable for internal evidence handling.

| Field | Contract |
| --- | --- |
| schema_version | Integer 1. |
| scope | Existing store-kind ScopeRef with exact tenant and store IDs. Hydration requires an independently supplied expected store scope. A mismatch fails before hydrating amounts or lines. Callers authorize access separately. |
| quote_ref, offer_ref, catalog_revision | Opaque nonempty UTF-8 strings without separators or control characters. Values are preserved verbatim. Reference generation, uniqueness enforcement and referential resolution belong to the issuing service. |
| issued_at, expires_at | UTC Gregorian timestamps using YYYY-MM-DDTHH:MM:SSZ. expires_at is explicitly nullable and must be at or after issued_at when supplied. expiryReachedAt returns null for missing expiry evidence, false before the recorded instant and true at or after it. This exposes chronology only. |
| total | Supplied canonical Money. The snapshot preserves the amount, including zero and sign. The issuer owns sign policy and total determination. |
| lines | Ordered list of {amount, terms}. Amount is supplied canonical Money. Terms are an ordered list of {key, value}; keys are distinct nonempty UTF-8 strings without separators or controls. Values are exact UTF-8 strings or explicit null. Term names, units and commercial meaning are supplied by the issuer. Empty line or term lists carry no component or term evidence. |

The line amounts may describe qualifying or supporting evidence, so the snapshot preserves the supplied total independently. In the synthetic fixture the first line retains selected duration and explicit unknown capacity. The second line carries a signed supporting amount. The snapshot copies both lists and rebuilds term entries to sever PHP references from caller-owned variables. Recovery uses the scope-checking array factory. This slice reaches the value-object boundary. Provider, persistence, channel adapters, pricing/expiry policy and purchase eligibility are future work under separate authorization.

## Verification and cost

- PHP 8.2.36 and 8.4.28 both passed syntax checks, CORE-006 (7,846 assertions per runtime), PLAT-006 scope, and the CORE-025 fixture. The fixture covers the symmetric bounds, exact arithmetic above JavaScript's safe integer range, overflow, unknown currency/version, type coercion, decimal display, scope mismatches, malformed and nullable expiry, the exact expiry boundary, alias resistance and byte-stable scoped round trips.
- Node 24.22.3 parsed the fixture from --fixture, reserialized the identical bytes and verified the signed line amounts with BigInt. The fixture uses synthetic scope and quote IDs. This is a channel-neutral wire check for a pure PHP contract. Browser and SQL-specific behavior enter at the adapter slice. The existing hosted PHP jobs discover the focused script through their normal fixture glob. It opens zero database connections and requires no fixture credentials.
- Run php scripts/tests/core-025-money-quote-contract.php for assertions, add --fixture to emit the golden quote JSON, or --benchmark for synthetic CLI timings. Measurements below use the PHP CLI containers on the same host, nine batches of 10,000 calls after one warm-up batch. They include JSON encoding, decoding and hydration. Money also includes exact toman conversion. Timing is informational and scoped to the in-memory fixture.

| PHP | Money round trip and toman, median (range) | Two-line quote round trip, median (range) |
| --- | --- | --- |
| 8.2.36 | 1.626 µs (1.545–1.872) | 12.014 µs (11.622–16.990) |
| 8.4.28 | 1.661 µs (1.627–1.690) | 12.449 µs (12.210–15.598) |

The single Money example encodes to 78 bytes and the two-line quote to 649 bytes. A1 and A2 share the accepted Money wire object. Cross-role schema parity with REL-025 belongs to combined admission.

## Pinned reference comparison

- AmoBot reuses one checkout across bot and web and verifies the optional displayed amount inside checkout. YASB keeps the canonical amount reusable across channels and leaves commitment with the future commercial authority. [Source](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Modules/Store/Services/CustomerCheckout.php#L63-L76) · [MIT license](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE)
- ShopVPN projects price, duration, capacity and stock separately. The quote fixture preserves term evidence separately from Money, while availability remains with its own source. [Source](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/web_store/routes.py#L95-L110) · [Source-available license](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE)
- MirzaBot's reporting converts aggregate prices to floats before formatting. The exact Money path uses canonical strings and digit-position display, leaving report observations with their existing provenance. [Source](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/admin.php#L336-L347) · [AGPL-3.0 license](https://github.com/mahdiMGF2/mirzabot/blob/e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7/LICENSE)

The comparison was source-only. To roll back this slice, revert its six additions. Application call sites and persisted state have no dependency on this increment.
