# CORE-049 — Close paid renewal early branches and serialize actual staged service presentation

Role A1; ready only after protected SETUP-047 merge. Read merged dispatch/card, AGENTS.md, ARCHITECTURE-017/025/026 and Issue #50. Branch agent/a1/CORE-049.

## Exact scope
- M `src/Services/Fulfillment/Renewal.php`
- M `src/Services/Subscriptions/SubscriptionInvoice.php`
- M `src/Services/Subscriptions/RebeccaAccountClaims.php`
- M `src/Services/Subscriptions/ServiceSearch.php`
- M `src/Api/Handlers/ServiceHandler.php`
- M `src/Telegram/Handlers/ServiceDetail.php`
- M `src/Admin/Web/Pages/SubscriptionsPage.php`
- M `scripts/tests/core-046-rebecca-upstream-recovery.php`
- M `scripts/tests/core-048-rebecca-renewal-serialization.php`
- M `scripts/tests/core-039-rebecca-display-evidence.php`
- M `scripts/tests/service-search.php`
- A `scripts/tests/core-049-rebecca-paid-presentation.php`
- A `docs/coordination/handoffs/CORE-049.md`

## Outcome and acceptance
Complete actual paid renewal preflight and API/Telegram/admin observation callers requested in 7712274645. Before existing product-unavailable refund, prove exact payment, funding order, original invoice/actor/panel/ID, existing claim and competing-effect gate under existing lease; distinguish known no-effect refusal from unresolved earlier provider effects, preserve original typed refund semantics and one credit. Staged national-stock effects remain denied before effects, do not implement stock ownership or new refund rules. Bind actual staged API/Telegram/admin read and projection to verified by-ID evidence under existing writer lease, retain safe persisted/read-only presentation when busy or unverified, never emit another account's links/status or persist stale results. Preserve existing legacy/nonstaged, response, role, filtering and pagination contracts, no new schema or request DDL. Native SQL and authenticated loopback actual callers, prior uncertain renewal with missing product, wrong actor/binding, replay, competing pending effect, stale alias and cached status, valid exact ID and legacy parity. Measure cost and report remaining writer gaps; no adoption, live target, stock/move ownership, direct external administration or new policy.

## Delivery
One coherent evolving PR; no cosmetic edits to meet scope. Report concrete scope correction if needed. Provide actual baseline/candidate behavior, tests, measured costs, remaining blockers, rollback and fixed roadmap stage evidence. All six hosted checks required. No production calls, deployment, actual live migration, force or self-merge. CORE-008/REL-008 remain blocked.
