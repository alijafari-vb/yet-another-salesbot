# CORE-051 installed payment fulfillment bootstrap

Admitted base `4d7448e93cab81dace1ba784e3a539db22adb29f`. SETUP-049 authorizes the five changed paths.

## Installed runtime and setup

`Claims::claim` and `Claims::begin` read the installed definition inside their existing transactions before locking or writing a payment. Both tables must be InnoDB. The journal must have its installed column types and nullability, primary key, full unique order index, and state and lease index. Payment reports must have their existing identity and status fields, a single-column primary key, and a usable order index covering at least 191 characters. Claiming also checks the report timestamp field it writes. Legacy compatible report types, nullable flags and existing collation matching are supported. An absent, partial, incompatible or inaccessible definition returns the existing schema-unavailable result.

An unexpired claim keeps its existing lease and replay behavior. Begin refuses a journal whose persisted payment report ID differs from the locked report, even when the token matches. Older journals with a null report ID still use the existing compatibility path.

Explicit setup still uses the existing journal DDL and adds the expected report index when absent. The compatibility bootstrap inspects table and index presence before issuing either statement, so an already installed caller avoids DDL on cold start. A fresh runtime claim never uses that bootstrap. The installer definitions in `table.php` remain the reference for provisioning.

## Evidence

The [CORE-051 native fixture](../../../scripts/tests/core-051-installed-payment-bootstrap.php) runs fresh PHP processes against disposable MariaDB and MySQL. A real DML-only account proves CREATE permission is denied. A separate account with an inaccessible journal verifies the fail-closed read path. Native assertions cover an active competing lease, replay, a different locked payment identity, missing and incomplete tables, wrong lease and index definitions, a nontransactional journal, and a missing claim timestamp. The metadata read holds the table definition through the claim transaction. An explicit setup call reinstalls the existing report index in a fixture with no effect on payment state.

The real paid dispatcher runs through the restricted worker on the [CORE-050 installed fixture](../../../scripts/tests/core-050-paid-credential-boundaries.php). Its fresh valid denial makes one authenticated by-ID GET and returns one typed 1,300-toman wallet credit. Replay issues no additional DML, credit or provider request. Earlier credential, typed renewal and legacy payment identity fixtures remain part of the regression checks.

### Cold-process measurement

PHP 8.4 with MariaDB 11.4.14. Each row represents 12 fresh worker processes. Medians cover the PHP claim or begin call and its SQL. Process creation and fixture setup are outside the timed interval. The admitted base on the DML-only principal returned schema unavailable, so its faster refusal does not measure a successful payment path.

| Entry and privileges | Admitted base | Candidate |
| --- | --- | --- |
| Claim, fixture setup account | 12 successful, 12 DDL attempts, 24 DML statements, 6.66 ms median | 12 successful, zero DDL attempts, 24 DML statements, 16.91 ms median |
| Begin, fixture setup account | 12 successful, 12 DDL attempts, 12 DML statements, 3.07 ms median | 12 successful, zero DDL attempts, 12 DML statements, 9.36 ms median |
| Claim, DML-only account | Zero successful, 12 denied DDL attempts, zero DML statements, 1.23 ms median | 12 successful, zero DDL attempts, 24 DML statements, 11.07 ms median |
| Begin, DML-only account | Zero successful, 12 denied DDL attempts, zero DML statements, 1.05 ms median | 12 successful, zero DDL attempts, 12 DML statements, 10.42 ms median |

## Remaining boundaries and rollback

- Checkout Settlement, payment Confirmation, fulfillment Recovery, CryptoCheck and CroncardJob still use the compatibility bootstrap. They avoid DDL when the existing table and index are present. On an incomplete install they can still enter the old bootstrap if they run before a guarded claim. Moving them to installed-only verification needs separate scope. [Request to A5](https://github.com/alijafari-vb/yet-another-salesbot/issues/50#issuecomment-7716325915)
- The patch adds no schema artifacts to remove. A rollback to prior code restores request-time bootstrap attempts. Before any authorized rollback, isolate payment writers and retain payment, wallet, checkout and fulfillment history and leases. Verify the installed definitions and original pending payment disposition before resuming. Keep DDL credentials in the explicit maintenance path.

| Fixed stage | Evidence |
| --- | --- |
| C02/C03 | Durable payment identity, typed claims and preserved single credit through the actual dispatcher under DML-only privileges. |
| F05/F08 | Read-only readiness and fail-closed drift checks, explicit existing bootstrap, known rollback behavior and scoped remaining writers. |
