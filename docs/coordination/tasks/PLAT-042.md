# PLAT-042 — V2 reconciliation and inventory-to-order evidence read models

Role A3; ready only after protected SETUP-056 merge. Branch agent/a3/PLAT-042. Read merged dispatch, AGENTS.md, ARCHITECTURE-033, #50 and listed dependencies.

## Exact deliverables under current guard
- A `src/Admin/Reporting/CommercialReconciliationReport.php`
- A `src/Admin/Reporting/CommercialStockReport.php`
- A `scripts/tests/plat-042-commercial-reconciliation.php`
- A `docs/coordination/handoffs/PLAT-042.md`

## Outcome and acceptance
Deliver independently usable bounded administrator read models for C02–C06/F03. Reuse admitted person/subscription/order, historical-debtor and current-owner semantics, known scoped checkout/report/journal/invoice/wallet and stock references. Build distinct subtotals for receivables, recorded checkout obligations, verified payment evidence and wallet movements rather than adding these as one revenue amount. Preserve exact decimal strings, original IDs and unit/provenance, distinguish unknown/unassigned/conflicting/unavailable vs verified zero, no invented joins or totals. Report stock eligibility, recorded reservation/delivery/release and refund linkage to original known funded cycle, keep uncertain/held cases explicitly unresolved. No new mutation, adoption, ownership, schema or financial policy. Bounded queries and existing authorization/scope semantics; no customer-facing or unrestricted export endpoint. Native isolated acceptance compares original row totals and references independently, active and retained ledger, multiple orders per person, unassigned/archive-only debt, known-empty/mixed funding, replay, missing/conflicting reference and unavailable source. Expose a stable read contract and examples for A4 without requiring A1's unmerged classes. Include compatibility/latency observations where measured, no production claim.

## Candidate wider scope (not currently authorized)
Existing ManualSalesPeople/ManualSales read surfaces, RebeccaInventory/RebeccaClaimReview, Inventory read models and adjacent PLAT-030/034/036/039/040/041 fixtures are later optional candidates after formal transition and one-writer coordination; shared checkout, wallet or refund writers remain A1 territory. Not authorized now.

## Delivery
Complete the coherent package in one evolving PR, not micro-waves. No cosmetic changes or speculative writes. Use the existing synthetic/local fixtures and native PHP 8.2/8.4 × relevant DB combinations where appropriate; actual browser/SQL where applicable; all six hosted checks and exact source evidence. Report unknown evidence and any concrete blocker with minimal needed recovery; continue independent authorized work. No self-merge, force, guard/workflow edits, live actions or bypass. Existing access, financial and release rules remain. Owner direction 7740778026 applies; optional scope mechanism is not yet active.
