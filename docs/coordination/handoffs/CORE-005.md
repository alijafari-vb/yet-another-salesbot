# CORE-005 — Evidence for automatic Rebecca refunds

Base `255f2771623054b339376f91e42d0a518a606bf6` on integration/next. The PR records the tested head. Scope is M `src/Services/Panels/PanelInspection.php`, M `src/Services/Fulfillment/SubscriptionRefunds.php`, A `scripts/tests/core-005-refund-evidence.php`, and A this handoff.

On the base, `PanelInspection::DataUser()` converted missing usage and bounds to display zero. The refund formula could therefore calculate unused quota from unknown usage, return full price for a live on-hold account, or approve zero from the expiry shortcut before validating inputs. The display fields still use their legacy representation. Automatic calculation reads separate evidence, using REL-004's positive integer usage, known state, exact account, and typed quota and expiry. Pinned Rebecca `UserDetail` declares nullable `data_limit` and `expire` fields without omission, so explicit JSON null denotes unbounded while an absent or malformed field is unknown. A wire zero can be masked, so no verified-zero path is inferred. A live on-hold state alone does not establish that the account is untouched. Older trusted server-side provider arrays still work when they supply explicit typed values and numeric identity.

Approval checks fresh evidence before claiming, matches the recorded account binding, then verifies evidence again before removal or posting. If an unstarted claim loses evidence, it returns to waiting. Stock, national, fresh manual and non-Rebecca amounts, as well as the existing formula and wallet destination, retain their prior policy. Modern Rebecca can omit ID on detail and uses the existing exact-username live ID lookup.

A pre-existing Rebecca processing request can finish at its stored amount when there is a known account binding, a valid stored amount and an authoritative user 404 through REL-004. A live or indeterminate account goes to review without another deletion call. This applies to shared resume actions because the old claim does not store whether its amount was manual or automatic. It does not recalculate a past approval. The existing locked invoice transition and ledger transaction prevent replay. The code cannot prove the original legacy quote or make a provider read and deletion atomic. Application rollback would reopen coercion and guessed approvals. No data migration or production panel access was used.

## Reproduction

```sh
FAOXIMA_TEST_DSN='mysql:host=127.0.0.1;dbname=faoxima_core_005_refund_evidence;charset=utf8mb4' \
FAOXIMA_TEST_DB_USER=root FAOXIMA_TEST_DB_PASSWORD='<fixture-only password>' \
php scripts/tests/core-005-refund-evidence.php
```

With PHP 8.3.37, MySQL 8.0.46 and MariaDB 11.4.14, the final fixture failed 35 of 39 assertions on each base database and passed all 39 after the fix. It exercises real HTTP reads and removal against a loopback fixture plus real approval, balance and ledger paths. The base accepted a zero approval on expired unknown consumption, so later assertions also observed the closed state. The fix leaves unknown requests unpaid and preserves the successful one-credit and legacy reconciliation paths.

`subscription-refunds`, `subscription-parity`, `subscription-audit-fixes` and `rel-004-rebecca-read-evidence` passed on both engines. PHP lint, `git diff --check`, and the trusted target scope verifier passed.
