<?php

declare(strict_types=1);

namespace Faoxima\Core\Release;

use Faoxima\Cron\Backup\BackupRestoreReadiness;
use RuntimeException;

/** Combines offline evidence for manual review without accepting attestations for operational gates. */
final class ReleaseReadiness
{
    public const MAINTENANCE_PLAN_LIMIT = 8192;
    public const STAGING_REHEARSAL_LIMIT = 8192;
    public const OPERATIONAL_EVIDENCE_LIMIT = 18432;
    public const CANDIDATE_ACCEPTANCE_LIMIT = 12288;
    public const CANDIDATE_ACCEPTANCE_FORMAT = 'yasb-v1-candidate-acceptance-v1';

    private function __construct(
        public readonly int $exitCode,
        private readonly array $report,
        private readonly ?array $maintenancePlan = null,
        private readonly ?array $stagingRehearsal = null,
        private readonly ?array $operationalEvidence = null,
        private readonly ?array $candidateAcceptance = null,
    )
    {
    }

    public function toArray(bool $includeOperatorChecklist = false): array
    {
        if (!$includeOperatorChecklist) {
            return $this->report;
        }
        $checklist = [
            'scope' => 'offline_manual_review',
            'observed_offline' => [
                'candidate_inventory' => $this->report['source']['candidate'],
                'backup_integrity' => $this->report['gates']['backup_integrity']['status'],
                'signature' => $this->report['gates']['signature']['status'],
            ],
            'target' => [
                'inspection' => 'not_attempted',
                'person_schema' => self::gate('unknown', 'Record absent, ready, partial or incompatible from the person ledger plan.'),
                'rename_schema' => self::gate('unknown', 'Record absent, ready or incompatible from the rename maintenance plan.'),
                'claim_schema' => self::gate('unknown', 'Inspect the optional Rebecca claim table and the installed renewal lease with a fresh read-only plan.'),
                'pending_operations' => self::gate('unknown', 'Independently review unresolved claim and rename journal entries before update or rollback. Preserve the guards and reservations until operations are reconciled.'),
                'runtime_and_schema' => self::gate('unknown', 'Rehearse the update with the exact candidate and representative isolated stack. Confirm CLI output, binary identities and financial parity.'),
                'restore_execution' => $this->report['gates']['restore_execution'],
                'blocker_disposition' => self::gate('unknown', 'Record reviewed disposition of named V1 blockers, including CORE-008 and REL-008, outside this offline report.'),
                'rollback_decision' => self::gate('not_recorded', 'Record the decision for the exact release, preserve journals and take a verified backup. Stop on schema drift, unresolved attempts or failed reconciliation. Additive DDL may commit independently. Rehearse baseline and data recovery separately.'),
                'owner_approval' => $this->report['gates']['owner_approval'],
            ],
            'maintenance' => [
                'preconditions' => 'Use the independently verified schema name. Take a verified backup, pause writers and schema changes, and use the read-only plans before deciding on apply.',
                'person_plan' => 'php scripts/manual-sales-people-migrate.php --expected-schema=SCHEMA',
                'person_apply' => 'php scripts/manual-sales-people-migrate.php --expected-schema=SCHEMA --apply',
                'rename_plan' => 'php scripts/manual-sales-rename-maintenance.php --expected-schema=SCHEMA',
                'rename_apply' => 'php scripts/manual-sales-rename-maintenance.php --expected-schema=SCHEMA --apply',
                'claims_plan' => 'php scripts/rebecca-claims-maintenance.php --expected-schema=SCHEMA',
                'claims_apply' => 'php scripts/rebecca-claims-maintenance.php --expected-schema=SCHEMA --apply',
            ],
            'staging' => self::gate('operator_rehearsal_required',
                'Run php scripts/v1-staging-rehearsal.php --help for the disposable rehearsal. Review the exact commit, each check and cleanup before requesting a separate target decision.'),
        ];
        if ($this->maintenancePlan !== null) {
            $checklist['supplied_maintenance_plan'] = $this->maintenancePlan;
        }
        if ($this->stagingRehearsal !== null) {
            $checklist['supplied_staging_rehearsal'] = $this->stagingRehearsal;
        }
        if ($this->operationalEvidence !== null) {
            $checklist['operational_evidence'] = $this->operationalEvidence;
        }
        if ($this->candidateAcceptance !== null) {
            $checklist['candidate_acceptance'] = $this->candidateAcceptance;
            $checklist['candidate_owner_decisions'] = [
                'release_decision' => self::gate('not_recorded', 'After independent current-head CI and target review, record a separate stop or go for the exact artifacts.'),
                'durable_receipt_delivery' => self::gate('unresolved', 'Decide durable receipt delivery, retention and access separately.'),
                'external_adoption' => self::gate('unresolved', 'Decide external adoption and ownership separately.'),
                'known_blockers' => self::gate('unresolved', 'Record the authorized disposition of CORE-008 and REL-008.'),
            ];
        }
        if ($this->operationalEvidence !== null || $this->candidateAcceptance !== null) {
            $checklist['operational_target'] = [
                'artifact_and_revision_linkage' => self::gate('unknown', 'Match the release commit, retained prior bundle and signed backup to the exact target and capture point.'),
                'representative_data' => self::gate('unknown', 'Verify isolated coverage of the target schema, workload and representative sanitized data.'),
                'recovery_objectives' => self::gate('unknown', 'Obtain owner-approved RPO and RTO and measure recoverable data age and end-to-end recovery against them in a representative rehearsal.'),
                'pending_journals' => self::gate('unknown', 'Reconcile finance, provider, claim, renewal and rename journals on their original identities. Preserve reservations and unknown effects.'),
                'schema_and_trigger_parity' => self::gate('unknown', 'Compare restored rows, schema, trigger definitions, definer, activity and application parity before reopening writers.'),
                'data_restore' => self::gate('not_attempted', 'Verify and restore the target artifact to a separate destination.'),
                'prior_code_recovery' => self::gate('not_attempted', 'Match and rehearse the retained prior bundle against the restored data.'),
                'writer_quiescence' => self::gate('unknown', 'Confirm app, bot, cron, queues, callbacks and administrative writers are paused and in-flight work is accounted for.'),
                'external_identity' => self::gate('unknown', 'Independently verify Telegram and Rebecca identity/configuration for the approved target.'),
                'tls_and_webview' => self::gate('unknown', 'Verify target TLS, session and real Telegram WebView behavior.'),
                'target_authorization' => self::gate('not_recorded', 'Require the independent owner decision for the exact target and artifacts.'),
            ];
        }
        return $this->report + ['operator_checklist' => $checklist];
    }

    /** A supplied plan has no provenance or target authority. Preserve only bounded, typed observations. */
    public function withMaintenancePlan(string $json): self
    {
        $plan = strlen($json) <= self::MAINTENANCE_PLAN_LIMIT ? json_decode($json, true, 8) : null;
        $observed = is_array($plan) ? self::maintenanceObservation($plan) : null;
        if ($observed === null) {
            return new self(2, array_replace($this->report, ['status' => 'input_error', 'code' => 'invalid_maintenance_plan']));
        }
        return new self($this->exitCode, $this->report, $observed, $this->stagingRehearsal, $this->operationalEvidence, $this->candidateAcceptance);
    }

