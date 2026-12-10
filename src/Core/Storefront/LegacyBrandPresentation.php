<?php

declare(strict_types=1);

namespace Faoxima\Core\Storefront;

/** Branding reads for the existing installation. The entry points retain their own policies. */
final class LegacyBrandPresentation
{
    private const COMMON_SETTINGS = [
        'brand_name', 'brand_mark', 'brand_title', 'brand_logo', 'brand_logo_state', 'brand_accent',
    ];
    private const IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];

    public static function readCommonSettings(callable $read): array
    {
        $settings = [];
        foreach (self::COMMON_SETTINGS as $key) {
            $settings[$key] = $read($key);
        }
        return $settings;
    }

    public static function forApi(array $settings, string $assetDirectory): array
    {
        $brand = self::identity($settings, $assetDirectory, shell: false);
        $mode = strtolower(trim(self::setting($settings, 'brand_mode', shell: false)));
        $forceDark = !in_array(
            strtolower(trim(self::setting($settings, 'brand_force_dark', shell: false))),
            ['0', 'off', 'false', 'no'],
            true,
        );
        return $brand + [
            'has_custom_logo' => $brand['avatar_state'] === 'custom',
            'accent' => self::accent($settings, shell: false),
            'mode' => !$forceDark && $mode === 'light' ? 'light' : 'dark',
        ];
    }

    public static function forShell(array $settings, string $assetDirectory): array
    {
        return self::identity($settings, $assetDirectory, shell: true) + [
            'accent' => self::accent($settings, shell: true),
            'mode' => 'dark',
        ];
    }

    private static function identity(array $settings, string $assetDirectory, bool $shell): array
    {
        $logo = self::setting($settings, 'brand_logo', $shell);
        [$state, $logoUrl] = self::logo(
            $assetDirectory,
            $shell ? $logo : trim($logo),
            self::setting($settings, 'brand_logo_state', $shell),
            $shell,
        );

        return [
            'name' => self::displayText($settings, 'brand_name', 'faoxima', $shell),
            'mark' => self::displayText($settings, 'brand_mark', 'M', $shell),
            'title' => self::displayText($settings, 'brand_title', '', $shell),
            'logo_url' => $logoUrl,
            'avatar_state' => $state,
            'is_default_logo' => $state === 'default',
        ];
    }

    private static function displayText(array $settings, string $key, string $default, bool $shell): string
    {
        $stored = $settings[$key] ?? null;
        if ($shell) {
            return is_scalar($stored) && $stored !== '' ? (string) $stored : $default;
        }
        $text = trim(self::setting($settings, $key, shell: false));
        return $text !== '' ? $text : $default;
    }

    private static function setting(array $settings, string $key, bool $shell): string
    {
        $value = $settings[$key] ?? null;
        // The shell historically keeps scalar values and whitespace from installation settings.
        return is_string($value) || ($shell && is_scalar($value)) ? (string) $value : '';
    }

    private static function accent(array $settings, bool $shell): string
    {
        $value = self::setting($settings, 'brand_accent', $shell);
        $accent = strtolower($shell ? $value : trim($value));
        return preg_match('/^#[0-9a-f]{6}$/', $accent) ? $accent : ($shell ? '' : '#7c5cff');
    }

    private static function logo(string $directory, string $name, string $state, bool $shell): array
    {
        $custom = $name === '' ? '' : self::imageDataUri($directory . '/' . basename($name));
        if ($custom !== '') {
            return ['custom', $custom];
        }
        if ($state === 'custom' || $state === 'initials') {
            return ['initials', ''];
        }

        $path = $directory . '/default_logo.jpg';
        // The shell serves the packaged default as JPEG, while the API detects its format.
        $fallback = $shell ? self::dataUri(@file_get_contents($path), 'image/jpeg') : self::imageDataUri($path);
        return $fallback !== '' ? ['default', $fallback] : ['initials', ''];
    }

    private static function imageDataUri(string $path): string
    {
        if (!is_file($path) || !is_readable($path)) {
            return '';
        }
        $info = @getimagesize($path);
        $mime = $info['mime'] ?? '';
        if (!in_array($mime, self::IMAGE_TYPES, true)) {
            return '';
        }
        return self::dataUri(@file_get_contents($path), $mime);
    }

    private static function dataUri(string|false $bytes, string $mime): string
    {
        return $bytes === false || $bytes === '' ? '' : 'data:' . $mime . ';base64,' . base64_encode($bytes);
    }
}
