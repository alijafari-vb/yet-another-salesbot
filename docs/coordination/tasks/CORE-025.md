# CORE-025 — CORE-010 first implementation slice: canonical Money and immutable quote contract

Role A1; ready only after protected SETUP-021 merge. Branch agent/a1/CORE-025. Read AGENTS.md, ARCHITECTURE-001 and Issue #50.

## Exact scope
- A `src/Core/Money/Money.php`
- A `src/Core/Money/IrrDisplay.php`
- A `src/Orders/Quotes/QuoteSnapshot.php`
- A `src/Orders/Quotes/QuoteLine.php`
- A `scripts/tests/core-025-money-quote-contract.php`
- A `docs/coordination/handoffs/CORE-025.md`

## Outcome and acceptance
Implement reusable immutable canonical Money and exact IRR display conversion using existing ExactInteger. No float, coercion or unproved legacy/gateway conversion. Exact integer-string IRR v1 wire roundtrip, checked arithmetic, sign/overflow and explicit currency compatibility, display toman as exact decimal string (1 toman = 10 rial, no rounding). Implement a channel-neutral immutable quote snapshot for explicitly supplied, already validated canonical amounts and terms; explicit store scope via existing ScopeRef, opaque quote/offer/catalog revision refs, UTC issue/expiry metadata and immutable line amounts; no live pricing, FX, discount precedence, quantity/unit normalization, expiry policy, eligibility, or checkout mutation. Define and document exact internal quote fields, distinguish display-only from authorization. Test exact large integers, unknown/malformed values, mutation resistance, expiry boundary as evidence, cross-scope mismatch, serialization and stable channel-neutral fixture. Include benchmark, no consumer migration until separate approved slice. Do not use legacy display observation as canonical money.

## Delivery
One evolving branch/PR for the entire package; routine technical decisions within exact scope. Maintain PHP 8.2/8.4 and both DB families; use deterministic positive/negative, boundary and parity tests, real synthetic browser evidence for UI, measured cost, and permitted pinned references. New focused tests must fit existing CI disposable fixture contract, not skip or weaken tests. No workflow edits, production data, provider calls, live schema changes, deployment, force or self-merge. Existing CORE-008/REL-008 blocked; do not retry or circumvent. Do not copy unauthorized code/assets. Record evidence, limitations and rollback; do not claim roadmap capability complete. If another normative decision is needed, isolate that part and deliver independent work.
