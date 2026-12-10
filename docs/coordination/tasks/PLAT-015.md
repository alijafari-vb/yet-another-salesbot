# PLAT-015 — Usable live draft brand preview in existing admin settings (A05 / B01)

Role A3; one substantial package; ready only after protected SETUP-013 merge. Branch agent/a3/PLAT-015. Read merged AGENTS.md, STABILIZATION-009 and Issue #50.

## Exact scope
- A `app/assets/v1.3.5/brand-preview.js`
- M `app/assets/v1.3.5/pages/settings.js`
- M `app/assets/css/app.css`
- M `scripts/tests/miniapp-subscriptions.cjs`
- A `docs/coordination/handoffs/PLAT-015.md`

## Outcome and acceptance
Deliver a coherent, responsive live preview of the existing installation's brand in the authorized Mini App admin settings, using a reusable original frontend preview module and existing server-confirmed brand data. Preview unsaved initials/title/accent and light/dark presentation locally, distinguish saved from draft, allow reset and show relevant representative catalog/header surfaces with synthetic content. No extra API requests, no new settings writes, no altered save/upload behavior, no persistent changes until existing explicit save, no external image sources or public route, tenant selection, resolver, permissions or cache changes. Preserve existing permission gate, settings search, unsaved unrelated fields, theme and existing brand defaults/limits; never imply an unsaved draft is active. Use accessible controls and focus, RTL/LTR, narrow and desktop, both modes, missing/custom/default logo cases, and actual browser tests. Provide reviewable visual evidence through an authorized existing artifact channel or reproducible fixture; no real user data. No claim of independent domain/storefront completion.

## Delivery
Own ordinary implementation decisions inside the merged exact scope; one evolving branch/PR for this entire package, no intermediate PR or redundant checkpoint. Apply correctness, maintainability, simplicity, measured performance, reliability, security/privacy, backward compatibility, accessible and polished UI/UX. Benchmark relevant authorized pinned references from CORE-014/REL-014 handoffs; verify provenance/license, never copy unauthorized code/assets, report unavailable sources once. User-facing work must include actual end-to-end browser evidence and representative screenshots accessible for A5 review via already permitted artifacts or reproducible fixtures, without new external uploads or separate PRs. Record actual tests, before/after evidence and limitations in same handoff. Preserve mandatory CI, no force/self-merge, no live data or deployment. CORE-008/REL-008 remain blocked; no retries or circumvention. Extra peer review only for material risk. If authorized path genuinely unnecessary, report scope adjustment rather than cosmetic edits.
