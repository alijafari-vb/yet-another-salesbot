<?php

declare(strict_types=1);

namespace Faoxima\Core\Release;

/** Adds operator guidance to the admitted hygiene report without rescanning the candidate. */
final class PackagingPreflight
{
    private const PLAT_FIXTURE = 'scripts/tests/fixtures/plat-027-bot-registry-schema.sql';
    private const SQL_FIXTURE_GROUP = 'scripts/tests/fixtures/[redacted].sql';

    public static function inspect(string $root): array
    {
        return self::report(ConfigurationHygiene::inspect($root));
    }

    public static function invalidArguments(): array
    {
        return self::report(ConfigurationHygiene::invalidArguments());
    }

    private static function report(array $hygiene): array
    {
        $guidance = [match ($hygiene['status']) {
            'passed' => [
                'code' => 'review_package_policy',
                'message' => 'Review the package against the owner-approved publication scope and record the separate release decision.',
            ],
            'violations_found' => [
                'code' => 'review_packaging_inputs',
                'message' => 'Review the reported findings against the package inputs and assemble a fresh candidate from approved inputs.',
            ],
            'input_error' => [
                'code' => 'select_candidate',
                'message' => 'Supply --root with a local, authorized, disposable staging directory.',
            ],
            'incomplete' => [
                'code' => 'retry_complete_check',
                'message' => 'Resolve the hygiene issues and rerun on a stable, readable staged candidate within the policy limits.',
            ],
        }];

        $rules = [];
        $fixtureGroup = $usersFile = false;
        foreach ($hygiene['findings'] as $finding) {
            $rules[$finding['rule']] = true;
            if ($finding['rule'] !== 'data_artifact') {
                continue;
            }
            $path = $finding['path'];
            $fixtureGroup = $fixtureGroup || $path === self::SQL_FIXTURE_GROUP;
            $usersFile = $usersFile || $path === 'users.json' || str_ends_with($path, '/users.json');
        }

        if ($fixtureGroup) {
            $guidance[] = [
                'code' => 'review_development_sql',
                'reference' => self::PLAT_FIXTURE,
                'message' => 'Check the package inputs for the referenced PLAT-027 development fixture. If present, its name triggers the current policy. The redacted group can include other SQL files.',
            ];
        }
        if ($usersFile) {
            $guidance[] = [
                'code' => 'review_users_file',
                'reference' => 'users.json',
                'message' => 'Review provenance and packaging for this data-artifact name. Use the approved handling process for deployment data.',
            ];
        }
        foreach ([
            'environment_file' => ['review_runtime_configuration', 'Keep deployment configuration in the approved configuration channel. Review the staged inputs for local environment and configuration files.'],
            'key_material' => ['review_key_custody', 'Check key material against the approved key distribution process and review its inclusion in the package inputs.'],
            'data_artifact' => ['review_data_artifacts', 'Confirm the origin and approved packaging scope of the reported data artifacts by name.'],
            'opaque_archive' => ['review_nested_archives', 'Review the inclusion of nested archives against the approved package scope.'],
            'repository_metadata' => ['review_source_export', 'Review the staged inputs against the approved source export.'],
            'public_template_mismatch' => ['review_public_files', 'Compare the package inputs with the pinned public-file versions and seek policy review for intentional changes.'],
        ] as $rule => [$code, $message]) {
            $applies = isset($rules[$rule])
                || ($rule === 'environment_file' && isset($rules['local_configuration']))
                || ($rule === 'public_template_mismatch' && isset($rules['public_schema_mismatch']));
            if ($applies) {
                $guidance[] = compact('code', 'message');
            }
        }
        if ($hygiene['counts']['violations_without_details'] > 0) {
            $guidance[] = [
                'code' => 'review_unlisted_violations',
                'message' => 'The hygiene summary counts additional violations. Review the approved package input manifest before retrying.',
            ];
        }

        return [
            'report_version' => 1,
            'status' => $hygiene['status'],
            'hygiene' => $hygiene,
            'guidance' => $guidance,
        ];
    }
}
