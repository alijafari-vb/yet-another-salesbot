# CORE-056 recorded commercial evidence

`CommercialRecordedEvidence::inspect()` projects one checkout and its already-authorized source records through the CORE-055 inspectors. It operates on values from a caller-owned snapshot. It uses no database connection, system clock, provider, wallet, or mutable runtime policy. A3 can call it after its scoped read. A4 can render the resulting evidence and its gaps. The schema version is 1.

## Read and identity contract

Pass a store `ScopeRef`, the exact owner and checkout reference, an explicit `DateTimeImmutable` observation cutoff, and the bounded row sets below. The reader establishes the store boundary before querying legacy tables, which carry owner IDs but lack a canonical `ScopeRef`. Each source accepts one native associative row, two rows to represent ambiguity, an empty list for an observed absence, or null/omission for an unavailable source. Use exact binary comparisons for legacy identifiers, under the same read-only snapshot. Fetch at most two rows where cardinality is unproven.

| Key | Source and match |
| --- | --- |
| `checkout` | `checkout_order` by exact `checkout_id` and `id_user`. The amount fields are `final_price`, `wallet_amount`, and `external_amount`. The adapter holds dependent evidence if the checkout identity conflicts. |
| `payment_checkouts` | The checkout candidates in this store for the same owner and exact original `payment_order_id`. Include competing checkouts even when their status differs. One exact candidate is required. |
| `journal` | `payment_fulfillment` by the exact original order reference. The journal operation must match the checkout operation and the journal must bind the native report primary key. |
| `payment` | `Payment_report` selected by that journal primary key and authorized owner. The adapter checks the primary ID, original order ID, owner, and report `id_invoice` against checkout `op_key`. The checkout operation must agree with the operation key. A populated `settle_order_id` must equal the original order reference. |
| `invoice` | `invoice` by exact `meta.invoice_id` and owner, with exact `Service_location` against `meta.invoice_panel`. A scoped invoice ID and panel are required for an invoice association. |
| `history` | `invoice_sales_history` by that exact invoice and owner. Its `price_product` supplies the original recorded sale. An exact archived invoice and owner with a documented unit can still establish the sale after invoice cleanup. A conflicting current invoice withholds the archive projection. The mutable invoice price is outside the projection. |

The payment section exposes the exact report and journal references, their separate status fields, the report creation time parsed with the admitted payment policy, and journal creation and completion times where available. Its verified state describes the exact linked `paid` report amount. Consult `checkout.funding` for the split and the price trace's payment stage for the comparison with the external portion. A previous report with the same order string or another payment attempt cannot fill an absent original link. A null journal report ID leaves the payment unknown. A report marked `paid` can coexist with a processing journal.

## Supplied provenance

- `units` has optional `checkout_order`, `Payment_report`, and `invoice_sales_history` witnesses. Each witness contains `scope`, `owner`, `ref`, `source`, `observed_at`, and `unit`. Bind `ref` to the checkout ID, report primary ID as a decimal string, or invoice ID, respectively. The adapter verifies the association and cutoff. The authorized reader establishes the source and unit. `IRR` is a whole rial. `toman_v1` uses the admitted 10-to-1 display mapping in reverse only for witnesses that establish this stored unit. Native nonnegative decimal strings or PHP integers are supported. Exact trailing zeros are retained in `recorded`. Fractions smaller than one rial, ambiguous units, and out-of-range values are withheld from canonical arithmetic.
- `pricing.kind` is `fixed` or `custom`. Its `binding` is a source witness with the same scope, owner and exact checkout `ref`, plus `quote_ref`, `offer_ref` and `catalog_revision`. Supply the original typed `QuoteSnapshot` and any observed same-offer revisions as a list in `pricing.quotes` (maximum 64). The reader gets the snapshots through `QuoteSnapshotRepository` under the requested scope. Each later revision needs an entry in `pricing.revision_sources` keyed by quote reference, with an independent witness for the same scope and owner, exact quote `ref`, `source` and `observed_at`. Observations must be at or after their quote issuance and at or before the cutoff. Without a verified observation, a same-offer snapshot is withheld from the revision list. The optional `base` witness binds the exact quote reference, recorded `amount` and `unit`. `adjustments` uses the CORE-055 observation format. It preserves the supplied comparison order, explicit rounding and observed amounts. The adapter checks the quote binding independently of checkout metadata and lists witnessed revisions by issuance time. The `original` flag marks the bound quote. A newer snapshot never replaces it. CORE-055 applies its quote window to the comparison. The chronological revisions and independently verified archived sale remain available after the window closes.
- `refund` can carry CORE-055 `cycle`, `components`, `service`, `settlements`, and a caller-selected `comparison`. The adapter requires an exact invoice and original paid report, a coherent recorded split, a matching external amount, and matching invoice and payment references on the cycle. The caller establishes the funded cycle, attributed components and service freshness, and links any recorded credits to that cycle. An accepted `cancel_service` row can support observation of the request. The fixture establishes the recorded credit separately using an exact wallet ledger row with matching owner, invoice, credit direction, refund category and amount. The synthetic fixture independently designates the funded cycle and comparison basis. The reported credit and arithmetic comparison have separate fields and may differ.
- `cost.facts` accepts CORE-055 `direct_cost`, `overhead` and `fee` records for this checkout, each with independently confirmed scope, source identity, exact IRR and effective time. The adapter supplies the verified checkout obligation as the price input. `cost.scenario` is an explicit optional comparison. A missing fact remains unresolved, including a fee with no evidence of zero.

