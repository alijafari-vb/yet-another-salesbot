<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use Faoxima\Core\Http\CurlRequest;
use Faoxima\Services\Fulfillment\ProviderState;
use PDO;
use RuntimeException;

final class MarzbanCheckoutDelivery
{
    public function __construct(private PDO $pdo)
    {
    }

    public function deliver(int $sellerId, string $customerId, string $target, string $invoice, array $plan, ?string $panelName = null): string
    {
        $username = $panelName ?? $invoice;
        $panel = $this->panel($plan['panelCode']);
        $endpoint = rtrim($panel['url_panel'], '/');
        $bytes = $plan['dataLimitBytes'];
        $binding = hash('sha256', json_encode([$sellerId, $customerId, $target, $username, $panel['code_panel'],
            $endpoint, $panel['username_panel'], $panel['proxies'], $panel['inbounds'], $bytes, $plan['durationDays']], JSON_THROW_ON_ERROR));
        // The invoice remains the durable key even if a panel name is later reused.
        if ($panelName !== null) $binding = hash('sha256', $invoice . ':' . $binding);
        $expires = CheckoutDeliveryIntent::bind($this->pdo, $invoice, $binding, $plan['durationDays']);
        $note = 'yasb-checkout:' . $binding;

        $token = $this->login($panel);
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
        return CheckoutDelivery::subscriptionUrl($endpoint, $remote['subscription_url']);
    }

    public function checkConnection(string $code): void
    {
        $panel = $this->panel($code);
        self::proxySettings($panel['proxies']);
        json_decode($panel['inbounds'] ?? '{}', false, 16, JSON_THROW_ON_ERROR);
        $this->login($panel);
    }

    private function login(array $panel): string
    {
        $endpoint = rtrim($panel['url_panel'], '/');
        $login = $this->request($endpoint . '/api/admin/token')->post([
            'username' => $panel['username_panel'], 'password' => $panel['password_panel'],
        ]);
        $token = json_decode($login['body'] ?? '', true)['access_token'] ?? null;
        if ((int) ($login['status'] ?? 0) !== 200 || !is_string($token) || $token === '') {
            throw new RuntimeException('Marzban delivery login failed');
        }
        return $token;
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
