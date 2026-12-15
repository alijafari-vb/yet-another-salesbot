# Rebecca ownership on an existing V1 database

The old release baseline is `982cf2369627f01ce38d8914611f33ec9371f25e`. The V1 fix is based on `bf846aee3ce87fd4f40954c5b61754ccbd712c7b`. The offline file inventory added on `integration/next` in REL-056 can still be used to compare the original pinned bundles. Its candidate manifest is specific to the original V1 and will reject a changed runtime bundle.

V1 selects the ownership path when the optional ledger exists. The original CLI's schema plan checked the ledger's shape and unsettled states. It could report an empty, structurally valid ledger as ready for use even when existing subscriptions had no claims. The new legacy modes check ownership coverage independently of schema readiness. The migration works with a compatible ledger and renewal lease already present, including an empty ledger left by the failed V1 attempt.

## Read-only evidence

Run the legacy plan mode of `scripts/rebecca-claims-maintenance.php` from the exact candidate staged privately on the host. Its configuration must select the intended installation schema. The command uses a read-only SQL transaction and authenticated loopback Rebecca GETs. Its JSON reports counts and machine-readable reasons. Keep the staged application private and share only the aggregate JSON.

Use the standalone `--legacy-audit` mode for aggregate triage without a migration digest. It selects the database from the installation configuration and reports migration candidates, previously confirmed claims, historical rows, unfunded drafts and blocker counts. Completed Cron removals (`removeTime` and `removevolume`) enter the historical count only when pending-operation checks pass. Non-service invoice states with unresolved evidence are counted by known status. A typed account absence, an access denial and a different account identity are distinct blockers.

An unpaid invoice is classified separately as an unfunded draft only when the installed invoice, wallet, payment, checkout, stock, sales history and ownership records show no link to a provisioned or funded service and Rebecca returns its typed absence response for the exact local alias. The maintenance command leaves those orders untouched and rechecks them before applying any migration. A funded, ambiguous or unreachable account still blocks the batch.

A matching cancelled or expired purchase checkout can be retained as history while its invoice is classified as an unfunded draft. This requires an unused or released reservation, an untouched wallet state, no payment or settlement reference, no fulfillment other than an explicit user cancellation, and no wallet entry referencing the checkout. The other local evidence checks and Rebecca's typed absence still apply. The checkout and its existing status are preserved.

## Staged ownership migration

The standard plan still requires full coverage. A staged plan and its apply can use the same private continuity manifest. Each entry must bind one exact invoice, customer, username and Rebecca panel ID to one supported blocker and one reviewed connection receipt. The only supported blockers are a missing legacy credential with no local provider ID and typed Rebecca absence by both the stored ID and the exact alias. A changed identity, unreadable provider, existing claim or unsettled operation stays a blocker. An unlisted blocker or an unmatched manifest entry prevents the whole batch from applying.

The manifest is a private regular JSON file with top-level `format` set to `yasb-rebecca-continuity-v1`, the target `schema`, and an `invoices` array. Each entry has these fields.

- `invoice_id`, `customer_id`, `panel_id` and `username` are exact strings from the installation.
- `reason` is `historical_credential_missing` or `provider_account_not_found`.
- `continuity` is `existing_direct_connection` or `verified_replacement_connection`.
- `receipt_sha256` is the distinct SHA-256 of the corresponding private evidence reviewed by the release operator. That evidence must identify the invoice and record a successful connection independent of the application's subscription feed. Retain the evidence on the installation host with the release records. The migration binds the reviewed reference into its digest. Verifying a connection and authorizing any replacement are separate operator actions.

For staged coverage the post-apply observation must report `staged_covered` with the exact reviewed hold count. Plan and apply check all other owners and recheck held evidence inside their transaction. A hold creates no claim and makes no change to the invoice or the provider. The original app feed requires an existing valid invoice token and a confirmed Rebecca claim, then reads the bound account by ID. An unconfirmed invoice has no feed payload. The bot and Mini App can show its local status, and Cron leaves its provider account alone. The connection receipt is therefore required for any invoice retained temporarily without a claim.

Before activation, exercise the actual client refresh for confirmed feeds, including any extra Rebecca protocols in use. Recheck every held connection after the switch. Any missing continuity, coverage mismatch, or failed customer-facing smoke check prevents activation or triggers rollback before normal writers resume.

