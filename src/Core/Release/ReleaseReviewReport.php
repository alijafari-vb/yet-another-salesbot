<?php

declare(strict_types=1);

namespace Faoxima\Core\Release;

final class ReleaseReviewReport
{
    private readonly array $result;

    /**
     * The backup result is supplied by the offline verifier orchestration, never by a saved assertion alone.
     * @param array{baseline: string, candidate: string} $expected
     */
    public function __construct(ReleaseComparison $comparison, array $expected, array $backup)
    {
        $diff = $comparison->toArray();
        $references = [];
        foreach (['baseline', 'candidate'] as $side) {
            $actual = $diff[$side]['inventory_sha256'];
            $references[$side] = [
                'release' => $diff[$side]['release'],
                'expected_sha256' => $expected[$side],
                'inventory_sha256' => $actual,
                'status' => hash_equals($expected[$side], $actual) ? 'matched' : 'mismatch',
            ];
        }
        $matched = $references['baseline']['status'] === 'matched' && $references['candidate']['status'] === 'matched';
        $integrity = $backup['integrity'] === 'verified';
        $authenticated = $backup['authenticity'] === 'verified_against_supplied_key';
        $backupNext = match ($backup['reason']) {
            'saved_evidence_mismatch', 'saved_evidence_unreadable' =>
                'Regenerate the REL-015 report for the exact ZIP, manifest and verification mode.',
            'verifier_dependency_missing', 'verifier_unavailable_or_incomplete' =>
                'Check the local verifier dependencies and rerun the offline checks.',
            default => 'Supply the matching stable local ZIP and manifest, then repeat verification.',
        };
        $this->result = [
            'report_version' => 1,
            'status' => $matched && $integrity && $authenticated ? 'manual_review_required' : 'needs_evidence',
            'source' => [
                'status' => $matched ? 'compared' : 'unverified',
                'references' => $references,
                'comparison' => $matched ? $diff : null,
            ],
            'backup' => $backup,
            'gates' => [
                self::gate('inventory_references', $matched ? 'matched' : 'unverified',
                    $matched ? 'Review the source delta and confirm release-bundle provenance independently.'
                        : 'Obtain the expected canonical inventories and recheck both reference digests.'),
                self::gate('backup_integrity', $backup['integrity'],
                    $integrity ? 'Record the verified ZIP digest with the backup inventory.' : $backupNext),
                self::gate('backup_authenticity', $backup['authenticity'],
                    $authenticated ? 'Confirm that the supplied public key is trusted for this backup.'
                        : 'Obtain the detached signature and a public key from an independent trusted source.'),
                self::gate('backup_release_linkage', 'manual_review_required',
                    'Confirm the archive belongs to the intended baseline and capture point.'),
                self::gate('runtime_and_schema', 'manual_review_required',
                    'Check runtime, dependencies, configuration and migration compatibility separately.'),
                self::gate('isolated_restore', 'manual_review_required',
                    'Rehearse restore on an isolated target and reconcile the restored data.'),
                self::gate('rollback_and_approval', 'manual_review_required',
                    'Record rollback prerequisites and stop conditions, and obtain explicit owner approval.'),
            ],
        ];
    }

    public function toArray(): array
    {
        return $this->result;
    }

    public function exitCode(): int
    {
        return $this->result['status'] === 'manual_review_required' ? 0 : 1;
    }

    private static function gate(string $id, string $status, string $next): array
    {
        return ['id' => $id, 'status' => $status, 'next' => $next];
    }
}
