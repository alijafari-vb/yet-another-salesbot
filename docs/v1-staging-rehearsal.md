# Disposable V1 staging rehearsal

Run this from an unconfigured Linux checkout of the exact candidate. Use a disposable MySQL or MariaDB instance listening on literal loopback port 3306, with an empty `faoxima_rel_046_installed_v1_workflow` database. The previous `faoxima_rel_045_v1_staging_rehearsal` anchor also remains supported. The tool checks the checkout configuration fingerprint, rejects app database and provider overrides, and stages committed source under a private temporary directory. PHP 8.2/8.4 with the project extensions, Git, tar, setsid, Node, Chromium and Playwright are needed for a full rehearsal. The tool uses installed browser dependencies.

The fixture controller needs `CREATE USER` and grantable table DDL/DML permissions on its anchor prefix and the exact native fixture schemas below. Use a separate fixture controller and keep its password in `FAOXIMA_TEST_DB_PASSWORD`. The installer has a generated account scoped to its schema. The shared workflow uses that schema with a separate account limited to SELECT, INSERT, UPDATE and DELETE. Full execution requires these names to be unused and the instance to show only the empty anchor and system databases.

- `faoxima_core_044_rebecca_writer_integration`
- `faoxima_core_045_rebecca_lifecycle`
- `faoxima_manual_sales`
- `faoxima_plat_032_rebecca_claim_review`

## Plan and execute

```sh
php scripts/v1-staging-rehearsal.php
```

The plan lists the check states with no database access. For explicit execution, set both fixture credential environment variables, then supply the independently selected commit, exact anchor and absolute browser dependency paths.

```sh
umask 077
export FAOXIMA_TEST_DSN='mysql:host=127.0.0.1;dbname=faoxima_rel_046_installed_v1_workflow;charset=utf8mb4'

php scripts/v1-staging-rehearsal.php --execute \
  --candidate=EXPECTED_COMMIT_SHA \
  --schema=faoxima_rel_046_installed_v1_workflow \
  --node=/absolute/node --chromium=/absolute/chromium \
  --playwright=/absolute/node_modules > rehearsal.json
```

| Check | Evidence |
| --- | --- |
| Installation and repeat upgrade | Native 89-table install, actual person/rename/claim commands, explicit 92/93/94 profiles, repeat upgrade of the populated 94-table schema, exact selected financial rows and pending journals |
| Shared installed workflow | On the same installed dataset, dispatch Mini App wallet purchase and renewal, issue an unpaid manual subscription through the admin page, create and assign distinct current owner and historical debtor, then record receipt. Compare wallet and settlement rows, stable provider claims, authenticated provider writes, duplicate submissions and repeat-install parity |
| Purchase | CORE-044 wallet, paid recovery and manual same-ID projection with native SQL and an authenticated loopback Rebecca fixture |
| Renewal | CORE-045 writes and recovery on the original ID, one wallet debit, queue activation and interrupted operations |
| Manual sales | Actual admin issuance, receipt, renewal, reconciliation and unresolved identity in the admitted manual-sales fixture. Historical debtor and payment/price parity also run in the installed-schema check |
| Historical review | PLAT-032 read-only claim and historical reconciliation, unknown, conflict and malformed evidence |
| Resumed payment | EXP-044 with the real Mini App client in Chromium and a loopback API fixture. Tests resume, renewal and recharge across four layouts |

The shared workflow uses the actual Mini App verification and bearer authentication entry points, the administrator login form, and session-protected sales and people pages. The fixture generates a synthetic bot signing credential and separate admin and support passwords. The real Mini App issues tokens against the installed session table, and the real admin login rotates the session cookie. The provider implements a stateful subset of the Rebecca HTTP contract on loopback. Wallet and manual settlement writes are produced by the application. Fixtures seed user, product, panel and admin prerequisites plus legacy historical rows for upgrade comparison. The four complementary native checks and the Chromium check use separate datasets from the same commit.

Run the shared installed profile without Node or Chromium with the same commit and anchor:

