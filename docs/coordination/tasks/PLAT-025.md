# PLAT-025 — PLAT-010 prerequisite: scoped store identity and public metadata contract implementation

Role A3; ready only after protected SETUP-021 merge. Branch agent/a3/PLAT-025. Read AGENTS.md, ARCHITECTURE-001 and Issue #50.

## Exact scope
- A `src/Core/Scope/StoreContext.php`
- A `src/Core/Storefront/PublicStoreRef.php`
- A `src/Core/Storefront/PublicStoreMetadata.php`
- A `src/Core/Storefront/PublicStoreDirectory.php`
- A `scripts/tests/plat-025-public-store-contract.php`
- A `docs/coordination/handoffs/PLAT-025.md`

## Outcome and acceptance
Implement reusable typed explicit store context over existing ScopeRef, separate opaque public store reference and minimized immutable public metadata projection. Implement deterministic in-memory directory for explicitly supplied trusted publications, exact ref binding and neutral unavailable response (unknown/draft/inactive/retired/unavailable), no implicit default or legacy name fallback. Logical reference validation without selecting physical DB IDs or generation/storage policy. Do not claim directory proves persistent non-reuse; document future registry invariant. No auth/session integration, real tenant migration, permission change, domain resolution, host trust, database writes, external endpoints or public exposure. Test independent scope and public projection invariants, mismatched/ref duplicate, lifecycle/brand revisions, strict allowlist, neutral outcome equality, immutability and no secret/private identity in output. Shared envelope defined in ARCHITECTURE-001; preserve historical fixture classes. This is a prerequisite, not PLAT-010 completion.

## Delivery
One evolving branch/PR for the entire package; routine technical decisions within exact scope. Maintain PHP 8.2/8.4 and both DB families; use deterministic positive/negative, boundary and parity tests, real synthetic browser evidence for UI, measured cost, and permitted pinned references. New focused tests must fit existing CI disposable fixture contract, not skip or weaken tests. No workflow edits, production data, provider calls, live schema changes, deployment, force or self-merge. Existing CORE-008/REL-008 blocked; do not retry or circumvent. Do not copy unauthorized code/assets. Record evidence, limitations and rollback; do not claim roadmap capability complete. If another normative decision is needed, isolate that part and deliver independent work.
