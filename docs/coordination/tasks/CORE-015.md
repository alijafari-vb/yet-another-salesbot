# CORE-015 — Consistent order and operation presentation across existing administration channels (C02)

Role A1; one substantial package; ready only after protected SETUP-013 merge. Branch agent/a1/CORE-015. Read merged AGENTS.md, STABILIZATION-009 and Issue #50.

## Exact scope
- A `src/Orders/Presentation/OrderDisplay.php`
- M `src/Admin/Telegram/Handlers/AdminOrderDirectory.php`
- M `panel/invoice.php`
- M `panel/service.php`
- A `scripts/tests/core-015-order-presentation.php`
- A `docs/coordination/handoffs/CORE-015.md`

## Outcome and acceptance
Deliver a shared read-only order presentation layer consumed by the existing Telegram order directory and web purchase/operation lists. Map source-specific types, states, amounts and labels through explicit pure adapters, preserve existing channel-specific labels and meanings unless an unambiguous display-only inconsistency is demonstrably corrected. Do not equate paid with delivered, unknown with success, or combine unrelated IDs. Preserve original raw state and amount, exact legacy numeric behavior, output escaping, filters, permissions, source queries, callback identity, deletion eligibility and all mutation paths. Improve clarity of existing purchase/operation list navigation and display only, using existing authorized routes and existing role checks. No new read scope, payment, receipt, refund, settlement, SQL schema, provider or authentication changes. Test actual synthetic channel outputs for purchase, renewal, extras, unknown/open/failed/completed statuses, zero/missing/fractional amounts and safe text; compare legacy output and identify deliberate UX differences. Include representative reviewable visual evidence of admin lists where feasible. Not full C02 or acceptance of financial policy.

## Delivery
Own ordinary implementation decisions inside the merged exact scope; one evolving branch/PR for this entire package, no intermediate PR or redundant checkpoint. Apply correctness, maintainability, simplicity, measured performance, reliability, security/privacy, backward compatibility, accessible and polished UI/UX. Benchmark relevant authorized pinned references from CORE-014/REL-014 handoffs; verify provenance/license, never copy unauthorized code/assets, report unavailable sources once. User-facing work must include actual end-to-end browser evidence and representative screenshots accessible for A5 review via already permitted artifacts or reproducible fixtures, without new external uploads or separate PRs. Record actual tests, before/after evidence and limitations in same handoff. Preserve mandatory CI, no force/self-merge, no live data or deployment. CORE-008/REL-008 remain blocked; no retries or circumvention. Extra peer review only for material risk. If authorized path genuinely unnecessary, report scope adjustment rather than cosmetic edits.
