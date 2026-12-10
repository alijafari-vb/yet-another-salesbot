<?php

declare(strict_types=1);

namespace Faoxima\Core\Database {
    final class Db
    {
        public static function runtimeReady(): bool
        {
            return true;
        }

        public static function select($table, $fields, $column = null, $key = null, $type = 'select'): mixed
        {
            if ($table === 'setting') {
                return [];
            }
            if ($table === 'admin' && $type === 'count') {
                return $key === '11' ? 1 : 0;
            }
            if ($table !== 'shopSetting' || $column !== 'Namevalue') {
                throw new \RuntimeException('Unexpected fixture query');
            }
            if ($key === ($GLOBALS['brandFixture']['fail'] ?? null)) {
                throw new \RuntimeException('Synthetic read failure');
            }
            return $GLOBALS['brandFixture']['rows'][$key] ?? null;
        }
    }
}

namespace {
    use Faoxima\Api\Handlers\BrandHandler;

    $source = getenv('PLAT014_SOURCE_ROOT') ?: dirname(__DIR__, 2);
    require_once $source . '/src/bootstrap.php';

    if (($argv[1] ?? '') === '--fixture') {
        [, , $entry, $sandbox, $configuration] = $argv;
        $GLOBALS['brandFixture'] = json_decode($configuration, true, 512, JSON_THROW_ON_ERROR);
        $GLOBALS['pdo'] = ($GLOBALS['brandFixture']['connected'] ?? true) ? new class extends PDO {
            public function __construct() {}
        } : null;
        $_SERVER['SCRIPT_NAME'] = '/fixture/app/index.php';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        if ($entry === 'shell') {
            require $sandbox . '/app/index.php';
            exit;
        }
        require $sandbox . '/src/Api/Handlers/BrandHandler.php';
        (new BrandHandler(['id' => $GLOBALS['brandFixture']['admin'] ?? '11'], []))->handle();
        throw new RuntimeException('Info handler returned without emitting a response.');
    }

    function outputFor(string $entry, string $sandbox, array $configuration): array
    {
        $configuration = array_intersect_key($configuration, array_flip(['rows', 'fail', 'connected', 'admin']));
        $process = proc_open([PHP_BINARY, __FILE__, '--fixture', $entry, $sandbox,
            json_encode($configuration, JSON_THROW_ON_ERROR)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not launch brand entry point');
        }
        $body = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0 || $error !== '' || str_contains($body, 'Warning:')) {
            throw new RuntimeException("$entry failed: $error");
        }
        if ($entry === 'api') {
            $response = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            if (($response['status'] ?? null) !== true) {
                throw new RuntimeException('Unexpected brand info response envelope');
            }
            return $response['obj'];
        }
        if (preg_match('/window\.__APP_CONFIG__ = (.*);\R/', $body, $matches) !== 1) {
            throw new RuntimeException('Brand config not found in rendered shell');
        }
        $config = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
        return ['brand' => $config['brand'], 'forceDark' => $config['forceDark'], 'qrEnabled' => $config['qrEnabled']];
    }

    function dataUri(string $mime, string $bytes): string
    {
        return 'data:' . $mime . ';base64,' . base64_encode($bytes);
    }

