# CORE-040 — Rebecca expiry and last-seen evidence

SETUP-035, pinned base `f3797990f46a6dbdabe76d275f88a3cf34ead6b8`. This is direct V1/F01 evidence for the existing Rebecca service detail read. [Task card](../tasks/CORE-040.md) · [ARCHITECTURE-015](../decisions/accepted/ARCHITECTURE-015.md)

## What the producer can establish

The existing Rebecca `service` GET adds `subscription_time_evidence_v1` with exactly `expiry` and `online`. The previous fields and `traffic_evidence_v1` remain available to their current callers. Shared payment and config payloads retain the prior shape. [Handler](../../../src/Api/Handlers/ServiceHandler.php) · [Traffic evidence](CORE-039.md)

| Provider input | New display evidence |
| --- | --- |
| Positive integer expiry from 1 through 253402300799, with no deferred expiry | `{"state":"known","unix_seconds":"2000000000"}` for an input of 2000000000 |
| Explicit null expiry with confirmed nondeferred status | `{"state":"unbounded","unix_seconds":null}` |
| Omitted, zero, ill-typed, out-of-range, deferred or contradictory expiry | `{"state":"unknown","unix_seconds":null}` |
| Valid UTC last-seen timestamp | `{"state":"timestamp","value":"2024-02-29T23:59:58Z"}` for that instant, at whole-second precision |
| Missing, null, malformed or unsupported presence data | `{"state":"unknown","value":null}` |

Rebecca's DTO uses a nullable integer for `expire`. The read copies the nullable database value. On hold, Rebecca rejects a positive absolute expiry and derives the deadline on activation from the hold duration. Disabling an account can retain information used to restore on-hold status. The adapter treats null expiry as unbounded for active or limited accounts without deferred markers, and for disabled accounts only if the two hold fields are explicitly null. An expired account with a null expiry is contradictory. [Pinned DTO](https://github.com/alijafari-vb/Rebecca/blob/d36787338ee967404052a1a3435e9603623286f3/internal/app/user/dto.go#L127-L147) · [Read mapping](https://github.com/alijafari-vb/Rebecca/blob/d36787338ee967404052a1a3435e9603623286f3/internal/app/user/user_get.go#L218-L237) · [On-hold validation](https://github.com/alijafari-vb/Rebecca/blob/d36787338ee967404052a1a3435e9603623286f3/internal/app/user/validation.go#L382-L404) · [Activation](https://github.com/alijafari-vb/Rebecca/blob/d36787338ee967404052a1a3435e9603623286f3/internal/app/user/lifecycle.go#L199-L224) · [Restore-on-hold rule](https://github.com/alijafari-vb/Rebecca/blob/d36787338ee967404052a1a3435e9603623286f3/internal/app/api/admin_lifecycle.go#L171-L185)

