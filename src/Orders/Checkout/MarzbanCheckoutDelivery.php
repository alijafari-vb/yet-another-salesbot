<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use Faoxima\Core\Http\CurlRequest;
use Faoxima\Services\Fulfillment\ProviderState;
use InvalidArgumentException;
use PDO;
use RuntimeException;

final class MarzbanCheckoutDelivery implements CheckoutDeliveryLinkDriver
{
    private array $routes;

    public function __construct(private PDO $pdo, string $config)
    {
        $routes = json_decode($config, true, 6, JSON_THROW_ON_ERROR);
        if (!is_array($routes) || $routes === []) {
            throw new InvalidArgumentException('Checkout delivery routes are unavailable');
        }
        $panelOwners = [];
        foreach ($routes as $seller => $targets) {
            if (!is_int($seller) || $seller <= 0 || !is_array($targets) || $targets === []) {
                throw new InvalidArgumentException('Invalid delivery seller');
            }
            foreach ($targets as $target => $plan) {
                $code = $plan['panelCode'] ?? null;
                $bytes = $plan['dataLimitBytes'] ?? null;
                $days = $plan['durationDays'] ?? null;
                if (!is_string($target) || $target === '' || !is_array($plan) || count($plan) !== 3
                    || !is_string($code) || !preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $code)
                    || !is_int($bytes) || $bytes <= 0 || !is_int($days) || $days < 1 || $days > 3650
                    || ($panelOwners[$code] ?? $seller) !== $seller) {
                    throw new InvalidArgumentException('Invalid or shared delivery route');
                }
                $panelOwners[$code] = $seller;
            }
        }
        $this->routes = $routes;
    }

    public static function intentDdl(): string
    {
        return 'CREATE TABLE IF NOT EXISTS checkout_seller_delivery_intent (
            invoice_id BINARY(16) PRIMARY KEY,
            binding BINARY(32) NOT NULL,
            service_expires_at BIGINT UNSIGNED NOT NULL,
            CONSTRAINT fk_seller_delivery_intent FOREIGN KEY (invoice_id) REFERENCES checkout_seller_delivery(invoice_id)
        ) ENGINE=InnoDB';
    }

    public function deliver(int $sellerId, string $customerId, string $target, string $idempotencyKey): void
    {
        $this->deliverWithLink($sellerId, $customerId, $target, $idempotencyKey);
    }

    public function hasSeller(int $sellerId): bool
    {
        return isset($this->routes[$sellerId]);
    }

    public function deliverWithLink(int $sellerId, string $customerId, string $target, string $idempotencyKey): string
    {
        $plan = $this->routes[$sellerId][$target] ?? null;
        if ($plan === null || !preg_match('/\Acheckout-([0-9a-f]{32})\z/', $idempotencyKey, $invoice)) {
            throw new RuntimeException('Delivery destination is not registered for this seller');
        }
        $username = $invoice[1];
        $panel = $this->panel($plan['panelCode']);
        $endpoint = rtrim($panel['url_panel'], '/');
        $bytes = $plan['dataLimitBytes'];
        $binding = hash('sha256', json_encode([$sellerId, $customerId, $target, $username, $panel['code_panel'],
            $endpoint, $panel['username_panel'], $panel['proxies'], $panel['inbounds'], $bytes, $plan['durationDays']], JSON_THROW_ON_ERROR));
        $expires = $this->bind($username, $binding, $plan['durationDays']);
        $note = 'yasb-checkout:' . $binding;

        $login = $this->request($endpoint . '/api/admin/token')->post([
            'username' => $panel['username_panel'], 'password' => $panel['password_panel'],
        ]);
        $token = json_decode($login['body'] ?? '', true)['access_token'] ?? null;
        if ((int) ($login['status'] ?? 0) !== 200 || !is_string($token) || $token === '') {
            throw new RuntimeException('Marzban delivery login failed');
        }
        $read = $this->request($endpoint . '/api/user/' . $username, $token);
        $existing = $read->get();
        $existingDetail = json_decode($existing['body'] ?? '', true)['detail'] ?? null;
        if ((int) ($existing['status'] ?? 0) === 404 && $existingDetail === 'User not found' && $expires > time()) {
            // Marzban enforces username uniqueness. Never rename or overwrite the account on retry.
            $create = $this->request($endpoint . '/api/user', $token);
            $create->setHeaders(['Content-Type: application/json']);
            $create->post(json_encode([
                'username' => $username, 'note' => $note, 'data_limit' => $bytes, 'expire' => $expires,
                'data_limit_reset_strategy' => 'no_reset', 'proxies' => self::proxySettings($panel['proxies']),
                'inbounds' => json_decode($panel['inbounds'] ?? '{}', false, 16, JSON_THROW_ON_ERROR) ?? (object) [],
            ], JSON_THROW_ON_ERROR));
            $existing = $read->get();
        }
        $remote = json_decode($existing['body'] ?? '', true);
        $snapshot = ProviderState::snapshotFromDatauser($remote, 'marzban');
        if ((int) ($existing['status'] ?? 0) !== 200 || empty($snapshot['exists']) || $snapshot['username'] !== $username
            || $snapshot['status'] !== 'active' || $snapshot['data_limit'] !== $bytes || $snapshot['expire'] !== $expires
            || ($remote['note'] ?? null) !== $note || !is_string($remote['subscription_url'] ?? null)) {
            throw new RuntimeException('The Marzban subscription could not be verified');
        }
        return self::subscriptionUrl($endpoint, $remote['subscription_url']);
    }

    private static function subscriptionUrl(string $endpoint, string $link): string
    {
        if (str_starts_with($link, '/') && !str_starts_with($link, '//')) {
            $link = $endpoint . $link;
        }
        $url = parse_url($link);
        $panel = parse_url($endpoint);
        if (strlen($link) > 2048 || str_contains($link, '\\') || filter_var($link, FILTER_VALIDATE_URL) === false
            || !is_array($url) || array_intersect(['user', 'pass', 'fragment'], array_keys($url)) !== []) {
            throw new RuntimeException('The Marzban subscription link is invalid');
        }
        $localFixture = $url['scheme'] === 'http' && $panel['scheme'] === 'http' && $url['host'] === '127.0.0.1'
            && ($url['port'] ?? 80) === ($panel['port'] ?? 80);
        if ($url['scheme'] !== 'https' && !$localFixture) {
            throw new RuntimeException('The Marzban subscription link is invalid');
        }
        return $link;
    }

    private function panel(string $code): array
    {
        $statement = $this->pdo->prepare('SELECT id, code_panel, type, status, url_panel, username_panel, password_panel,
                version_panel, conecton, proxies, inbounds FROM marzban_panel WHERE BINARY code_panel = ? LIMIT 2');
        $statement->execute([$code]);
        $panels = $statement->fetchAll(PDO::FETCH_ASSOC);
        $panel = $panels[0] ?? [];
        $endpoint = rtrim($panel['url_panel'] ?? '', '/');
        $url = parse_url($endpoint);
        if (count($panels) !== 1 || $panel['type'] !== 'marzban' || $panel['status'] !== 'active'
            || $panel['version_panel'] !== '0' || $panel['conecton'] !== 'offconecton'
            || !is_array($url) || filter_var($endpoint, FILTER_VALIDATE_URL) === false
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($url)) !== []
            || ($url['scheme'] !== 'https' && !($url['scheme'] === 'http' && $url['host'] === '127.0.0.1'))) {
            throw new RuntimeException('The registered Marzban panel is unavailable');
        }
        $aliases = $this->pdo->prepare("SELECT id FROM marzban_panel WHERE id <> ? AND TRIM(TRAILING '/' FROM url_panel) = ? LIMIT 1");
        $aliases->execute([$panel['id'], $endpoint]);
        if ($aliases->fetchColumn() !== false) {
            throw new RuntimeException('The registered Marzban endpoint is shared');
        }
        return $panel;
    }

    private function bind(string $invoice, string $binding, int $days): int
    {
        $expires = time() + $days * 86400;
        $this->pdo->prepare('INSERT INTO checkout_seller_delivery_intent (invoice_id, binding, service_expires_at)
            VALUES (UNHEX(?), UNHEX(?), ?) ON DUPLICATE KEY UPDATE invoice_id = invoice_id')->execute([$invoice, $binding, $expires]);
        $read = $this->pdo->prepare('SELECT LOWER(HEX(binding)) AS binding, service_expires_at
            FROM checkout_seller_delivery_intent WHERE invoice_id = UNHEX(?)');
        $read->execute([$invoice]);
        $intent = $read->fetch(PDO::FETCH_ASSOC);
        if ($intent === false || $intent['binding'] !== $binding) {
            throw new RuntimeException('The delivery destination or terms changed after the first attempt');
        }
        return (int) $intent['service_expires_at'];
    }

    private static function proxySettings(?string $json): object
    {
        $proxies = json_decode($json ?? '{}', false, 16, JSON_THROW_ON_ERROR);
        if (!is_object($proxies) || get_object_vars($proxies) === []) {
            throw new RuntimeException('The delivery panel has no configured proxies');
        }
        foreach ($proxies as $spec) {
            if (!is_object($spec)) {
                throw new RuntimeException('The delivery panel has invalid proxy settings');
            }
            foreach (['id', 'uuid', 'password', 'secret', 'auth', 'private_key', 'public_key', 'pre_shared_key', 'peer_ips'] as $field) {
                unset($spec->{$field});
            }
        }
        return $proxies;
    }

    private function request(string $url, ?string $token = null): CurlRequest
    {
        $request = new CurlRequest($url);
        $request->redactUrl();
        $request->setTimeout(8);
        $request->setHeaders(['Accept: application/json']);
        $request->setBearerToken($token);
        return $request;
    }
}
