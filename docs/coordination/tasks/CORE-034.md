# CORE-034 — C03/C05 canonical balanced journal and transactional local storage

Role A1; ready only after protected SETUP-029 merge. Branch agent/a1/CORE-034. Read AGENTS.md, ARCHITECTURE-001/002/003/004/005/006/007/008/009 and Issue #50.

## Exact scope
- A `src/Orders/Accounting/JournalEntry.php`
- A `src/Orders/Accounting/JournalPosting.php`
- A `src/Orders/Accounting/JournalRepository.php`
- A `scripts/tests/fixtures/core-034-journal-schema.sql`
- A `scripts/tests/core-034-journal.php`
- A `docs/coordination/handoffs/CORE-034.md`

## Outcome and acceptance
Implement a bounded canonical immutable balanced journal entry with explicit store scope, caller-supplied opaque entry/account/reference identities, ordered signed canonical Money postings and exact zero-sum validation. No float, no implicit account semantics, no order-dependent overflow rejection for mathematically balanced entries within explicit posting/count bounds. Provide fixture-only caller-owned MySQL/MariaDB append and exact scoped read: one immutable canonical entry with byte equality duplicate vs conflict, strict row identity and canonical validation, native locking/read errors propagated. Fixture schema only, no migration, live ledger/wallet integration, balance authority, chart of accounts, revenue recognition, debt, fees, payment or refund posting policy. Test actual transaction atomicity, rollback, concurrent same-key duplicate/conflict, scope mismatch, corrupted rows, currency/precision/bounds, duplicate and reordered postings with explicit semantics, and a synthetic journal entry referencing an admitted quote without treating it as payment evidence. Measure bounded read/write cost and explain next evidence/policy needed for real accounting.

## Delivery
One evolving PR; own routine implementation and revisions within exact scope. Preserve PHP 8.2/8.4 and both DB families. Use deterministic positive/negative, boundary, exact baseline parity and measured cost; real synthetic browser evidence for UI and permitted pinned references. Focused fixtures must fit existing CI disposable database contract, no skips or weakened tests. No workflow edits, production data, provider calls, live schema changes, deployment, force or self-merge. Existing CORE-008/REL-008 blocked; do not retry or circumvent. No unauthorized copying. Record actual evidence, limitations and rollback; do not claim full roadmap capability.