```sh
php scripts/v1-staging-rehearsal.php --execute --installed-only \
  --candidate=EXPECTED_COMMIT_SHA --schema=faoxima_rel_046_installed_v1_workflow > rehearsal.json
```

The V2 report identifies `full`, `installed_only` or `installation_only`. Exit 0 means the plan was printed or all seven checks passed, as indicated by `status`. Exit 1 means incomplete or failed. The two bounded profiles deliberately return `incomplete` when their checks pass and complementary checks are `not_run`. Missing browser dependencies, missing fixture success evidence and cleanup failure remain visible. Exit 2 means rejected input. The bounded profiles allow known test anchors retained by the existing CI job.

## Review and stop conditions

Compare the reported candidate and all stage exits with the chosen commit. Inspect `cleanup` and the financial and pending-operation parity evidence before relying on the report. An interrupted or failed run with incomplete cleanup calls for inspecting or replacing the disposable instance before reuse. Repeated execution creates fresh schemas and requires unused names. The tool owns only databases and accounts it successfully created.

Pass the same JSON as stdin to `scripts/release-readiness.php --operator-checklist --staging-rehearsal-stdin` together with the existing offline inventory and signed artifact arguments. The reader accepts formats V1 through V6 and displays bounded evidence under `supplied_staging_rehearsal` as unverified operator input. The report leaves target compatibility, target restore, rollback decisions and owner approval to independent operational evidence.

An upgrade rehearsal must stop on schema drift, unresolved postconditions, mismatched balances, missing process evidence or uncertain cleanup. For a separate target decision, retain the previous bundle, durable claim and rename journals, and a verified artifact. Rehearse restoring to a separate empty destination and reconcile selected bytes and exact balances. DDL can commit before a later step fails. Keeping the guards until outstanding attempts are reconciled prevents blind provider retries during rollback. [Explicit schema maintenance](coordination/handoffs/REL-044.md) · [Restore acceptance](coordination/handoffs/REL-041.md)

## Populated update and rollback

Prepare the empty `faoxima_rel_047_installed_v1_rollback` anchor on a separate disposable loopback instance. Use the same pristine checkout, explicit candidate and controller credential variables. Allow the controller to grant table privileges including `TRIGGER` within this one anchor prefix. The rehearsal grants that privilege to its generated installer/restore account on the two owned schemas. It uses separate DML accounts for requests and recovery. The rehearsal treats server settings as read-only.

```sh
export FAOXIMA_TEST_DSN='mysql:host=127.0.0.1;dbname=faoxima_rel_047_installed_v1_rollback;charset=utf8mb4'

git rev-parse --is-shallow-repository
php scripts/v1-staging-rehearsal.php --execute --rollback-only \
  --candidate=EXPECTED_COMMIT_SHA \
  --prior-revision=11f3399cb6561b5e3c7787a46c18169b579d884d \
  --schema=faoxima_rel_047_installed_v1_rollback > rollback.json
```

The V5 rollback profile runs the shared 94-table installed workflow. It signs a separate Mini App login and submits an authenticated renewal. The loopback Rebecca fixture applies the write and interrupts verification, leaving the wallet intent and renewal journal pending. The provider trace and account state stay outside the restored database.

Use an ordinary full checkout for prior-code evidence. The only admitted prior is BATCH-042 at the exact SHA above. The tool checks that the commit is a local ancestor of the candidate. It verifies the pinned Git tree and runtime manifest, the archive commit header and compressed bytes, and the content and executable modes of the 1,967 extracted files. It then runs the prior invoice, renewal-key and Rebecca identity readers on the real pending operation inside a read-only transaction. Checkpoint comparisons verify that this compatibility probe leaves the source schema, rows, triggers and provider trace unchanged. The recovery worker checks the same extracted files before loading prior code. `prior_revision_evidence` records the tree, manifest and archive digests, byte and file counts, and archive and compatibility timings. The compressed digest identifies the bytes in that run. Git or gzip versions can affect compression.

