# PLAT-013 — Offline synthetic storefront preview

Role A3; priority 1; ready only after protected SETUP-011 merge. Fresh latest integration/next; branch agent/a3/PLAT-013. Read merged AGENTS.md, STABILIZATION-007 and Issue #50.

## Exact scope
- A `scripts/tests/fixtures/plat-013-storefront-preview.html`
- A `scripts/tests/plat-013-storefront-preview.cjs`
- A `docs/coordination/handoffs/PLAT-013.md`

## Task and acceptance
Build an executable, offline, static HTML prototype in the test fixture area, not a public application route. Demonstrate two synthetic storefront brands, RTL/LTR, light/dark, neutral unavailable mock state, and accessible catalog cards using invented display strings only. Render with local assets or inline CSS, no network, auth, resolver, payment, real customer data, storage, cache or provisioning. Label the prototype as a mock of the proposed contract, with any visual choices explicitly non-binding. Browser test both brands and layouts at 320/425/1024, document screenshots and limitations. No runtime integration or implied acceptance of PLAT-009/011.

## Delivery
Record exact SHA, actual commands/results, source evidence, limitations and follow-up. Run trusted base scope guard and diff check; no cosmetic edits to meet guard. Publish one PR with READY_FOR_A5_REVIEW or BLOCKED and report unresolved items directly in Issue #50. No scope expansion, polling, self-merge or production deployment.
