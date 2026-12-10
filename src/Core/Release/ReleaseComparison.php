<?php

declare(strict_types=1);

namespace Faoxima\Core\Release;

final class ReleaseComparison
{
    public readonly array $files;
    public readonly array $counts;
    public readonly bool $releaseLabelChanged;

    public function __construct(
        private readonly ReleaseInventory $baseline,
        private readonly ReleaseInventory $candidate,
    ) {
        $paths = array_keys($baseline->files + $candidate->files);
        sort($paths, SORT_STRING);
        $files = ['added' => [], 'removed' => [], 'changed' => [], 'unchanged' => []];
        foreach ($paths as $path) {
            $before = $baseline->files[$path] ?? null;
            $after = $candidate->files[$path] ?? null;
            if ($before === null) {
                $files['added'][] = ['path' => $path, 'after' => $after];
            } elseif ($after === null) {
                $files['removed'][] = ['path' => $path, 'before' => $before];
            } elseif ($before !== $after) {
                $files['changed'][] = ['path' => $path, 'before' => $before, 'after' => $after];
            } else {
                $files['unchanged'][] = ['path' => $path, 'file' => $before];
            }
        }
        $this->files = $files;
        $this->counts = array_map('count', $files);
        $this->releaseLabelChanged = $baseline->release !== $candidate->release;
    }

    public function differs(): bool
    {
        return $this->releaseLabelChanged || $this->sourceDiffers();
    }

    private function sourceDiffers(): bool
    {
        return $this->counts['added'] + $this->counts['removed'] + $this->counts['changed'] > 0;
    }

    public function toArray(): array
    {
        $checklist = [
            'Confirm artifact provenance and retain the baseline inventory and its matching release bundle.',
            'Review changed, added and removed paths with their owners before selecting a candidate.',
            'Verify current and candidate runtime, dependency, configuration and database compatibility separately.',
            'Verify a matching backup and complete an isolated restore rehearsal with reconciled data.',
            'Record rollback prerequisites, irreversible migrations, stop conditions and the responsible approver before any rollout decision.',
        ];
        return [
            'report_version' => 1,
            'status' => $this->differs() ? 'differences' : 'identical',
            'baseline' => self::identity($this->baseline),
            'candidate' => self::identity($this->candidate),
            'release_label_changed' => $this->releaseLabelChanged,
            'same_label_different_sources' => !$this->releaseLabelChanged && $this->sourceDiffers(),
            'counts' => $this->counts,
            'files' => $this->files,
            'review_checklist' => $checklist,
            'scope' => 'Allowlisted source inventory only. Restore and rollback remain separate verification gates.',
        ];
    }

    private static function identity(ReleaseInventory $inventory): array
    {
        return [
            'release' => $inventory->release,
            'files' => count($inventory->files),
            'bytes' => $inventory->totalBytes,
            'inventory_sha256' => hash('sha256', $inventory->toJson()),
        ];
    }
}