The signed SQL artifact captures all 94 tables, their rows, schema and trigger definitions before the simulated failure. The candidate installer runs again against the populated source. A test-only post-update fault changes the synthetic balance and fails the financial gate. Restoration starts in a fresh schema using the exact original trigger definer and database collation. The test checks the detached signature, SQL digest, trigger metadata, one audit event, and exact data parity. It then runs renewal reconciliation and wallet recovery on the restored destination. Reconciliation must read the original provider ID and leave the ledger and provider write counts unchanged.

| Condition | Report |
| --- | --- |
| Verified archive, compatible pending data and successful recovery under prior code | `prior_revision_evidence.state: verified` and `checks.installed_rollback.state: passed` |
| Pin omitted, commit missing locally or checkout shallow | `rollback_prior_revision_not_selected`, `rollback_prior_revision_missing` or `rollback_prior_checkout_shallow`. With valid triggers, the tool still restores data and runs recovery under the candidate, reporting `data_restore: verified` and `code_rollback: unavailable`. |
| Wrong pin, unproven ancestry, bad archive or incompatible data | Wrong pin is rejected before fixture allocation. Ancestry, archive or compatibility failures stop before signed backup or restore. |
| Restricted MySQL with binary logging on and untrusted trigger creators | Error 1419 is detected before code staging, backup or restore. The rollback check is `unavailable` and prior evidence is `not_run`. Use a separate trigger-enabled disposable instance for the positive case. |

The rehearsal does not fetch prior objects or change server settings. Use `php scripts/tests/rel-049-prior-revision-evidence.php` in the same checkout to exercise the Git selection and archive controls without a database.

The `rollback_only` profile returns exit 1 and overall `incomplete` when its checks succeed because the complementary fixtures were skipped. Inspect `installed_rollback`, `prior_revision_evidence` and `cleanup` for the precise result. Keep the previous bundle, signed artifact and durable provider journals for independent target validation. The measured timings cover the disposable rehearsal. Target backup age, recovery time and authorization still require separate evidence.


## Authenticated installed workflow

Use the empty `faoxima_rel_048_installed_auth_workflow` anchor with the disposable loopback account, pristine checkout and explicit candidate. This profile needs the project PHP extensions and uses native HTTP requests.

```sh
export FAOXIMA_TEST_DSN='mysql:host=127.0.0.1;dbname=faoxima_rel_048_installed_auth_workflow;charset=utf8mb4'

php scripts/v1-staging-rehearsal.php --execute --authenticated-only \
  --candidate=EXPECTED_COMMIT_SHA --schema=faoxima_rel_048_installed_auth_workflow > authenticated.json
```

The V4 report records signed `initData` validation, durable hashed bearer lookup, real administrator login and logout, and the financial/provider effect checks. The loopback server routes allowlisted requests to the actual PHP entry points and applies a separate private fixture boundary. The application sees generated credentials and synthetic identities. The fixture uses an empty required-channel list and disables outbound reporting through its disposable data. Keep the fixture on the explicitly isolated instance.

The negative checks cover tampered, expired and foreign-bot signatures, missing, expired and tampered bearer tokens, foreign ownership, bad passwords, anonymous and lower-role sessions, invalid and cross-session CSRF tokens, a foreign origin, and old or logged-out session cookies. Purchase, renewal and receipt replay use the original request references and compare stored financial rows and the provider trace before and after each request. The rehearsal measures business replay effects under the existing auth contract. Telegram delivery, WebView behavior and TLS/session behavior on the target deployment require separate operational evidence.

The authenticated profile deliberately returns overall `incomplete` because the complementary suites are `not_run`. Inspect `checks.installed_workflow`, `authentication` and `cleanup` for the actual result. The full and rollback profiles also use the real entry points for their shared installed workflow. The full and installed profiles still produce V2, authentication produces V4, and rollback produces V5. Previously recorded V3 receipts still load.

## Operational evidence for manual V1 review

`release-readiness.php --operational-evidence-stdin` is an offline view of the disposable profiles. It adds a target checklist without changing the existing target gates. Keep source inventory digests, the signed backup digest, and the expected commit identities separate. A receipt's Git SHA does not establish that the independently verified ZIP belongs to that release or capture point.

