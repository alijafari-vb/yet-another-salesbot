# Admission v2

The required check `Coordination scope` validates exact paths/status from the trusted target dispatch.json, current-base ancestry, same-repo head, regular file modes, dependency artifacts and assigned branch. For retired P0 proposals exactly one newly added Markdown ADR was allowed; stabilization tasks require exact authorized path/status diff, including regression and handoff. No cosmetic changes to meet scope; request policy adjustment if needed. No agent may change the policy which grants its scope. Owner-authorized governance PRs have a separate restricted documentation/policy-only allowlist; validate candidate dispatch syntax and manually review changes. Branch names and self-controlled workflow checks are defense-in-depth, not authenticated role authorization; same account requires owner/A5 admission review.

## SETUP-001 transition
Old `Audit-only scope` intentionally rejects non-audit changes. This owner-requested transition replaces the workflow job name with `Coordination scope`. The transitional job recognizes only coordination/a5/SETUP-001 against the exact admitted base d282ab4b46639d56abd2862d508a09bd2378e4b3, verifies the explicit file/status allowlist and runs isolated guard tests. Proposed workflow code is part of the transition PR; A5 and owner must inspect the exact diff, not trust a self-reported green check alone. Do not merge until the new check and all four regression checks succeed. Then owner explicitly changes the integration-only Ruleset required check from Audit-only scope to Coordination scope. Keep strict up-to-date policy, PR requirement, conversation resolution, no bypass/force/deletion, and all four regression checks. Do not change main rules. No bypass or direct target write.

## Stabilization transition
SETUP-002 uses the existing Coordination scope check and ordinary protected PR merge. It changes only coordination metadata and accepted stabilization scope, not the guard/workflow or product. Existing required checks and rules remain. Verify candidate policy's ready cards, existing dependency artifacts, disjoint exact path/status and owner authorization. Scope guard is not a substitute for review or authenticated role identity.

## Normal admission
1. Exact head/base and permitted diff verified. Dependencies present and approved for the type of task.
2. Technical review posted by A5, peer review if requested, no unresolved blockers. No fabricated independent approval.
3. All required checks pass on current head/base. Merge serially using expected head SHA; verify after merge. If stale, synchronize and rerun, not force.
4. Proposal ADRs remain proposed; owner decides accepted architecture. Approved decision record and a fresh scoped policy entry are required before implementation. No production deploy here.

Scope check is not a substitute for access control. Do not store secrets or customer data. No PR workflow has write permissions or production credentials.