## Ownership evidence

The audit's `review` array groups blocked rows by reason and evidence. It distinguishes open and closed payment or checkout records, settlement references and service history. For unresolved ownership it reports whether a past credential source exists, whether the recorded provider ID responds, and whether the same alias resolves to a different account. These extra reads do not change eligibility. An empty evidence source or a provider error remains a blocker.

Use the standalone `--legacy-backup-audit=/absolute/private/backup-directory` mode to correlate ownership blockers with the installation's earlier SQL dumps and recorded fulfillment. The scanner supports plain SQL, gzip SQL, and SQL members in ZIP archives. SQL is parsed as data and never replayed. A recovered credential must match the exact historical invoice or manual subscription and still pass the live provider proof. The public JSON contains only grouped outcomes. A matching backup credential is evidence for review and this mode never inserts or updates a claim.

- `ready` (exit 5) means a nonempty migration batch passed its checks. The aggregate response contains a digest of the observations. Customer-facing coverage still requires the batch.
- `covered` (exit 0) means the observed eligible rows already have verified claims. Confirm the counts against the actual installation inventory and investigate any difference before activation.
- `blocked`, `incompatible`, or failed execution means the candidate stays on hold. Investigate the original rows in the installation. Do not repair them from an aggregate count.
- Historical terminal rows are counted separately from live owners. A manual record with an exact `source_invoice` shares the invoice's claim. A standalone delivered manual sale requires its own claim and original subscription evidence.

The migration checks exact local owner and panel binding, a stable subscription credential retained by the local row, and Rebecca's current authenticated response for the canonical account ID. It supports credential-key and stable-address links, including key-only links and configurable prefixes. A username lookup can locate a candidate ID when the cache is missing it. That case additionally checks provider creation time against the recorded local association to reject a later re-creation. A legacy proxy URL with only a local token, a generated signed URL without independent stable credential evidence, a rotated or missing credential, a conflicting cached identity, or an unresolved mutation needs private reconciliation.

An HTTPS panel is eligible only when its configured base URL exactly matches the privately supplied `FAOXIMA_REBECCA_LOCAL_HTTPS_ORIGIN` and the same HTTPS identity is served on `127.0.0.1` at that port. The client preserves the original hostname and path, verifies the certificate and hostname, and sends the request directly to loopback with redirects disabled. Establish the local TLS route with an unauthenticated preflight before running the ownership plan. Make the same approved value available to both CLI and runtime processes for any later release. The panel URL and ownership binding stay identical. Manual rename still requires the existing contract and principal attestation.

## Rehearsal and rollback boundary

Add `--legacy-claims-fixture` to the existing disposable `--release-candidate` rehearsal. Inspect `legacy_claims_fixture`, `installed_workflow`, `installed_rollback` and `cleanup` in the resulting receipt. The claim fixture verifies the original empty-table failure, a read-only plan, all-or-nothing writes, exact installed read paths and refusal on credential drift and a reused alias. The existing installed rollback profile tests signed backup, restore and recovery on disposable data.

Before the target reaches a Stop decision, finish the aggregate ownership inventory, compare file provenance and resolve local variants and mutable paths, verify a private restore of the current production backup and reconcile financial balances and journals. Check the real PHP-FPM dependencies, MySQL grants and all relevant app, Cron and external Rebecca writers. Validate the served Mini App graph and cached WebViews. The old and pinned V1 bundles both refer to changed modules at some of the same URLs, including `router.js?v=0.0.129`.

The target release must use a reviewed method to pause and drain app, queue, Cron and external panel writers. While paused, the explicit legacy apply mode recomputes the plan, requires the reviewed digest and writes all new claims plus the minimum local ID projection in one transaction. It performs no provider mutation or request-time DDL. Keep writers paused until a fresh plan reports coverage and the switched bundle passes read-only smoke checks. Genuine race or coverage failures block promotion.

Verify the actual Stop/Start and file rollback scripts before binding them into a single target installer. On pre-resume failure the deployment must switch back to the exact previous files, verify the old entry points and preserve live database history. A signed database restore is rehearsed privately. A live restore after writers resume requires its own recovery decision so new orders and payments are retained. The successful fixture receipt cannot authorize a production release.