### Collect a disposable observation

1. Independently select the exact candidate SHA and the admitted prior SHA. As part of the review, choose an earliest accepted UTC time and create a fresh 32-character lowercase hexadecimal observation ID. Keep those values outside the packet so the reader has independent values to compare. For example, use `openssl rand -hex 16` for the ID and `date -u +%Y-%m-%dT%H:%M:%SZ` for UTC timestamps.
2. On the pristine checkout of the candidate, record when observation begins. Run the authenticated profile against the empty authentication anchor and the rollback profile against the separate rollback anchor, as shown above. Use the same candidate for both. Preserve the actual JSON and record when observation ends. Exit 1 is expected for a successful bounded profile. Inspect each check, its output and cleanup.
3. Use the linked receipt procedure below for new runs. Historical reports without a `rehearsal_observation` can still carry independently observed `backup_captured_at`, `interruption_at`, `recovery_started_at` and `reconciled_at` whole-second UTC timestamps. Leave events you could not observe absent. The reader computes age and recovery duration in seconds. The `rollback_elapsed_ms`, `backup_step_ms` and `restore_step_ms` fields are the fixture's monotonic measurements in milliseconds.

### Link measured authentication and recovery receipts

Use the same fresh observation ID and independently selected candidate on both runs. The authentication receipt is finalized first. Supply its `receipt_sha256` to the rollback run. Each profile still returns exit 1 when its bounded checks finish successfully. Check the report for the actual result.

```sh
set -e
umask 077
candidate="$EXPECTED_CANDIDATE_COMMIT_SHA"
prior=11f3399cb6561b5e3c7787a46c18169b579d884d
test "$(git rev-parse HEAD)" = "$candidate"
observation_id=$(openssl rand -hex 16)
since=$(date -u +%Y-%m-%dT%H:%M:%SZ)
started=$since

export FAOXIMA_TEST_DSN='mysql:host=127.0.0.1;dbname=faoxima_rel_048_installed_auth_workflow;charset=utf8mb4'
php scripts/v1-staging-rehearsal.php --execute --authenticated-only \
  --candidate="$candidate" --schema=faoxima_rel_048_installed_auth_workflow \
  --observation-id="$observation_id" > authenticated.json || test "$?" -eq 1
jq -e '.checks.installed_workflow.state == "passed" and .cleanup.status == "complete"' authenticated.json
auth_digest=$(jq -er '.rehearsal_observation.receipt_sha256' authenticated.json)

export FAOXIMA_TEST_DSN='mysql:host=127.0.0.1;dbname=faoxima_rel_047_installed_v1_rollback;charset=utf8mb4'
php scripts/v1-staging-rehearsal.php --execute --rollback-only \
  --candidate="$candidate" --prior-revision="$prior" --schema=faoxima_rel_047_installed_v1_rollback \
  --observation-id="$observation_id" --auth-receipt-sha256="$auth_digest" > rollback.json || test "$?" -eq 1
finished=$(date -u +%Y-%m-%dT%H:%M:%SZ)
```

The additive observation records UTC with microseconds and monotonic elapsed microseconds at each reached event. The rollback clock records backup start before the dump, backup capture after validating the signed ZIP digest, detection of the injected interruption, start of the isolated recovery work, restore parity, verified reconciliation of the original journal, and cleanup. The signed artifact SHA-256 identifies the disposable bytes. No backup file, key, credential or customer data is emitted. The earlier capture instant is bracketed by the backup-start and verified-capture observations. The resulting age bounds are for this simulated interruption. Observed recovery time includes the isolated recovery work through reconciliation. The reader also shows recovery and cleanup in monotonic milliseconds.

