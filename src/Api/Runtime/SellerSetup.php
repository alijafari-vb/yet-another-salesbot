<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

use DomainException;
use Faoxima\Orders\Checkout\CheckoutChannels;
use PDO;

/** Private, account-locked setup. Never provision a checkout tenant or call a payment adapter. */
final class SellerSetup
{
    public static function schema(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS seller_setup (
                application_id BINARY(16) PRIMARY KEY, slug CHAR(18) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
                step ENUM('brand','product','preview') NOT NULL DEFAULT 'brand',
                offer VARCHAR(128) NOT NULL DEFAULT '', terms CHAR(64) NOT NULL DEFAULT '',
                price INT UNSIGNED NULL, renewal INT UNSIGNED NULL,
                FOREIGN KEY (application_id) REFERENCES seller_shop_draft(application_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS seller_brand_draft (
                application_id BINARY(16) PRIMARY KEY,
                theme VARCHAR(12) NOT NULL, headline VARCHAR(64) NOT NULL, guide VARCHAR(160) NOT NULL,
                FOREIGN KEY (application_id) REFERENCES seller_setup(application_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS seller_trial (
                application_id BINARY(16) NOT NULL, revision BIGINT UNSIGNED NOT NULL,
                receipt BINARY(16) NOT NULL UNIQUE, snapshot TEXT NOT NULL, confirmed_at DATETIME(6) NOT NULL,
                PRIMARY KEY (application_id, revision),
                FOREIGN KEY (application_id) REFERENCES seller_setup(application_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ];
    }

    private static function catalog(array $offers): array
    {
        $items = [];
        foreach (CheckoutChannels::catalog(['offers' => $offers]) as $item) {
            $id = $item['offer'];
            $raw = $offers[$id];
            if ($id === '' || strlen($id) > 128 || !isset($raw['wholesalePrice'], $raw['renewalWholesalePrice'], $raw['renewalPrice'])) {
                continue;
            }
            $items[$id] = ['id' => $id, 'label' => $item['label'], 'cost' => $raw['wholesalePrice'],
                'renewalCost' => $raw['renewalWholesalePrice'], 'price' => $raw['finalPrice'], 'renewal' => $raw['renewalPrice']];
        }
        return $items;
    }

    private static function terms(array $offers, string $id): string
    {
        return $id === '' ? '' : hash('sha256', json_encode($offers[$id], JSON_THROW_ON_ERROR));
    }

    private static function validate(array $values, array $items): void
    {
        $item = $items[$values['offer']] ?? null;
        if (!in_array($values['step'], ['brand', 'product', 'preview'], true)
            || (!$item && ($values['offer'] !== '' || $values['step'] === 'preview'))) {
            throw new DomainException();
        }
        foreach (['price' => 'cost', 'renewal' => 'renewalCost'] as $field => $cost) {
            $price = $values[$field];
            if ($price === '' && $values['step'] !== 'preview') continue;
            if (!$item || !preg_match('/\A[1-9][0-9]{0,9}\z/', $price)
                || (int) $price < $item[$cost] || (int) $price > 1000000000) {
                throw new DomainException();
            }
        }
    }

    /** Caller holds the application, draft and membership locks for the entire transaction. */
    public static function process(PDO $db, array &$draft, array $offers, string $action, array $data): array
    {
        $ref = $draft['reference'];
        $query = $db->prepare('SELECT slug,step,offer,price,renewal,terms FROM seller_setup WHERE application_id=UNHEX(?) FOR UPDATE');
        $query->execute([$ref]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            // Reserve an address for older drafts on first access, without changing their revision.
            $slug = 's-' . bin2hex(random_bytes(6));
            $db->prepare('INSERT INTO seller_setup (application_id,slug) VALUES (UNHEX(?),?)')->execute([$ref, $slug]);
            $query->execute([$ref]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
        }
        $style = $db->prepare('SELECT theme,headline,guide FROM seller_brand_draft WHERE application_id=UNHEX(?)');
        $style->execute([$ref]);
        $appearance = $style->fetch(PDO::FETCH_ASSOC) ?: ['theme' => 'classic', 'headline' => '', 'guide' => ''];
        $items = self::catalog($offers);
        $values = ['step' => $row['step'], 'offer' => $row['offer'], 'price' => (string) $row['price'],
            'renewal' => (string) $row['renewal']];
        $changed = $row['offer'] !== '' && (!isset($items[$row['offer']]) || $row['terms'] !== self::terms($offers, $row['offer']));
        if ($changed) {
            $values = ['step' => 'product', 'offer' => '', 'price' => '', 'renewal' => ''];
        }
        if ($action === 'seller-setup' || $action === 'seller-save') {
            $updated = $appearance;
            if ($action === 'seller-setup') {
                foreach ($appearance as $key => $value) {
                    if (isset($data[$key])) $updated[$key] = trim($data[$key]);
                }
                if (!in_array($updated['theme'], ['classic', 'sea', 'forest', 'plum'], true)) throw new DomainException();
                foreach (['headline' => 64, 'guide' => 160] as $key => $limit) {
                    if (!preg_match('/\A[^<>\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]{0,' . $limit . '}\z/u', $updated[$key])) {
                        throw new DomainException();
                    }
                }
            }
            $brand = trim($data['brand']);
            $next = $action === 'seller-save' ? $values : array_replace($values, array_intersect_key($data, $values));
            self::validate($next, $items);
            if ($changed || $brand !== $draft['brand'] || $next !== $values || $updated !== $appearance) {
                if ($data['revision'] !== (string) $draft['revision']) throw new DomainException();
                $db->prepare('UPDATE seller_shop_draft SET brand=?, revision=revision+1 WHERE application_id=UNHEX(?)')
                    ->execute([$brand, $ref]);
                $db->prepare('UPDATE seller_setup SET step=?,offer=?,price=?,renewal=?,terms=? WHERE application_id=UNHEX(?)')
                    ->execute([$next['step'], $next['offer'], $next['price'] ?: null, $next['renewal'] ?: null,
                        self::terms($offers, $next['offer']), $ref]);
                if ($updated !== $appearance) {
                    $db->prepare('INSERT INTO seller_brand_draft (application_id,theme,headline,guide)
                        VALUES (UNHEX(?),?,?,?) ON DUPLICATE KEY UPDATE theme=?,headline=?,guide=?')
                        ->execute([$ref, ...array_values($updated), ...array_values($updated)]);
                    $appearance = $updated;
                }
                $draft['brand'] = $brand;
                ++$draft['revision'];
                $values = $next;
            }
        }
        $values['appearance'] = $appearance;
        $receipt = null;
        if ($action === 'seller-trial' && ($values['step'] !== 'preview' || $data['slug'] !== $row['slug']
            || $data['revision'] !== (string) $draft['revision'])) {
            throw new DomainException();
        }
        if ($values['step'] === 'preview') {
            $receipt = self::receipt($db, $draft, $items[$values['offer']], $values, $action === 'seller-trial');
        }
        return $values + ['slug' => $row['slug'], 'offers' => array_values($items), 'receipt' => $receipt];
    }

    private static function receipt(PDO $db, array $draft, array $item, array $values, bool $confirm): ?array
    {
        $key = [$draft['reference'], $draft['revision']];
        $query = $db->prepare('SELECT snapshot FROM seller_trial WHERE application_id=UNHEX(?) AND revision=? FOR UPDATE');
        $query->execute($key);
        $saved = $query->fetchColumn();
        if ($saved !== false) return json_decode($saved, true, 8, JSON_THROW_ON_ERROR);
        if (!$confirm) return null;
        $receipt = ['appearance' => $values['appearance'], 'id' => bin2hex(random_bytes(16)), 'brand' => $draft['brand'], 'offer' => $item['id'],
            'label' => $item['label'], 'price' => (int) $values['price'], 'renewal' => (int) $values['renewal'],
            'cost' => $item['cost'], 'renewalCost' => $item['renewalCost']];
        $db->prepare('INSERT INTO seller_trial (application_id,revision,receipt,snapshot,confirmed_at)
            VALUES (UNHEX(?),?,UNHEX(?),?,UTC_TIMESTAMP(6))')
            ->execute([...$key, $receipt['id'], json_encode($receipt, JSON_THROW_ON_ERROR)]);
        return $receipt;
    }
}
