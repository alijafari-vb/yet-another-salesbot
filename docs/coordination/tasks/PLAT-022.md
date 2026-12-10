# PLAT-022 — Support inbox navigation and recorded workload (D06 adjacent)

Role A3; ready only after protected SETUP-018 merge. Branch agent/a3/PLAT-022. Read merged AGENTS.md, STABILIZATION-014 and Issue #50.

## Exact scope
- A `src/Admin/Web/Pages/TicketInboxView.php`
- M `panel/tickets.php`
- A `scripts/tests/plat-022-ticket-inbox-view.php`
- A `scripts/tests/plat-022-ticket-inbox-view.cjs`
- A `docs/coordination/handoffs/PLAT-022.md`

## Outcome and acceptance
Improve the existing administrator/support ticket inbox listing with explicit current-page workload breakdown using existing ticket status helper, and easy status navigation retaining validated query/date with page reset. Explain existing default unanswered view and distinguish filtered total from page counts. Preserve detail/return links, role restrictions, list order, table data, creation/reply/media/delete forms, existing query and data exposure. No new access, customer data fields, mutation, routing policy, message reads, notifications or external calls. Synthetic real-page and browser parity tests including existing support permissions, keyboard, empty/unknown, filter navigation, responsive RTL/LTR and themes. No real tickets or message delivery; not implementation of D06 surveys or tenant adoption.

## Delivery
Own routine implementation decisions within merged exact scope; one evolving branch/PR for the entire package, no intermediate PR or redundant checkpoint. Apply correctness, maintainability, measured performance, reliability, security/privacy, backward compatibility, accessible polished UI/UX. Benchmark relevant authorized pinned references from CORE-014/REL-014 handoffs; verify provenance/license, never copy unauthorized code/assets. Include actual end-to-end browser evidence and representative screenshots via existing permitted artifacts or reproducible fixtures, without new external uploads or separate PRs. Record actual tests, before/after evidence and limitations in same handoff. Preserve mandatory CI, no force/self-merge, no live data or deployment. CORE-008/REL-008 remain blocked; no retries or circumvention. Extra peer review only for material risk. If authorized path genuinely unnecessary, report scope adjustment rather than cosmetic edits.
