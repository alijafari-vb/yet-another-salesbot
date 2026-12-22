<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

final class StorefrontAssets
{
    public const ICON = 'assets/branding/storefront-icon-192.png';
    public const LARGE_ICON = 'assets/branding/storefront-icon-512.png';
    public const OFFLINE_PAGE = 'storefront-offline.html';
    public const WORKER = 'assets/v1.3.5/storefront-worker.js';
    public const THEME_ICONS = 'assets/v1.3.5/edit-theme-icons.js';

    private const PUBLIC_FILES = [
        'assets/v1.3.5/design.css' => true,
        'assets/v1.3.5/design-views.js' => true,
        'assets/v1.3.5/design-store.js' => true,
        'assets/v1.3.5/design-auth.js' => true,
        'assets/v1.3.5/design-workspace.js' => true,
        'assets/v1.3.5/design-screens.js' => true,
        'assets/v1.3.5/design-admin.json' => true,
        'assets/v1.3.5/design-dialogs.json' => true,
        'assets/v1.3.5/design-states.json' => true,
        'assets/v1.3.5/design-owner.json' => true,
        'assets/v1.3.5/design-web.json' => true,
        'assets/v1.3.5/design-dealer.json' => true,
        'assets/v1.3.5/design-workspace.css' => true,
        'assets/css/app.css' => true,
        'assets/css/seller-store.css' => true,
        'assets/v1.3.5/seller-store.js' => true,
        'assets/v1.3.5/seller-enrollment.js' => '13',
        'assets/v1.3.5/agent-services.js' => '3',
        'assets/v1.3.5/seller-setup.js' => '5',
        'assets/v1.3.5/storefront-support.js' => '1',
        'assets/v1.3.5/storefront-brand.js' => '1',
        'assets/v1.3.5/storefront-guide.js' => '1',
        'assets/v1.3.5/service-card.js' => '2',
        'assets/v1.3.5/home-shortcuts.js' => '1',
        'assets/v1.3.5/icons.js' => '0.0.52',
        'assets/v1.3.5/theme.js' => '0.0.52',
        'assets/v1.3.5/utils.js' => '0.0.52',
        self::THEME_ICONS => true,
        'fonts/Vazirmatn-Variable.woff2' => false,
        'fonts/Vazirmatn-Regular.woff2' => false,
        'fonts/Vazirmatn-Medium.woff2' => false,
        'fonts/Vazirmatn-Bold.woff2' => false,
        self::ICON => true,
        self::LARGE_ICON => true,
        self::OFFLINE_PAGE => true,
    ];

    public static function graph(): array
    {
        static $graph;
        if ($graph !== null) {
            return $graph;
        }
        $app = dirname(__DIR__, 3) . '/app/';
        $files = [];
        foreach (self::PUBLIC_FILES as $file => $version) {
            $digest = hash_file('sha256', $app . $file, true);
            $revision = $version === true ? substr(bin2hex($digest), 0, 16) : $version;
            $files[$file] = [
                'url' => $file . ($revision === false ? '' : '?v=' . $revision),
                'integrity' => 'sha256-' . base64_encode($digest),
            ];
        }
        $revision = hash('sha256', serialize($files) . hash_file('sha256', $app . self::WORKER));
        return $graph = ['revision' => substr($revision, 0, 20), 'files' => $files];
    }

    public static function url(string $file): string
    {
        return self::graph()['files'][$file]['url'];
    }
}
