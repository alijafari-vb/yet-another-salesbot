# CORE-028 — Canonical quote storage and scoped readback

SETUP-024, milestone 13. Base 581c5d443b617a38c9537ef6f99f332722e54013. The [task card](../tasks/CORE-028.md) and [ARCHITECTURE-004](../decisions/accepted/ARCHITECTURE-004.md) authorize the four delivered paths and disposable storage only.

## Repository contract

[QuoteSnapshotRepository](../../../src/Orders/Quotes/QuoteSnapshotRepository.php) receives an existing QuoteSnapshot and an expected store scope supplied by the caller. The caller derives scope and authorizes access independently. The append operation requires an active caller transaction and MySQL or MariaDB in PDO exception mode. Find uses the caller's current isolation view and returns null for a missing valid scoped key. A persisted payload that fails validation raises UnexpectedValueException. Neither operation owns a transaction boundary.

| Operation | Fixture contract |
| --- | --- |
| Identity | Composite primary key of tenant, store and quote reference. The three VARBINARY columns each hold at most 191 bytes and compare exact bytes, including case. The admitted scope/reference rules still apply. The limit is fixture-specific and defines neither an ID format nor an allocation scheme. |
| Payload | BLOB, at most 65,535 bytes. The encoding is the admitted snapshot v1 JSON shape in its serializer order, using unescaped Unicode and slashes. Amounts remain signed decimal strings throughout. Quote and offer refs, revision, line order and terms, and issue and expiry evidence round-trip intact. |
| Append | One INSERT for a new identity. A native duplicate-key result triggers a current locking read of the same scoped key. Exact bytes return duplicate, while different bytes raise a conflict. The repository has no update or replacement operation. Engine lock waits, deadlocks and isolation errors propagate for the caller to handle. |
| Readback | One SELECT with all three key components, then validation through QuoteSnapshot and Money. The embedded scope and quote ref must match the key. Re-encoding must reproduce the stored bytes. This rejects malformed JSON, unknown versions and currencies, numeric amount tokens, invalid amounts or dates, and noncanonical or ambiguous envelopes. Use QuoteReadView for internal presentation after the read. |

The fixture SQL lives in scripts/tests/fixtures. Repository operations assume the supplied schema and perform no DDL. Production persistence, expiry policy, eligibility, exposure and financial authorization require later decisions. [Fixture schema](../../../scripts/tests/fixtures/core-028-quote-schema.sql) · [Quote v1](../../../src/Orders/Quotes/QuoteSnapshot.php#L62) · [Quote read view](../../../src/Orders/Quotes/QuoteReadView.php#L25)

## Verification

The focused fixture matches the existing CI loopback DSN and refuses other database names and nonempty schemas. Use a fresh disposable database for every invocation.

    FAOXIMA_TEST_DSN='mysql:host=127.0.0.1;dbname=faoxima_core_028_quote_repository;charset=utf8mb4' php scripts/tests/core-028-quote-repository.php

Supply the disposable fixture's FAOXIMA_TEST_DB_USER and FAOXIMA_TEST_DB_PASSWORD via the environment. The existing CI PHP loop supplies them and creates the isolated schema. The test itself creates only the authorized fixture table.

The native fixture exercises two independent connections to prove commit, rollback, read-own-write and invisible uncommitted data. Two overlapping attempts hit the actual unique-key lock and surface error 1205. A new transaction sees an exact duplicate after the winner commits and can successfully insert after the winner rolls back. The repeatable-read case tests a prior miss followed by a committed competing writer, distinguishes duplicate and conflict via a current locking read, and handles an engine-reported 1020 only when native snapshot isolation is enabled, with duplicate and conflict verified after caller retry. Final row count and original bytes are asserted.

Tests also cover cross-store and cross-tenant misses, independent identities and case, wrong-scope append and projection, invalid key types, byte-limit boundaries, fourteen malformed/noncanonical payloads, and exact readback above JavaScript's safe integer range and at both signed canonical bounds. The projected quote retains ordered terms, Unicode, zero and nullable expiry and presents the exact boundary observation.

All four local combinations of PHP 8.2.36/8.4.28 and MariaDB 11.4.14/MySQL 8.0.46 passed. The previous repeatable-read miss was resolved by a current locking read on both engines with their default settings. The nonempty-schema guard was verified on each combination, and an unrelated DSN was rejected before connecting. Syntax, CORE-025 Money/quote and CORE-026 catalog and projection parity passed on both PHP versions.

## Measured cost

The test's --benchmark option measures a representative 773-byte synthetic quote over loopback. Timing covers prepare, execution and caller-side processing inside a transaction, with quote construction included for fresh appends. Seven measured batches of 300 operations follow one warm-up per mode. Each batch rolls back and the timings exclude transaction begin, rollback and durable commit. Statement counts are one for fresh append, two for a duplicate attempt, and one for find with local projection.

| Database and PHP | Fresh append, µs/op median (range) | Duplicate, µs/op median (range) | Read and project, µs/op median (range) |
| --- | --- | --- | --- |
| MariaDB 11.4.14 / 8.2.36 | 91.393 (90.337–98.078) | 198.671 (160.779–258.140) | 107.262 (102.034–119.234) |
| MariaDB 11.4.14 / 8.4.28 | 90.482 (80.239–136.495) | 162.501 (160.036–214.947) | 105.960 (102.189–123.472) |
| MySQL 8.0.46 / 8.2.36 | 142.399 (125.148–179.976) | 226.746 (203.634–244.563) | 194.088 (122.669–194.837) |
| MySQL 8.0.46 / 8.4.28 | 141.564 (128.678–170.300) | 185.019 (181.304–284.704) | 123.604 (114.045–142.581) |

## Source and authority boundary

The next slice can consume only a verified exact source tied to the server-authorized store, customer and offer revision and accepted commercial policy. Record unit and precision before any lossy representation, then use an immutable canonical snapshot as evidence within the commercial authority. Validate scope, access, source and current eligibility at their respective boundaries. The previous checkout provenance trace identifies where those proofs are still missing. A future adapter can shadow-compare against the legacy display before any activation. [CORE-027 provenance](CORE-027.md#fixed-price-provenance)

- AmoBot reuses a single checkout for Bot and Web and checks the expected amount at that operation boundary. The YASB fixture preserves exact historical evidence for a future authority to use. [Pinned source](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/app/Modules/Store/Services/CustomerCheckout.php#L63-L78) · [MIT license](https://github.com/amir-aghajani/amo-bot/blob/c24cfe97400b451e460636694529b1330a3dad81/LICENSE)
- ShopVPN scopes order retrieval to the verified caller before exposing order detail. The YASB repository takes an explicitly authorized store and matches exact scope in the key and payload. The caller retains access control. [Pinned source](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/web_store/routes.py#L439-L455) · [Source-available license](https://github.com/mehdirafatpanah/Shopvpn/blob/0963918c6c2fb62113d6f16a2f461a9bfb605d35/LICENSE)

Reference comparison was source-only. To roll back, revert the four added paths and discard the test database. Existing application call sites and persisted data have no dependency on this increment.