The pinned detail endpoint reads last-seen presence from the database, converts a time value to UTC RFC3339 with optional fractional seconds, and passes through stored text. The pinned SQLite writer uses UTC calendar text with a space separator and microseconds. The adapter accepts valid dates in those forms and emits UTC to whole seconds. Unsupported offsets, invalid calendar values, zero-time placeholders and the literal `online` and `offline` strings yield unknown. The endpoint supplies last-seen time and masks usage when necessary. It supplies no current-state sentinel or freshness proof. Source inspection used the pinned AGPL-3.0 repository as a contract reference. [Detail query and mapping](https://github.com/alijafari-vb/Rebecca/blob/d36787338ee967404052a1a3435e9603623286f3/internal/app/user/user_get.go#L143-L156) · [Presence expression](https://github.com/alijafari-vb/Rebecca/blob/d36787338ee967404052a1a3435e9603623286f3/internal/app/online/active.go#L5-L14) · [Time serialization](https://github.com/alijafari-vb/Rebecca/blob/d36787338ee967404052a1a3435e9603623286f3/internal/app/user/users_list.go#L855-L868) · [SQLite writer format](https://github.com/alijafari-vb/Rebecca/blob/d36787338ee967404052a1a3435e9603623286f3/internal/app/nodecontroller/repository.go#L1651-L1656) · [Detail response](https://github.com/alijafari-vb/Rebecca/blob/d36787338ee967404052a1a3435e9603623286f3/internal/app/api/users.go#L200-L225) · [License](https://github.com/alijafari-vb/Rebecca/blob/d36787338ee967404052a1a3435e9603623286f3/LICENSE)

The existing account-name, recorded panel ID, selected-order and cache-token checks apply. The private provenance stays in the existing 20-second panel cache and is removed before saving invoice snapshots. Older cache entries keep admitted traffic evidence but supply unknown time evidence. Saved-link fallback supplies unknown time evidence. [Panel adapter](../../../src/Services/Panels/PanelInspection.php) · [Handler](../../../src/Api/Handlers/ServiceHandler.php)

The old Rebecca detail formatter could throw a `TypeError` when `strtotime` rejected an input and the resulting false reached `jdate`. The Rebecca detail branch now emits null for that legacy field and unknown online evidence, allowing the rest of the response to render. Parseable legacy values keep their original presentation. [Formatter](../../../jdf.php) · [Handler](../../../src/Api/Handlers/ServiceHandler.php)

## Acceptance evidence

- [x] All 88 real handler cases passed in each pairing of PHP 8.2.36 and 8.4.28 with MariaDB 11.4.14 and MySQL 8.0.46. The extended fixture covers omitted, null, positive, invalid and deferred expiry, both source timestamp formats, calendar boundaries, ambiguous presence, exact identity, cached provenance, and saved-link fallback. All 30 cases in the unchanged PLAT-008 config-selection fixture also passed on each pairing.
- [x] The 85 previously returning cases matched HTTP status and raw wire bytes after removing only the new field. All 1,738 attempted SQL statements for those cases matched. All 76 loopback provider GETs across the full corpus, cache keys, TTLs and operations, previous cache fields, and invoice snapshot effects matched. Each of three legacy formatter failures (numeric zero, array and invalid timestamp text) changed from HTTP 500 to HTTP 200. In these cases the handler executes the same initial 11 statements and then completes the existing detail path, reaching the same 22 statements as the ordinary finite read. The fixture normalizes the legacy generated observation times in snapshot comparisons. [Fixture](../../../scripts/tests/core-039-rebecca-display-evidence.php)
- [x] The admitted EXP-039 Chromium regression passed 35 Rebecca traffic vectors, four RTL/LTR light/dark layouts, and Rebecca/Marzban request parity. Its 21 synthetic reads measured 5.70 ms median and 7.70 ms p95 from response to layout. This test exercises the admitted browser view. The new time view and cross-role replay are EXP-040 work. [Browser runner](../../../scripts/tests/miniapp-subscriptions.cjs)

| PHP 8.4 loopback median / p95 | Base cold | Candidate cold | Base cached | Candidate cached |
| --- | ---: | ---: | ---: | ---: |
| MariaDB | 6.44 / 6.90 ms | 5.47 / 6.54 ms | 4.41 / 5.85 ms | 4.80 / 5.88 ms |
| MySQL | 7.96 / 9.45 ms | 7.85 / 9.49 ms | 6.53 / 8.47 ms | 7.12 / 8.19 ms |

These are whole fixture HTTP times, including temporary fixture setup and, on cold reads, the loopback provider. The finite cold and cache-hit traces retained 22 and 21 attempted SQL statements respectively.

## Reproduce

Use the existing empty `faoxima_core_039_rebecca_display_evidence` loopback database and fixture account with `SELECT` and `CREATE TEMPORARY TABLES`. Run `php scripts/tests/core-039-rebecca-display-evidence.php` with the existing `FAOXIMA_TEST_*` environment. The `--export` output adds `wire` as the exact handler JSON. The existing `legacy` entry omits both additive fields. The comparison used the extended fixture in a disposable copy of the pinned base, expected absent time evidence there, and captured the three `jdate` exceptions through the existing generic exception response. The remaining captures can be compared after removing only the time field from the candidate's raw wire. Run with `--benchmark` for 21 cold and 21 cache-hit HTTP reads. [Fixture](../../../scripts/tests/core-039-rebecca-display-evidence.php)

Live provider observations, current online status, other panel semantics and combined UI acceptance remain separate work. The new field needs no database migration. A scoped revert restores the prior handler response. Existing cache entries expire on their normal TTL.