The receipt hash covers the complete report, including SHA, observation ID, events, artifact digest and the linked authentication digest where applicable. Hashes detect inconsistent or mismatched records and the reader checks that authentication finished before rollback started. This is an unsigned integrity link between disposable receipts. Preserve the original receipts and independently review them. On clock regression, invalid order or digest mismatch the timestamps cannot supply positive operational evidence. Shallow checkout can still report observed data restore and reconciliation, while 1419 has no backup or recovery timestamps. Cleanup failure keeps the overall result blocked. Do not copy external event timestamps into a linked packet.

Assemble the packet locally. In the example, `candidate`, `prior`, `observation_id`, `since`, `started` and `finished` are the independently selected values and observed times from the preceding steps.

```sh
umask 077
jq -n --arg candidate "$candidate" --arg prior "$prior" --arg id "$observation_id" \
  --arg started "$started" --arg finished "$finished" \
  --slurpfile auth authenticated.json --slurpfile rollback rollback.json \
  '{format:"yasb-v1-operational-evidence-v1", scope:"disposable_fixture",
    candidate:$candidate, prior_revision:$prior, observation_id:$id,
    started_at:$started, finished_at:$finished, authentication_report:$auth[0], rollback_report:$rollback[0]}' \
  > operational.json

php scripts/release-readiness.php \
  --baseline BASELINE.json --candidate CANDIDATE.json \
  --expect-baseline BASELINE_SHA256 --expect-candidate CANDIDATE_SHA256 \
  --archive BACKUP.zip --manifest BACKUP.json --signature BACKUP.sig --public-key BACKUP.pub \
  --expect-archive BACKUP_SHA256 --operator-checklist --operational-evidence-stdin --require-bound-rehearsal \
  --expect-candidate-commit "$candidate" --expect-prior-commit "$prior" \
  --expect-observation-id "$observation_id" --evidence-since "$since" < operational.json
```

The packet is limited to 18 KiB. It accepts one V4 authentication receipt and one V5 rollback receipt. Strict mode requires the linked observation on both receipts. For an older packet, omit `--require-bound-rehearsal` to retain the legacy reader; missing observations stay unknown. Keep credentials, names, configuration, customer data and logs outside the input. The reader displays only bounded observations. A malformed receipt or timestamp returns exit 2. A mismatched revision or observation ID, a run outside the selected review window, or an unfinished/blocked rehearsal returns exit 1 when the independent offline inputs are otherwise valid. Exit 0 means the independent offline inputs were verified and both fixture profiles provided usable observations. `unverified_operator_input` applies to the whole packet. The offline tool has no durable replay registry or authentication of the operator. RPO, RTO and approval for the target require independent evidence.

### Review before a target decision

| Check | Evidence to obtain independently |
| --- | --- |
| Identity and representative data | Match candidate and prior bundles to the target release, capture point and independently verified signed backup. Use isolated sanitized data and a representative stack. Record any meaningful differences in workload, schema and volume. |
| RPO and RTO | Have the owner record acceptable loss and recovery intervals. Measure target-representative recoverable data age and time through service verification, including manual steps and writer restart. Compare like units and retain the actual timestamps. |
| Writer quiescence and journals | Account for web, Telegram, cron, queues, callbacks and administrative writers before schema work. Preserve unsettled wallet, provider, claim, renewal and rename operations and the original IDs. Stop on unresolved effects or missing ownership evidence. |
| Data and prior-code recovery | Verify the signed backup and restore to a fresh isolated destination with matching collation and authorized same-definer triggers. Compare data, schema, activity events and finance. Verify the prior bundle, then resume a staged operation without a duplicate debit or provider mutation. |
| External identity and access | Independently confirm the expected Telegram and Rebecca bindings, TLS, session behavior and real-device Telegram WebView behavior before accepting the target. |
| Authorization and remaining blockers | Record independent owner authorization for the exact artifacts and target. Record dispositions for CORE-008 and REL-008 under the approved scope. |

A shallow checkout can yield `data_restore: fixture_verified` with `prior_code_restore: unavailable`. Restricted MySQL 1419 blocks the rollback before creating an artifact and leaves prior code `not_run`. Neither result supports a full rollback decision. Stop if evidence mismatches or if quiescence, parity, compatibility, reconciliation or cleanup is uncertain. Retain the prior bundle, signed artifact and durable journals, rehearse a separate restore and confirm the application and financial invariants before reopening writers. Reverting code alone cannot undo committed DDL or a prior provider effect. The offline checklist does not execute this runbook.

