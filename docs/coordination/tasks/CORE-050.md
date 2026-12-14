# CORE-050 — Close upstream paid checkout denial and exact staged credential delivery

Role A1; ready only after protected SETUP-048 merge. Read merged dispatch/card, AGENTS.md, ARCHITECTURE-017/025/026/027 and Issue #50. Branch agent/a1/CORE-050.

## Exact scope
- M `src/Services/Fulfillment/PaymentDelivery.php`
- M `src/Orders/Checkout/Settlement.php`
- M `src/Services/Subscriptions/RebeccaAccountClaims.php`
- M `src/Telegram/Handlers/ServiceDelivery.php`
- M `src/Telegram/Handlers/ConfigurationDelivery.php`
- M `src/Telegram/Support/InfoCards.php`
- M `src/Services/Panels/Drivers/Rebecca.php`
- M `scripts/tests/core-046-rebecca-upstream-recovery.php`
- M `scripts/tests/core-039-rebecca-display-evidence.php`
- A `scripts/tests/core-050-paid-credential-boundaries.php`
- A `docs/coordination/handoffs/CORE-050.md`

## Outcome and acceptance
Reproduce upstream checkout denial/credit before Renewal dispatch and close any bypass of exact original payment, funding, actor, panel/ID and unresolved-effect checks under existing lease; distinguish fresh no-effect denial from prior uncertain effects, preserve typed legacy refund/settlement, one credit and no stock/move policy. Inspect requests 7713782395 and 7713295122. Route staged QR/config/image card/IP evidence through exact verified account context or explicitly withhold unverified details; no alias fallback or credential leakage, no stale projection. Preserve legacy nonstaged wire, roles and delivery. Native actual dispatcher and Telegram callers with synthetic credentials and authenticated loopback: competing lease, earlier uncertain effect, replay, wrong actor and matching alias on wrong ID, valid exact ID, unavailable observation, parity. Measure cost, prove no duplicate financial/provider effect. If a listed path needs no substantive change or another path is necessary, request explicit scope correction; never edit cosmetically.

## Delivery
One evolving PR per role for the full capability package, with concise acceptance checklist and evidence handoff (feature IDs, baseline/candidate behavior, remaining target gaps). Work independently from pinned admitted base, no interim PRs or routine waits. Run focused tests during implementation and all required checks on final head. Revise on concrete correctness, security, material performance or acceptance failures. Preserve PHP 8.2/8.4 and both DB families; deterministic positive/negative/boundary/parity and measured cost, real synthetic browser evidence for UI when applicable. Reuse admitted code and permitted pinned references with license/provenance; no unauthorized copying. No workflow edits, production data, live schema, deployment, provider calls, force or self-merge. Existing CORE-008/REL-008 blocked: do not retry/circumvent. No cosmetic changes to satisfy exact scope; ask A5 for a specific scope correction if genuinely needed. Do not mark an entire roadmap feature complete without its acceptance evidence. All six hosted checks required. Report actual rollback evidence and remaining blockers.
