# ARCHITECTURE-017 — V1 manual sales and subscription identity direction

Owner confirmed the hierarchy and stable identity on 2026-12-14 (Issue #50 comment 7680102384), then approved the proposed direction to continue. This records the agreed architectural invariants, not permission to change product files or release. Implementation requires exact subsequent protected dispatch.

## Identity and provider compatibility
- Person > subscriptions > orders. Immutable local IDs for each; a person's account can exist independently of Telegram. No automatic association by name or telephone.
- A subscription is identified by its immutable local ID and validated provider identity scoped to its stable panel binding. For Rebecca the numeric user ID is the primary provider key, stored losslessly as canonical decimal text at interfaces. Username is mutable metadata, not an authoritative key; links are mutable delivery data. Numeric IDs are not globally unique across panels.
- Verify the pinned Rebecca feature/user-id-username-rename and upstream variants and deployed capability before enabling new operations. Use by-ID when supported, retain strictly verified compatibility for older versions. Do not retry an uncertain mutation using a different identity. Rename retains local subscription identity and historical orders and follows verified provider postconditions; preserve other provider contracts.
- Manual renewal current likely defect: inspect in renew() omits the optional Rebecca ID resolution while sameAccount/identity may require it. Reproduce in synthetic environment, fix without weakening identity checks. This is not a diagnosis of the owner's live account.
- External panel inventory is scoped, bounded and read-only by default. Explicit adoption must be idempotent and preserve remote subscription, never create a charge or fictitious invoice or infer Telegram ownership. Conflicts and unassigned items require review.

## Financial model
- Each delivered order has its own amount and settlement state, independently paid or outstanding. Subscription and person totals derive from authoritative order amounts and audited payment/reversal events; do not maintain independently editable totals. A zero balance is settled, not proof of an actual cash receipt. Preserve original order IDs, revisions, historical prices, receipts and audit trails.
- Current subscription owner and historical order debtor are distinct. Reassignment never silently transfers old debts. Keep unassigned legacy orders visible and reconcile them to global totals. Deletion or archiving of service must not erase the receivable.
- Failed, provisioning and uncertain deliveries remain distinguishable; no automatic confirmed sale or repayment inferred from unknown state.
- Partial payment and multi-order settlement are possible future capabilities via explicit allocation and audited atomic operations, not a change of legacy payment semantics until specified. Overpayments, credit/refund, debt transfer, historical unit/currency conversion and financial correction rules remain explicit policy decisions; no silent defaults.
- Additive migration and dry-run/reconciliation must establish equal exact opening totals, stable bindings, unresolved-item reporting, safe rollback and restoration; no production migration without separate release approval.

## V1 UI
Person list with debtor/settled filters and search; dossier with subscriptions and order drill-down; order-level payment history and status; subscription and global totals; explicit external adoption and verified rename; responsive and accessible neutral error and conflict states. Keep normal bot wallet separate. A4 uses independently agreed fixture contracts only; no guessed backend authority.

## Sequence
Finish wave 24, including A3 fixture scope correction. Then prioritize A1 manual renewal/Rebecca stable-ID compatibility, A2 recovery blocker and migration/reconciliation, A3 person/subscription model and external inventory, A4 manual sales experience. Exact scopes and interfaces require subsequent protected dispatch. Existing CORE-008/REL-008 blocked, no bypass. No live provider calls, historical schema repair or deployment authorized here.

REL-040 reports a new release blocker: PDO fallback dump omitted all 41 installed triggers; strict restore reports blocked. Preserve or explicitly reject incomplete artifacts with tested definer/privilege and event semantics. Treat as a separate next priority, not a passing restore certificate. No new product write authorization by this record.
