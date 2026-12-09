# PLAT-004 — Fail closed on invalid config download signing credentials

Role A3; priority 2; peer A4; A5 admission. Ready ONLY after SETUP-004 merges. Fresh latest integration/next; branch `agent/a3/PLAT-004`. Read STABILIZATION-002, prior handoff and relevant source. No unrelated edits.

## Exact authorized diff
- M `src/Api/Handlers/ConfigFileHandler.php`
- A `scripts/tests/plat-004-download-signing.php`
- A `docs/coordination/handoffs/PLAT-004.md`

Guard requires equality; do not fabricate edits. If changes differ, request exact revised scope. No other tracked changes.

## Task and acceptance
Evidence: ConfigFileHandler signDownloadToken/verifyDownloadToken use GLOBALS APIKEY with empty default; an empty signing key must never mint or validate a grant. Token fields are cast to int after ctype_digit; verify range/canonical representation and expiry. Trace all callers, preserve supported 5-minute issue/download path and existing format for valid real secret. Reject empty/invalid configured secret, malformed or noncanonical out-of-range user/expiry, invalid signature and expired token; fail safely on issue through existing response protocol; do not disclose token/key in errors. Do not silently extend TTL or invalidate valid issued tokens without evidence; inspect actual TTL call sites before choosing upper bound. Test missing key, forgery using empty key, malformed, expiry boundary, wrong key, valid ordinary token and actual token-mode handler, PHP matrix. Do NOT design full resource-bound grant or change MiniApp.php/auth/frontend in this task; broader token scope, revocation and URL fallback are separate follow-ups. If caller compatibility requires additional file, report blocker.

## Delivery
Actual before/after reproduction where feasible; commands and results including failures/skips, exact SHA and diff, evidence, compatibility, rollback and residual risks in handoff. For read-only inventory, record actual scratch tests and complete proposed path inventory. Use synthetic isolated fixtures; no production. Run relevant current tests, syntax, git diff --check and trusted scope check. Open one PR against integration/next, post READY_FOR_A5_REVIEW or BLOCKED with specific recovery. After publishing, check approved queue once and continue next independent ready task if eligible. Never wait for peer, poll, self-merge or change policy.
