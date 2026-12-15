# PLAT-043 — Authorized commercial order dossier and cross-source reconciliation

Role A3; ready only after protected SETUP-057 merge. Branch agent/a3/PLAT-043. Read merged dispatch, AGENTS.md, ARCHITECTURE-033/034 and #50.

## Exact scope
- A `src/Admin/Reporting/CommercialOrderDossier.php`
- A `scripts/tests/plat-043-commercial-order-dossier.php`
- A `docs/coordination/handoffs/PLAT-043.md`

## Deliverable
Compose admitted CommercialReconciliationReport and CommercialStockReport into a bounded read-only single-order dossier for a caller-authorized owner and exact original checkout/invoice. Keep historical debtor, current owner, recorded obligation, external payment, wallet debit/credit, stock/refund history separate with units, original source IDs, per-source availability and unresolved or contradictory links. Use one caller-owned consistent read snapshot where appropriate; no inferred ownership, no private delivery content or customer secrets, no unbounded global list or new endpoint. Verify exact original-row oracle on native synthetic paid/mixed, archived manual debt, repeated read, missing/conflicting refs, unavailable source, pagination boundaries; include stable consumer shape for A4. Do not depend on CORE-056 unmerged adapter, do not implement new pricing or settlement policy, mutate or migrate.

## Acceptance
One evolving PR, substantive native regression and handoff, exact scope and all six hosted checks. Preserve all existing valuable behavior; independently complete safe subgoals. Record actual runs and unresolved evidence, no cosmetic edits. No self-merge, force, guard/workflow changes, production access, real data, new financial/authorization policy or release. Escalate only concrete missing scope or owner decisions. No claim of operational release from synthetic evidence.
