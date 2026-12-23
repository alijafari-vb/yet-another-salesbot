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

    public function checkConnection(int $seller, string $customer, array $plan, ?array $source): void
    {
        if ($source !== null) {
            $this->readBound($seller, $customer, $source['source_id'], $source, $plan, true);
            return;
        }
        $panel = $this->panel($plan['panelCode'], $seller, $plan['rebeccaAdminId']);
        self::assertAdmin(['panel' => $panel, 'api_key' => $panel['api_key']], $plan['rebeccaAdminId']);
    }

    public function deliver(int $sellerId, string $customerId, string $target, string $invoice, array $plan, ?string $panelName = null): string
    {
        $username = $panelName ?? $invoice;
        $panel = $this->panel($plan['panelCode'], $sellerId, $plan['rebeccaAdminId']);
        $config = ['panel' => $panel, 'api_key' => $panel['api_key']];
        $endpoint = $panel['url_panel'];
        $adminId = $plan['rebeccaAdminId'];
        $serviceId = $plan['serviceId'];
        $bytes = $plan['dataLimitBytes'];
        $binding = self::binding($sellerId, $customerId, $target, $username, $panel, $plan);
        // The invoice remains the durable key even if a panel name is later reused.
        if ($panelName !== null) $binding = hash('sha256', $invoice . ':' . $binding);
        $expires = CheckoutDeliveryIntent::bind($this->pdo, $invoice, $binding, $plan['durationDays']);
        $note = 'yasb-checkout:' . $binding;
        self::assertAdmin($config, $adminId);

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
        if (($plan['renewalEnabled'] ?? false) === true) {
            CheckoutDeliveryIntent::bindProvider($this->pdo, $invoice, self::providerUserId($config, $username, $adminId));
        }
        CheckoutSubscriptions::verified($this->pdo, $sellerId, $customerId, $invoice, $remote);
        return CheckoutDelivery::subscriptionUrl($endpoint, Rebecca::rebeccaSubscriptionUrl($remote, $endpoint));
    }

    public function renew(int $sellerId, string $customerId, string $invoice, string $sourceId, array $source, array $plan): string
    {
        [$config, $remote] = $this->readBound($sellerId, $customerId, $sourceId, $source, $plan, true);
        $panel = $config['panel'];
        $expectedId = (int) $source['provider_user_id'];
        $username = $source['panel_name'] ?? $sourceId;
        $binding = $source['binding'];
        $intent = CheckoutRenewals::intent($this->pdo, $invoice, $sourceId, $remote['expire'], $plan['durationDays']);
        $target = (int) $intent['target_expire'];
        if ($remote['expire'] !== $target) {
            if ($remote['expire'] !== (int) $intent['before_expire'] || $intent['write_started_at'] !== null) {
                throw new CheckoutRenewalReview('The earlier renewal write requires reconciliation');
            }
            if (!CheckoutRenewals::claimWrite($this->pdo, $invoice)) {
                throw new RuntimeException('Another worker owns the renewal write');
            }
            // Persist the attempt first. Never send another mutation if the first outcome is unknown.
            self::request($config, 'PUT', '/api/v2/users/' . rawurlencode($username), ['expire' => $target]);
            $remote = self::boundAccount($config, $username, $expectedId, $plan, $binding);
            if ($remote['expire'] !== $target) {
                throw new CheckoutRenewalReview('The renewal result does not match the recorded target');
            }
        }
        $endpoint = $panel['url_panel'];
        CheckoutSubscriptions::verified($this->pdo, $sellerId, $customerId, $sourceId, $remote);
        return CheckoutDelivery::subscriptionUrl($endpoint, Rebecca::rebeccaSubscriptionUrl($remote, $endpoint));
    }

    public function transfer(int $seller, string $customer, string $id, array $source, array $plan,
        string $old, ?callable $claim): string
    {
        [$config, $remote] = $this->readBound($seller, $customer, $id, $source, $plan, true);
        $endpoint = $config['panel']['url_panel'];
        $link = static fn ($account) => CheckoutDelivery::subscriptionUrl($endpoint,
            Rebecca::rebeccaSubscriptionUrl($account, $endpoint));
        if ($claim !== null) {
            if ($link($remote) !== $old || self::linkStatus($endpoint, $old) !== 200 || !$claim()) {
                throw new RuntimeException('Transfer requires reconciliation');
            }
            self::request($config, 'POST', '/api/user/' . rawurlencode($source['panel_name']) . '/revoke_sub');
            [, $remote] = $this->readBound($seller, $customer, $id, $source, $plan, true);
        }
        $new = $link($remote);
        if ($new === $old || !in_array(self::linkStatus($endpoint, $old), [401,403,404,410], true)
            || self::linkStatus($endpoint, $new) !== 200) {
            throw new RuntimeException('Subscription rotation not verified');
        }
        return $new;
    }

    /** Never send panel credentials to subscription URLs or follow redirects. */
    private static function linkStatus(string $endpoint, string $url): int
    {
        if (!str_starts_with($url, $endpoint . '/')
            || !preg_match('~\A/(?:[A-Za-z0-9_-]+/)*sub/[A-Za-z0-9._=-]+/?\z~', substr($url, strlen($endpoint)))
            || str_contains($url, '/.')) {
            throw new RuntimeException('Unsupported subscription host or path');
        }
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_TIMEOUT => 6, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static fn ($handle, $chunk) => strlen($chunk)]);
        return curl_exec($curl) ? (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE) : 0;
    }

    public function refresh(int $sellerId, string $customerId, string $sourceId, array $source, array $plan): void
    {
        [, $remote] = $this->readBound($sellerId, $customerId, $sourceId, $source, $plan, false);
        CheckoutSubscriptions::observe($this->pdo, $sellerId, $customerId, $sourceId, $remote);
    }

    private function readBound(int $sellerId, string $customerId, string $sourceId, array $source, array $plan, bool $renewing): array
    {
        $adminId = $plan['rebeccaAdminId'];
        $panel = $this->panel($plan['panelCode'], $sellerId, $adminId);
        $config = ['panel' => $panel, 'api_key' => $panel['api_key']];
        $username = $source['panel_name'] ?? $sourceId;
        $binding = self::binding($sellerId, $customerId, substr($source['operation_key'], strlen(CheckoutChannels::PURCHASE_KEY)),
            $username, $panel, $plan);
        if (isset($source['panel_name'])) $binding = hash('sha256', $sourceId . ':' . $binding);
        if (!hash_equals($source['binding'], $binding)) {
            throw new CheckoutRenewalReview('The purchased provider binding changed');
        }

        self::assertAdmin($config, $adminId);
        $expectedId = (int) $source['provider_user_id'];
        $remote = self::boundAccount($config, $username, $expectedId, $plan, $binding, $renewing);
        return [$config, $remote];
    }

    private static function boundAccount(array $config, string $username, int $expectedId, array $plan, string $binding, bool $renewing = true): array
    {
        $read = self::request($config, 'GET', '/api/user/' . rawurlencode($username));
        if ($read['status'] === 404) {
            throw new CheckoutRenewalReview('The purchased account is missing');
        }
        if ($read['status'] !== 200) {
            throw new RuntimeException('Rebecca read-back is temporarily unavailable');
        }
        $remote = $read['data'];
        $adminId = $plan['rebeccaAdminId'];
        if (($remote['username'] ?? null) !== $username || ($remote['admin_id'] ?? null) !== $adminId
            || ($remote['service_id'] ?? null) !== $plan['serviceId'] || ($remote['note'] ?? null) !== 'yasb-checkout:' . $binding
            || !in_array($remote['status'] ?? null, $renewing ? ['active', 'expired']
                : ['active', 'expired', 'limited', 'disabled', 'on_hold'], true)
            || !is_int($remote['expire'] ?? null) || $remote['expire'] <= 0
            || self::providerUserId($config, $username, $adminId) !== $expectedId) {
            throw new CheckoutRenewalReview('The purchased provider account could not be verified');
        }
        return $remote;
    }

    private static function providerUserId(array $config, string $username, int $adminId): int
    {
        $result = self::request($config, 'GET', '/api/users?username=' . rawurlencode($username) . '&limit=2&links=false');
        if ($result['status'] !== 200 || !is_array($result['data']['users'] ?? null)) {
            throw new RuntimeException('The Rebecca account ID is temporarily unavailable');
        }
        $users = $result['data']['users'];
        $user = $users[0] ?? [];
        if (count($users) !== 1 || ($user['username'] ?? null) !== $username
            || ($user['admin_id'] ?? null) !== $adminId || !is_int($user['id'] ?? null) || $user['id'] <= 0) {
            throw new CheckoutRenewalReview('The Rebecca account ID could not be verified');
        }
        return $user['id'];
    }

    private static function assertAdmin(array $config, int $adminId): void
    {
        $admin = self::request($config, 'GET', '/api/admin');
        if ($admin['status'] !== 200 || ($admin['data']['id'] ?? null) !== $adminId
            || ($admin['data']['role'] ?? '') !== 'reseller' || ($admin['data']['status'] ?? '') !== 'active') {
            throw new RuntimeException('The Rebecca key does not identify the registered seller account');
        }
    }

    private static function binding(int $seller, string $customer, string $target, string $username, array $panel, array $plan): string
    {
        return hash('sha256', json_encode(['rebecca', $seller, $customer, $target, $username, $panel['code_panel'],
            $panel['url_panel'], $plan['rebeccaAdminId'], $plan['serviceId'], $plan['dataLimitBytes'], $plan['durationDays']], JSON_THROW_ON_ERROR));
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
