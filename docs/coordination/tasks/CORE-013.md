# CORE-013 — Raw plan term provenance foundation

Role A1; priority 1; ready only after protected SETUP-011 merge. Fresh latest integration/next; branch agent/a1/CORE-013. Read merged AGENTS.md, STABILIZATION-007 and Issue #50.

## Exact scope
- A `src/Services/Subscriptions/RawPlanTerms.php`
- A `scripts/tests/core-013-raw-plan-terms.php`
- A `docs/coordination/handoffs/CORE-013.md`

## Task and acceptance
Create an isolated reusable read-only value helper for existing synthetic catalog/invoice term inputs. Preserve presence versus null, original scalar types/strings (including zero, fractional, padded and malformed inputs), and source field names for Volume_constraint, Volume, Volume_unit, Service_time and name_product. Do not infer units, round, price, interpret unlimited, select a commercial source, normalize historical rows, or use live data. Reject unsupported non-scalar input explicitly without exposing it. Keep raw values distinct from formatted labels; no runtime consumers, schema, API or payment changes. Test exact round trips and distinctions on PHP 8.2/8.4 with the existing CORE-011 and subscription presentation regression. This is a foundation, not adoption of CORE-009.

## Delivery
Record exact SHA, actual commands/results, source evidence, limitations and follow-up. Run trusted base scope guard and diff check; no cosmetic edits to meet guard. Publish one PR with READY_FOR_A5_REVIEW or BLOCKED and report unresolved items directly in Issue #50. No scope expansion, polling, self-merge or production deployment.