## Review a V1 release candidate

Run the combined profile on an isolated loopback database instance with an empty `faoxima_rel_054_v1_acceptance` anchor. Use the same pristine checkout and synthetic controller credentials as the [legacy upgrade rehearsal](#rehearse-a-populated-legacy-upgrade-and-reconciliation). The installed worker uses the existing `faoxima_rel_052_installed_journey_rollback_` source and destination names. Keep the candidate SHA, pinned prior SHA, observation ID and review start from independent selection before running the fixture.

```sh
umask 077
export FAOXIMA_TEST_DSN='mysql:host=127.0.0.1;dbname=faoxima_rel_054_v1_acceptance;charset=utf8mb4'
candidate="$EXPECTED_CANDIDATE_COMMIT_SHA"
prior=11f3399cb6561b5e3c7787a46c18169b579d884d
observation_id=$(openssl rand -hex 16)
since=$(date -u +%Y-%m-%dT%H:%M:%SZ)

php scripts/v1-staging-rehearsal.php --execute --release-candidate \
  --candidate="$candidate" --prior-revision="$prior" --observation-id="$observation_id" \
  --schema=faoxima_rel_054_v1_acceptance > candidate-acceptance.json || test "$?" -eq 1
```

The bounded profile returns exit 1 for a successful incomplete run because complementary suites are skipped. Inspect the JSON status, the check results and cleanup. The report binds the original legacy upgrade, ordinary authenticated workflow, signed ZIP, separate data restore and continuation of the original journal to one observation. The post-continuation check reads both the wallet transactions and the original archived debtor order through the installed entry points. Definitions and rows are compared before running the restored application. The ZIP, ephemeral signing material and disposable database objects are removed during cleanup.

Review the report offline. If you have an independently recorded digest for the disposable ZIP, pass it using `--expect-fixture-artifact`. Omit that option when the digest is unavailable and review the partial or blocked result. Copying a digest from the supplied JSON into the command does not provide an independent record. `--expect-archive` continues to refer to the separately supplied offline backup bundle.

```sh
php scripts/release-readiness.php --operator-checklist --candidate-acceptance-stdin \
  --expect-candidate-commit "$candidate" --expect-prior-commit "$prior" \
  --expect-observation-id "$observation_id" --evidence-since "$since" \
  --expect-fixture-artifact "$INDEPENDENT_FIXTURE_ZIP_SHA256" < candidate-acceptance.json
```

Read `operator_checklist.candidate_acceptance` for the selected observation and per-gate evidence. Its `fixture_observed` status requires the matching ZIP digest, ordered observation, complete cleanup, restored data and verified prior-code continuation. A shallow checkout can yield `partial` with verified restore and continuation on the candidate. A missing ZIP pin also yields `partial`. Restricted MySQL error 1419 yields `blocked` before an artifact exists. A mismatch of revision, run identity, time, or ZIP pin rejects the supplied evidence. The report retains exact decimal strings and separate active and retained assigned/unassigned totals. Its recovery measurement covers the synthetic start of recovery through verified continuation and the subsequent installed reads. A reader call with only the fixture manifest still exits 1 because the separate offline inventories and backup were not provided. Existing V1–V6 and V4/V5 readers retain their earlier argument and output contracts.

| Before an owner decision | Evidence to record |
| --- | --- |
| Current-head CI | Independently confirm the six checks on the reviewed release SHA. Record which runners were shallow or restricted and what each demonstrated. The manifest leaves hosted CI unattested. |
| Target and recovery | Review the [target checklist](#review-before-a-target-decision). Match the candidate, prior bundle, schema, runtime and signed target artifact. Measure recoverable age and elapsed recovery against owner-approved limits on a representative isolated stack. |
| Rollback stop conditions | Pause writers and account for in-flight work. Retain the prior bundle, verified backup and original journals. On schema or money mismatch, unresolved provider effects or incomplete cleanup, preserve evidence and stop. Rehearse restore to a fresh destination, verify definitions, rows, activity and authorization, and resume the original operation before considering reopening writers. |
| Outstanding decisions | Record disposition of CORE-008 and REL-008 and separate decisions on durable receipt delivery, retention and access, and external adoption and ownership. Record the owner's explicit stop or go for the exact target and artifacts. |

## Rehearse a populated legacy upgrade and reconciliation

Use the same unconfigured V6 checkout requirements on a disposable instance with an empty `faoxima_rel_053_v1_journey` anchor. The controller also needs privileges to create and later remove the synthetic source and restore schemas with the existing `faoxima_rel_052_installed_journey_rollback_` prefix. The HTTP worker retains its existing schema restriction. Use synthetic values for all fixture credentials.

```sh
umask 077
export FAOXIMA_TEST_DSN='mysql:host=127.0.0.1;dbname=faoxima_rel_053_v1_journey;charset=utf8mb4'

php scripts/v1-staging-rehearsal.php --execute --journey-rollback --legacy-upgrade \
  --candidate="$EXPECTED_CANDIDATE_COMMIT_SHA" \
  --prior-revision=11f3399cb6561b5e3c7787a46c18169b579d884d \
  --schema=faoxima_rel_053_v1_journey > legacy-journey.json
# Or run the executable regression against the same empty anchor
php scripts/tests/rel-053-v1-journey.php
```

In the controller, exit 1 can mean the bounded checks completed with the unrelated suites skipped. Inspect the JSON. Confirm the candidate, ordered observation and cleanup, then read the `legacy_upgrade` evidence and the `journey_restore.legacy_projection` fields together. The V6 reader continues to validate its existing checks and the digest covering the whole receipt. Review the additional legacy fields in the raw receipt. The ZIP is signed with an ephemeral fixture key and removed on cleanup. The report is an unsigned observation tied to that artifact's digest. MySQL 1419 leaves no artifact or restored projection. A shallow checkout can observe data restore and continuation with the candidate while leaving prior-code rollback unavailable.

1. Review the opening snapshot and all seven evidence buckets. Check exact delivered/paid/outstanding totals, the historical debtor and distinct current owner, original order and subscription IDs, receipts/reversals, price history and unresolved counts. The fixture starts from a real install and models a compatible partial rollout with existing assignments. The maintenance CLI adds only the missing table. The fixture explicitly records its known owners after proving that the maintenance command created no bindings.
2. Compare the read-only plan and apply from the same paused dataset. On a disposable copy with a literal installation config, run `php scripts/manual-sales-people-migrate.php --expected-schema=DISPOSABLE_SCHEMA`. Review the returned `plan_sha256`, then use the same command with `--apply --expect-plan-sha256=REVIEWED_DIGEST`. The latter returns `plan_drift` before DDL if any tracked row or recorded metadata changed. Review a new plan after resolving the cause. The digest covers all rows of the four legacy manual tables and existing person/owner/debtor tables. It streams those rows while maintaining a consistent read snapshot. Budget for a full read of each tracked table per snapshot, plus reconciliation. Pause all financial writers and schema changes throughout. The advisory lock coordinates maintenance calls. On a failed DDL or verification, some CREATEs may already be committed. Inspect the actual definitions and compare rows before deciding on recovery.
3. Check `legacy_upgrade.opening.legacy_sha256` against `legacy_upgrade.capture.legacy_sha256`. At both points, `retained` gives the full, archived, assigned and unassigned ledger tuples in order count, booked, paid and outstanding order. Money stays in decimal strings. The fixture sums exact original order IDs independently of the reporting queries and uses those totals to check the opening, the additive upgrade result and the restored dataset. It includes a delivered archive that retains its debtor after the subscription disappears, a delivered archive with unresolved attribution, and a tombstone without a delivery timestamp that contributes zero. Global totals at capture include new ordinary V6 orders. Confirm the same capture projection digest before backup, in the separate restore before continuation, and after continuation. Cross-check all table/trigger parity and the original pending renewal's no-duplicate debit and provider-write evidence in the V6 receipt.
4. Decide target eligibility separately. Compare the actual legacy schema versions, collation, row volumes and attribution exceptions against representative approved data. Measure the maintenance window and targeted restore, independently verify artifact/signing/definer compatibility, inventory in-flight writers and inspect undelivered or unknown orders manually. Obtain the operational decision and evidence required by the [target checklist](#review-before-a-target-decision).

## Run the installed journey through signed restore

The V6 profile uses one installed fixture to exercise the authenticated Mini App purchase and renewal, two subscriptions for one manual-sales owner, three exact orders, and the original historical debtor. The administrator submits and settles the orders through the actual forms. A replay of each additional order must leave both its financial records and the provider trace unchanged. The owner owes `42725` across two orders. The other person retains the paid historical order and its single `34000` receipt.

After the installed checks and upgrade parity, the same buyer bearer submits the pending renewal. The V6 runner signs the snapshot of that dataset, applies the existing controlled interruption, and restores into a separate schema. It compares all table rows, columns, trigger definitions and an actual trigger event. It also checks the exact person, subscription, debtor, receipt and journal projections. The restored Mini App bearer must return the original three wallet debits. An expired bearer remains denied, and a different buyer sees only their own history. The destination uses an empty PHP session directory. The source administrator cookie is denied, restored support credentials retain their role restrictions, and a fresh administrator login can read the original person dossier. The pending operation is then reconciled with the exact original identity and zero extra debit or provider mutation.

Run on the isolated disposable database server and create the empty `faoxima_rel_052_installed_journey_rollback` anchor. Use a controller scoped to the fixture and populate the existing synthetic `FAOXIMA_TEST_*` environment. In a full-history checkout, independently select the exact candidate and use the admitted prior revision from the rollback section.

```sh
set -e
umask 077
candidate="$EXPECTED_CANDIDATE_COMMIT_SHA"
prior=11f3399cb6561b5e3c7787a46c18169b579d884d
observation_id=$(openssl rand -hex 16)
since=$(date -u +%Y-%m-%dT%H:%M:%SZ)
test "$(git rev-parse HEAD)" = "$candidate"
export FAOXIMA_TEST_DSN='mysql:host=127.0.0.1;dbname=faoxima_rel_052_installed_journey_rollback;charset=utf8mb4'

php scripts/v1-staging-rehearsal.php --execute --journey-rollback \
  --candidate="$candidate" --schema=faoxima_rel_052_installed_journey_rollback \
  --prior-revision="$prior" --observation-id="$observation_id" > journey.json || test "$?" -eq 1

php scripts/release-readiness.php --operator-checklist --staging-rehearsal-stdin \
  --require-same-dataset --expect-candidate-commit "$candidate" --expect-prior-commit "$prior" \
  --expect-observation-id "$observation_id" --evidence-since "$since" < journey.json || test "$?" -eq 1
```

With only the rehearsal supplied, the reader still exits 1 because the independent offline release and backup inputs are missing. Inspect `operator_checklist.supplied_staging_rehearsal.journey_evidence` for the fixture result. To use the native regression directly, run `php scripts/tests/rel-052-installed-journey-rollback.php` in the same disposable environment. It asserts the expected outcome for the selected checkout and database.

V6 binds the complete receipt, UTC and monotonic events, source and destination snapshot digests, original journal, financial projection and verified ZIP SHA-256. The SHA-256 values identify the exact disposable evidence. The receipt is unsigned operator input. The older V4/V5 linked pair remains readable through its existing entry points. Strict same-dataset mode requires V6. A shallow checkout can complete data restoration with the candidate code and reports `partial`. Restricted MySQL 1419 stops before capture and reports `blocked`. A changed receipt, mismatched digest or observation identity, a regressed clock, or failed cleanup prevents complete fixture credit. Target RPO/RTO, writer quiescence, external provider capability and authorization require independent operational evidence.
