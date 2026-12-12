# CORE-039 — Rebecca traffic evidence for service detail

SETUP-034, pinned base `210a1fad96b676a856af0d10de8264b035ceb581`. This is direct V1/F01 evidence for the existing Rebecca service detail read. [Task card](../tasks/CORE-039.md) · [ARCHITECTURE-014](../decisions/accepted/ARCHITECTURE-014.md)

## Contract and source

The existing `GET` action `service` adds `traffic_evidence_v1` to Rebecca detail responses. It has exactly three fields, `usage`, `quota`, and `remaining`. Each field carries a `state` and `bytes`. Known bytes use canonical nonnegative decimal strings through signed 64-bit max. Unknown and unbounded bytes are `null`.

| Source evidence | Usage | Quota | Remaining |
| --- | --- | --- | --- |
| Validated usage 250 and raw integer quota 1000 | Known `"250"` | Known `"1000"` | Known `"750"` |
| Usage at or above a known quota | Known positive | Known positive | Known `"0"` |
| Validated usage 250 and explicit null quota | Known `"250"` | Unbounded | Unbounded |
| Wire usage zero and quota 1000 | Unknown | Known `"1000"` | Unknown |
| Validated usage 250 and quota omitted, malformed, or zero | Known `"250"` | Unknown | Unknown |
| Old cache shape or saved-link fallback | Unknown | Unknown | Unknown |

The pinned Rebecca DTO declares nullable `data_limit` and integer `used_traffic`. Its detail endpoint sets usage to zero when the caller lacks traffic visibility. The adapter carries the existing driver's positive `usage_bytes` and captures positive typed or explicit null quota before legacy conversion. This preserves the distinction between an omitted quota and a null quota. The field uses integer subtraction, including above JavaScript's safe integer limit. The refund evidence follows its existing independent path. [Pinned DTO](https://github.com/alijafari-vb/Rebecca/blob/d36787338ee967404052a1a3435e9603623286f3/internal/app/user/dto.go#L127-L148) · [Pinned traffic masking](https://github.com/alijafari-vb/Rebecca/blob/d36787338ee967404052a1a3435e9603623286f3/internal/app/api/users.go#L200-L225) · [Driver audit](REL-004.md) · [Refund evidence](CORE-005.md)

The detail handler uses its existing selected invoice, owner lookup, exact username, order-scoped panel cache key and subscription-token comparison. The new field needs matching account names. When both panel IDs are recorded and disagree, it reports unknown, consistent with the existing snapshot identity check. When a provider omits its numeric ID, the existing supplementary lookup remains independent of the detail driver's exact-name validation. New cache entries can carry the provenance in the existing 20-second cache. The provenance is removed before the invoice snapshot is saved. The shared payload builder defaults to the prior response shape for payment status and config callers. Stock, manual and other providers keep their prior shapes. [Adapter](../../../src/Services/Panels/PanelInspection.php) · [Detail handler](../../../src/Api/Handlers/ServiceHandler.php) · [Snapshot identity check](../../../src/Services/Subscriptions/SubscriptionInvoice.php)

## Acceptance evidence

- [x] The new fixture ran the real service handler, adapter, Rebecca driver, and SQL paths with an isolated synthetic loopback panel and a test double at the Redis boundary. The first finite case failed on the pinned base because the field was absent. All 44 cases passed on PHP 8.2.36 and 8.4.28 paired with MariaDB 11.4.14 and MySQL 8.0.46. The cases cover typed and malformed evidence, integer bounds, missing provider ID, cache and exact identity, wrong method and owner, saved-link fallback, stock and manual data, and the shared builder. The unchanged REL-004 driver suite passed all 66 checks on both PHP versions.
- [x] All 44 captures per combination matched the pinned base after removing only the additive wire field and the private cache payload field. HTTP bodies, status and response headers retained parity. All 834 attempted SQL statements, 36 loopback provider GETs, cache operations and TTLs, and resulting invoice snapshots matched. The comparison normalizes only generated observation timestamps. Cold finite reads used 22 attempted SQL statements and one panel GET. Cache hits used 21 and zero. The saved-link fallback retained its two reads, including the existing ID lookup. No persistent tables were created by the fixture.
- [x] The first hosted candidate sent a new named argument to the legacy four-argument facade used by the existing PLAT-008 config-selection fixture. The rejected call returned 502 for omitted selectors. The revised call supplies an optional positional argument for Rebecca and keeps the original four arguments for other providers. The PLAT-008 fixture is unchanged. [Initial hosted regression](https://github.com/alijafari-vb/yet-another-salesbot/actions/runs/48914500827)
- [x] The unchanged EXP-038 Chromium regression passed four RTL/LTR light/dark layouts, including exact-order requests, manual refresh, and discarded obsolete reads. It measured a 4.80 ms median and 5.80 ms p95 from fixture response to layout across 21 reads. Combined browser consumption of the new field is EXP-039's scoped work. [Browser fixture](../../../scripts/tests/exp-038-service-detail-evidence.cjs)

| PHP 8.4 loopback median / p95 | Base cold | Initial candidate cold | Base cached | Initial candidate cached |
| --- | ---: | ---: | ---: | ---: |
| MariaDB | 4.72 / 7.11 ms | 4.49 / 4.74 ms | 4.08 / 4.94 ms | 3.85 / 4.49 ms |
| MySQL | 7.32 / 8.10 ms | 7.19 / 9.31 ms | 6.60 / 8.09 ms | 6.42 / 8.54 ms |

These are whole fixture HTTP times, including database setup and the synthetic provider on cold reads. The timings are descriptive. The statement and request traces establish the work performed.

Replay using an empty disposable loopback database named `faoxima_core_039_rebecca_display_evidence` and a fixture account with `SELECT` and `CREATE TEMPORARY TABLES`. With the existing `FAOXIMA_TEST_DSN`, `FAOXIMA_TEST_DB_USER` and `FAOXIMA_TEST_DB_PASSWORD` set, run `php scripts/tests/core-039-rebecca-display-evidence.php`. Use `--export` to compare legacy wire bytes and operation traces, or `--benchmark` for 21 cold and 21 cached requests. The existing renewal schema fallback is exercised with persistent DDL blocked by the fixture. [Executable fixture](../../../scripts/tests/core-039-rebecca-display-evidence.php)

## Remaining acceptance

Live provider parity and support for other provider traffic semantics, expiry, and online evidence remain open. The field carries no observation timestamp or freshness assertion. Full F01 and V1 acceptance require separate evidence. A scoped revert removes the additive display field. Legacy code ignores the private key in any cache entry until its normal expiry. No migration is required.
