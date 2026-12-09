# CORE-005 — Fail closed on unknown Rebecca consumption in automatic refund

Role A1; priority 1; peer A2; A5 admission. Ready ONLY after SETUP-005 merges. Fresh latest integration/next; branch `agent/a1/CORE-005`. Read FOUNDATION-001 and required artifacts, relevant source and ADRs. Exact scope in merged dispatch.json.

## Exact authorized diff
- M `src/Services/Panels/PanelInspection.php`
- M `src/Services/Fulfillment/SubscriptionRefunds.php`
- A `scripts/tests/core-005-refund-evidence.php`
- A `docs/coordination/handoffs/CORE-005.md`

No cosmetic changes; if required diff differs request A5 revised scope.

## Task and acceptance
REL-004 now exposes usage_bytes=null for indistinguishable zero/masked/missing consumption; PanelInspection converts raw absent usage to zero. Carry explicit Rebecca evidence in DataUser without changing legacy display keys or other panels. For automatic refunds of live Rebecca service, distinguish verified positive, verified zero (only if an independently authoritative witness actually exists; do not invent one), and unknown. Check evidence for necessary quota/time/status and account identity as appropriate, including on_hold without proven untouched state and missing fields. Unknown required input must produce manual_amount_required/review_required, not a guessed refund or automatic zero. Keep existing valid refund formula, existing stock/national policy and non-Rebecca behavior; do not change manual approval, price rounding or credit destination. Check quote and waiting-to-processing automatic approval using fresh evidence before any remote mutation/financial posting. Review recovery of already-processing legacy requests separately, never blindly re-credit/retry; do not change recorded amount without evidence. If safe handling requires scope outside listed files, report exact blocker. Actual fixture exercises read evidence, missing/zero/masked/malformed, real positive usage and valid state, zero mutation/ledger on unknown, duplicate retry and real approval path; both engines. No live panel. Preserve existing legacy fixtures or demonstrate precise incompatibility for scope review.

## Delivery
Actual red/green where possible, commands/results incl failures, exact SHA, compatibility, rollback/residual risks. Synthetic isolated data only. Relevant existing tests, syntax, git diff --check and trusted scope check. Open one PR against integration/next, READY_FOR_A5_REVIEW or BLOCKED with evidence/recovery. Continue next independent eligible task immediately after publication; no wait/poll/self-merge.
