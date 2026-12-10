<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

/** Builds display context and product-search links from the loaded category page. */
final class CategoryDirectoryView
{
    /**
     * @return array{query: string, total: int, shown: int, productSearch: array<int|string, string>}
     */
    public static function build(string $query, int $total, array $categories, bool $canSearchProducts): array
    {
        $links = [];
        if ($canSearchProducts) {
            foreach ($categories as $index => $category) {
                $name = $category['remark'] ?? null;
                if (is_string($name) && trim($name) !== '') {
                    $links[$index] = 'product.php?' . http_build_query(['q' => $name], '', '&', PHP_QUERY_RFC3986);
                }
            }
        }

        return ['query' => $query, 'total' => $total, 'shown' => count($categories), 'productSearch' => $links];
    }
}
