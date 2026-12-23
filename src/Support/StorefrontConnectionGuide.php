<?php

declare(strict_types=1);

namespace Faoxima\Support;

use Faoxima\Telegram\Support\Transport;
use PDO;
use PDOException;

final class StorefrontConnectionGuide
{
    public static function read(PDO $db): array
    {
        try {
            $settings = $db->query('SELECT keyboardmain, categoryhelp FROM setting LIMIT 1')->fetch(PDO::FETCH_ASSOC);
            if ($settings && !Transport::check_active_btn($settings['keyboardmain'], 'text_help')) {
                return ['enabled' => false, 'items' => []];
            }
            $grouped = (string) ($settings['categoryhelp'] ?? '0') === '1';
            $topics = $db->query('SELECT name_os, category, Description_os, app_title, app_link FROM help ORDER BY category, name_os, id');
        } catch (PDOException $error) {
            if (!in_array($error->getCode(), ['42S02', '42S22'], true)) {
                throw $error;
            }
            // Older installations can still show the built-in connection steps.
            return ['enabled' => true, 'items' => []];
        }

        $items = [];
        foreach ($topics as $topic) {
            $title = self::plainText((string) $topic['name_os']);
            $body = self::plainText((string) $topic['Description_os']);
            $url = trim($topic['app_link'] ?? '');
            $parts = filter_var($url, FILTER_VALIDATE_URL) ? parse_url($url) : false;
            if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true)
                || isset($parts['user']) || isset($parts['pass'])) {
                $url = '';
            }
            if ($title === '' || ($body === '' && $url === '')) continue;
            $items[] = [
                'title' => $title,
                'category' => $grouped ? self::plainText((string) $topic['category']) : '',
                'body' => $body,
                'url' => $url,
                'linkLabel' => self::plainText($topic['app_title'] ?? '') ?: 'دانلود برنامه',
            ];
        }
        return ['enabled' => true, 'items' => $items];
    }

    private static function plainText(string $value): string
    {
        $lines = preg_replace('~<br\s*/?>|</(?:p|li|div)\s*>~i', "\n", $value);
        return trim(html_entity_decode(strip_tags($lines), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