    $sandbox = sys_get_temp_dir() . '/yasb-brand-' . bin2hex(random_bytes(6));
    $logos = $sandbox . '/app/assets/branding';
    mkdir($logos, 0700, true);
    mkdir($sandbox . '/src/Api/Handlers', 0700, true);
    try {
        foreach (['app/index.php', 'src/Api/Handlers/BrandHandler.php'] as $entry) {
            if (!copy($source . '/' . $entry, $sandbox . '/' . $entry)) {
                throw new RuntimeException('Could not stage brand entry point');
            }
        }
        // The shell checks both paths. These fixtures never load installation configuration.
        file_put_contents($sandbox . '/config.php', '<?php');
        file_put_contents($sandbox . '/function.php', '<?php');
        $jpg = file_get_contents($source . '/app/assets/branding/default_logo.jpg');
        $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', true);
        file_put_contents($logos . '/tiny.gif', $gif);
        file_put_contents($logos . '/broken.png', 'synthetic unreadable image format');
        $fallback = dataUri('image/jpeg', $jpg);
        $custom = dataUri('image/gif', $gif);
        $shellBase = [
            'name' => 'faoxima', 'mark' => 'M', 'title' => '', 'logo_url' => $fallback,
            'avatar_state' => 'default', 'is_default_logo' => true, 'accent' => '', 'mode' => 'dark',
        ];
        $apiBase = array_slice($shellBase, 0, 6, true) + [
            'has_custom_logo' => false, 'accent' => '#7c5cff', 'mode' => 'dark', 'is_admin' => true,
        ];
        $initials = ['avatar_state' => 'initials', 'is_default_logo' => false, 'logo_url' => ''];
        $customLogo = ['avatar_state' => 'custom', 'is_default_logo' => false, 'logo_url' => $custom];
        $cases = [
            'missing' => [],
            'configured' => [
                'values' => ['brand_name' => 'Amber', 'brand_mark' => 'A', 'brand_title' => 'Short',
                    'brand_accent' => '#ABCDEF', 'brand_logo' => 'nested/tiny.gif', 'brand_logo_state' => 'initials', 'qr_disabled' => '1'],
                'shell' => $customLogo + ['name' => 'Amber', 'mark' => 'A', 'title' => 'Short', 'accent' => '#abcdef'],
                'api' => $customLogo + ['name' => 'Amber', 'mark' => 'A', 'title' => 'Short', 'accent' => '#abcdef', 'has_custom_logo' => true],
                'qr' => false,
            ],
            'whitespace and light' => [
                'values' => ['brand_name' => ' Shop ', 'brand_mark' => ' ', 'brand_title' => ' Demo ', 'brand_accent' => ' #AABBCC ',
                    'brand_logo' => 'tiny.gif ', 'brand_logo_state' => 'custom', 'brand_mode' => ' LIGHT ', 'brand_force_dark' => ' OFF '],
                'shell' => $initials + ['name' => ' Shop ', 'mark' => ' ', 'title' => ' Demo '],
                'api' => $customLogo + ['name' => 'Shop', 'title' => 'Demo', 'accent' => '#aabbcc', 'mode' => 'light', 'has_custom_logo' => true],
            ],
            'force dark' => ['values' => ['brand_mode' => 'light', 'brand_force_dark' => '1']],
            'invalid mode and color' => ['values' => ['brand_mode' => 'system', 'brand_force_dark' => 'no',
                'brand_accent' => 'not-a-color', 'brand_logo_state' => ' CUSTOM ']],
            'scalar and malformed rows' => [
                'values' => ['brand_name' => 17, 'brand_mark' => false, 'brand_title' => null, 'brand_logo_state' => 4],
                'rows' => ['brand_accent' => 'not a row', 'brand_logo' => ['unrelated' => 'tiny.gif']],
                'shell' => ['name' => '17', 'mark' => ''],
            ],
            'missing custom never restores default' => [
                'values' => ['brand_logo' => 'missing.png', 'brand_logo_state' => 'custom'], 'shell' => $initials, 'api' => $initials,
            ],
            'deleted logo stays initials' => ['values' => ['brand_logo_state' => 'initials'], 'shell' => $initials, 'api' => $initials],
            'unsupported custom' => ['values' => ['brand_logo' => 'broken.png', 'brand_logo_state' => 'custom'],
                'shell' => $initials, 'api' => $initials],
            'absent packaged logo' => ['asset' => null, 'shell' => $initials, 'api' => $initials],
            'empty packaged logo' => ['asset' => '', 'shell' => $initials, 'api' => $initials],
            'alternate packaged MIME' => [
                'asset' => $gif, 'shell' => ['logo_url' => dataUri('image/jpeg', $gif)], 'api' => ['logo_url' => $custom],
            ],
            'malformed packaged bytes' => [
                'asset' => 'fixture', 'shell' => ['logo_url' => dataUri('image/jpeg', 'fixture')], 'api' => $initials,
            ],
            'shell read failure' => [
                'values' => ['brand_name' => 'Configured', 'brand_accent' => '#112233'],
                'fail' => 'qr_disabled', 'api' => ['name' => 'Configured', 'accent' => '#112233'],
            ],
            'shell without DB' => ['values' => ['brand_name' => 'Configured'], 'connected' => false, 'api' => ['name' => 'Configured']],
            'non-admin information' => ['admin' => '22', 'api' => ['is_admin' => false]],
        ];
        foreach ($cases as $label => $case) {
            $asset = array_key_exists('asset', $case) ? $case['asset'] : $jpg;
            $path = $logos . '/default_logo.jpg';
            if ($asset !== null) {
                file_put_contents($path, $asset);
            } elseif (is_file($path)) {
                unlink($path);
            }

            $case['rows'] = ($case['rows'] ?? []) + array_map(static fn ($value) => ['value' => $value], $case['values'] ?? []);
            $shell = outputFor('shell', $sandbox, $case);
            $api = outputFor('api', $sandbox, $case);
            if ($shell !== ['brand' => array_replace($shellBase, $case['shell'] ?? []), 'forceDark' => true, 'qrEnabled' => $case['qr'] ?? true]
                || $api !== array_replace($apiBase, $case['api'] ?? [])) {
                throw new RuntimeException("$label changed the legacy entry point output");
            }
        }
        echo count($cases) * 2 . " legacy branding entry-point comparisons passed.\n";
    } finally {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sandbox, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($sandbox);
    }
}
