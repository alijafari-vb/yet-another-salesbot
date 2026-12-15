# V1 legacy upgrade from `982cf236`

This procedure prepares isolated staging and an owner decision. The intended old source is `982cf2369627f01ce38d8914611f33ec9371f25e`. The V1 candidate is `bf846aee3ce87fd4f40954c5b61754ccbd712c7b`. The earlier reported `5ff56945…` is on a divergent line. Confirm the full installed bundle before choosing a rollback source. Keep V1 fixed as V2 work is admitted. [Authorization and boundaries](coordination/decisions/accepted/ARCHITECTURE-034.md)

## Offline package and local-file preflight

Use three stable, separate, private, regular-file trees. Keep the staging area and reports outside the served tree. Use the same approved source export and runtime packaging policy to reconstruct both reference trees from full Git history. Do not copy deployment data into the candidate. The following commands build disposable reference trees in an empty private work directory. The supplied installed copy must come from an authorized sanitized export of the installation. Where feasible, exclude protected file contents from that export and record their identity separately through the approved operator channel.

```sh
umask 077
mkdir old-reference v1-reference
old=982cf2369627f01ce38d8914611f33ec9371f25e
candidate=bf846aee3ce87fd4f40954c5b61754ccbd712c7b

git -C "$SOURCE_REPO" archive "$old" -- . ':!users.json' \
  ':!scripts/tests/fixtures/plat-027-bot-registry-schema.sql' | tar -xf - -C old-reference
git -C "$SOURCE_REPO" archive "$candidate" -- . ':!users.json' \
  ':!scripts/tests/fixtures/plat-027-bot-registry-schema.sql' | tar -xf - -C v1-reference

php "$TOOLS_REPO/scripts/v1-legacy-upgrade-preflight.php" \
  --old-reference "$(realpath old-reference)" \
  --candidate "$(realpath v1-reference)" \
  --installed-copy "$SANITIZED_INSTALLED_COPY"
```

`SOURCE_REPO` is a full-history source checkout and `TOOLS_REPO` contains REL-056. Preserve executable bits on export. Supply canonical absolute paths and leave the roots unchanged throughout the scan. Use the JSON and its exit code together.

| Status | Exit | Operator interpretation |
| --- | ---: | --- |
| `matched_offline_copy` | 0 | The observed managed paths in the copy match the old reference. The candidate runtime manifest and staged package hygiene passed. Release remains on hold. |
| `review_required` | 1 | Review changed or missing managed paths, the number of unclassified files, or candidate hygiene. Investigate any delta before choosing the installed baseline or building the release bundle. |
| `rejected` | 2 | Correct invalid or unstable input, an unexpected reference manifest, or an unsupported file type. Recollect the copy if its identity is uncertain. |

Runtime manifests cover `app`, `src`, `panel`, `vendor`, `api`, `installer`, the cron trees, root entry points, dependency files and other carried source. They bind each managed path, size, bytes and executable intent. Review the release policy separately for development fixtures, CI and documentation. The full Git archive contains two paths rejected by packaging hygiene. The reference export excludes the development registry fixture and `users.json`; existing broadcast queue files remain operator-managed runtime state. Package the reviewed release inventory separately with its own digest and verification. [Packaging policy](coordination/handoffs/REL-037.md)

