# CORE-031 — Recorded order evidence

SETUP-026, milestone 15. Base ad8307e5edb2e1bc8900cb5cd0470c706b3c24c2. The [task card](../tasks/CORE-031.md) and [ARCHITECTURE-006](../decisions/accepted/ARCHITECTURE-006.md) authorize the six delivered paths.

## Existing operator surfaces

OrderEvidence takes the already-selected source, kind and recorded status. The projector returns a stable internal state and plain Persian context. Web purchases and operations display it beside the legacy badge. On small screens the operations note is available in the existing row detail sheet. Telegram shows one additional line in the existing authorized detail reply. The original amount and status labels remain visible on every surface.

| Selected source | Recorded evidence | Context shown |
| --- | --- | --- |
| Invoice purchase | paid | The order records payment. Settlement and delivery remain unverified by this row. |
| Invoice purchase | active, held, limited, expired, disabled or removed | The row describes a subscription lifecycle. Settlement needs its own evidence. |
| Invoice purchase | unpaid, pending, manual review or explicit pending refund | Identify the missing payment, delivery, review or refund outcome. |
| Service operation | paid versus done or completed | Separate recorded payment from explicit recorded operation completion. Completion describes the operation row. |
| Service operation | pending, applying, processing, review or failure | Identify an unresolved outcome or give neutral closure context where applicable. |
| Payment report in Telegram | waiting, paid, reconciling, or expired | Distinguish receipt review and a recorded payment from observed settlement or delivery. |
| Any | Unknown source, unsupported kind, unrecognized state or malformed value | Show neutral unknown evidence and keep the original label. |

The projector consumes no identifiers, amount, provider response or related row. It does not derive scope, infer invoice/operation/receipt correlation, or determine eligibility for a retry. Existing web role checks, CSRF, filters, paginator, amount, row identity, reconciliation controls, Telegram routes and receipt callbacks stay in their respective handlers. The pre-existing subscription lookups in Telegram detail are outside the projection. [Projector](../../../src/Orders/Presentation/OrderEvidence.php) · [Purchase list](../../../panel/invoice.php) · [Operation list](../../../panel/service.php) · [Telegram detail](../../../src/Admin/Telegram/Handlers/AdminOrderDirectory.php#L199)

## Verification

The permanent fixture drives ten existing web renders and eleven Telegram callbacks. It compares all existing form/table/link markup after removing only the new note and normalizing the per-session CSRF token. It compares the ordered original SQL strings and the Telegram reply, including callback controls and the parse mode, after removing the new line. The pinned SETUP-026 signature is 8b32c8204d18c4f4fa6806d86dbef9d374e9fc7a5d3e07dd2ca212a1e3d259d8. Reproduce in a separate baseline checkout by copying the focused test there and running it with --capture on both revisions.

Coverage includes administrator and support roles, private and public selected rows, exact filters and page boundaries, empty/missing detail and unchanged Telegram list, same numeric ID in the three record sources, malformed states, receipt action availability and explicit completion. The fixture records six or seven web SQL statements including header work and two or three Telegram statements including existing navigation bookkeeping, with identical per-view traces between revisions. The in-memory fixture reuses CORE-015's synthetic data and layout bootstrap. The native run imports those synthetic rows into the CI-selected empty loopback schema, checks the same signatures, and rejects other schemas or nonempty fixtures. Telegram output is captured via a local transport stub.

PHP 8.2.36 and 8.4.28 passed syntax, CORE-015 and CORE-016. The focused fixture and exact baseline comparison passed with each PHP version across SQLite, MariaDB 11.4.14 and MySQL 8.0.46.

Chromium 156 exercised both revisions at 390 px and 1280 px using the actual web pages and existing layout JS. It checked the unauthenticated redirect, retained table status/selection, mobile operation details and desktop reconciliation controls, and confirmed that support lacks the deletion and reconciliation actions. External requests were blocked. Local frames are under /workspace/scratch/core031-evidence. To reproduce, prepare and serve the synthetic CORE-015 fixture with --prepare-web, as described in its [handoff](CORE-015.md). Open /fixture-session, read the purchase badge on the first page, and open the review-rename operation via the mobile row. Use /fixture-session?role=staff for the support view.

### Measured cost

Seven measured batches of 25 loopback requests followed one warm-up, alternating revision order. PHP 8.4.28 served the actual synthetic pages with SQLite and existing role sessions. All measured ranges overlap. The timings include setup, SQL and rendering and are not estimates of native database latency.

| Route | Base median (range), ms | Candidate median (range), ms | Base / candidate bytes |
| --- | --- | --- | --- |
| Purchase page | 2.056 (1.978–2.856) | 2.348 (1.913–2.810) | 98,636 / 99,520 |
| Operation page | 2.159 (1.887–2.400) | 1.906 (1.830–2.020) | 98,540 / 99,387 |
| Open operations | 1.823 (1.762–2.069) | 1.776 (1.713–2.469) | 93,253 / 93,563 |

## Commercial-policy options for the owner

- **Personal discounts.** Choose integer percentages with a bound or exact decimal percentages with an explicit scale and bound. Separately decide whether invalid or out-of-range values reject the configuration or are clamped with an audit event. The current 7.5% fixture yields 930.465 in Mini App and 925.4625 in Telegram on 1000.5. Negative and over-100 percentages show why the treatment of invalid values is an independent choice. Any adoption needs fixed and custom fixtures for zero, fractional, negative, malformed and high rates. [CORE-029 matrix](CORE-029.md#observed-channel-differences)
- **Coupons and quote authority.** Choose exclusivity or an explicitly ordered combination of personal and coupon discounts, and decide whether the first display is indicative or a versioned quote that requires renewed confirmation when terms change. Under FX, one fixed fixture initially showed 1510 in Mini App and then finalized to 1470 after a coupon, while Telegram repriced to 1470. A verified scoped issuer could own the final amount. The compatibility alternative keeps the existing channel confirmations and uses shadow comparison until policy and source proofs are ready. [CORE-029 matrix](CORE-029.md#observed-channel-differences)
- **Rounding and units.** After verifying exact source unit and precision, compare one accepted final rounding step with explicitly specified intermediate steps for FX or coupons. The custom FX coupon fixture ends at 580 in Mini App and 590 in Telegram. Cover ties and the smallest representable amount at each chosen stage, with parity from accepted quote evidence to persisted checkout and display. Legacy display labels remain observations under current policy. [CORE-029 matrix](CORE-029.md#observed-channel-differences) · [CORE-027 provenance](CORE-027.md#fixed-price-provenance)
- **Follow-up authority.** Decide which scoped evidence may establish settlement, fulfillment outcome and permission to repeat an uncertain effect. Candidate inputs include verified payment evidence, explicit operation/fulfillment records and typed correlation established by the issuing authority. Existing order statuses alone leave those decisions open. Require conflict, unknown, idempotency and cross-scope acceptance cases before exposing new actions. [Architecture](../decisions/accepted/ARCHITECTURE-001.md)

## Reference comparison and rollback

- AmoBot has separate order detail and retry/cancel routes. CORE-031 keeps recorded evidence alongside the existing detail without deriving action authority. [Pinned source](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/routes/api.php#L187-L190) · [MIT license](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE)
- ShopVPN resolves the caller's order before returning details and uses a separate delivery route. CORE-031 consumes only the already-selected row and introduces no route or delivery access. [Pinned source](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/web_store/routes.py#L439-L455) · [Source-available license](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE)

Reference comparison was source-only. To roll back, revert the single delivery commit. The change requires no data or schema rollback.