    public function withStagingRehearsal(string $json, bool $requireSameDataset = false, array $expected = []): self
    {
        $input = strlen($json) <= self::STAGING_REHEARSAL_LIMIT ? json_decode($json, true, 10) : null;
        $observed = is_array($input) ? self::stagingObservation($input) : null;
        if ($observed === null) {
            return new self(2, array_replace($this->report, ['status' => 'input_error', 'code' => 'invalid_staging_rehearsal']));
        }
        if ($requireSameDataset && !isset($observed['journey_evidence'])) {
            return new self(2, array_replace($this->report, ['status' => 'input_error', 'code' => 'same_dataset_rehearsal_required']));
        }
        if ($expected !== []) {
            if (!$requireSameDataset || !self::validRehearsalSelection($expected)) {
                return self::invalidOptions();
            }
            if (!self::matchesRehearsalSelection($observed, $expected)) {
                return new self(max(1, $this->exitCode), array_replace($this->report,
                    ['status' => 'needs_evidence', 'code' => 'same_dataset_rehearsal_mismatch']),
                    $this->maintenancePlan, null, $this->operationalEvidence, $this->candidateAcceptance);
            }
        }
        if ($requireSameDataset && $this->exitCode === 0 && $observed['journey_evidence']['status'] !== 'fixture_observed') {
            return new self(1, array_replace($this->report, ['status' => 'needs_evidence', 'code' => 'same_dataset_rehearsal_incomplete']),
                $this->maintenancePlan, $observed, $this->operationalEvidence, $this->candidateAcceptance);
        }
        return new self($this->exitCode, $this->report, $this->maintenancePlan, $observed, $this->operationalEvidence, $this->candidateAcceptance);
    }

    private static function validRehearsalSelection(array $expected): bool
    {
        $since = self::utcSecond($expected['since'] ?? null);
        return self::isCommit($expected['candidate'] ?? null) && self::isCommit($expected['prior'] ?? null)
            && $expected['candidate'] !== $expected['prior'] && self::isObservationId($expected['id'] ?? null)
            && $since !== null && $since <= time();
    }

    private static function matchesRehearsalSelection(array $observed, array $expected): bool
    {
        $binding = $observed['rehearsal_observation'];
        $started = self::observationMicroseconds($binding['events']['started']['utc']);
        $finished = self::observationMicroseconds($binding['events']['finished']['utc']);
        return $observed['candidate'] === $expected['candidate'] && $observed['prior_revision_evidence']['requested'] === $expected['prior']
            && $binding['id'] === $expected['id'] && intdiv($started, 1_000_000) >= self::utcSecond($expected['since'])
            && intdiv($finished, 1_000_000) <= time();
    }

    public function withCandidateAcceptance(string $json, array $expected, ?string $fixtureArtifact = null): self
    {
        if (!self::validRehearsalSelection($expected) || ($fixtureArtifact !== null && !self::isDigest($fixtureArtifact))) {
            return self::invalidOptions();
        }
        $input = strlen($json) <= self::CANDIDATE_ACCEPTANCE_LIMIT ? json_decode($json, true, 12) : null;
        $manifest = $input['candidate_acceptance'] ?? null;
        $observed = is_array($manifest) && ($manifest['format'] ?? null) === self::CANDIDATE_ACCEPTANCE_FORMAT
            && ($input['format'] ?? null) === 'yasb-v1-staging-rehearsal-v6' && array_key_exists('legacy_upgrade', $input)
            ? self::stagingObservation($input) : null;
        $summary = $observed === null ? null : self::candidateAcceptanceSummary($input, $observed, $fixtureArtifact);
        if ($summary === null) {
            return new self(2, array_replace($this->report, ['status' => 'input_error', 'code' => 'invalid_candidate_acceptance']));
        }
        $rejection = match (true) {
            !self::matchesRehearsalSelection($observed, $expected) => 'candidate_acceptance_selection_mismatch',
            $summary['artifact']['pin'] === 'mismatch' => 'candidate_fixture_artifact_mismatch',
            default => null,
        };
        if ($rejection !== null) {
            return new self(max(1, $this->exitCode), array_replace($this->report, ['status' => 'needs_evidence', 'code' => $rejection]));
        }
        if ($this->exitCode === 0 && $summary['status'] !== 'fixture_observed') {
            return new self(1, array_replace($this->report, ['status' => 'needs_evidence', 'code' => 'candidate_fixture_evidence_incomplete']),
                $this->maintenancePlan, $this->stagingRehearsal, $this->operationalEvidence, $summary);
        }
        return new self($this->exitCode, $this->report, $this->maintenancePlan, $this->stagingRehearsal, $this->operationalEvidence, $summary);
    }

    public function withOperationalEvidence(string $json, string $candidate, string $prior, string $id, string $since,
        bool $requireBound = false): self
    {
        $now = time();
        $earliest = self::utcSecond($since);
        if (!self::isCommit($candidate) || !self::isCommit($prior) || $candidate === $prior
            || !self::isObservationId($id) || $earliest === null || $earliest > $now) {
            return self::invalidOptions();
        }
        $input = strlen($json) <= self::OPERATIONAL_EVIDENCE_LIMIT ? json_decode($json, true, 12) : null;
        if (!is_array($input) || ($input['format'] ?? null) !== 'yasb-v1-operational-evidence-v1'
            || ($input['scope'] ?? null) !== 'disposable_fixture'
            || !self::isCommit($input['candidate'] ?? null) || !self::isCommit($input['prior_revision'] ?? null)
            || !self::isObservationId($input['observation_id'] ?? null)) {
            return $this->invalidOperationalEvidence();
        }
        $times = self::operationalTimes($input);
        if ($times === null) {
            return $this->invalidOperationalEvidence();
        }
        $auth = self::operationalReceipt($input['authentication_report'] ?? null, 'yasb-v1-staging-rehearsal-v4');
        $rollback = self::operationalReceipt($input['rollback_report'] ?? null, 'yasb-v1-staging-rehearsal-v5');
        if ($auth === false || $rollback === false) {
            return $this->invalidOperationalEvidence();
        }
        $rollbackPrior = $rollback['prior_revision_evidence']['requested'] ?? null;
        $rejection = match (true) {
            $input['observation_id'] !== $id => 'observation_id_mismatch',
            $input['candidate'] !== $candidate, $input['prior_revision'] !== $prior,
                $auth !== null && $auth['candidate'] !== $candidate, $rollback !== null && $rollback['candidate'] !== $candidate,
                $rollbackPrior !== null && $rollbackPrior !== $prior => 'revision_mismatch',
            $times['started_at'] < $earliest => 'observation_outside_review_window',
            $times['finished_at'] > $now => 'observation_in_future',
            default => self::rehearsalBindingRejection($auth, $rollback, $times, $id, $requireBound),
        };
        $observed = ['scope' => 'disposable_fixture', 'provenance' => 'unverified_operator_input'];
        if ($rejection !== null) {
            return $this->withOperationalObservation($observed + ['status' => 'blocked', 'code' => $rejection]);
        }
        return $this->withOperationalObservation($observed + self::operationalSummary($candidate, $prior, $times, $auth, $rollback));
    }

    private function invalidOperationalEvidence(): self
    {
        return new self(2, array_replace($this->report, ['status' => 'input_error', 'code' => 'invalid_operational_evidence']),
            $this->maintenancePlan, $this->stagingRehearsal);
    }

    private function withOperationalObservation(array $observed): self
    {
        $exit = $this->exitCode;
        $report = $this->report;
        if ($exit === 0 && $observed['status'] !== 'fixture_observed') {
            $exit = 1;
            $report = array_replace($report, ['status' => 'needs_evidence', 'code' => 'operational_fixture_evidence_incomplete']);
        }
        return new self($exit, $report, $this->maintenancePlan, $this->stagingRehearsal, $observed, $this->candidateAcceptance);
    }

    private static function isCommit(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{40}\z/', $value) === 1;
    }

    private static function isObservationId(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{32}\z/', $value) === 1;
    }