Preserve `config.php`, environment overlays, `info.php`, writable storage and logs, generated broadcast queue files, and per-install defaults listed by preflight. The installed copy can legitimately lack its removed installer directory, which the report counts. Keep local permissions and service settings in the installed-bundle inventory. Review a different `table.php` as local code: record why it differs, compare its behavior and schema against the pinned migration source, and retain the original in the rollback bundle. Use the reviewed candidate `table.php` in isolated staging after disposition of the difference. Stop on unexplained local changes. [Legacy updater scope](https://github.com/alijafari-vb/yet-another-salesbot/blob/bf846aee3ce87fd4f40954c5b61754ccbd712c7b/scripts/upgrade-admin-workflows.sh#L40)

## Isolated upgrade and rollback sequence

1. Record the observed installed artifact digest, candidate artifact digest, service user, serving SAPI and CLI patch versions, extensions and effective application DB grants. Use the same PHP 8.3 SAPI, engine/collation, schema and trigger policy in staging. Run `php8.3 -v`, `php8.3 -m` and a private FPM service probe under its actual pool. Review Composer production platform requirements and validate the PDO/MySQL connection and representative admin/API requests under the application grants. Avoid public diagnostic pages and retain only sanitized results.
2. Restore a verified pre-upgrade backup into an isolated copy with writers stopped and original identifiers intact. Collect schema definitions, columns, indexes, trigger/definer inventory, row counts, exact old financial totals, and original person, subscription, checkout, payment, invoice, receipt and journal references. Account for queued and external effects before testing. Verify that unknown attribution remains unresolved.
3. Run the pinned V1 installer/schema runner under the staged candidate and verify its diagnostics and postconditions. Use the admitted maintenance CLIs in order where their plans justify changes. The person ledger uses `manual-sales-people-migrate.php --expected-schema=SCHEMA` to produce the reviewed `plan_sha256` and `--apply --expect-plan-sha256=DIGEST` to apply. Run `manual-sales-rename-maintenance.php` and `rebecca-claims-maintenance.php` in plan mode before their explicit `--apply`. Stop on drift or unsupported schema, journals or lease definitions. Verify totals and all selected old rows after each stage. Rerun against the same staged copy to check that no new changes or repeated effects occur. DDL can commit before a later step fails. [Existing legacy plan and apply](v1-staging-rehearsal.md#rehearse-a-populated-legacy-upgrade-and-reconciliation)
4. Verify the backup ZIP with its signed manifest, independent expected digest and trusted Ed25519 public key using `scripts/backup-restore-readiness.php`. Restore to a **separate empty destination** and compare the old definitions, all relevant rows and exact ledger/queue state. Exercise an actual trigger event. Start the verified old bundle against that isolated restore and reconcile the same pending operation and its already-recorded effect. Repeat recovery and require zero extra debits, provider writes and history duplicates. Measure the recoverable point and time through reconciled reads against approved RPO/RTO and the maintenance window. [Backup tooling](coordination/handoffs/REL-041.md) · [Decision checklist](v1-release-operator-checklist.md)

The local surgical upgrader only stages `panel` and `src`, plus three existing admin schema calls. The general Compose update path would substitute a different deployment model for Rebecca's external application. Use the isolated whole-runtime procedure with the independently verified prior bundle. A future target cutover requires separate authorization, a writer pause covering webhooks and workers, a named rollback owner and retention of original journals. On any mismatch, ambiguous external effect, failing trigger, restoration failure or exceeded budget, keep writers stopped and preserve evidence for review.

## Current target evidence

The owner observed PHP CLI 8.3.6 with required CLI extensions, an active PHP 8.3 FPM service, and MySQL 8.0.46 with binary logging disabled. Three sampled installed files match the intended old source. The local `table.php` differs and passed syntax checking. Reported free space is 14 GiB and installed app size is 29 MiB. The 42.42 MB SQL figure covers all non-system schemas and supplies no app-only backup or restore budget. Serving FPM modules, real application DB privileges/definers, full deployed artifact, provenance of the local schema code, representative backup/restore and measured target RPO/RTO remain open. [Sanitized inventory](https://github.com/alijafari-vb/yet-another-salesbot/issues/50#issuecomment-7743724231) · [CLI and capacity details](https://github.com/alijafari-vb/yet-another-salesbot/issues/50#issuecomment-7743759359)

The native synthetic fixture records what it directly observed. A shallow checkout can run the local path controls while explicitly reporting that pinned source/native evidence was unavailable. The owner still needs to record a disposition for CORE-008 and REL-008, durable receipt delivery/retention/access and external adoption/ownership. Release requires an explicit stop/go for the selected artifact and target. [REL-056 evidence](coordination/handoffs/REL-056.md)
