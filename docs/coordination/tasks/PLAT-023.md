# PLAT-023 — Catalog category to product discovery navigation (existing platform)

Role A3; ready only after protected SETUP-019 merge. Branch agent/a3/PLAT-023. Read merged AGENTS.md, STABILIZATION-015 and Issue #50.

## Exact scope
- A `src/Admin/Web/Pages/CategoryDirectoryView.php`
- M `panel/category.php`
- A `scripts/tests/plat-023-category-directory.php`
- A `scripts/tests/plat-023-category-directory.cjs`
- A `docs/coordination/handoffs/PLAT-023.md`

## Outcome and acceptance
Improve category directory search context and navigation to existing product search using already-visible category names and existing product.php?q= contract. Clearly label this as broad product search, not exact membership; never imply count or exact category match. Respect existing product-page access, use only existing authorization checks, escaped encoded URLs, preserve existing category list, order, pagination, exact form contracts and ordering modal behavior. Explain that ordering applies to existing full catalog workflow; no changes to ordering, create/edit/delete, schema, product search, role policy or tenant context. Provide explicit reset/empty and distinguish page count vs result total. Synthetic before/after actual-page and browser evidence on encoded names, duplicate-like names, query/page transitions, permission boundaries, focus, RTL/LTR responsive themes; no actual mutations. If existing access cannot be safely determined within scope, omit cross-link and report blocker.

## Delivery
Own routine implementation decisions within merged exact scope; one evolving branch/PR for the entire package, no intermediate PR or redundant checkpoint. Apply correctness, maintainability, measured performance, reliability, security/privacy, backward compatibility, accessible polished UI/UX. Benchmark relevant authorized pinned references from CORE-014/REL-014 handoffs; verify provenance/license, never copy unauthorized code/assets. Include actual end-to-end browser evidence and representative screenshots via existing permitted artifacts or reproducible fixtures, without new external uploads or separate PRs. Record actual tests, before/after evidence and limitations in same handoff. Preserve mandatory CI, no force/self-merge, no live data or deployment. CORE-008/REL-008 remain blocked; no retries or circumvention. Extra peer review only for material risk. If authorized path genuinely unnecessary, report scope adjustment rather than cosmetic edits.
