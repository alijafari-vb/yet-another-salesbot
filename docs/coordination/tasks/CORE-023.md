# CORE-023 — Discount and gift code recorded lifecycle clarity (D07 adjacent)

Role A1; ready only after protected SETUP-019 merge. Branch agent/a1/CORE-023. Read merged AGENTS.md, STABILIZATION-015 and Issue #50.

## Exact scope
- A `src/Admin/Web/Pages/DiscountCodeView.php`
- M `panel/discounts.php`
- A `scripts/tests/core-023-discount-code-view.php`
- A `scripts/tests/core-023-discount-code-view.cjs`
- A `docs/coordination/handoffs/CORE-023.md`

## Outcome and acceptance
Improve existing discount and gift code management: present recorded expiry, usage cap and usage counts consistently for the two independent lists; explicitly distinguish no expiry/no cap from unknown evidence and recorded exhausted/expired state, without asserting redemption eligibility. Verify the existing domain semantics before selecting labels, including boundary timestamps and legacy values; no new redemption or monetary policy. Preserve original code identities, pricing, section/targeting, order, independent search/date/page contexts, all current forms and existing query/data access. Provide independent per-list reset where compatible, no extra queries, no code or user identity in new summaries, no real codes or financial mutations. Test real-page synthetic parity, recorded expiry boundary and unknown states, encoded filters, two-list pagination, roles, desktop/mobile RTL/LTR light/dark and keyboard. Partial existing discount operator increment, not D07 completion.

## Delivery
Own routine implementation decisions within merged exact scope; one evolving branch/PR for the entire package, no intermediate PR or redundant checkpoint. Apply correctness, maintainability, measured performance, reliability, security/privacy, backward compatibility, accessible polished UI/UX. Benchmark relevant authorized pinned references from CORE-014/REL-014 handoffs; verify provenance/license, never copy unauthorized code/assets. Include actual end-to-end browser evidence and representative screenshots via existing permitted artifacts or reproducible fixtures, without new external uploads or separate PRs. Record actual tests, before/after evidence and limitations in same handoff. Preserve mandatory CI, no force/self-merge, no live data or deployment. CORE-008/REL-008 remain blocked; no retries or circumvention. Extra peer review only for material risk. If authorized path genuinely unnecessary, report scope adjustment rather than cosmetic edits.
