# CORE-034 — C05 balanced journal and usable recorded wallet accounting review

Role A1; ready only after protected SETUP-029 merge. Branch agent/a1/CORE-034. Read AGENTS.md, ARCHITECTURE-001 through 009 and Issue #50 (roadmap baseline v1).

## Exact scope
- A `src/Orders/Accounting/JournalEntry.php`
- A `src/Orders/Accounting/JournalPosting.php`
- A `src/Orders/Accounting/JournalRepository.php`
- A `scripts/tests/fixtures/core-034-journal-schema.sql`
- A `scripts/tests/core-034-journal.php`
- A `src/Orders/Accounting/RecordedWalletEvidence.php`
- A `scripts/wallet-accounting-review.php`
- A `scripts/tests/core-034-wallet-accounting-review.php`
- A `docs/coordination/handoffs/CORE-034.md`

## Outcome and acceptance
Implement a bounded canonical immutable balanced journal entry with explicit store scope, caller-supplied opaque entry/account/reference identities, ordered signed canonical Money postings and exact zero-sum validation. No float, no implicit account semantics, no order-dependent overflow rejection for mathematically balanced entries within explicit posting/count bounds. Provide fixture-only caller-owned MySQL/MariaDB append and exact scoped read: one immutable canonical entry with byte equality duplicate vs conflict, strict row identity and canonical validation, native locking/read errors propagated. Fixture schema only, no migration, live ledger/wallet integration, balance authority, chart of accounts, revenue recognition, debt, fees, payment or refund posting policy. Test actual transaction atomicity, rollback, concurrent same-key duplicate/conflict, scope mismatch, corrupted rows, currency/precision/bounds, duplicate and reordered postings with explicit semantics, and a synthetic journal entry referencing an admitted quote without treating it as payment evidence. Measure bounded read/write cost and explain next evidence/policy needed for real accounting.

**Usable operator deliverable (C05):** in addition to the journal fixture, deliver an offline read-only recorded wallet accounting review CLI and loader for an explicitly selected authorized disposable local restored snapshot, with no production configuration/bootstrap, no schema initialization or write privileges. Use existing wallet_ledger/user schema and documented provenance; summarize recorded credits/debits by category, signed exact net recorded movement and count of missing/malformed balance-after evidence. Distinguish recorded totals from profit, opening/closing balances, settlement or complete ledger; do not infer missing initial balance, chronology, currency conversion or revenue recognition. Exact decimal string arithmetic with bounded aggregation and explicit overflow/unavailable states; no customer IDs, descriptions, order references or secrets in output. Validate read-only transaction and no mutations, same database engines, known source schema, empty/missing/malformed/large exact values, rollback/connection failures, output size and query count. Provide a usable --help and versioned structured report with safe errors and exit semantics. Compare known synthetic entries against independent exact oracle. No live financial writes, automatic repair, new ledger authority or policy. Demonstrate end-to-end CLI on a disposable restored fixture.

## Delivery
One evolving PR per role for the whole capability package, with acceptance checklist and short evidence handoff (feature IDs, baseline/candidate behavior, remaining target gaps). Work independently against the pinned admitted base. Do not create interim PRs or wait for routine peer messages. Run focused tests during implementation, full required checks on the final candidate; revise only on concrete correctness, security, material performance or acceptance failures. Preserve PHP 8.2/8.4 and both DB families; deterministic positive/negative/boundary/parity and measured cost, real synthetic browser evidence for UI. Reuse existing code and authorized references with license/provenance; no unauthorized copying. No workflow edits, production data, live schema, deployment, provider calls, force or self-merge. Existing CORE-008/REL-008 blocked: do not retry/circumvent. No cosmetic changes to satisfy exact scope; ask A5 for a specific scope correction if genuinely needed. Do not mark a whole feature complete without its acceptance evidence.
