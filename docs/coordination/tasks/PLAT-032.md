# PLAT-032 — Operational reconciliation and historical identity review workspace

Role A3; ready only after protected SETUP-043 merge. Read merged dispatch, AGENTS.md, ARCHITECTURE-017/021/022 and Issue #50. Branch agent/a3/PLAT-032.

## Exact scope
- M `src/Admin/Reporting/RebeccaInventory.php`
- M `src/Admin/Reporting/RebeccaInventoryAdoption.php`
- M `panel/rebecca_inventory.php`
- M `scripts/tests/plat-031-rebecca-inventory.php`
- M `scripts/tests/plat-031-rebecca-inventory-workspace.php`
- M `scripts/tests/plat-031-rebecca-inventory-workspace.cjs`
- A `src/Admin/Reporting/RebeccaClaimReview.php`
- A `scripts/tests/plat-032-rebecca-claim-review.php`
- A `docs/coordination/handoffs/PLAT-032.md`

## Outcome and acceptance
Deliver full administrator-only reconciliation triage across existing provider inventory, local invoice/manual ledger and admitted CORE-044 claim state. Use read-only exact existing schema, bounded pages/search by stable ID/panel/local order reference, explicit attempt/review/confirmed/retired evidence with ambiguous versus absent versus read-error states, scope/identity mismatch and historical unresolved cases. Link verified order/subscription/person dossier only where exact existing association proven, distinguish current owner from historical debtor and preserve source amounts, no inference from alias/phone/Telegram/admin ID. Inspect existing claim and marker metadata safely; optional schema absent or malformed is unavailable, no request DDL. Actual workspace with clear evidence provenance, role/CSRF gates, bounded local queries and explicit provider GET only when requested, no secrets or delivery credential exposure. No new adoption, claim clearing, marker creation, provider mutation, payment/debt assignment or automatic remediation; explicitly document prerequisites for safe later adoption. Independently test exact admitted CORE-044 schema, native DB and real browser across layout/role/large ID/multi-panel/legacy/malformed cases, no provider/finance/local ledger writes and measured reads. Do not rely on A1 unmerged changes.

## Delivery
One coherent evolving PR; no cosmetic edits to meet scope. Report concrete scope correction if needed. Provide actual baseline/candidate behavior, tests, measured costs, remaining blockers, rollback and fixed roadmap stage evidence. All six hosted checks required. No production calls, deployment, actual live migration, force or self-merge. CORE-008/REL-008 remain blocked.
