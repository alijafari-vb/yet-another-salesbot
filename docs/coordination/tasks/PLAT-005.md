# PLAT-005 — Fail closed on invalid Telegram verification secret and identity

Role A3; priority 1; peer A4; A5 admission. Ready ONLY after SETUP-005 merges. Fresh latest integration/next; branch `agent/a3/PLAT-005`. Read FOUNDATION-001 and required artifacts, relevant source and ADRs. Exact scope in merged dispatch.json.

## Exact authorized diff
- M `src/Api/Runtime/Auth.php`
- A `scripts/tests/plat-005-auth-validation.php`
- A `docs/coordination/handoffs/PLAT-005.md`

No cosmetic changes; if required diff differs request A5 revised scope.

## Task and acceptance
Auth::validateInitData and validateContactResponse derive HMAC from passed bot token with no validity guard; validateInitData merely requires user.id presence, then VerifyHandler casts to int. Validate configured bot token using actual installer contract (see PLAT-004), reject invalid/empty key before signature verification, verify canonical positive Telegram user ID within PHP integer range (valid JSON int or canonical decimal string as supported), reject bool/float/arrays/overflow, validate hash shape, date bounds without loose overflow. Review contact caller and reject malformed IDs if present without changing valid phone-only behavior or signed field semantics. Preserve both currently supported contact HMAC forms, canonical Telegram signed values, existing TTLs and exception semantics. No new session table, no query/parser overhaul or linking changes. Test genuine synthetic signed payloads with invalid empty key, malformed id/date/hash, valid signed input including Unicode/encoded fields, contact signatures and existing auth fixtures. No real token or personal data. If legacy test fixtures require changes outside scope, report exact scope blocker; do not weaken actual key checks merely to satisfy tests.

## Delivery
Actual red/green where possible, commands/results incl failures, exact SHA, compatibility, rollback/residual risks. Synthetic isolated data only. Relevant existing tests, syntax, git diff --check and trusted scope check. Open one PR against integration/next, READY_FOR_A5_REVIEW or BLOCKED with evidence/recovery. Continue next independent eligible task immediately after publication; no wait/poll/self-merge.
