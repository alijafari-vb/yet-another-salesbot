# PLAT-003 — Apply shared ticket ownership to direct Telegram customer paths

Role A3; priority 1; peer A4; A5 admission. Ready ONLY after SETUP-004 merges. Fresh latest integration/next; branch `agent/a3/PLAT-003`. Read STABILIZATION-002, prior handoff and relevant source. No unrelated edits.

## Exact authorized diff
- M `src/Telegram/Handlers/Tickets.php`
- A `scripts/tests/plat-003-telegram-ticket-ownership.php`
- A `docs/coordination/handoffs/PLAT-003.md`

Guard requires equality; do not fabricate edits. If changes differ, request exact revised scope. No other tracked changes.

## Task and acceptance
Evidence: Tickets.php direct bot list/read/reply/album/close relies on Tracking-only lookups and updates after weak first-row check. PLAT-002 merged TicketReplies::ownedThread/record/close with fail-closed mixed Tracking. Reuse shared service or equivalent scoped predicates without modifying it. List, open/read, album, reply entry and submit, close must reject foreign or mixed owner; use actual owner and known row identity/bounds, current status, no data leakage through media/group messages and no rejected side effects/notifications. Verify submit revalidates root after conversation gap, no unscoped Tracking queries for customer actions. Preserve normal admin reply and customer navigation, existing Mini App redirects, status and language. Do not modify admin handlers, creation/uniqueness schema, or automatically repair historical data. Actual dispatcher/handler fixture on synthetic database and fake Telegram calls for two owners, mixed tracking, direct album/close/reply, valid normal ticket and stale state, no cross-owner reads or effects, both engines. Report remaining writers, creation collision, attachment reference trust separately.

## Delivery
Actual before/after reproduction where feasible; commands and results including failures/skips, exact SHA and diff, evidence, compatibility, rollback and residual risks in handoff. For read-only inventory, record actual scratch tests and complete proposed path inventory. Use synthetic isolated fixtures; no production. Run relevant current tests, syntax, git diff --check and trusted scope check. Open one PR against integration/next, post READY_FOR_A5_REVIEW or BLOCKED with specific recovery. After publishing, check approved queue once and continue next independent ready task if eligible. Never wait for peer, poll, self-merge or change policy.
