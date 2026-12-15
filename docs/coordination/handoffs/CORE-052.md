# CORE-052 installed payment writers

Admitted base `a6fdd9be8dfb314105408a656e032057a4a40939` (SETUP-051). The task changes the 16 paths in the merged dispatch.

## Runtime contract

- `Store::installedTx` verifies the installed report and fulfillment journal before locking or writing rows. The metadata read pins both tables until the writer commits or rolls back. Claims, begin, completion, settlement, recovery, checkout and crypto effects apply the gate on their writer connection. Joined confirmation does so within its existing savepoint. Automatic crypto evidence and the paid claim share that transaction and commit together.
- Checkout verifies the installed definition before a service observation and again in the funding transaction after a staged observation. Checkout's existing schema helper runs inside the transaction, where its maintenance branches are disabled. The original report, operation, checkout owner and current lease control funding, legacy decisions and known refunds. Successful replay keeps the same original payment and financial history.
- The optional fifth `purchaseEligibility` argument to `Checkout\Settlement::gateFulfillment` accepts an internal callback with `(PDO $pdo, array $payment, array $checkout, array $record, string $phase)`. It receives the locked rows on the writer connection before any purchase funding effects. Phase is `fresh` for `claimed` and `reconcile` for active recovery. A result other than strict `true`, an exception or an expired lease rolls back and returns `review` with `checkout_purchase_eligibility_unverified`. An omitted callback preserves existing behavior. The caller can use the provided PDO to read and lock related eligibility rows. [Coordination contract](https://github.com/alijafari-vb/yet-another-salesbot/issues/50#issuecomment-7734215156)
- Journal transitions lock the report before the journal and check the recorded primary key and operation. An owned effect requires an unexpired lease. Recovery rotates expired leases and retains the original before/target state for reconciliation. Journals with legacy null report IDs retain their compatibility path when the report lookup is unique and the operation agrees. Confirmation leaves in-flight and review records out of terminal-expiry projection.
- Card cron checks readiness before configuring its sweep. Claim and recovery recheck readiness inside each effect transaction. Crypto expiry, recovery review, automated proof recording, known legacy refund and retry bookkeeping also use installed checks. Terminal outcomes and ledger credits remain separate from uncertain delivery. The explicit setup compatibility entry still uses the existing maintenance DDL when needed.

## Fixture evidence

- [CORE-052 native fixture](../../../scripts/tests/core-052-installed-payment-writers.php) exercises cold checkout, confirmation, recovery, completion, automated crypto verification and actual card cron under real SELECT/INSERT/UPDATE/DELETE grants. It tests SQL denial of CREATE, absent and partial journal, incomplete report index, joined savepoint rollback, expired and replaced lease, the legacy crypto expiry and refund sweep, verified crypto review, and replay with one card wallet credit and one verified crypto proof. The actual card job and sweep use a temporary runtime, fixture PDO and the existing Telegram test double.
- [CORE-051](../../../scripts/tests/core-051-installed-payment-bootstrap.php) adds recovery and confirmation to inaccessible, malformed and absent schema cases and retains a native metadata lock/DDL contention check. [CORE-050](../../../scripts/tests/core-050-paid-credential-boundaries.php) checks a drifted report index before any observation and preserves the exact claim, zero writes to the ledger and zero panel calls. The restored definition allows the existing one-refund and one-shortfall-credit cases. Provider observations in these fixtures use authenticated loopback endpoints.
- The focused matrix covers PHP 8.2 and 8.4 with MariaDB 11.4.14 and MySQL 8.0.46. It includes CORE-050/051/052, CORE-046 upstream recovery and the existing crypto hash regression. The original CORE-004/007 SQL identity assertions were checked separately with their default-port DSNs.
- The CORE-052 fixture supplies synthetic eligibility refusal, uncertainty and exception outcomes before the debit, shortfall and refund paths. It checks zero writer DDL and DML, unchanged report, checkout, journal and ledger, and the locked callback arguments and phase. A positive control debits 300 toman once and resumes with the existing call signature. CORE-044 and PLAT-038 now seed the original report, operation and a live lease using the installed definition. CORE-049 installs the existing report index in setup. All three retain their original assertions.

### Cold installed baseline and candidate before the SETUP-051 amendment

PHP 8.4 and MariaDB 11.4.14. Each row represents 12 fresh workers per revision with a DML-only principal. Durations are observed fixture medians inside the PHP entry. Process startup and seeding are outside that interval. SQL counts include direct statements and prepared statements charged when prepared. Both revisions completed all 72 installed samples per revision with zero DDL attempts and the same DML counts. Missing-schema refusals in the candidate attempted zero DDL and zero DML.

| Entry | Statements, base → candidate | DML per 12 | Median ms, base → candidate |
| --- | ---: | ---: | ---: |
| Checkout | 288 → 168 | 12 | 39.81 → 12.31 |
| Confirmation | 72 → 120 | 24 | 3.42 → 8.30 |
| Recovery | 108 → 156 | 24 | 4.96 → 14.50 |
| Completion | 72 → 144 | 24 | 5.06 → 7.07 |
| Automated crypto verification | 156 → 168 | 48 | 9.64 → 8.43 |
| Card cron | 828 → 948 | 96 | 33.45 → 43.61 |

Checkout uses one installed effect transaction for the ordinary path. Crypto confirmation reuses the already pinned writer transaction for proof insertion and the paid claim. The other added reads validate the installed definition and original lease and identity before writes. Timing includes shared fixture-runner variability.

## Rollback and remaining evidence

The patch adds no schema artifacts. The joined confirmation fixture preserves caller-owned writes through a failed readiness check and proves the caller can roll them back. The crypto fixture injects a ledger failure and verifies preserved proof and no second credit. A code rollback restores the old compatibility bootstrap on the changed paths. For an authorized rollback, quiesce payment writers, retain the original journal and lease history, verify the installed definitions and reconcile pending effects before resuming.

| Fixed stage | Evidence and remaining gates |
| --- | --- |
| C02/C03 | Durable report and operation binding, expiry and recovery fencing, and single-credit parity in scoped native paths. The representative cross-channel payment and stock journey still depends on platform and receipt evidence. |
| F05/F08 | Installed-only scoped readiness, transactional pinning and savepoint evidence. Representative legacy reconciliation, external writers, adoption, target evidence and release admission remain separate. |

The existing staged service lease coordinates with the payment transaction across the provider observation. PLAT-039 owns the caller integration and the inventory eligibility assertion against the admitted callback. Manual receipts and user-facing recovery are assigned to EXP-049. This delivery records evidence for the scoped lifecycle and leaves the fixed roadmap stage assessment to A5.