    private static function utcSecond(mixed $value): ?int
    {
        if (!is_string($value) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/', $value) !== 1) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new \DateTimeZone('UTC'));
        return $date !== false && $date->format('Y-m-d\TH:i:s\Z') === $value && $date->getTimestamp() >= 0
            ? $date->getTimestamp() : null;
    }

    private static function operationalTimes(array $input): ?array
    {
        $times = [];
        $last = null;
        foreach (['started_at', 'backup_captured_at', 'interruption_at', 'recovery_started_at', 'reconciled_at', 'finished_at'] as $name) {
            $value = $input[$name] ?? null;
            if ($value === null && $name !== 'started_at' && $name !== 'finished_at') {
                continue;
            }
            $second = self::utcSecond($value);
            if ($second === null || ($last !== null && $second < $last)) {
                return null;
            }
            $times[$name] = $last = $second;
        }
        if ((isset($times['recovery_started_at']) && !isset($times['interruption_at']))
            || (isset($times['reconciled_at']) && !isset($times['recovery_started_at']))) {
            return null;
        }
        return $times;
    }

    private static function operationalReceipt(mixed $receipt, string $format): array|false|null
    {
        if ($receipt === null) {
            return null;
        }
        if (!is_array($receipt) || ($receipt['format'] ?? null) !== $format) {
            return false;
        }
        return self::stagingObservation($receipt) ?? false;
    }

    /** A format-stable integrity identifier, without signatures or target authority. */
    public static function rehearsalReceiptDigest(array $receipt): string
    {
        unset($receipt['rehearsal_observation']['receipt_sha256']);
        return hash('sha256', json_encode(self::orderedReceiptValue($receipt), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private static function orderedReceiptValue(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        return array_map(self::orderedReceiptValue(...), $value);
    }

    private static function observationMicroseconds(mixed $utc): ?int
    {
        if (!is_string($utc) || preg_match('/\A(.{19})\.([0-9]{6})Z\z/', $utc, $match) !== 1) {
            return null;
        }
        $seconds = self::utcSecond($match[1] . 'Z');
        return $seconds === null ? null : $seconds * 1_000_000 + (int) $match[2];
    }

    private static function rehearsalObservation(array $input, bool $isAuth, bool $phaseVerified, bool $journey): ?array
    {
        $observation = $input['rehearsal_observation'];
        if (!is_array($observation) || ($observation['format'] ?? null) !== 'yasb-v1-rehearsal-observation-v1'
            || !self::isObservationId($observation['id'] ?? null) || !is_array($observation['events'] ?? null)
            || !self::isDigest($observation['receipt_sha256'] ?? null)) {
            return null;
        }
        try {
            if (!hash_equals(self::rehearsalReceiptDigest($input), $observation['receipt_sha256'])) {
                return null;
            }
        } catch (\JsonException) {
            return null;
        }
        $authHash = $observation['auth_receipt_sha256'] ?? null;
        $artifact = $observation['artifact_sha256'] ?? null;
        $events = $observation['events'];
        $phases = $isAuth ? ['authenticated_verified'] : [
            ...($journey ? ['authenticated_verified'] : []), 'backup_started', 'backup_captured',
            'interruption_detected', 'recovery_started', 'restore_verified', ...($journey ? ['restored_auth_verified'] : []), 'reconciled',
        ];
        $phaseNames = array_values(array_filter($phases, static fn (string $name): bool => array_key_exists($name, $events)));
        $order = ['started', ...$phaseNames, 'cleanup_started', 'cleanup_finished', 'finished'];
        if ($phaseNames !== array_slice($phases, 0, count($phaseNames)) || count($events) !== count($order)
            || (($phaseNames === $phases) !== $phaseVerified)
            || (in_array('backup_captured', $phaseNames, true) ? !self::isDigest($artifact) : $artifact !== null)
            || ($authHash !== null && ($isAuth || $journey || !self::isDigest($authHash)))) {
            return null;
        }
        $lastUtc = $lastTick = null;
        $regressed = false;
        $safe = [];
        foreach ($order as $name) {
            $event = $events[$name] ?? null;
            $utc = self::observationMicroseconds($event['utc'] ?? null);
            $tick = $event['elapsed_us'] ?? null;
            if ($utc === null || !is_int($tick) || $tick < 0 || $tick > 900_000_000 || ($lastTick !== null && $tick < $lastTick)) {
                return null;
            }
            $regressed = $regressed || ($lastUtc !== null && $utc < $lastUtc);
            $safe[$name] = ['utc' => $event['utc'], 'elapsed_us' => $tick];
            $lastUtc = $utc;
            $lastTick = $tick;
        }
        $chronology = $regressed ? 'clock_regression' : 'ordered';
        if (($observation['chronology'] ?? null) !== $chronology) {
            return null;
        }
        return ['format' => $observation['format'], 'id' => $observation['id'], 'receipt_sha256' => $observation['receipt_sha256'],
            'auth_receipt_sha256' => $authHash, 'artifact_sha256' => $artifact, 'chronology' => $chronology, 'events' => $safe];
    }

    private static function rehearsalBindingRejection(?array $auth, ?array $rollback, array $times, string $id, bool $required): ?string
    {
        $authBinding = $auth['rehearsal_observation'] ?? null;
        $rollbackBinding = $rollback['rehearsal_observation'] ?? null;
        if ($authBinding === null && $rollbackBinding === null) {
            return $required ? 'rehearsal_binding_missing' : null;
        }
        if (($required || ($auth !== null && $rollback !== null)) && ($authBinding === null || $rollbackBinding === null)) {
            return 'rehearsal_binding_missing';
        }
        if (count($times) > 2) {
            return 'external_timings_with_bound_receipt';
        }
        foreach (array_filter([$authBinding, $rollbackBinding]) as $binding) {
            if ($binding['id'] !== $id) {
                return 'observation_id_mismatch';
            }
            if ($binding['chronology'] !== 'ordered') {
                return 'rehearsal_clock_regression';
            }
            $start = self::observationMicroseconds($binding['events']['started']['utc']);
            $finish = self::observationMicroseconds($binding['events']['finished']['utc']);
            if (intdiv($start, 1_000_000) < $times['started_at'] || intdiv($finish, 1_000_000) > $times['finished_at']) {
                return 'rehearsal_outside_observation_window';
            }
        }
        if ($authBinding !== null && $rollbackBinding !== null
            && ($rollbackBinding['auth_receipt_sha256'] !== $authBinding['receipt_sha256']
                || $rollbackBinding['events']['started']['utc'] < $authBinding['events']['finished']['utc'])) {
            return 'authentication_receipt_mismatch';
        }
        return null;
    }

    private static function operationalSummary(string $candidate, string $prior, array $times, ?array $auth, ?array $rollback): array
    {
        $authObservations = $auth !== null && $auth['status'] === 'incomplete' && $auth['cleanup'] === 'complete'
            ? $auth['authentication'] : null;
        $rollbackObservations = $rollback !== null && $rollback['status'] === 'incomplete' && $rollback['cleanup'] === 'complete'
            ? $rollback['installed_rollback'] : null;
        $check = $rollback['checks']['installed_rollback'] ?? null;
        $priorVerified = ($rollbackObservations['code_rollback'] ?? null) === 'verified';
        $failure = ($auth['status'] ?? null) === 'failed' || ($rollback['status'] ?? null) === 'failed';
        $code = $failure ? 'rehearsal_failed_or_cleanup_incomplete' : ($check['code'] ?? null);
        $status = match (true) {
            $failure || ($code === 'rollback_mysql_trigger_privilege_1419') => 'blocked',
            $authObservations !== null && $priorVerified => 'fixture_observed',
            default => 'partial',
        };
        $backupAge = $rollbackObservations !== null && isset($times['backup_captured_at'], $times['interruption_at'])
            ? $times['interruption_at'] - $times['backup_captured_at'] : null;
        $recoveryDuration = $rollbackObservations !== null && isset($times['reconciled_at'])
            ? $times['reconciled_at'] - $times['recovery_started_at'] : null;
        if ($rollbackObservations === null) {
            $times = array_intersect_key($times, array_flip(['started_at', 'finished_at']));
        }
        $summary = [
            'status' => $status, 'code' => $code ?? ($status === 'partial' ? 'missing_fixture_observations' : 'matched_fixture_observations'),
            'candidate' => $candidate, 'expected_prior_revision' => $prior,
            'timestamps_utc' => array_map(static fn (int $second): string => gmdate('Y-m-d\TH:i:s\Z', $second), $times),
            'representative_data' => 'target_representativeness_unknown',
            'installed_authentication' => $authObservations === null ? 'unknown' : 'fixture_verified',
            'data_restore' => $rollbackObservations !== null ? 'fixture_verified'
                : (($check['state'] ?? null) === 'unavailable' ? 'unavailable' : 'unknown'),
            'prior_code_restore' => $priorVerified ? 'fixture_verified'
                : ($rollbackObservations['code_rollback'] ?? (($code === 'rollback_mysql_trigger_privilege_1419') ? 'not_run' : 'unknown')),
            'observed_prior_revision' => $rollbackObservations['prior_revision'] ?? null,
            'pending_journal_recovery' => $rollbackObservations === null ? 'unknown' : 'fixture_same_id_recovered',
            'schema_and_trigger_parity' => $rollbackObservations === null ? 'unknown' : [
                'tables' => $rollbackObservations['tables'], 'triggers' => $rollbackObservations['triggers'],
                'rows_compared' => $rollbackObservations['rows_compared'], 'schema' => true, 'data' => true, 'triggers_equal' => true,
            ],
            'fixture_measurements' => [
                'backup_age_seconds' => $backupAge, 'observed_recovery_duration_seconds' => $recoveryDuration,
                'rollback_elapsed_ms' => $rollback['elapsed_ms'] ?? null,
                'backup_step_ms' => $rollbackObservations['backup_ms'] ?? null, 'restore_step_ms' => $rollbackObservations['restore_ms'] ?? null,
            ],
        ];
        $authBinding = $auth['rehearsal_observation'] ?? null;
        $rollbackBinding = $rollback['rehearsal_observation'] ?? null;
        if ($authBinding !== null || $rollbackBinding !== null) {
            $summary['rehearsal_observations'] = ['authentication' => $authBinding, 'rollback' => $rollbackBinding];
            $events = $rollbackBinding['events'] ?? [];
            $summary['fixture_measurements'] += [
                'backup_capture_start_to_interruption_seconds' => null, 'observed_recovery_duration_ms' => null,
                'cleanup_duration_ms' => isset($events['cleanup_finished'])
                    ? ($events['cleanup_finished']['elapsed_us'] - $events['cleanup_started']['elapsed_us']) / 1000 : null,
            ];
            if ($rollbackObservations !== null && isset($events['reconciled'])) {
                $interruption = self::observationMicroseconds($events['interruption_detected']['utc']);
                $summary['fixture_measurements']['backup_age_seconds'] =
                    ($interruption - self::observationMicroseconds($events['backup_captured']['utc'])) / 1_000_000;
                $summary['fixture_measurements']['backup_capture_start_to_interruption_seconds'] =
                    ($interruption - self::observationMicroseconds($events['backup_started']['utc'])) / 1_000_000;
                $summary['fixture_measurements']['observed_recovery_duration_seconds'] =
                    (self::observationMicroseconds($events['reconciled']['utc'])
                        - self::observationMicroseconds($events['recovery_started']['utc'])) / 1_000_000;
                $summary['fixture_measurements']['observed_recovery_duration_ms'] =
                    ($events['reconciled']['elapsed_us'] - $events['recovery_started']['elapsed_us']) / 1000;
            }
        }
        return $summary;
    }

    private static function candidateAcceptanceSummary(array $input, array $observed, ?string $fixtureArtifact): ?array
    {
        $manifest = $input['candidate_acceptance'];
        $restore = $manifest['restored'] ?? null;
        $rollback = $observed['installed_rollback'];
        $legacy = $input['legacy_upgrade'];
        $php = $input['php'] ?? null;
        $engine = $input['engine'] ?? null;
        if (!array_key_exists('restored', $manifest) || ($rollback !== null ? !is_array($restore) : $restore !== null)
            || ($observed['installation'] !== null ? !is_array($legacy) : $legacy !== null)
            || !is_string($php) || preg_match('/\A8\.[0-9]+\.[0-9]+[A-Za-z0-9.+-]{0,24}\z/', $php) !== 1
            || ($engine === null ? $observed['installation'] !== null : (
                !is_array($engine) || !in_array($engine['family'] ?? null, ['mysql', 'mariadb'], true)
                    || !is_string($engine['version'] ?? null) || preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $engine['version']) !== 1
            ))) {
            return null;
        }
        $captured = $observed['journey_evidence']['captured'] !== null;
        $opening = $capture = null;
        if ($legacy !== null) {
            $opening = self::candidateLedger($legacy['opening'] ?? null);
            $capture = self::candidateLedger($legacy['capture'] ?? null);
            if ($opening === null || ($captured ? $capture === null : isset($legacy['capture']))
                || ($legacy['schema_profiles'] ?? null) !== [89, 91, 92, 93, 94]
                || !self::isDigest($legacy['plan_sha256'] ?? null) || !self::isDigest($legacy['repeat_plan_sha256'] ?? null)
                || ($capture !== null && ($capture['legacy_sha256'] !== $opening['legacy_sha256']
                    || $capture['totals']['archived'] !== $opening['totals']['archived']
                    || $capture['totals']['ledger_unassigned'] !== $opening['totals']['ledger_unassigned']))) {
                return null;
            }
        }
        $definitions = $archiveRead = null;
        if ($restore !== null) {
            $definitions = $restore['source_definitions_sha256'] ?? null;
            $archiveRead = ['debtor_id' => 'a530000000000002', 'order_id' => 'cd00000000000010', 'outstanding' => '40'];
            $expectedRead = ['bearer' => 'same_owner_and_expiry', 'admin' => 'fresh_login_only',
                'role_boundary' => true, 'archived_order' => $archiveRead];
            $projection = $capture['projection_sha256'];
            if (!self::isDigest($definitions) || ($restore['restored_definitions_sha256'] ?? null) !== $definitions
                || ($restore['post_resume'] ?? null) !== $expectedRead
                || ($input['journey_restore']['legacy_projection'] ?? null) !== [
                    'source_sha256' => $projection, 'restored_sha256' => $projection, 'reconciled_sha256' => $projection,
                ]) {
                return null;
            }
        }
        $observation = $observed['rehearsal_observation'];
        $artifact = $observation['artifact_sha256'];
        $prior = $observed['prior_revision_evidence'];
        $blocked = $observed['journey_evidence']['status'] === 'blocked';
        $verifiedRestore = $observed['journey_evidence']['restored'];
        $priorAvailable = $verifiedRestore !== null && $prior['state'] === 'verified';
        $pin = match (true) {
            $artifact === null => 'unavailable',
            $fixtureArtifact === null => 'not_supplied',
            hash_equals($fixtureArtifact, $artifact) => 'matched',
            default => 'mismatch',
        };
        $events = $observation['events'];
        $elapsed = static fn (string $start, string $finish): float =>
            ($events[$finish]['elapsed_us'] - $events[$start]['elapsed_us']) / 1000;
        return [
            'format' => self::CANDIDATE_ACCEPTANCE_FORMAT, 'scope' => 'disposable_fixture',
            'provenance' => 'unverified_operator_input', 'status' => $blocked ? 'blocked' : (
                $priorAvailable && $pin === 'matched' ? 'fixture_observed' : 'partial'),
            'candidate' => $observed['candidate'], 'prior' => $prior,
            'observation_id' => $observation['id'], 'receipt_sha256' => $observation['receipt_sha256'],
            'artifact' => ['sha256' => $artifact, 'pin' => $pin,
                'fixture_signature' => $verifiedRestore === null ? 'unavailable' : 'verified_in_fixture'],
            'runtime' => ['php' => $php, 'database' => $engine === null ? null : [
                'family' => $engine['family'], 'version' => $engine['version'],
            ]],
            'gates' => [
                'installation' => $observed['checks']['installation']['state'],
                'ordinary_authenticated_workflow' => $observed['checks']['installed_workflow']['state'],
                'legacy_upgrade_reconciliation' => $opening === null ? 'unavailable' : 'fixture_verified',
                'signed_restore_and_continuation' => $verifiedRestore === null ? 'unavailable' : 'fixture_verified',
                'prior_code' => $priorAvailable ? 'fixture_verified' : 'unavailable',
                'cleanup' => $observed['cleanup'],
                'hosted_ci' => 'not_attested',
                'target' => 'not_attempted',
            ] + (isset($input['legacy_claims_fixture']) ? ['legacy_rebecca_claims' => 'fixture_verified'] : []),
            'rollback_check' => $observed['checks']['installed_rollback'],
            'ledger' => ['opening' => $opening, 'capture' => $capture],
            'restored' => $verifiedRestore === null ? null : [
                'definitions_sha256' => $definitions, 'snapshot_sha256' => $verifiedRestore['restored_snapshot_sha256'],
                'tables' => $rollback['tables'], 'triggers' => $rollback['triggers'], 'rows_compared' => $rollback['rows_compared'],
                'journal_sha256' => $verifiedRestore['journal_sha256'], 'recovery' => $rollback['recovery'],
                'post_resume_archive' => $archiveRead,
            ],
            'fixture_measurements' => [
                'elapsed_ms' => $observed['elapsed_ms'],
                'backup_step_ms' => $verifiedRestore === null ? null : $rollback['backup_ms'],
                'restore_step_ms' => $verifiedRestore === null ? null : $rollback['restore_ms'],
                'recovery_through_checks_ms' => $verifiedRestore === null ? null : $elapsed('recovery_started', 'reconciled'),
                'cleanup_ms' => $elapsed('cleanup_started', 'cleanup_finished'),
            ],
        ];
    }

    private static function candidateLedger(mixed $phase): ?array
    {
        if (!is_array($phase) || !self::isDigest($phase['legacy_sha256'] ?? null)
            || !self::isDigest($phase['projection_sha256'] ?? null)) {
            return null;
        }
        $totals = [];
        foreach (['active', 'assigned', 'unassigned', 'ledger', 'archived', 'ledger_assigned', 'ledger_unassigned'] as $name) {
            $tuple = $phase['retained'][$name] ?? null;
            if (in_array($name, ['active', 'assigned', 'unassigned'], true)) {
                $row = $phase['global'][$name] ?? null;
                $tuple = is_array($row) ? [$row['orders'] ?? null, $row['booked'] ?? null,
                    $row['paid'] ?? null, $row['outstanding'] ?? null] : null;
            }
            if (!is_array($tuple) || !array_is_list($tuple) || count($tuple) !== 4
                || !is_int($tuple[0]) || $tuple[0] < 0 || $tuple[0] > 100000) {
                return null;
            }
            foreach (array_slice($tuple, 1) as $amount) {
                if (!is_string($amount) || preg_match('/\A(?:0|[1-9][0-9]{0,25})\z/', $amount) !== 1) {
                    return null;
                }
            }
            if ($tuple[1] !== self::addFixtureDecimals($tuple[2], $tuple[3])) {
                return null;
            }
            $totals[$name] = $tuple;
        }
        foreach ([['active', 'assigned', 'unassigned'], ['ledger', 'active', 'archived'],
            ['ledger', 'ledger_assigned', 'ledger_unassigned']] as [$total, $left, $right]) {
            [$a, $b] = [$totals[$left], $totals[$right]];
            if ($totals[$total] !== [$a[0] + $b[0], self::addFixtureDecimals($a[1], $b[1]),
                self::addFixtureDecimals($a[2], $b[2]), self::addFixtureDecimals($a[3], $b[3])]) {
                return null;
            }
        }
        return ['totals' => $totals, 'legacy_sha256' => $phase['legacy_sha256'], 'projection_sha256' => $phase['projection_sha256']];
    }

    /** The fixture ledger includes unsigned sums larger than PHP_INT_MAX. */
    private static function addFixtureDecimals(string $left, string $right): string
    {
        $width = max(strlen($left), strlen($right));
        $left = str_pad($left, $width, '0', STR_PAD_LEFT);
        $right = str_pad($right, $width, '0', STR_PAD_LEFT);
        $sum = '';
        $carry = 0;
        for ($i = $width - 1; $i >= 0; --$i) {
            $digit = (int) $left[$i] + (int) $right[$i] + $carry;
            $sum = ($digit % 10) . $sum;
            $carry = intdiv($digit, 10);
        }
        return ($carry === 0 ? '' : '1') . $sum;
    }

    private static function stagingObservation(array $input): ?array
    {
        $format = $input['format'] ?? null;
        if (!in_array($format, ['yasb-v1-staging-rehearsal-v1', 'yasb-v1-staging-rehearsal-v2', 'yasb-v1-staging-rehearsal-v3',
            'yasb-v1-staging-rehearsal-v4', 'yasb-v1-staging-rehearsal-v5', 'yasb-v1-staging-rehearsal-v6'], true)
            || ($input['scope'] ?? null) !== 'disposable_fixture'
            || ($input['mode'] ?? null) !== 'execute' || ($input['identity'] ?? null) !== 'matched_commit'
            || !self::isCommit($input['candidate'] ?? null)) {
            return null;
        }
        $hasWorkflow = $format !== 'yasb-v1-staging-rehearsal-v1';
        $journey = $format === 'yasb-v1-staging-rehearsal-v6';
        if (array_key_exists('legacy_claims_fixture', $input)) {
            $claimFixture = $input['legacy_claims_fixture'];
            if (!$journey || !is_array($input['candidate_acceptance'] ?? null) || !is_array($claimFixture)
                || ($claimFixture['state'] ?? null) !== 'passed' || ($claimFixture['exit'] ?? null) !== 0
                || ($claimFixture['code'] ?? null) !== 'verified' || !self::rehearsalTime($claimFixture['ms'] ?? null)) {
                return null;
            }
        }
        $hasPriorEvidence = $format === 'yasb-v1-staging-rehearsal-v5' || $journey;
        $hasRollback = $format === 'yasb-v1-staging-rehearsal-v3' || $hasPriorEvidence;
        $hasAuthentication = $format === 'yasb-v1-staging-rehearsal-v4' || $journey;
        $profile = $input['profile'] ?? null;
        $expected = ['installation', 'purchase', 'renewal', 'manual_sales', 'historical_review', 'resumed_payment'];
        if ($hasWorkflow) {
            $profiles = match (true) {
                $hasRollback => [$journey ? 'journey_rollback' : 'rollback_only'],
                $hasAuthentication => ['authenticated_only'],
                default => ['full', 'installed_only', 'installation_only'],
            };
            if (!in_array($profile, $profiles, true)) {
                return null;
            }
            array_splice($expected, 1, 0, 'installed_workflow');
        }
        if ($hasRollback) {
            $expected[] = 'installed_rollback';
        }
        $checks = $input['checks'] ?? null;
        if (!is_array($checks) || count($checks) !== count($expected)) {
            return null;
        }
        $states = [];
        foreach ($expected as $name) {
            $check = $checks[$name] ?? null;
            if (!is_array($check) || !in_array($check['state'] ?? null, ['passed', 'failed', 'unavailable', 'not_run'], true)
                || !array_key_exists('exit', $check) || ($check['exit'] !== null && !is_int($check['exit']))) {
                return null;
            }
            if (($check['state'] === 'passed' && ($check['exit'] !== 0 || !self::rehearsalTime($check['ms'] ?? null)))
                || (in_array($check['state'], ['unavailable', 'not_run'], true) && $check['exit'] !== null)) {
                return null;
            }
            $states[$name] = ['state' => $check['state'], 'exit' => $check['exit'],
                'ms' => self::rehearsalTime($check['ms'] ?? null) ? $check['ms'] : null];
        }
        $install = $input['installation'] ?? null;
        if ($states['installation']['state'] === 'passed') {
            if (!is_array($install) || ($install['profiles'] ?? null) !== [89, 92, 93, 94]
                || ($install['financial_parity'] ?? null) !== true || ($install['pending_claims'] ?? null) !== 5
                || ($install['pending_renames'] ?? null) !== 2) {
                return null;
            }
            $install = array_intersect_key($install, array_flip(['profiles', 'financial_parity', 'pending_claims', 'pending_renames']));
        } elseif ($install !== null) {
            return null;
        }
        $workflow = $input['installed_workflow'] ?? null;
        if ($hasWorkflow) {
            if (($profile !== 'full' && array_column(array_slice($states, 2, 5), 'state') !== array_fill(0, 5, 'not_run'))
                || ($profile === 'installation_only' && $states['installed_workflow']['state'] !== 'not_run')) {
                return null;
            }
            if ($states['installed_workflow']['state'] === 'passed') {
                if ($install === null || !is_array($workflow) || ($workflow = self::installedWorkflowObservation($workflow)) === null) {
                    return null;
                }
            } elseif ($workflow !== null) {
                return null;
            }
        }
        $authentication = null;
        if ($hasAuthentication) {
            $authentication = $input['authentication'] ?? null;
            if ($workflow !== null) {
                if (!is_array($authentication) || ($authentication = self::installedAuthenticationObservation($authentication)) === null) {
                    return null;
                }
            } elseif ($authentication !== null) {
                return null;
            }
        }
        $rollback = null;
        if ($hasRollback) {
            $check = $states['installed_rollback']['state'];
            $rollback = $input['installed_rollback'] ?? null;
            if ($rollback !== null) {
                if ($workflow === null || !is_array($rollback)
                    || ($rollback = self::installedRollbackObservation($rollback, $check)) === null) {
                    return null;
                }
            } elseif ($check === 'passed') {
                return null;
            }
        }
        $cleanup = $input['cleanup']['status'] ?? null;
        $status = $input['status'] ?? null;
        $allPassed = array_column($states, 'state') === array_fill(0, count($expected), 'passed');
        if (!in_array($cleanup, ['complete', 'failed'], true) || !self::rehearsalTime($input['elapsed_ms'] ?? null)
            || !in_array($status, ['passed', 'incomplete', 'failed'], true)
            || ($status === 'passed' && (!$allPassed || $cleanup !== 'complete'))
            || ($status === 'incomplete' && ($allPassed || $cleanup !== 'complete' || in_array('failed', array_column($states, 'state'), true)))) {
            return null;
        }
        $observed = ['provenance' => 'unverified_operator_input', 'candidate' => $input['candidate'], 'status' => $status,
            'checks' => $states, 'installation' => $install, 'cleanup' => $cleanup, 'elapsed_ms' => $input['elapsed_ms']];
        if ($hasWorkflow) {
            $observed += ['profile' => $profile, 'installed_workflow' => $workflow];
        }
        if ($hasRollback) {
            $observed['installed_rollback'] = $rollback;
        }
        if ($hasPriorEvidence) {
            $prior = $input['prior_revision_evidence'] ?? null;
            if (!is_array($prior) || ($prior = self::priorRevisionObservation($prior, $checks['installed_rollback'], $rollback, $input)) === null) {
                return null;
            }
            $observed['prior_revision_evidence'] = $prior;
            if ($states['installed_rollback']['state'] === 'unavailable') {
                $observed['checks']['installed_rollback']['code'] = $checks['installed_rollback']['code'];
            }
        }
        if ($journey || array_key_exists('rehearsal_observation', $input)) {
            if ((!$hasAuthentication && !$hasPriorEvidence)
                || !array_key_exists('rehearsal_observation', $input)
                || ($binding = self::rehearsalObservation($input, $hasAuthentication && !$journey,
                    ($journey ? $rollback : ($authentication ?? $rollback)) !== null, $journey)) === null) {
                return null;
            }
            $observed['rehearsal_observation'] = $binding;
        }
        if ($journey) {
            $evidence = self::journeyObservation($input, $observed, $authentication !== null);
            if ($evidence === null) {
                return null;
            }
            $observed['journey_evidence'] = $evidence;
        }
        return $hasAuthentication ? $observed + ['authentication' => $authentication] : $observed;
    }

    private static function journeyObservation(array $input, array $observed, bool $authenticated): ?array
    {
        $capture = $input['installed_journey'] ?? null;
        $restore = $input['journey_restore'] ?? null;
        $binding = $observed['rehearsal_observation'];
        $rollback = $observed['installed_rollback'];
        if ($authenticated !== is_array($capture) || (!$authenticated && $capture !== null)
            || $authenticated !== isset($binding['events']['authenticated_verified'])
            || ($rollback !== null) !== is_array($restore) || ($rollback === null && $restore !== null)) {
            return null;
        }
        if ($capture !== null) {
            $expected = ['people' => 2, 'subscriptions' => 2, 'orders' => 3, 'receipt_amount' => '34000',
                'owner_outstanding' => '42725', 'historical_debtor_paid' => '34000', 'manual_submit_replay' => 'no_duplicate_effect'];
            foreach ($expected as $field => $value) {
                if (($capture[$field] ?? null) !== $value) {
                    return null;
                }
            }
            if (!self::isDigest($capture['projection_sha256'] ?? null)) {
                return null;
            }
            $capture = $expected + ['projection_sha256' => $capture['projection_sha256']];
        }
        if ($restore !== null) {
            $auth = ['bearer' => 'same_owner_and_expiry', 'admin' => 'fresh_login_only', 'role_boundary' => true];
            if (($restore['auth'] ?? null) !== $auth || ($restore['artifact_sha256'] ?? null) !== $binding['artifact_sha256']
                || ($restore['projection_sha256'] ?? null) !== $capture['projection_sha256']
                || !self::isDigest($restore['journal_sha256'] ?? null)
                || !self::isDigest($restore['source_snapshot_sha256'] ?? null)
                || ($restore['restored_snapshot_sha256'] ?? null) !== $restore['source_snapshot_sha256']
                || ($rollback['authenticated_entrypoint'] ?? null) !== '/api/miniapp.php') {
                return null;
            }
            $restore = array_intersect_key($restore, array_flip(['artifact_sha256', 'source_snapshot_sha256', 'restored_snapshot_sha256',
                'journal_sha256', 'projection_sha256', 'auth']));
        }
        $blocked = $binding['chronology'] !== 'ordered' || $observed['status'] === 'failed'
            || ($observed['checks']['installed_rollback']['code'] ?? null) === 'rollback_mysql_trigger_privilege_1419';
        $status = match (true) {
            $blocked => 'blocked',
            $restore !== null && $rollback['code_rollback'] === 'verified' => 'fixture_observed',
            default => 'partial',
        };
        return ['status' => $status, 'captured' => $capture, 'restored' => $blocked ? null : $restore];
    }

    private static function priorRevisionObservation(array $prior, array $check, ?array $rollback, array $input): ?array
    {
        $pin = '11f3399cb6561b5e3c7787a46c18169b579d884d';
        $requested = $prior['requested'] ?? null;
        $state = $prior['state'] ?? null;
        $code = $prior['code'] ?? null;
        if (!array_key_exists('requested', $prior) || !in_array($requested, [null, $pin], true)) {
            return null;
        }
        $observed = ['requested' => $requested, 'state' => $state, 'code' => $code];
        $extraFixture = isset($input['legacy_claims_fixture']) ? 1 : 0;
        if ($state === 'not_run') {
            $prerequisite = $check['code'] ?? null;
            if ($rollback !== null || $code !== 'not_run' || $check['state'] === 'passed'
                || ($check['state'] === 'unavailable' && ($input['checks']['installed_workflow']['state'] !== 'passed'
                    || !in_array($prerequisite, [
                    'rollback_requires_php_zip_and_sodium', 'rollback_mysql_trigger_privilege_1419',
                    'rollback_controller_trigger_grant_unavailable', 'rollback_destination_trigger_grant_unavailable',
                ], true)))) {
                return null;
            }
            if ($prerequisite === 'rollback_mysql_trigger_privilege_1419'
                && (($input['engine']['family'] ?? null) !== 'mysql'
                    || !self::rehearsalCleanupCounts($input['cleanup'], 1 + $extraFixture, 2 + $extraFixture))) {
                return null;
            }
            return $observed;
        }
        if (($rollback['authenticated_entrypoint'] ?? null) !== '/api/miniapp.php'
            || ($check['code'] ?? null) !== $code
            || !self::rehearsalCleanupCounts($input['cleanup'], 2 + $extraFixture, 3 + $extraFixture)) {
            return null;
        }
        if ($state === 'unavailable') {
            $isUnavailable = $requested === null
                ? $code === 'rollback_prior_revision_not_selected'
                : in_array($code, ['rollback_prior_checkout_shallow', 'rollback_prior_revision_missing'], true);
            return $check['state'] === 'unavailable' && $isUnavailable ? $observed : null;
        }
        $archiveHash = $prior['archive_sha256'] ?? null;
        $archiveBytes = $prior['archive_bytes'] ?? null;
        if ($state !== 'verified' || $code !== 'verified' || $requested !== $pin || $check['state'] !== 'passed'
            || ($prior['tree_sha'] ?? null) !== '3a2742841827e5000479d40f18598f3ed30bf02e'
            || ($prior['manifest_sha256'] ?? null) !== '852ba72f7e615ca73120c11304853dffb5d847ca082c9059a6bf8ea2cb0fc8c4'
            || ($prior['files_verified'] ?? null) !== 1967
            || !is_string($archiveHash) || preg_match('/\A[0-9a-f]{64}\z/', $archiveHash) !== 1
            || !is_int($archiveBytes) || $archiveBytes < 1 || $archiveBytes > 16777216
            || !self::rehearsalTime($prior['archive_ms'] ?? null) || !self::rehearsalTime($prior['compatibility_ms'] ?? null)) {
            return null;
        }
        return $observed + array_intersect_key($prior, array_flip(['tree_sha', 'manifest_sha256', 'files_verified',
            'archive_sha256', 'archive_bytes', 'archive_ms', 'compatibility_ms']));
    }

    private static function rehearsalCleanupCounts(array $cleanup, int $databases, int $accounts): bool
    {
        return $cleanup['status'] === 'failed'
            || (($cleanup['databases_removed'] ?? null) === $databases && ($cleanup['accounts_removed'] ?? null) === $accounts);
    }

    private static function installedAuthenticationObservation(array $authentication): ?array
    {
        $expected = [
            'entrypoints' => ['/api/verify.php', '/api/miniapp.php', '/panel/login.php', '/panel/logout.php'],
            'init_data' => 'verified', 'bearer' => 'hashed_session_lookup', 'admin_session' => 'rotated_and_revoked',
            'denials' => ['tampered_init_data', 'expired_init_data', 'foreign_bot', 'missing_bearer', 'tampered_bearer',
                'expired_bearer', 'foreign_owner', 'anonymous_admin', 'bad_password', 'login_csrf', 'old_session',
                'wrong_role', 'invalid_csrf', 'cross_session_csrf', 'foreign_origin', 'logged_out'],
            'replays' => ['purchase', 'renewal', 'manual_receipt'], 'no_denied_effects' => true,
        ];
        foreach ($expected as $field => $value) {
            if (($authentication[$field] ?? null) !== $value) {
                return null;
            }
        }
        return self::rehearsalTime($authentication['auth_ms'] ?? null)
            ? $expected + ['auth_ms' => $authentication['auth_ms']] : null;
    }

    private static function installedRollbackObservation(array $rollback, string $check): ?array
    {
        $prior = '11f3399cb6561b5e3c7787a46c18169b579d884d';
        if (!in_array($check, ['passed', 'unavailable'], true)) {
            return null;
        }
        $expected = [
            'data_restore' => 'verified', 'code_rollback' => $check === 'passed' ? 'verified' : 'unavailable',
            'prior_revision' => $check === 'passed' ? $prior : null, 'tables' => 94, 'triggers' => 41,
            'signature_verified' => true, 'update_failure_detected' => true, 'schema_parity' => true,
            'data_parity' => true, 'trigger_parity' => true, 'trigger_events' => 1, 'wallet_balance' => '17200',
            'recovery' => ['provider_id' => '9007199254740993', 'new_debits' => 0, 'new_provider_writes' => 0],
            'negative_controls' => ['signature', 'definer', 'collation', 'trigger_visibility', 'partial_update'],
        ];
        foreach ($expected as $field => $value) {
            if (!array_key_exists($field, $rollback) || $rollback[$field] !== $value) {
                return null;
            }
        }
        foreach (['rows_compared' => 100000, 'artifact_bytes' => 8388608] as $field => $limit) {
            $value = $rollback[$field] ?? null;
            if (!is_int($value) || $value < 1 || $value > $limit) {
                return null;
            }
            $expected[$field] = $value;
        }
        foreach (['backup_ms', 'update_ms', 'restore_ms'] as $field) {
            if (!self::rehearsalTime($rollback[$field] ?? null)) {
                return null;
            }
            $expected[$field] = $rollback[$field];
        }
        if (array_key_exists('authenticated_entrypoint', $rollback)) {
            if ($rollback['authenticated_entrypoint'] !== '/api/miniapp.php') {
                return null;
            }
            $expected['authenticated_entrypoint'] = '/api/miniapp.php';
        }
        return $expected;
    }

    private static function installedWorkflowObservation(array $workflow): ?array
    {
        $expected = [
            'paths' => ['wallet_purchase', 'wallet_renewal', 'manual_sale', 'person_assignment', 'manual_settlement'],
            'table_count' => 94, 'wallet_balances' => ['20000', '18800', '17900'], 'wallet_debits' => ['1200', '900'],
            'purchase_settlement' => '1200', 'manual_receipt' => '34000', 'manual_outstanding' => ['34000', '0'],
            'owner_debtor_distinct' => true,
            'provider_ids' => ['9007199254740993', '9007199254740994'],
            'provider_writes' => ['create' => 2, 'reset' => 1, 'update' => 1], 'upgrade_parity' => true,
        ];
        foreach ($expected as $field => $value) {
            if (($workflow[$field] ?? null) !== $value) {
                return null;
            }
        }
        return self::rehearsalTime($workflow['repeat_upgrade_ms'] ?? null)
            ? $expected + ['repeat_upgrade_ms' => $workflow['repeat_upgrade_ms']] : null;
    }

    private static function rehearsalTime(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && $value >= 0 && $value <= 900000;
    }

    private static function maintenanceObservation(array $plan): ?array
    {
        if (($plan['format'] ?? null) !== 'yasb-rebecca-claim-maintenance-v1' || ($plan['mode'] ?? null) !== 'plan'
            || ($plan['observation'] ?? null) !== 'selected_installation_only') {
            return null;
        }
        $schemas = [];
        foreach (['claim_schema', 'lease_schema', 'rename_schema'] as $name) {
            $schema = $plan[$name] ?? null;
            if (!is_array($schema) || !in_array($schema['state'] ?? null, ['absent', 'ready', 'incompatible'], true)) {
                return null;
            }
            $schemas[$name] = $schema['state'];
        }
        $ok = $schemas['lease_schema'] === 'ready' && !in_array('incompatible', $schemas, true);
        $status = $ok ? 'plan' : 'incompatible';
        if (($plan['status'] ?? null) !== $status || !is_array($plan['pending'] ?? null)) {
            return null;
        }
        $pending = [];
        foreach (['claims' => ['claim_schema', ['reserved', 'attempted', 'observed', 'review', 'retiring']],
            'renames' => ['rename_schema', ['attempted', 'review']]] as $group => [$schema, $states]) {
            if (!array_key_exists($group, $plan['pending'])) {
                return null;
            }
            $counts = $plan['pending'][$group];
            if ($schemas[$schema] !== 'ready') {
                if ($counts !== null) {
                    return null;
                }
                $pending[$group] = null;
                continue;
            }
            if (!is_array($counts) || count($counts) !== count($states)) {
                return null;
            }
            foreach ($states as $state) {
                if (!is_int($counts[$state] ?? null) || $counts[$state] < 0) {
                    return null;
                }
                $pending[$group][$state] = $counts[$state];
            }
        }
        return ['provenance' => 'unverified_operator_input', 'plan_result' => $status, 'schemas' => $schemas, 'pending' => $pending];
    }

    public static function invalidOptions(): self
    {
        $report = self::inspect([], [], [])->toArray();
        $report['status'] = 'input_error';
        $report['code'] = 'invalid_options';
        return new self(2, $report);
    }

    /**
     * @param array{baseline?: string, candidate?: string} $inventories
     * @param array{archive?: string, manifest?: string, signature?: string, public_key?: string} $backupPaths
     * @param array{baseline?: string, candidate?: string, archive?: string} $expected
     */
    public static function inspect(array $inventories, array $backupPaths, array $expected): self
    {
        $invalidDigest = false;
        foreach (['baseline', 'candidate', 'archive'] as $name) {
            if (isset($expected[$name]) && !self::isDigest($expected[$name])) {
                $invalidDigest = true;
            }
        }
        [$baseline, $baselineRef] = self::readReference($inventories['baseline'] ?? null, $expected['baseline'] ?? null, !$invalidDigest);
        [$candidate, $candidateRef] = self::readReference($inventories['candidate'] ?? null, $expected['candidate'] ?? null, !$invalidDigest);
        $comparison = null;
        if ($baselineRef['identity'] === 'matched' && $candidateRef['identity'] === 'matched') {
            $delta = new ReleaseComparison($baseline, $candidate);
            $comparison = [
                'status' => $delta->differs() ? 'differences' : 'identical',
                'release_label_changed' => $delta->releaseLabelChanged,
                'same_label_different_sources' => !$delta->releaseLabelChanged && $delta->differs(),
                'counts' => $delta->counts,
            ];
        }

        $readiness = BackupRestoreReadiness::inspect($invalidDigest ? [] : $backupPaths, $expected['archive'] ?? null);
        $backup = $readiness->toArray();
        // REL-027 owns the fresh verification. Carry forward only the report's bounded evidence fields.
        $backup = array_intersect_key($backup, array_flip([
            'code', 'integrity', 'authenticity', 'artifacts', 'archive_identity', 'archive', 'sql_entry', 'restore',
        ]));
        $code = match (true) {
            $invalidDigest => 'invalid_expected_sha256',
            in_array('rejected', [$baselineRef['inventory'], $candidateRef['inventory']], true) => 'source_input_rejected',
            $comparison === null => 'source_evidence_incomplete',
            $readiness->exitCode !== 0 => 'backup_evidence_incomplete',
            default => 'offline_evidence_verified',
        };
        $exit = match ($code) {
            'invalid_expected_sha256', 'source_input_rejected' => 2,
            'offline_evidence_verified' => 0,
            default => 1,
        };
        return new self($exit, [
            'report_version' => 1,
            'status' => match ($exit) {
                0 => 'manual_review_required',
                1 => 'needs_evidence',
                2 => 'input_error',
            },
            'code' => $code,
            'source' => [
                'status' => $comparison === null ? 'unverified' : 'compared',
                'baseline' => $baselineRef,
                'candidate' => $candidateRef,
                'comparison' => $comparison,
            ],
            'backup' => $backup,
            'gates' => [
                'source' => self::gate($comparison === null ? 'unverified' : 'matched',
                    $comparison === null
                        ? 'Obtain the two canonical inventories and their trusted digests.'
                        : 'Review the detailed delta and confirm baseline and candidate bundle provenance.'),
                'backup_integrity' => self::gate($backup['integrity'],
                    'Verify the exact ZIP and canonical manifest again after transfer.'),
                'archive_identity' => self::gate($backup['archive_identity']['status'],
                    'Compare the observed archive digest with the independently selected backup.'),
                'signature' => self::gate($backup['authenticity'],
                    'Confirm the detached signature and the public key from a trusted source independent of the archive.'),
                'backup_release_linkage' => self::gate('unknown',
                    'Confirm that the backup belongs to the intended baseline and capture point.'),
                'restore_execution' => self::gate($backup['restore']['status'],
                    'Rehearse restore on an approved isolated target and reconcile the restored data and application invariants.'),
                'schema_runtime' => self::gate('unknown',
                    'Verify runtime, dependencies, configuration, schema and migration compatibility on the intended stack.'),
                'rollback' => self::gate('unknown',
                    'Retain the baseline bundle and document and rehearse rollback, including irreversible changes and stop conditions.'),
                'owner_approval' => self::gate('not_recorded',
                    'Record an explicit owner decision for the exact artifacts and operational evidence before rollout.'),
            ],
        ]);
    }

    private static function readReference(?string $path, ?string $expected, bool $read): array
    {
        $valid = $expected === null || self::isDigest($expected);
        $reference = [
            'inventory' => $path === null ? 'missing' : 'unexamined',
            'identity' => !$valid ? 'invalid' : ($expected === null ? 'missing' : 'unknown'),
            'expected_sha256' => $valid ? $expected : null,
            'observed_sha256' => null,
        ];
        if ($path === null || !$read) {
            return [null, $reference];
        }
        try {
            $inventory = ReleaseInventory::fromFile($path);
        } catch (RuntimeException) {
            $reference['inventory'] = 'rejected';
            return [null, $reference];
        }
        $reference['inventory'] = 'canonical';
        $reference['observed_sha256'] = hash('sha256', $inventory->toJson());
        if ($expected !== null) {
            $reference['identity'] = hash_equals($expected, $reference['observed_sha256']) ? 'matched' : 'mismatch';
        }
        return [$inventory, $reference];
    }

    private static function isDigest(mixed $digest): bool
    {
        return is_string($digest) && preg_match('/\A[0-9a-f]{64}\z/', $digest) === 1;
    }

    private static function gate(string $status, string $next): array
    {
        return ['status' => $status, 'next' => $next];
    }
}
