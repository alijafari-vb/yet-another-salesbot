<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use Faoxima\Services\Panels\Drivers\Rebecca;
use Faoxima\Services\Panels\Drivers\RebeccaException;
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
        $config = ['panel' => $panel, 'api_key' => $panel['api_key'], 'verify_tls' => true];
        $this->contract($config);
        self::assertAdmin($config, $plan['rebeccaAdminId']);
    }

    public function deliver(int $sellerId, string $customerId, string $target, string $invoice, array $plan, ?string $panelName = null): string
    {
        $username = $panelName ?? $invoice;
        $panel = $this->panel($plan['panelCode'], $sellerId, $plan['rebeccaAdminId']);
        $config = ['panel' => $panel, 'api_key' => $panel['api_key'], 'verify_tls' => true];
        $contract = $this->contract($config);
        $byId = ($contract['contract'] ?? '') === Rebecca::CONTRACT_BY_ID;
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

        $providerId = null;
        if ($byId) {
            $lookup = Rebecca::rebeccaResolveUserId($config, $username, $adminId);
            if ($lookup['status'] === false) {
                if (($lookup['code'] ?? '') !== Rebecca::ERR_NOT_FOUND) {
                    throw RebeccaException::fromResult($lookup);
                }
                if ($expires <= time()) {
                    throw new RuntimeException('The Rebecca subscription could not be verified');
                }
                $created = Rebecca::rebeccaCreateUser($config, $username, $bytes, $expires, $serviceId, $note, 0, null, true);
                if ($created['status'] === true) {
                    $providerId = self::intValue($created['data']['id'] ?? null);
                    if ($providerId === null || $providerId <= 0) {
                        $again = Rebecca::rebeccaResolveUserId($config, $username, $adminId);
                        if ($again['status'] === false) {
                            throw RebeccaException::fromResult($created);
                        }
                        $providerId = (int) $again['data'];
                    }
                } else {
                    $code = (string) ($created['code'] ?? '');
                    if (in_array($code, [Rebecca::ERR_INSUFFICIENT_ROLE, Rebecca::ERR_INCOMPATIBLE_VERSION,
                        Rebecca::ERR_CAPABILITY_MISSING, Rebecca::ERR_INVALID_REQUEST], true)) {
                        throw RebeccaException::fromResult($created);
                    }
                    // A lost/incomplete reply may still have created the account. Resolve by exact name before failing.
                    $again = Rebecca::rebeccaResolveUserId($config, $username, $adminId);
                    if ($again['status'] === false) {
                        throw RebeccaException::fromResult($created);
                    }
                    $providerId = (int) $again['data'];
                }
            } else {
                $providerId = (int) $lookup['data'];
            }
            $read = Rebecca::rebeccaGetUserById($config, $providerId, $username, $adminId, $contract);
            if ($read['status'] === false) {
                throw RebeccaException::fromResult($read);
            }
            $remote = $read['data'];
            if (self::intValue($remote['id'] ?? null) !== $providerId) {
                throw new RuntimeException('The Rebecca subscription could not be verified');
            }
        } else {
            $existing = Rebecca::rebeccaGetUser($config, $username, null, $adminId, $contract);
            if ($existing['status'] === false) {
                if (($existing['code'] ?? '') !== Rebecca::ERR_NOT_FOUND) {
                    throw RebeccaException::fromResult($existing);
                }
                if ($expires <= time()) {
                    throw new RuntimeException('The Rebecca subscription could not be verified');
                }
                $created = Rebecca::rebeccaCreateUser($config, $username, $bytes, $expires, $serviceId, $note, 0, null, true);
                $existing = Rebecca::rebeccaGetUser($config, $username, null, $adminId, $contract);
                if ($existing['status'] === false) {
                    if (($existing['code'] ?? '') === Rebecca::ERR_UNAVAILABLE && $created['status'] === false) {
                        throw RebeccaException::fromResult($created);
                    }
                    throw RebeccaException::fromResult($existing);
                }
            }
            $remote = $existing['data'];
            if (($plan['renewalEnabled'] ?? false) === true) {
                $resolved = Rebecca::rebeccaResolveUserId($config, $username, $adminId);
                if ($resolved['status'] === false) {
                    throw RebeccaException::fromResult($resolved);
                }
                $providerId = (int) $resolved['data'];
                if (self::intValue($remote['id'] ?? null) !== null && self::intValue($remote['id']) !== $providerId) {
                    throw new CheckoutRenewalReview('The Rebecca account ID could not be verified');
                }
            }
        }

        if (($remote['username'] ?? null) !== $username || strtolower((string) ($remote['status'] ?? '')) !== 'active'
            || self::intValue($remote['admin_id'] ?? null) !== $adminId
            || self::intValue($remote['service_id'] ?? null) !== $serviceId
            || self::intValue($remote['data_limit'] ?? null) !== $bytes
            || self::intValue($remote['expire'] ?? null) !== $expires
            || ($remote['note'] ?? '') !== $note
            || ($remote['data_limit_reset_strategy'] ?? '') !== 'no_reset') {
            throw new RuntimeException('The Rebecca subscription could not be verified');
        }
        if (($plan['renewalEnabled'] ?? false) === true) {
            if (!$byId) {
                $resolved = Rebecca::rebeccaResolveUserId($config, $username, $adminId);
                if ($resolved['status'] === false) {
                    throw RebeccaException::fromResult($resolved);
                }
                $providerId = (int) $resolved['data'];
            }
            CheckoutDeliveryIntent::bindProvider($this->pdo, $invoice, (int) $providerId);
        }
        CheckoutSubscriptions::verified($this->pdo, $sellerId, $customerId, $invoice, $remote);
        return CheckoutDelivery::subscriptionUrl($endpoint, Rebecca::rebeccaSubscriptionUrl($remote, $endpoint));
    }

    public function renew(int $sellerId, string $customerId, string $invoice, string $sourceId, array $source, array $plan): string
    {
        [$config, $contract, $remote] = $this->readBound($sellerId, $customerId, $sourceId, $source, $plan, true);
        $panel = $config['panel'];
        $expectedId = (int) $source['provider_user_id'];
        $username = $source['panel_name'] ?? $sourceId;
        $intent = CheckoutRenewals::intent($this->pdo, $invoice, $sourceId, $remote['expire'], $plan['durationDays']);
        $target = (int) $intent['target_expire'];
        if (self::intValue($remote['expire'] ?? null) !== $target) {
            if (self::intValue($remote['expire'] ?? null) !== (int) $intent['before_expire'] || $intent['write_started_at'] !== null) {
                throw new CheckoutRenewalReview('The earlier renewal write requires reconciliation');
            }
            if (!CheckoutRenewals::claimWrite($this->pdo, $invoice)) {
                throw new RuntimeException('Another worker owns the renewal write');
            }
            // Persist the attempt first. Never send another mutation if the first outcome is unknown.
            $update = Rebecca::rebeccaUpdateUser($config, $username, ['expire' => $target], $expectedId, $plan['rebeccaAdminId'], $contract, true);
            if ($update['status'] === false) {
                $code = (string) ($update['code'] ?? '');
                if (in_array($code, [Rebecca::ERR_INSUFFICIENT_ROLE, Rebecca::ERR_INCOMPATIBLE_VERSION,
                    Rebecca::ERR_CAPABILITY_MISSING, Rebecca::ERR_NOT_FOUND, Rebecca::ERR_CONFLICT,
                    Rebecca::ERR_INVALID_REQUEST], true)) {
                    throw RebeccaException::fromResult($update);
                }
            }
            [, $contract, $remote] = $this->readBound($sellerId, $customerId, $sourceId, $source, $plan, true);
            if (self::intValue($remote['expire'] ?? null) !== $target) {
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
        [$config, $contract, $remote] = $this->readBound($seller, $customer, $id, $source, $plan, true);
        $endpoint = $config['panel']['url_panel'];
        $link = static fn ($account) => CheckoutDelivery::subscriptionUrl($endpoint,
            Rebecca::rebeccaSubscriptionUrl($account, $endpoint));
        if ($claim !== null) {
            if ($link($remote) !== $old || self::linkStatus($endpoint, $old) !== 200 || !$claim()) {
                throw new RuntimeException('Transfer requires reconciliation');
            }
            $revoke = Rebecca::rebeccaRevokeSub($config, $source['panel_name'], (int) $source['provider_user_id'], $plan['rebeccaAdminId'], $contract, true);
            if ($revoke['status'] === false && in_array((string) ($revoke['code'] ?? ''), [
                Rebecca::ERR_INSUFFICIENT_ROLE, Rebecca::ERR_INCOMPATIBLE_VERSION, Rebecca::ERR_CAPABILITY_MISSING,
                Rebecca::ERR_NOT_FOUND, Rebecca::ERR_CONFLICT, Rebecca::ERR_INVALID_REQUEST,
            ], true)) {
                throw RebeccaException::fromResult($revoke);
            }
            [, $contract, $remote] = $this->readBound($seller, $customer, $id, $source, $plan, true);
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
        [, $contract, $remote] = $this->readBound($sellerId, $customerId, $sourceId, $source, $plan, false);
        CheckoutSubscriptions::observe($this->pdo, $sellerId, $customerId, $sourceId, $remote);
    }

    private function readBound(int $sellerId, string $customerId, string $sourceId, array $source, array $plan, bool $renewing): array
    {
        $adminId = $plan['rebeccaAdminId'];
        $panel = $this->panel($plan['panelCode'], $sellerId, $adminId);
        $config = ['panel' => $panel, 'api_key' => $panel['api_key'], 'verify_tls' => true];
        $contract = $this->contract($config);
        $byId = ($contract['contract'] ?? '') === Rebecca::CONTRACT_BY_ID;
        $username = $source['panel_name'] ?? $sourceId;
        $binding = self::binding($sellerId, $customerId, substr($source['operation_key'], strlen(CheckoutChannels::PURCHASE_KEY)),
            $username, $panel, $plan);
        if (isset($source['panel_name'])) $binding = hash('sha256', $sourceId . ':' . $binding);
        if (!hash_equals($source['binding'], $binding)) {
            throw new CheckoutRenewalReview('The purchased provider binding changed');
        }

        self::assertAdmin($config, $adminId);
        $expectedId = (int) $source['provider_user_id'];
        $read = Rebecca::rebeccaGetUser($config, $username, $expectedId, $adminId, $contract);
        if ($read['status'] === false) {
            $code = (string) ($read['code'] ?? '');
            if ($code === Rebecca::ERR_NOT_FOUND) {
                throw new CheckoutRenewalReview('The purchased account is missing');
            }
            if (in_array($code, [Rebecca::ERR_IDENTITY_MISMATCH, Rebecca::ERR_CONFLICT], true)) {
                throw new CheckoutRenewalReview('The purchased provider account could not be verified');
            }
            if (in_array($code, [Rebecca::ERR_UNAVAILABLE, Rebecca::ERR_INCOMPLETE_RESPONSE], true)) {
                throw new RebeccaException($code, 'Rebecca read-back is temporarily unavailable', $read['http_code'] ?? null, $read);
            }
            throw RebeccaException::fromResult($read);
        }
        $remote = $read['data'];
        if (($remote['username'] ?? null) !== $username || self::intValue($remote['admin_id'] ?? null) !== $adminId
            || self::intValue($remote['service_id'] ?? null) !== $plan['serviceId']
            || ($remote['note'] ?? null) !== 'yasb-checkout:' . $source['binding']
            || !in_array(strtolower((string) ($remote['status'] ?? '')), $renewing ? ['active', 'expired']
                : ['active', 'expired', 'limited', 'disabled', 'on_hold'], true)
            || self::intValue($remote['expire'] ?? null) === null || self::intValue($remote['expire']) <= 0) {
            throw new CheckoutRenewalReview('The purchased provider account could not be verified');
        }
        if ($byId) {
            if (self::intValue($remote['id'] ?? null) !== $expectedId) {
                throw new CheckoutRenewalReview('The purchased provider account could not be verified');
            }
        } else {
            $resolved = Rebecca::rebeccaResolveUserId($config, $username, $adminId);
            if ($resolved['status'] === false) {
                $code = (string) ($resolved['code'] ?? '');
                if ($code === Rebecca::ERR_NOT_FOUND) {
                    throw new CheckoutRenewalReview('The purchased provider account could not be verified');
                }
                throw new RebeccaException($code, 'Rebecca read-back is temporarily unavailable', $resolved['http_code'] ?? null, $resolved);
            }
            if ((int) $resolved['data'] !== $expectedId) {
                throw new CheckoutRenewalReview('The purchased provider account could not be verified');
            }
            if (self::intValue($remote['id'] ?? null) !== null && self::intValue($remote['id']) !== $expectedId) {
                throw new CheckoutRenewalReview('The purchased provider account could not be verified');
            }
        }
        return [$config, $contract, $remote];
    }

    private function contract(array $config): array
    {
        $result = Rebecca::rebeccaDetectContract($config);
        if (($result['status'] ?? false) === false) {
            throw RebeccaException::fromResult($result);
        }
        return $result;
    }

    private static function assertAdmin(array $config, int $adminId): void
    {
        $result = Rebecca::rebeccaVerifyReseller($config, $adminId);
        if ($result['status'] === false) {
            throw RebeccaException::fromResult($result);
        }
    }

    private static function intValue(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        return is_string($value) && preg_match('/\A[0-9]+\z/D', $value) ? (int) $value : null;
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
}
