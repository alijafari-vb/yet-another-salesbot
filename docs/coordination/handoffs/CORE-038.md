# CORE-038 — Pending-payment read availability

SETUP-033, pinned base `59a1440fd44c75abeb9d64177985f480dcc6590d`. This change supplies V1 evidence for C02 order visibility and C03 recognition of unavailable evidence in payment follow-up. [Task card](../tasks/CORE-038.md) · [ARCHITECTURE-013](../decisions/accepted/ARCHITECTURE-013.md)

## Contract and compatibility

| Condition | Pinned base | Candidate |
| --- | --- | --- |
| Primary pending-payment SELECT fails | HTTP 200, `{"status":true,"msg":"Successful","obj":{"pending":[]}}` | HTTP 503, `{"status":false,"msg":"دریافت فهرست پرداخت‌های در انتظار ممکن نشد. دوباره تلاش کنید.","obj":[]}` |
| Successful read with no displayable rows | HTTP 200, `{"status":true,"msg":"Successful","obj":{"pending":[]}}` | Identical bytes |

Both use `Content-Type: application/json; charset=utf-8` and `Cache-Control: no-store, max-age=0`. The handler uses the existing failure emitter and logs the exception class without recording raw exception text. The runtime declares an array result for `Db::fetchAll()`, and the configured PDO connection uses exception mode. An invalid return from the typed call would raise a throwable inside the same error boundary. Optional enrichment keeps its existing fallback, including default labels if the label query fails. [Handler](../../../src/Api/Handlers/PendingPaymentsHandler.php) · [API DB wrapper](../../../src/Api/Runtime/Db.php) · [OpenAPI](../../../contracts/legacy/miniapp-catalog-account.openapi.json)

The caller inventory found two production Mini App consumers. Account preserves a successful profile and wallet read independently, renders pending data as unavailable on 503, and offers an explicit retry. Home treats the banner as optional and leaves it hidden when the read fails. The shared transport excludes this action from automatic retries. The development mock supplies fixture data. The Telegram account layout reads separate evidence through its own code. No caller required a compatibility change. [Account](../../../app/assets/v1.3.5/pages/account.js) · [Home](../../../app/assets/v1.3.5/pages/home.js) · [Transport](../../../app/assets/v1.3.5/api.js) · [Telegram layout](../../../src/Telegram/Presentation/AccountLayout.php)

## Acceptance evidence

- [x] The real PHP dispatcher passed 60 cases on each pairing of PHP 8.2.36 and 8.4.28 with MariaDB 11.4.14 and MySQL 8.0.46. Each request used synthetic temporary tables on loopback. Local APCu was off. The candidate fixture was also run on the pinned base with its historical expected response restored for the primary fault.
- [x] In each 58-case export, 57 captures matched byte for byte, including the other five actions, successful pending reads, cap and ordering cases, denied access, and headers. Only the primary fault's status and body differed. All 335 attempted dispatch statements per export matched in order and text. Successful pending used 10 statements, genuine empty and primary failure used seven each, and each attempted the primary SELECT once. Missing or expired authorization, a blocked account, and a disallowed method attempted zero primary SELECTs. Pending cases attempted zero record writes. The label-query fault still returned the successful payload with default labels. [Dispatcher fixture](../../../scripts/tests/rel-035-miniapp-read-contract.php)
- [x] The OpenAPI 3.1 metaschema validated. Ajv validated 232 captures across the four exports and rejected all 10 malformed payloads. Chromium 156.0.8078.79 sent 11 exact authenticated GETs and preserved the genuine empty response and typed 503 error, with one request per case. [Transport fixture](../../../scripts/tests/rel-035-miniapp-read-contract.cjs)
- [x] The unchanged EXP-033 Chromium suite passed four RTL/LTR light/dark layouts. The account kept its wallet and profile during a pending 503. Each keyboard retry sent one pending GET, with no background retry or new profile request. Recovery kept the same wallet and profile DOM elements. Each normal layout made two initial API reads. The 30-row render and layout measured 10.60 ms median and 22.70 ms p95. [Account browser fixture](../../../scripts/tests/exp-033-pending-payments.cjs)

The loopback benchmark used PHP 8.4.28 and 11 requests per action in each of two base and two candidate runs. Timings include HTTP, fixture setup, and authentication. On MariaDB, pending-read medians were 4.34–5.12 ms on base and 4.72–4.85 ms on candidate, with p95 ranges of 5.84–6.75 and 6.05–6.19 ms. On MySQL, medians were 8.17–9.23 ms and 8.81–10.37 ms, with p95 ranges of 9.95–11.53 and 12.79–13.28 ms. Other MySQL actions also varied across runs. The statement traces give an exact comparison of database work.

Replay using the disposable DB setup in [REL-035](REL-035.md). Run the PHP fixture with `--export` for the Node contract test and `--benchmark` for the six representative HTTP actions. Run the existing account test with `EXP033_PENDING_ONLY=1 node scripts/tests/miniapp-subscriptions.cjs`.

## Remaining acceptance

C02 still requires unified order management across order types. C03 still requires classified failures and separately authorized recovery, reconciliation, and provider evidence. Full V1 requires the broader compatibility, operational rehearsal, and release gates. This change uses no live data and makes no provider calls. If rollback is needed, revert the handler, contract and paired fixtures together to restore the prior wire behavior. [V1 gate](../decisions/accepted/ARCHITECTURE-013.md)
