<?php

declare(strict_types=1);

namespace Faoxima\Core\Release;

use Faoxima\Cron\Backup\BackupRestoreReadiness;
use RuntimeException;

/** Combines offline evidence for manual review without accepting attestations for operational gates. */
final class ReleaseReadiness
{
    public const MAINTENANCE_PLAN_LIMIT = 8192;

    private function __construct(
        public readonly int $exitCode,
        private readonly array $report,
        private readonly ?array $maintenancePlan = null,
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
        ];
        if ($this->maintenancePlan !== null) {
            $checklist['supplied_maintenance_plan'] = $this->maintenancePlan;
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
        return new self($this->exitCode, $this->report, $observed);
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

    private static function isDigest(string $digest): bool
    {
        return preg_match('/\A[0-9a-f]{64}\z/', $digest) === 1;
    }

    private static function gate(string $status, string $next): array
    {
        return ['status' => $status, 'next' => $next];
    }
}
