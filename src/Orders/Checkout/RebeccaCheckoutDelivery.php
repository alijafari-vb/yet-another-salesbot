<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use Faoxima\Services\Panels\Drivers\Rebecca;
use PDO;
use RuntimeException;

final class RebeccaCheckoutDelivery
{
    public function __construct(private PDO $pdo, private array $panelOwners)
    {
    }

    public function deliver(int $sellerId, string $customerId, string $target, string $username, array $plan): string
    {
        $panel = $this->panel($plan['panelCode'], $sellerId, $plan['rebeccaAdminId']);
        $config = ['panel' => $panel, 'api_key' => $panel['api_key']];
        $endpoint = $panel['url_panel'];
        $adminId = $plan['rebeccaAdminId'];
        $serviceId = $plan['serviceId'];
        $bytes = $plan['dataLimitBytes'];
        $binding = hash('sha256', json_encode(['rebecca', $sellerId, $customerId, $target, $username, $panel['code_panel'],
            $endpoint, $adminId, $serviceId, $bytes, $plan['durationDays']], JSON_THROW_ON_ERROR));
        $expires = CheckoutDeliveryIntent::bind($this->pdo, $username, $binding, $plan['durationDays']);
        $note = 'yasb-checkout:' . $binding;

        $admin = self::request($config, 'GET', '/api/admin');
        if ($admin['status'] !== 200 || ($admin['data']['id'] ?? null) !== $adminId
            || ($admin['data']['role'] ?? '') !== 'reseller' || ($admin['data']['status'] ?? '') !== 'active') {
            throw new RuntimeException('The Rebecca key does not identify the registered seller account');
        }
        $path = '/api/user/' . $username;
        $existing = self::request($config, 'GET', $path);
        if ($existing['status'] === 404 && ($existing['data']['detail'] ?? '') === 'User not found' && $expires > time()) {
            self::request($config, 'POST', '/api/v2/users', [
                'username' => $username, 'service_id' => $serviceId, 'data_limit' => $bytes, 'expire' => $expires,
                'status' => 'active', 'data_limit_reset_strategy' => 'no_reset', 'note' => $note,
            ]);
            $existing = self::request($config, 'GET', $path);
        }

        $remote = $existing['data'];
        if ($existing['status'] !== 200 || ($remote['username'] ?? '') !== $username || ($remote['status'] ?? '') !== 'active'
            || ($remote['admin_id'] ?? null) !== $adminId || ($remote['service_id'] ?? null) !== $serviceId
            || ($remote['data_limit'] ?? null) !== $bytes || ($remote['expire'] ?? null) !== $expires
            || ($remote['note'] ?? '') !== $note || ($remote['data_limit_reset_strategy'] ?? '') !== 'no_reset') {
            throw new RuntimeException('The Rebecca subscription could not be verified');
        }
        return CheckoutDelivery::subscriptionUrl($endpoint, Rebecca::rebeccaSubscriptionUrl($remote, $endpoint));
    }

    private function panel(string $code, int $seller, int $adminId): array
    {
        $read = $this->pdo->prepare('SELECT code_panel, type, status, url_panel, api_key
            FROM marzban_panel WHERE BINARY code_panel = ? LIMIT 2');
        $read->execute([$code]);
        $rows = $read->fetchAll(PDO::FETCH_ASSOC);
        $panel = $rows[0] ?? [];
        $url = rtrim($panel['url_panel'] ?? '', '/');
        $parts = parse_url($url);
        $key = $panel['api_key'] ?? '';
        if (count($rows) !== 1 || $panel['type'] !== 'rebecca' || $panel['status'] !== 'active'
            || !is_array($parts) || filter_var($url, FILTER_VALIDATE_URL) === false
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts)) !== []
            || ($parts['scheme'] !== 'https' && !($parts['scheme'] === 'http' && $parts['host'] === '127.0.0.1'))
            || !preg_match('/\A[\x21-\x7e]+\z/', $key)) {
            throw new RuntimeException('The registered Rebecca panel is unavailable');
        }
        foreach ($this->panelOwners as $otherCode => [$otherSeller, $otherAdmin]) {
            if ($otherSeller === $seller) {
                continue;
            }
            $read->execute([$otherCode]);
            foreach ($read->fetchAll(PDO::FETCH_ASSOC) as $other) {
                if ($other['api_key'] === $key
                    || ($otherAdmin === $adminId && self::endpointIdentity($other['url_panel'] ?? '') === self::endpointIdentity($url))) {
                    throw new RuntimeException('The Rebecca account is shared by multiple sellers');
                }
            }
        }
        $panel['url_panel'] = $url;
        return $panel;
    }

    private static function endpointIdentity(string $url): string
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        return $scheme . '://' . rtrim(strtolower($parts['host'] ?? ''), '.')
            . ':' . ($parts['port'] ?? ($scheme === 'https' ? 443 : 80)) . rtrim($parts['path'] ?? '', '/');
    }

    private static function request(array $config, string $method, string $path, ?array $payload = null): array
    {
        $response = Rebecca::rebeccaApiRequest($config, $method, $path, $payload, redactUrl: true, timeout: 8, verifyTls: true);
        $data = json_decode($response['body'] ?? '', true);
        return ['status' => (int) ($response['status'] ?? 0), 'data' => is_array($data) ? $data : []];
    }
}