Use one snapshot whose read observations are valid at the supplied cutoff. The cutoff bounds dated witnesses, quote observations and service facts. Current-state legacy rows do not reconstruct historical status transitions. To publish an earlier status, the reader needs retained evidence at that time. Typed evidence must satisfy the admitted CORE-055 contracts. Invalid argument shapes or out-of-scope typed facts raise exceptions. Bounded native absence and contradictions are represented with states and reason codes. An out-of-range native funding sum reports `funding_sum_out_of_range` and withholds the split from the CORE-055 arithmetic.

## Consumer examples

A3 can build the bounded row sets from a caller-owned snapshot and pass optional witnessed sources when it has them.

```php
$result = CommercialRecordedEvidence::inspect($scope, $owner, $checkoutRef, $asOf, $nativeRows, $witnesses);
$original = $result['original_price'];
$paidObservation = $result['payment'];
$firstGap = $result['price']['trace']['first_unverified_stage'] ?? null;
$firstDivergence = $result['price']['trace']['first_divergent_stage'] ?? null;
```

A4 can read `original_price.amount.money` when `original_price.state` is `verified`, and render the original sale separately from a later entry in `price.quote_revisions`. `Money` serializes amount minor as a decimal string with `currency: IRR` and `currency_spec_version: 1`. Amount evidence also contains the recorded decimal text, source unit, source token, and observation timestamp when available. `checkout`, `payment`, `invoice`, `original_price`, `price`, `refund`, and `cost` are always present. Each exposes `state` and `reason`; details may be omitted or null on unavailable or conflicting evidence. Preserve unknown, conflict, and CORE-055 divergence as distinct states. A report ID, journal ID, and order reference describe different native identities. Refund comparison and recorded credit stay separate. Cost difference is a comparison using the recorded obligation.

## Open authority decisions

- The live checkout runtime records an operation key, a final price, and invoice metadata. The admitted quote contract has its own quote reference, offer and revision. The legacy checkout metadata supplies no general original quote binding. A confirmed provenance source for binding a particular legacy checkout to a canonical quote is still needed. The fixture uses explicit external binding evidence.
- `checkout_order` stores integer amounts without unit metadata. `Payment_report.price` and `invoice_sales_history.price_product` are legacy text. Matching numerals, a label, and a current catalog value cannot resolve the stored unit or prove the origin of a historical value. Admission of per-path historical unit evidence remains open. Missing witnesses keep the canonical amounts unknown.
- CORE-055 compares only evidenced adjustments in caller-supplied order. Current bot and Mini App calculation paths still need an owner decision on price authority, adjustment precedence, and which dated FX or rounding evidence to retain.
- The accepted cancel request records a disposition and amount. The invoice-linked ledger credit can prove a recorded wallet effect. These records alone do not identify which funded cycle or add-ons qualify for a refund, select a comparison basis, or establish fee or cost recognition. The fixture supplies independent synthetic provenance for cycle, service, and cost. No historic fee, overhead, vendor cost, accounting recognition, refund eligibility or destination is inferred by this adapter.

## Verification

Run `scripts/tests/core-056-recorded-commercial-evidence.php` on an empty loopback `faoxima_core_056_recorded_commercial_evidence` schema. The fixture uses admitted quote storage, checkout and fulfillment DDL, the reporting snapshot writer, the wallet ledger DDL and minimal legacy report, invoice and request columns. Independent assertions check source row identities and amounts, fixed and custom quotes, original versus later price revisions, original payment versus replacement, same-order report identity, mixed funding, missing and contradictory rows, owner/scope and cutoff, and independent refund and cost observations. Repeat reads compare byte-identical results inside the read-only transaction. After rollback, the fixture compares the complete source row bytes and counts. All data is synthetic.

CORE-056 and the admitted CORE-055 regression both passed in all four combinations. The local scope and batch verifier test suite also passed all 22 tests.

| PHP | Database | Fixed example with refund and cost | Custom example |
| --- | --- | ---: | ---: |
| 8.2.36 | MariaDB 11.4.14 | 250.98 µs | 57.27 µs |
| 8.4.28 | MariaDB 11.4.14 | 242.62 µs | 60.97 µs |
| 8.2.36 | MySQL 8.0.46 | 233.79 µs | 67.58 µs |
| 8.4.28 | MySQL 8.0.46 | 254.78 µs | 60.75 µs |

Warm measurements use the already-read fixture inputs, 300 warm-up calls and the median of nine batches of 1,000 calls. Timings cover projection and comparison, excluding database reads and JSON encoding.
