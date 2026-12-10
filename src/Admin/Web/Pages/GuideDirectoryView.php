<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

final class GuideDirectoryView
{
    /** Builds page-local filters from displayed fields and recorded presence. */
    public static function build(array $rows): array
    {
        $categoryKeys = [];
        $categories = [];
        $contentTypes = [];
        $cards = [];
        foreach ($rows as $index => $row) {
            $category = (string) ($row['category'] ?? '');
            $categoryKey = $categoryKeys[':' . $category] ??= 'category-' . count($categoryKeys);
            $categories[$categoryKey] = $category === '' ? 'بدون دسته' : $category;

            $badges = [];
            if (!empty($row['Media_os'])) {
                $type = (string) ($row['type_Media_os'] ?? '');
                $media = $type !== '' && isset(ConnectionGuides::MEDIA[$type]) ? $type : 'media';
                $badges[$media] = ConnectionGuides::MEDIA[$media] ?? 'رسانه';
            }
            if (!empty($row['app_link'])) {
                $badges['download'] = 'لینک دانلود ثبت‌شده';
            }
            $content = $badges ?: ['unrecorded' => 'بدون رسانه یا لینک دانلود ثبت‌شده'];
            $contentTypes += $content;
            $cards[$index] = ['category' => $categoryKey, 'content' => array_keys($content), 'badges' => $badges];
        }

        return ['categories' => $categories, 'contentTypes' => $contentTypes, 'cards' => $cards];
    }
}
