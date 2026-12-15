<?php

namespace Faoxima\Services\Panels\Drivers;

use Faoxima\Core\Http\CurlRequest;
use Faoxima\Services\Panels\PanelHttp;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;
use PDO;
use stdClass;

final class Rebecca
{
    public const INVENTORY_PAGE_SIZE = 25;
    public const INVENTORY_MAX_OFFSET = 9975;
    public const INVENTORY_STATUSES = ['active', 'disabled', 'expired', 'limited', 'on_hold', 'deleted'];

    public static function rebeccaGetBaseUrl($panelUrl = null)
{
    return rtrim((string) $panelUrl, '/');
}

    public static function claimTransportAvailable(string $url): bool
    {
        return preg_match('~\Ahttp://127\.0\.0\.1:[1-9][0-9]{0,4}\z~', $url) === 1
            || self::localHttpsResolution($url) !== null;
    }

    /** Explicitly route this configured TLS identity to the local Rebecca listener. */
    private static function localHttpsResolution(string $url): ?string
    {
        $approved = getenv('FAOXIMA_REBECCA_LOCAL_HTTPS_ORIGIN');
        if (!is_string($approved) || $url !== rtrim($approved, '/')
            || filter_var($url, FILTER_VALIDATE_URL) === false
            || preg_match('~\Ahttps://([a-zA-Z0-9.-]+)(?::([1-9][0-9]{0,4}))?((?:/[a-zA-Z0-9._-]+)*)\z~D', $url, $parts) !== 1) {
            return null;
        }
        $host = $parts[1];
        $port = $parts[2] === '' ? 443 : (int) $parts[2];
        $dnsName = filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && preg_match('/(?:\A|\.)[a-z][a-z0-9-]*\z/i', $host) === 1;
        if ($port > 65535 || ($host !== '127.0.0.1' && !$dnsName)
            || array_intersect(['.', '..'], explode('/', $parts[3])) !== []) {
            return null;
        }
        return "$host:$port:127.0.0.1";
    }

    public static function getRebeccaPanelConfig($namePanel, bool $readOnly = false)
{
    $panel = \Faoxima\Core\Database\Db::select("marzban_panel", "*", "name_panel", $namePanel,
        $readOnly ? "fetchAll" : "select", ['cache' => !$readOnly]);
    if ($readOnly) {
        $panel = is_array($panel) && count($panel) === 1 && ($panel[0]['name_panel'] ?? null) === $namePanel ? $panel[0] : null;
    }
    if (!$panel || !is_array($panel) || ($panel['type'] ?? null) !== "rebecca") {
        return [
            'status' => false,
            'msg' => 'Rebecca panel not found'
        ];
    }
    if (empty($panel['api_key'])) {
        return [
            'status' => false,
            'msg' => 'API key is not configured for this Rebecca panel'
        ];
    }
    $baseUrl = self::rebeccaGetBaseUrl($panel['url_panel'] ?? null);
    if ($baseUrl === '') {
        return [
            'status' => false,
            'msg' => 'Rebecca panel URL is not configured'
        ];
    }
    if (!$readOnly && ($panel['url_panel'] ?? '') !== $baseUrl) {
        \Faoxima\Core\Database\Db::update("marzban_panel", "url_panel", $baseUrl, "id", $panel['id']);
    }
    return [
        'status' => true,
        'panel' => array_merge($panel, ['url_panel' => $baseUrl]),
        'api_key' => $panel['api_key']
    ];
}

    public static function rebeccaApiRequest(array $panelConfig, string $method, string $endpoint, $payload = null, bool $asJson = true, bool $redactUrl = false, ?int $timeout = null)
{
    $panel = $panelConfig['panel'];
    $apiKey = $panelConfig['api_key'];
    $baseUrl = self::rebeccaGetBaseUrl($panel['url_panel'] ?? null);
    $url = rtrim($baseUrl, '/') . $endpoint;
    $request = new CurlRequest($url);
    $localHttps = self::localHttpsResolution($baseUrl);
    if ($localHttps !== null) {
        $request->pinLocalHttps($localHttps);
    }
    if ($redactUrl) {
        $request->redactUrl();
    }
    if ($timeout !== null) {
        $request->setTimeout($timeout);
    }
    $headers = [
        'accept: application/json',
        'Authorization: Bearer ' . $apiKey,
    ];
    if ($payload !== null && $asJson) {
        $headers[] = 'Content-Type: application/json';
    }
    $request->setHeaders($headers);

    if ($asJson && $payload !== null && is_array($payload)) {
        $payload = json_encode($payload);
    }

    switch (strtoupper($method)) {
        case 'POST':
            $response = $request->post($payload);
            break;
        case 'PUT':
            $response = $request->put($payload);
            break;
        case 'PATCH':
            $response = $request->PATCH($payload);
            break;
        case 'DELETE':
            $response = $request->delete($payload);
            break;
        default:
            $response = $request->get();
            break;
    }

    return $response;
}

    public static function rebeccaDecodeResponse(array $response, bool $strictJson = false)
{
    if (!empty($response['error'])) {
        return [
            'status' => false,
            'msg' => $response['error']
        ];
    }

    $statusCode = $response['status'] ?? null;
    $decodedBody = [];
    $jsonError = null;
    if (!empty($response['body'])) {
        $decoded = json_decode($response['body'], true);
        if (json_last_error() === JSON_ERROR_NONE) {
            $decodedBody = $decoded;
        } else {
            $jsonError = json_last_error_msg();
        }
    }

    if ($statusCode !== null && $statusCode >= 400) {
        $message = '';
        if (is_array($decodedBody) && isset($decodedBody['message'])) {
            $message = $decodedBody['message'];
        } elseif (is_array($decodedBody) && isset($decodedBody['detail'])) {
            $detail = $decodedBody['detail'];
            $message = is_array($detail) ? json_encode($detail, JSON_UNESCAPED_UNICODE) : $detail;
        } else {
            $message = $statusCode;
        }
        return [
            'status' => false,
            'msg' => $message,
            'http_code' => (int) $statusCode
        ];
    }

    if ($strictJson && ($jsonError !== null || empty($response['body']) || !is_array($decodedBody))) {
        return [
            'status' => false,
            'msg' => $jsonError !== null ? 'Invalid JSON from panel: ' . $jsonError : 'Empty or non-object response from panel',
            'http_code' => $statusCode !== null ? (int) $statusCode : null,
            'invalid_response' => true
        ];
    }

    return [
        'status' => true,
        'data' => $decodedBody,
        'raw' => $response
    ];
}

    private static function invalidReadResponse(?int $code): array
    {
        return [
            'status' => false,
            'msg' => 'Invalid Rebecca read response',
            // Legacy consumers treat http_code=404 as proof that the user is absent.
            'http_code' => $code === 404 ? null : $code,
            'response_http_code' => $code,
            'invalid_response' => true,
        ];
    }

    private static function decodeReadResponse(array $response, callable $matches, bool $userLookup = false): array
    {
        $code = $response['status'] ?? null;
        if (!is_int($code) || $code < 200 || $code > 599) {
            return self::invalidReadResponse(is_int($code) ? $code : null);
        }
        if (!empty($response['errno']) || ($code < 400 && ($code >= 300 || !empty($response['error'])))) {
            return self::invalidReadResponse($code);
        }

        $body = $response['body'] ?? null;
        if ($code >= 400) {
            if ($userLookup && $code === 404) {
                $error = is_string($body) ? json_decode($body) : null;
                $detail = $error instanceof stdClass ? ($error->detail ?? $error->message ?? null) : null;
                if (!empty($response['error']) || !is_string($detail)
                    || preg_match('/\AUser (?:not found|does not exist)[.!]?\z/i', trim($detail)) !== 1) {
                    return self::invalidReadResponse($code);
                }
                return ['status' => false, 'msg' => 'User not found', 'http_code' => 404, 'not_found' => true];
            }
            return ['status' => false, 'msg' => "Rebecca read failed (HTTP $code)", 'http_code' => $code];
        }

        // Validate JSON object and list types before the associative decode flattens them.
        $object = is_string($body) ? json_decode($body) : null;
        if (!$object instanceof stdClass || !$matches($object)) {
            return self::invalidReadResponse($code);
        }
        return ['status' => true, 'data' => json_decode($body, true), 'raw' => $response];
    }

    private static function userRowIsValid(stdClass $user): bool
    {
        return is_string($user->username ?? null) && trim($user->username) !== ''
            && is_string($user->status ?? null)
            && in_array(strtolower($user->status), ['active', 'disabled', 'expired', 'limited', 'on_hold', 'deleted'], true);
    }

    private static function decodeSystemResponse(array $response): array
    {
        return self::decodeReadResponse($response, static function (stdClass $body): bool {
            if (!(is_string($body->version ?? null) && trim($body->version) !== '') && !isset($body->total_user)) {
                return false;
            }
            foreach (['total_user', 'online_users', 'users_active', 'users_expired', 'users_limited', 'users_disabled',
                'cpu_usage', 'uptime_seconds', 'incoming_bandwidth', 'outgoing_bandwidth'] as $name) {
                if (isset($body->$name) && (!is_numeric($body->$name) || !is_finite((float) $body->$name) || $body->$name < 0)) {
                    return false;
                }
            }
            foreach (['memory', 'disk'] as $name) {
                $metric = $body->$name ?? null;
                if ($metric === null) {
                    continue;
                }
                if (!$metric instanceof stdClass) {
                    return false;
                }
                foreach ([$metric->current ?? null, $metric->total ?? null] as $value) {
                    if ($value !== null && (!is_numeric($value) || !is_finite((float) $value) || $value < 0)) {
                        return false;
                    }
                }
            }
            return !isset($body->version) || is_string($body->version);
        });
    }

    public static function rebeccaTestConnection($baseUrl, $apiKey, bool $requireJson = false)
{
    $apiKey = trim((string) $apiKey);
    $normalizedBaseUrl = self::rebeccaGetBaseUrl($baseUrl);

    if ($apiKey === '') {
        return ['status' => false, 'msg' => 'Rebecca API key is missing'];
    }
    if ($normalizedBaseUrl === '') {
        return ['status' => false, 'msg' => 'Rebecca panel URL is missing'];
    }

    $panelConfig = [
        'status' => true,
        'panel' => [
            'type' => 'rebecca',
            'url_panel' => $normalizedBaseUrl,
            'api_key' => $apiKey,
        ],
        'api_key' => $apiKey,
    ];

    $response = self::rebeccaApiRequest($panelConfig, 'GET', '/api/system', redactUrl: $requireJson, timeout: $requireJson ? 8 : null);
    $decoded = self::decodeSystemResponse($response);

    if ($decoded['status'] === false) {
        return $decoded + ['response' => $response];
    }

    return [
        'status' => true,
        'msg' => 'Rebecca connection succeeded',
        'data' => $decoded['data'],
        'response' => $response,
        'panel_config' => $panelConfig,
    ];
}

    public static function rebeccaGetServices($namePanelOrConfig, $offset = null, $limit = null)
{
    $config = is_array($namePanelOrConfig) ? $namePanelOrConfig : self::getRebeccaPanelConfig($namePanelOrConfig);
    if ($config['status'] === false) {
        return $config;
    }
    $endpoint = '/api/v2/services';
    $paginated = $offset !== null && $limit !== null;
    if ($paginated) {
        $endpoint .= '?' . http_build_query(['offset' => max(0, intval($offset)), 'limit' => max(1, intval($limit))]);
    }
    $response = self::rebeccaApiRequest($config, 'GET', $endpoint);
    $decoded = self::rebeccaDecodeResponse($response, $paginated);
    if ($decoded['status'] === false) {
        return $decoded;
    }
    $services = $decoded['data'];
    if (isset($services['services']) && is_array($services['services'])) {
        $services = $services['services'];
    } elseif (isset($services['items']) && is_array($services['items'])) {
        $services = $services['items'];
    }
    if (!is_array($services) || ($paginated && !array_is_list($services))) {
        return ['status' => false, 'msg' => 'Invalid services response from Rebecca'];
    }
    return ['status' => true, 'services' => $services];
}

    public static function rebeccaGetServicePage($namePanelOrConfig, $page = 1, $perPage = 5)
{
    $page = max(1, intval($page));
    $perPage = max(1, intval($perPage));
    $offset = ($page - 1) * $perPage;
    $config = is_array($namePanelOrConfig) ? $namePanelOrConfig : self::getRebeccaPanelConfig($namePanelOrConfig);
    $result = self::rebeccaGetServices($config, $offset, $perPage);
    if ($result['status'] === false) {
        return $result;
    }
    $hasNext = false;
    if (count($result['services']) === $perPage) {
        $next = self::rebeccaGetServices($config, $offset + $perPage, 1);
        if ($next['status'] === false) {
            return $next;
        }
        $hasNext = count($next['services']) > 0;
    }
    return array_merge($result, ['page' => $page, 'has_next' => $hasNext]);
}

    public static function rebeccaServiceLabel(array $service)
{
    $idValue = $service['id'] ?? ($service['service_id'] ?? '?');
    $id = is_numeric($idValue) ? intval($idValue) : $idValue;
    foreach (['name', 'title', 'remark'] as $key) {
        if (!empty($service[$key]) && is_string($service[$key])) {
            $label = trim($service[$key]);
            if ($label !== '') {
                return $label;
            }
        }
    }
    return "service-{$id}";
}

    public static function rebeccaUsableServices(array $services)
{
    $usable = [];
    foreach ($services as $serviceRow) {
        if (!is_array($serviceRow) || !isset($serviceRow['id']) || !is_numeric($serviceRow['id']) || intval($serviceRow['id']) <= 0) {
            continue;
        }
        $usable[intval($serviceRow['id'])] = $serviceRow;
    }
    return array_values($usable);
}

    public static function rebeccaBuildServiceKeyboard(array $services, $currentServiceId, $page = 1, $perPage = 5, $hasNext = null)
{
    $usable = self::rebeccaUsableServices($services);
    $total = count($usable);
    if ($total === 0 && ($hasNext === null || intval($page) <= 1)) {
        return null;
    }
    $perPage = max(1, intval($perPage));
    $pages = $hasNext === null ? (int) ceil($total / $perPage) : null;
    $page = max(1, intval($page));
    if ($pages !== null) {
        $page = min($page, $pages);
    }
    $currentServiceId = trim((string) $currentServiceId);
    $rows = [];
    $visible = $hasNext === null ? array_slice($usable, ($page - 1) * $perPage, $perPage) : $usable;
    foreach ($visible as $serviceRow) {
        $serviceId = (string) intval($serviceRow['id']);
        $checkIcon = ($currentServiceId === $serviceId) ? '✅' : '❌';
        $callback = 'rebeccasetservice#' . $serviceId;
        if ($hasNext !== null || $pages > 1) {
            $callback .= '#' . $page;
        }
        $rows[] = [[
            'text' => self::rebeccaServiceLabel($serviceRow) . " {$checkIcon}",
            'callback_data' => $callback,
        ]];
    }
    if ($hasNext !== null || $pages > 1) {
        $nav = [];
        if ($page > 1) {
            $nav[] = ['text' => '◀️ قبلی', 'callback_data' => 'rebeccaservicepage#' . ($page - 1)];
        }
        $nav[] = ['text' => $pages === null ? (string) $page : "{$page} / {$pages}", 'callback_data' => 'rebeccaservicenoop'];
        if ($hasNext === null ? $page < $pages : $hasNext) {
            $nav[] = ['text' => 'بعدی ▶️', 'callback_data' => 'rebeccaservicepage#' . ($page + 1)];
        }
        $rows[] = $nav;
    }
    return [
        'keyboard' => json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE),
        'page' => $page,
        'pages' => $pages,
        'ids' => array_map(function ($row) {
            return (string) intval($row['id']);
        }, $usable),
    ];
}

    public static function rebeccaResolveServiceId($namePanel, $serviceValue = null)
{
    $serviceValue = is_string($serviceValue) ? trim($serviceValue) : $serviceValue;
    if (is_numeric($serviceValue) && intval($serviceValue) > 0) {
        return ['status' => true, 'service_id' => intval($serviceValue)];
    }
    $servicesResponse = self::rebeccaGetServices($namePanel);
    if ($servicesResponse['status'] === false) {
        return $servicesResponse;
    }
    $services = $servicesResponse['services'];
    if (empty($services) || !isset($services[0]['id'])) {
        return ['status' => false, 'msg' => 'No services available on Rebecca panel'];
    }
    return ['status' => true, 'service_id' => intval($services[0]['id'])];
}

    public static function rebeccaNormalizeExpire($timestamp)
{
    $timestamp = intval($timestamp);
    if ($timestamp <= 0) {
        return time() + (86400 * 365 * 10);
    }
    if ($timestamp <= time()) {
        return time() + 300;
    }
    return $timestamp;
}

    public static function rebeccaCreateUser($namePanel, string $username, int $dataLimitBytes, int $expireTs, $serviceValue, $note = '', int $ipLimit = 0, ?int $onHoldExpireDurationSeconds = null, bool $strictJson = false)
{
    $config = self::getRebeccaPanelConfig($namePanel);
    if ($config['status'] === false) {
        return $config;
    }
    $serviceResult = self::rebeccaResolveServiceId($namePanel, $serviceValue);
    if ($serviceResult['status'] === false) {
        return $serviceResult;
    }
    $payload = [
        "username" => $username,
        "data_limit" => $dataLimitBytes,
        "service_id" => $serviceResult['service_id'],
        "note" => (string) $note,
        "ip_limit" => max(0, $ipLimit),
    ];
    if ($onHoldExpireDurationSeconds !== null && $onHoldExpireDurationSeconds > 0) {
        $payload["status"] = "on_hold";
        $payload["on_hold_expire_duration"] = $onHoldExpireDurationSeconds;
    } else {
        $payload["expire"] = self::rebeccaNormalizeExpire($expireTs);
    }
    $response = self::rebeccaApiRequest($config, 'POST', '/api/v2/users', $payload);
    return self::rebeccaDecodeResponse($response, $strictJson);
}

    public static function rebeccaSubscriptionUrl(array $user, string $baseUrl): string
    {
        foreach ([$user['subscription_url'] ?? null, $user['subscription_urls']['username-key'] ?? null] as $link) {
            if (!is_string($link) || $link === '' || preg_match('/[\s\x00-\x1f\x7f]/', $link) || str_contains($link, '\\')) {
                continue;
            }
            $parts = parse_url($link);
            if ($parts === false) {
                continue;
            }
            $relative = !isset($parts['scheme']) && !isset($parts['host']);
            if ($relative && (str_starts_with($link, '//')
                || (trim($parts['path'] ?? '', '/') === '' && ($parts['query'] ?? '') === ''))) {
                continue;
            }
            $url = $relative ? rtrim($baseUrl, '/') . '/' . ltrim($link, '/') : $link;
            if (\Faoxima\Services\Delivery\ServiceDelivery::rxValidSubscriptionUrl($url)) {
                return $url;
            }
        }
        return '';
    }

    public static function rebeccaGetUser($namePanel, string $username)
{
    $config = self::getRebeccaPanelConfig($namePanel);
    if ($config['status'] === false) {
        return $config;
    }
    $encodedUsername = urlencode($username);
    $response = self::rebeccaApiRequest($config, 'GET', "/api/user/{$encodedUsername}");
    $decoded = self::decodeReadResponse($response, static fn (stdClass $user): bool =>
        self::userRowIsValid($user) && $user->username === $username, userLookup: true);
    if ($decoded['status']) {
        $usage = $decoded['data']['used_traffic'] ?? null;
        // Rebecca returns zero both for real zero and for traffic masked by permissions.
        $decoded['usage_bytes'] = is_int($usage) && $usage > 0 ? $usage : null;
    }
    return $decoded;
}

    public static function canonicalUserId(mixed $value): ?string
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }
        $id = (string) $value;
        return preg_match('/\A[1-9][0-9]{0,18}\z/', $id) && (strlen($id) < 19 || strcmp($id, '9223372036854775807') <= 0)
            ? $id : null;
    }

    /** Rebecca's legacy-name endpoint directs callers to the stable ID after a reassignment. */
    public static function isUsernameReassigned(?int $status, mixed $body): bool
    {
        return $status === 409 && $body instanceof stdClass
            && get_object_vars($body) === ['detail' => 'Username has been reassigned. Use the user ID.'];
    }

    public static function rebeccaGetUserById(string $namePanel, mixed $id, ?array $localPanel = null): array
    {
        if (!is_string($id) || self::canonicalUserId($id) === null) {
            return ['status' => false, 'msg' => 'Invalid Rebecca user ID'];
        }
        $config = self::getRebeccaPanelConfig($namePanel, readOnly: true);
        if (!$config['status'] || ($localPanel !== null && !self::sameLocalPanel($config, $localPanel))) {
            return ['status' => false, 'msg' => 'Rebecca panel configuration unavailable'];
        }
        $decoded = self::readById($config, '/api/users/by-id/' . $id, $id);
        if ($decoded['status']) {
            $decoded['user_id'] = $id;
        }
        return $decoded;
    }

    /** Observe a local binding on the exact ID regardless of what other aliases the panel exposes. */
    public static function rebeccaObserveBoundUser(string $namePanel, string $id, string $username, ?array $localPanel = null): ?array
    {
        if (!self::validUsername($username)) {
            return null;
        }
        $result = self::rebeccaGetUserById($namePanel, $id, $localPanel);
        return self::provesAccount($result, $username) ? $result['data'] : null;
    }

    private static function readById(array $config, string $path, string $id): array
    {
        return self::decodeReadResponse(self::rebeccaApiRequest($config, 'GET', $path, redactUrl: true),
            static fn (stdClass $user): bool => self::matchesById($user, $id), userLookup: true);
    }

    private static function matchesById(stdClass $user, string $id): bool
    {
        return self::userRowIsValid($user) && self::validUsername($user->username)
            && self::canonicalUserId($user->id ?? null) === $id;
    }

    private static function validUsername(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-zA-Z0-9._@-]{3,32}\z/', $value) === 1;
    }

    public static function validInventoryPanelCode(string $code): bool
    {
        return preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $code) === 1;
    }

    private static function inventoryConfig(PDO $pdo, string $code): ?array
    {
        if (!self::validInventoryPanelCode($code)) {
            return null;
        }
        $stmt = $pdo->prepare('SELECT id, code_panel, name_panel, url_panel, api_key, type, status FROM marzban_panel
            WHERE LOWER(code_panel)=LOWER(?) LIMIT 2');
        if ($stmt === false || !$stmt->execute([$code])) return null;
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $panel = $rows[0] ?? null;
        if (count($rows) !== 1 || $panel['code_panel'] !== $code || $panel['type'] !== 'rebecca'
            || $panel['status'] !== 'active' || !is_string($panel['name_panel']) || trim($panel['name_panel']) === ''
            || strlen($panel['name_panel']) > 1020 || preg_match('/[\x00-\x1f\x7f]/', $panel['name_panel'])
            || !is_string($panel['url_panel'])) {
            return null;
        }
        $panel['url_panel'] = self::rebeccaGetBaseUrl($panel['url_panel']);
        $config = ['panel' => $panel, 'api_key' => $panel['api_key']];
        if (!self::authenticatedMutationOrigin($config)) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT id FROM marzban_panel WHERE id<>? AND
            (LOWER(name_panel)=LOWER(?) OR (type='rebecca' AND LOWER(TRIM(TRAILING '/' FROM url_panel))=LOWER(?))) LIMIT 1");
        if ($stmt === false || !$stmt->execute([$panel['id'], $panel['name_panel'], $panel['url_panel']])
            || $stmt->fetchColumn() !== false) {
            return null;
        }
        return $config;
    }

    /** One authenticated read, with a projection containing neither configuration nor delivery data. */
    public static function rebeccaInventoryPage(PDO $pdo, string $panelCode, int $offset = 0, int $limit = self::INVENTORY_PAGE_SIZE): array
    {
        if ($offset < 0 || $offset > self::INVENTORY_MAX_OFFSET || $limit < 1 || $limit > self::INVENTORY_PAGE_SIZE) {
            return ['ok' => false, 'reason' => 'invalid_page'];
        }
        $config = self::inventoryConfig($pdo, $panelCode);
        if ($config === null) return ['ok' => false, 'reason' => 'panel_unavailable'];
        $endpoint = '/api/users?limit=' . $limit . '&offset=' . $offset . '&links=false&sort=username';
        $status = null;
        $response = self::inventoryResponse($config, $endpoint, $status);
        $users = $response->users ?? null;
        $total = $response->total ?? null;
        if ($status !== 200 || !is_int($total) || $total < 0 || !is_array($users)
            || count($users) !== min($limit, max(0, $total - $offset))) {
            return ['ok' => false, 'reason' => 'provider_unavailable'];
        }
        $accounts = [];
        foreach ($users as $user) {
            $row = self::inventoryAccountFields($user);
            if ($row === null) return ['ok' => false, 'reason' => 'provider_unavailable'];
            $accounts[] = $row;
        }
        return ['ok' => true, 'panel_code' => $panelCode, 'panel_name' => $config['panel']['name_panel'],
            'offset' => $offset, 'limit' => $limit, 'total' => $total, 'accounts' => $accounts];
    }

    public static function rebeccaInventoryAccount(PDO $pdo, string $panelCode, string $id): array
    {
        if (self::canonicalUserId($id) !== $id) return ['ok' => false, 'reason' => 'invalid_id'];
        $config = self::inventoryConfig($pdo, $panelCode);
        if ($config === null) return ['ok' => false, 'reason' => 'panel_unavailable'];
        $status = null;
        $response = self::inventoryResponse($config, '/api/users/by-id/' . $id, $status);
        $message = $response->detail ?? $response->message ?? null;
        if ($status === 404 && is_string($message) && preg_match('/\AUser (?:not found|does not exist)[.!]?\z/i', trim($message)) === 1) {
            return ['ok' => false, 'reason' => 'account_missing'];
        }
        $row = $status === 200 ? self::inventoryAccountFields($response) : null;
        if ($row === null || $row['id'] !== $id) return ['ok' => false, 'reason' => 'provider_unavailable'];
        return ['ok' => true, 'panel_code' => $panelCode, 'panel_name' => $config['panel']['name_panel'], 'accounts' => [$row]];
    }

    /** Resolve the same stable scope for local evidence without calling Rebecca. */
    public static function rebeccaInventoryScope(PDO $pdo, string $panelCode): ?array
    {
        $config = self::inventoryConfig($pdo, $panelCode);
        return $config === null ? null : ['panel_code' => $panelCode, 'panel_name' => $config['panel']['name_panel']];
    }

    private static function inventoryResponse(array $config, string $path, ?int &$status = null): ?stdClass
    {
        $body = '';
        $curl = curl_init($config['panel']['url_panel'] . $path);
        if ($curl === false) return null;
        try {
            if (!curl_setopt_array($curl, [
                CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $config['api_key']],
                CURLOPT_CONNECTTIMEOUT => PanelHttp::faoxima_panel_connect_timeout(2),
                CURLOPT_TIMEOUT => 2,
                CURLOPT_ENCODING => '',
                CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > 1048576) return 0;
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ] + PanelHttp::faoxima_curl_tls_options())) return null;
            if (function_exists('faoxima_apply_curl_proxy')) faoxima_apply_curl_proxy($curl, 'panel');
            curl_setopt($curl, CURLOPT_FOLLOWLOCATION, false);
            curl_setopt($curl, CURLOPT_HTTPGET, true);
            if (curl_exec($curl) !== true) return null;
            $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        } finally {
            curl_close($curl);
        }
        if ($status !== 200 && $status !== 404) {
            return null;
        }
        $value = json_decode($body, false, 32, JSON_BIGINT_AS_STRING);
        return $value instanceof stdClass ? $value : null;
    }

    private static function inventoryAccountFields(mixed $row): ?array
    {
        if (!$row instanceof stdClass || !self::validUsername($row->username ?? null)
            || !in_array($row->status ?? null, self::INVENTORY_STATUSES, true)) {
            return null;
        }
        $id = self::canonicalUserId($row->id ?? null);
        return $id === null ? null : ['id' => $id, 'username' => $row->username, 'status' => $row->status];
    }

    /** Update renewal terms without accepting names, credentials or other account changes. */
    public static function rebeccaUpdateUserById(string $namePanel, mixed $id, mixed $username, array $changes,
        ?array $localPanel = null): array
    {
        if ($changes === [] || array_diff_key($changes, array_flip(['data_limit', 'expire', 'status', 'on_hold_expire_duration']))) {
            return self::mutationOutcome('rejected', 'invalid_update');
        }
        foreach (['data_limit', 'expire'] as $field) {
            $value = $changes[$field] ?? null;
            if ($value !== null && (!is_int($value) || $value < 0)) {
                return self::mutationOutcome('rejected', 'invalid_update');
            }
        }
        $status = $changes['status'] ?? '';
        $onHold = $status === 'on_hold';
        $duration = $changes['on_hold_expire_duration'] ?? null;
        if ((array_key_exists('status', $changes) && !in_array($changes['status'], ['active', 'disabled', 'on_hold'], true))
            || ($onHold && (!is_int($duration) || $duration <= 0 || !array_key_exists('expire', $changes) || ($changes['expire'] ?? 0) !== 0))
            || (!$onHold && array_key_exists('on_hold_expire_duration', $changes))) {
            return self::mutationOutcome('rejected', 'invalid_update');
        }
        // The pinned provider stores zero and null quota/expiry as null.
        $expected = $changes;
        foreach (['data_limit', 'expire'] as $field) {
            if (($expected[$field] ?? null) === 0) {
                $expected[$field] = null;
            }
        }
        return self::mutateById($namePanel, $id, $username, 'PUT', '', $changes, $expected, $localPanel);
    }

    public static function rebeccaResetUsageById(string $namePanel, mixed $id, mixed $username, ?array $localPanel = null): array
    {
        return self::mutateById($namePanel, $id, $username, 'POST', '/reset', null, ['used_traffic' => 0], $localPanel);
    }

    public static function rebeccaRenameUserById(string $namePanel, mixed $id, mixed $oldUsername, mixed $newUsername,
        ?array $localPanel = null): array
    {
        if (!self::validUsername($newUsername) || $oldUsername === $newUsername) {
            return self::mutationOutcome('rejected', 'invalid_username');
        }
        return self::mutateById($namePanel, $id, $oldUsername, 'PATCH', '', ['username' => $newUsername], [], $localPanel);
    }

    private static function mutateById(
        string $namePanel, mixed $id, mixed $username, string $method, string $suffix, ?array $payload, array $expected,
        ?array $localPanel
    ): array {
        if (!is_string($id) || self::canonicalUserId($id) === null) {
            return self::mutationOutcome('rejected', 'invalid_id');
        }
        if (!self::validUsername($username)) {
            return self::mutationOutcome('rejected', 'invalid_username');
        }
        $config = self::getRebeccaPanelConfig($namePanel, readOnly: true);
        if (!$config['status'] || !self::authenticatedMutationOrigin($config)
            || ($localPanel !== null && !self::sameLocalPanel($config, $localPanel))) {
            return self::mutationOutcome('rejected', 'panel_unavailable');
        }

        $path = '/api/users/by-id/' . $id;
        $before = self::readById($config, $path, $id);
        if (!self::provesAccount($before, $username)) {
            return self::mutationOutcome('rejected', 'account_unverified');
        }
        $lifetime = null;
        if ($suffix === '/reset') {
            $used = $before['data']['used_traffic'] ?? null;
            $lifetime = $before['data']['lifetime_used_traffic'] ?? null;
            // Zero on the wire can be masking. An observable positive counter is needed before writing.
            if (!is_int($used) || $used <= 0 || !is_int($lifetime) || $lifetime < $used) {
                return self::mutationOutcome('rejected', 'usage_unverified');
            }
        }

        $targetName = $payload['username'] ?? $username;
        $write = self::rebeccaApiRequest($config, $method, $path . $suffix, $payload, redactUrl: true);
        $code = $write['status'] ?? null;
        $rejection = self::mutationRejection($write, $method === 'PATCH');
        if ($rejection !== null) {
            return self::mutationOutcome('rejected', $rejection, $code);
        }
        $ack = self::decodeReadResponse($write, static fn (stdClass $user): bool => self::matchesById($user, $id));
        if (!self::provesAccount($ack, $targetName)) {
            return self::mutationOutcome('uncertain', 'write_unconfirmed', $code);
        }
        $after = self::readById($config, $path, $id);
        if (!self::provesAccount($after, $targetName)) {
            return self::mutationOutcome('uncertain', 'postcondition_unverified', $code);
        }
        $data = $after['data'];
        foreach ($expected as $field => $value) {
            if (!array_key_exists($field, $data) || $data[$field] !== $value) {
                return self::mutationOutcome('uncertain', 'postcondition_unverified', $code);
            }
        }
        if ($lifetime !== null && (!is_int($data['lifetime_used_traffic'] ?? null) || $data['lifetime_used_traffic'] < $lifetime)) {
            return self::mutationOutcome('uncertain', 'postcondition_unverified', $code);
        }
        $account = [
            'id' => $id,
            'username' => $data['username'],
            'status' => $data['status'],
            'subscription_url' => self::rebeccaSubscriptionUrl($data, $config['panel']['url_panel']) ?: null,
        ] + array_intersect_key($data, $expected);
        return self::mutationOutcome('confirmed', null, $code, $account);
    }

    private static function provesAccount(array $result, string $username): bool
    {
        return $result['status'] && ($result['raw']['status'] ?? null) === 200
            && $result['data']['username'] === $username && strtolower($result['data']['status']) !== 'deleted';
    }

    private static function sameLocalPanel(array $config, array $expected): bool
    {
        $panel = $config['panel'];
        $url = $panel['url_panel'];
        return $url === self::rebeccaGetBaseUrl($expected['url_panel']) && self::claimTransportAvailable($url)
            && (string) $panel['id'] === (string) $expected['id'] && $panel['code_panel'] === $expected['code_panel']
            && $panel['name_panel'] === $expected['name_panel'] && $config['api_key'] === $expected['api_key'];
    }

    private static function authenticatedMutationOrigin(array $config): bool
    {
        $url = $config['panel']['url_panel'];
        $key = $config['api_key'];
        if (!is_string($key) || !preg_match('/\A[\x21-\x7e]+\z/', $key)
            || preg_match('/[\x00-\x20\x7f]/', $url) || str_contains($url, '\\')
            || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);
        if (!$parts || array_intersect_key($parts, array_flip(['user', 'pass', 'query', 'fragment']))) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme === 'http') {
            return ($parts['host'] ?? null) === '127.0.0.1';
        }
        $tls = PanelHttp::faoxima_curl_tls_options();
        return $scheme === 'https' && (self::localHttpsResolution($url) !== null
            || ($tls[CURLOPT_SSL_VERIFYPEER] === true && $tls[CURLOPT_SSL_VERIFYHOST] === 2));
    }

    private static function mutationRejection(array $response, bool $rename): ?string
    {
        $body = $response['body'] ?? null;
        if (!empty($response['error']) || !empty($response['errno']) || !is_string($body)) {
            return null;
        }
        $error = json_decode($body, true);
        if (!is_array($error) || count($error) !== 1) {
            return null;
        }
        // Only pinned provider errors emitted before commit establish rejection.
        return match ([$response['status'] ?? null, $error['detail'] ?? null]) {
            [400, 'invalid request body'] => 'invalid_request',
            [401, 'missing admin context'], [403, "You're not allowed"] => 'permission_denied',
            [404, 'User not found'] => 'account_absent',
            [409, 'User username already exists'] => $rename ? 'username_conflict' : null,
            default => null,
        };
    }

    private static function mutationOutcome(string $state, ?string $reason, ?int $code = null, ?array $account = null): array
    {
        return ['state' => $state, 'reason' => $reason, 'http_code' => $code === 0 ? null : $code, 'account' => $account];
    }

    public static function rebeccaExactAccountId(string $namePanel, string $username): ?string
    {
        $config = self::getRebeccaPanelConfig($namePanel, readOnly: true);
        if (!$config['status']) {
            return null;
        }
        // A one-row limit by itself could hide another match or a case alias.
        $endpoint = '/api/users?limit=2&links=false&username=' . rawurlencode($username) . '&offset=0';
        $response = self::rebeccaApiRequest($config, 'GET', $endpoint, redactUrl: true, timeout: 2);
        $decoded = self::decodeReadResponse($response, static function (stdClass $body) use ($username): bool {
            $users = $body->users ?? null;
            if (($body->total ?? null) !== 1 || !is_array($users) || count($users) !== 1 || !$users[0] instanceof stdClass) {
                return false;
            }
            return self::userRowIsValid($users[0]) && $users[0]->username === $username
                && strtolower($users[0]->status) !== 'deleted' && self::canonicalUserId($users[0]->id ?? null) !== null;
        });
        return $decoded['status'] ? (string) $decoded['data']['users'][0]['id'] : null;
    }

    public static function rebeccaListUsers(string $namePanel, array $usernames = [], ?string $search = null, bool $links = false): iterable
    {
        $config = self::getRebeccaPanelConfig($namePanel);
        if (!$config['status'] || ($usernames === [] && $search === null)) {
            return;
        }
        $limit = $search === null ? count($usernames) : 50;
        $params = ['limit=' . $limit, 'links=' . ($links ? 'true' : 'false')];
        if ($search !== null) {
            $params[] = 'search=' . rawurlencode($search);
            $params[] = 'match_whole_word=true';
        }
        foreach ($usernames as $username) {
            $params[] = 'username=' . rawurlencode($username);
        }
        $endpoint = '/api/users?' . implode('&', $params);
        $offset = 0;
        do {
            // Account IDs are supplementary on service lists. Let the list render even if the panel is slow.
            $response = self::rebeccaDecodeResponse(self::rebeccaApiRequest(
                $config, 'GET', $endpoint . '&offset=' . $offset, redactUrl: true, timeout: 2
            ), true);
            $users = $response['data']['users'] ?? [];
            if (!is_array($users) || $users === []) {
                return;
            }
            foreach ($users as $user) {
                if (is_array($user)) {
                    yield $user;
                }
            }
            $offset += count($users);
        } while ($search !== null && $offset < min(150, (int) ($response['data']['total'] ?? 0)));
    }

    public static function rebeccaGetOnHoldUsers($namePanel)
{
    $config = self::getRebeccaPanelConfig($namePanel);
    if ($config['status'] === false) {
        return $config;
    }
    $response = self::rebeccaApiRequest($config, 'GET', '/api/users?status=on_hold&limit=200');
    $decoded = self::decodeReadResponse($response, static function (stdClass $body): bool {
        if (!is_array($body->users ?? null)) {
            return false;
        }
        foreach ($body->users as $user) {
            if (!$user instanceof stdClass || !self::userRowIsValid($user)) {
                return false;
            }
        }
        return true;
    });
    return $decoded['status'] ? ['status' => true, 'users' => $decoded['data']['users']] : $decoded;
}

    public static function rebeccaUpdateUser($namePanel, string $username, array $payload)
{
    $config = self::getRebeccaPanelConfig($namePanel);
    if ($config['status'] === false) {
        return $config;
    }
    if (isset($payload['expire'])) {
        $payload['expire'] = self::rebeccaNormalizeExpire($payload['expire']);
    }
    $encodedUsername = urlencode($username);
    $response = self::rebeccaApiRequest($config, 'PUT', "/api/v2/users/{$encodedUsername}", $payload);
    return self::rebeccaDecodeResponse($response);
}

    public static function rebeccaRemoveUser($namePanel, string $username)
{
    $config = self::getRebeccaPanelConfig($namePanel);
    if ($config['status'] === false) {
        return $config;
    }
    $encodedUsername = urlencode($username);
    $response = self::rebeccaApiRequest($config, 'DELETE', "/api/user/{$encodedUsername}");
    return self::rebeccaDecodeResponse($response);
}

    public static function rebeccaGetUserUsage($namePanel, string $username)
{
    $config = self::getRebeccaPanelConfig($namePanel);
    if ($config['status'] === false) {
        return $config;
    }
    $encodedUsername = urlencode($username);
    $response = self::rebeccaApiRequest($config, 'GET', "/api/user/{$encodedUsername}/usage");
    return self::rebeccaDecodeResponse($response);
}

    public static function rebeccaResetUsage($namePanel, string $username)
{
    $config = self::getRebeccaPanelConfig($namePanel);
    if ($config['status'] === false) {
        return $config;
    }
    $encodedUsername = urlencode($username);
    $response = self::rebeccaApiRequest($config, 'POST', "/api/user/{$encodedUsername}/reset");
    return self::rebeccaDecodeResponse($response);
}

    public static function rebeccaRevokeSub($namePanel, string $username)
{
    $config = self::getRebeccaPanelConfig($namePanel);
    if ($config['status'] === false) {
        return $config;
    }
    $encodedUsername = urlencode($username);
    $response = self::rebeccaApiRequest($config, 'POST', "/api/user/{$encodedUsername}/revoke_sub");
    return self::rebeccaDecodeResponse($response);
}

    public static function rebeccaChangeStatus($namePanel, string $username, bool $enable)
{
    $status = $enable ? 'active' : 'disabled';
    return self::rebeccaUpdateUser($namePanel, $username, ['status' => $status]);
}

    public static function rebeccaSystemStats($namePanel)
{
    $config = self::getRebeccaPanelConfig($namePanel);
    if ($config['status'] === false) {
        return $config;
    }
    $response = self::rebeccaApiRequest($config, 'GET', '/api/system');
    return self::decodeSystemResponse($response);
}

    public static function rebeccaListNodes($namePanel)
{
    $config = self::getRebeccaPanelConfig($namePanel);
    if ($config['status'] === false) {
        return $config;
    }
    $response = self::rebeccaApiRequest($config, 'GET', '/api/nodes');
    return self::rebeccaDecodeResponse($response);
}

    public static function rebeccaGetSubInfo($namePanel, string $username, string $credentialKey)
{
    $config = self::getRebeccaPanelConfig($namePanel);
    if ($config['status'] === false) {
        return $config;
    }
    $encodedUsername = urlencode($username);
    $encodedKey = urlencode($credentialKey);
    $response = self::rebeccaApiRequest($config, 'GET', "/sub/{$encodedUsername}/{$encodedKey}/info");
    return self::rebeccaDecodeResponse($response, true);
}

    public static function rebeccaFormatConnectionInfoBlock(string $title, array $fields)
{
    $lines = [$title];
    foreach ($fields as $label => $value) {
        if ($value === null || $value === '') {
            continue;
        }
        $lines[] = "{$label}: {$value}";
    }
    return implode("\n", $lines);
}

    public static function rebeccaBuildExtraProtocolLinks(array $subInfo)
{
    $links = [];

    $anyconnect = is_array($subInfo['anyconnect'] ?? null) ? $subInfo['anyconnect'] : [];
    foreach ($anyconnect as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $remark = (string) ($entry['remark'] ?? 'AnyConnect');
        $links[] = self::rebeccaFormatConnectionInfoBlock($remark, [
            'Protocol' => 'AnyConnect',
            'Server' => $entry['address'] ?? ($entry['server'] ?? ''),
            'Port' => $entry['port'] ?? '',
            'Username' => $entry['username'] ?? '',
            'Password' => $entry['password'] ?? '',
        ]);
    }

    $l2tp = is_array($subInfo['l2tp'] ?? null) ? $subInfo['l2tp'] : [];
    foreach ($l2tp as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $remark = (string) ($entry['remark'] ?? 'L2TP/IPsec');
        $links[] = self::rebeccaFormatConnectionInfoBlock($remark, [
            'Protocol' => 'L2TP/IPsec',
            'Server' => $entry['address'] ?? ($entry['server'] ?? ''),
            'Port' => $entry['port'] ?? '',
            'Username' => $entry['username'] ?? '',
            'Password' => $entry['password'] ?? '',
            'IPsec PSK' => $entry['ipsec_psk'] ?? '',
        ]);
    }

    $ikev2 = is_array($subInfo['ikev2'] ?? null) ? $subInfo['ikev2'] : [];
    foreach ($ikev2 as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $remark = (string) ($entry['remark'] ?? 'IKEv2');
        $links[] = self::rebeccaFormatConnectionInfoBlock($remark, [
            'Protocol' => 'IKEv2',
            'Server' => $entry['address'] ?? ($entry['server'] ?? ''),
            'Port' => $entry['port'] ?? '',
            'Username' => $entry['username'] ?? '',
            'Password' => $entry['password'] ?? '',
        ]);
    }

    $pptp = is_array($subInfo['pptp'] ?? null) ? $subInfo['pptp'] : [];
    foreach ($pptp as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $remark = (string) ($entry['remark'] ?? 'PPTP');
        $links[] = self::rebeccaFormatConnectionInfoBlock($remark, [
            'Protocol' => 'PPTP',
            'Server' => $entry['address'] ?? ($entry['server'] ?? ''),
            'Port' => $entry['port'] ?? '',
            'Username' => $entry['username'] ?? '',
            'Password' => $entry['password'] ?? '',
        ]);
    }

    $openvpn = is_array($subInfo['openvpn'] ?? null) ? $subInfo['openvpn'] : [];
    $ovpnProfiles = is_array($openvpn['profiles'] ?? null) ? $openvpn['profiles'] : [];
    foreach ($ovpnProfiles as $profile) {
        if (!is_array($profile)) {
            continue;
        }
        $downloadUrl = (string) ($profile['download_url'] ?? '');
        if ($downloadUrl === '') {
            continue;
        }
        $remark = (string) ($profile['remark'] ?? 'OpenVPN');
        $links[] = $downloadUrl . '#' . rawurlencode($remark);
    }

    $wireguard = is_array($subInfo['wireguard'] ?? null) ? $subInfo['wireguard'] : [];
    $wgProfiles = is_array($wireguard['profiles'] ?? null) ? $wireguard['profiles'] : [];
    $wgDownloadUrls = [];
    foreach ($wgProfiles as $profile) {
        if (!is_array($profile)) {
            continue;
        }
        $downloadUrl = (string) ($profile['download_url'] ?? '');
        if ($downloadUrl === '') {
            continue;
        }
        $remark = (string) ($profile['remark'] ?? 'WireGuard');
        $wgDownloadUrls[] = $downloadUrl . '#' . rawurlencode($remark);
    }

    return ['links' => $links, 'wireguard_download_links' => $wgDownloadUrls];
}

    public static function rebeccaBuildDisplayLinks($namePanel, array $userData, string $username, ?callable $readSubInfo = null)
{
    $baseLinks = is_array($userData['links'] ?? null) ? $userData['links'] : [];
    $taggedLinks = [];
    foreach ($baseLinks as $rawLink) {
        if (!is_string($rawLink) || trim($rawLink) === '') {
            continue;
        }
        if (stripos($rawLink, 'wireguard://') === 0) {
            continue;
        }
        $taggedLinks[] = $rawLink;
    }

    $credentialKey = (string) ($userData['credential_key'] ?? '');
    if ($credentialKey === '') {
        $usernameKeyPath = (string) ($userData['subscription_urls']['username-key'] ?? '');
        if ($usernameKeyPath !== '' && preg_match('#/sub/[^/]+/([a-zA-Z0-9]+)#', $usernameKeyPath, $m)) {
            $credentialKey = $m[1];
        }
    }
    if ($credentialKey === '') {
        return $taggedLinks;
    }

    $subInfoResponse = $readSubInfo === null
        ? self::rebeccaGetSubInfo($namePanel, $username, $credentialKey) : $readSubInfo($credentialKey);
    if (($subInfoResponse['status'] ?? false) === false) {
        return $taggedLinks;
    }
    $subInfo = $subInfoResponse['data'] ?? null;
    if (!is_array($subInfo)) {
        return $taggedLinks;
    }

    $extra = self::rebeccaBuildExtraProtocolLinks($subInfo);
    $merged = array_merge($taggedLinks, $extra['wireguard_download_links'], $extra['links']);
    return $merged;
}

    public static function rebeccaConfigDownloadInfo(string $link)
{
    if (!preg_match('/^https?:\/\//i', $link)) {
        return null;
    }
    $urlOnly = strtok($link, '#');
    $path = parse_url($urlOnly, PHP_URL_PATH) ?: '';
    $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
    if (preg_match('#/(?:wg|wireguard)(?:/|$)#i', $path)) {
        $kind = 'wireguard';
        $ext = '.conf';
    } elseif (preg_match('#/(?:ov|openvpn)(?:/|$)#i', $path) || $extension === 'ovpn') {
        $kind = 'openvpn';
        $ext = '.ovpn';
    } else {
        return null;
    }
    $basename = basename(parse_url($urlOnly, PHP_URL_PATH) ?: '');
    if ($basename === '' || strtolower(substr($basename, -strlen($ext))) !== strtolower($ext)) {
        $basename = $kind . $ext;
    }
    return ['url' => $urlOnly, 'kind' => $kind, 'filename' => $basename];
}

    /** Keep credentials delivered in the by-ID reply. Fetching a second file needs its own identity contract. */
    public static function rebeccaVerifiedConfigLinks(array $links): array
    {
        return array_values(array_filter($links, static function (string $link): bool {
            if (preg_match('~[\x00-\x20\x7f]~', $link) || self::rebeccaConfigDownloadInfo($link) !== null) {
                return false;
            }
            return preg_match('~^(?:https?|vless|vmess|trojan|ss|ssr|wireguard|hysteria2|hy2|tuic|socks5?)://.+~iD', $link) === 1;
        }));
    }

    public static function rebeccaDownloadConfigFile(string $url, string $destPath)
{
    $ch = curl_init($url);
    $fp = @fopen($destPath, 'wb');
    if ($fp === false) {
        curl_close($ch);
        return false;
    }
    $timeoutInfo = \Faoxima\Services\Panels\PanelHttp::faoxima_panel_timeout_info();
    curl_setopt_array($ch, [
        CURLOPT_FILE => $fp,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => (int) $timeoutInfo['timeout'],
        CURLOPT_CONNECTTIMEOUT => (int) $timeoutInfo['connect_timeout'],
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $success = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    fclose($fp);

    if (!$success || $httpCode >= 400 || (int) @filesize($destPath) === 0) {
        @unlink($destPath);
        return false;
    }
    return true;
}

    public static function rebeccaAccessInsightsPermissionStatus($namePanel)
{
    if (self::requiresExactCredentialEvidence((string) $namePanel)) {
        return ['status' => false, 'reason' => 'exact_identity_unavailable'];
    }
    $config = self::getRebeccaPanelConfig($namePanel);
    if ($config['status'] === false) {
        return ['status' => false, 'reason' => 'config_error', 'msg' => $config['msg'] ?? ''];
    }
    $decoded = self::readAccessInsights($config);
    if (($decoded['http_code'] ?? null) === 403 && empty($decoded['invalid_response'])) {
        return ['status' => false, 'reason' => 'forbidden', 'msg' => "You're not allowed"];
    }
    if ($decoded['status'] === false) {
        return $decoded + ['reason' => 'error'];
    }
    return ['status' => true, 'reason' => 'ok', 'msg' => ''];
}

    public static function rebeccaClientIpSummary($namePanel, string $username)
    {
        $insights = self::rebeccaClientIpIndex($namePanel);
        if (!$insights['status']) {
            return $insights;
        }
        $ips = $insights['users'][$username] ?? [];
        return ['status' => true, 'count' => count($ips), 'raw' => $ips];
    }

    public static function rebeccaClientIpIndex($namePanel): array
    {
        if (self::requiresExactCredentialEvidence((string) $namePanel)) {
            return ['status' => false, 'reason' => 'exact_identity_unavailable'];
        }
        $config = self::getRebeccaPanelConfig($namePanel);
        if ($config['status'] === false) {
            return $config;
        }
        $decoded = self::readAccessInsights($config);
        if ($decoded['status'] === false) {
            return $decoded;
        }
        $users = [];
        foreach ($decoded['data']['items'] as $item) {
            $names = array_unique([$item['user_key'] ?? '', $item['user_label'] ?? '']);
            foreach ($names as $name) {
                if ($name === '') {
                    continue;
                }
                foreach ($item['sources'] as $ip) {
                    $users[$name][$ip] = $ip;
                }
            }
        }
        return ['status' => true, 'users' => array_map('array_values', $users)];
    }

    private static function requiresExactCredentialEvidence(string $panelName): bool
    {
        $pdo = $GLOBALS['pdo'] ?? null;
        try {
            return $pdo instanceof PDO && RebeccaAccountClaims::stagedPanel($pdo, $panelName);
        } catch (\Throwable) {
            return true;
        }
    }

    private static function readAccessInsights(array $config): array
    {
        $response = self::rebeccaApiRequest($config, 'GET', '/api/core/access/insights');
        return self::decodeReadResponse($response, static function (stdClass $body): bool {
            if (!is_array($body->items ?? null)) {
                return false;
            }
            foreach ($body->items as $item) {
                if (!$item instanceof stdClass || !is_array($item->sources ?? null)) {
                    return false;
                }
                $key = $item->user_key ?? '';
                $label = $item->user_label ?? '';
                if (!is_string($key) || !is_string($label) || (trim($key) === '' && trim($label) === '')) {
                    return false;
                }
                foreach ($item->sources as $ip) {
                    if (!is_string($ip) || trim($ip) === '') {
                        return false;
                    }
                }
            }
            return true;
        });
    }

    public static function rebeccaCapabilityPermissions(array $admin)
{
    $defaults = [
        'standard' => ['create' => true, 'delete' => false, 'reset_usage' => false, 'revoke' => true],
        'reseller' => ['create' => true, 'delete' => false, 'reset_usage' => false, 'revoke' => true],
        'sudo' => ['create' => true, 'delete' => false, 'reset_usage' => false, 'revoke' => true],
        'full_access' => ['create' => true, 'delete' => true, 'reset_usage' => true, 'revoke' => true],
    ];
    $role = is_string($admin['role'] ?? null) ? strtolower($admin['role']) : null;
    $users = is_array($admin['permissions']['users'] ?? null) ? $admin['permissions']['users'] : null;
    if ($users === null && $role !== null && isset($defaults[$role])) {
        return ['source' => 'role_default', 'role' => $role, 'users' => $defaults[$role]];
    }
    if ($users !== null) {
        return ['source' => 'permissions', 'role' => $role, 'users' => $users];
    }
    if (array_key_exists('is_sudo', $admin)) {
        return ['source' => 'legacy', 'role' => !empty($admin['is_sudo']) ? 'sudo' : 'admin', 'users' => null];
    }
    return ['source' => 'unknown', 'role' => $role, 'users' => null];
}

    public static function rebeccaCapabilityReport(array $panel, array &$report)
{
    $apiKey = trim((string) ($panel['api_key'] ?? ''));
    $baseUrl = self::rebeccaGetBaseUrl($panel['url_panel'] ?? null);
    if ($apiKey === '' || $baseUrl === '') {
        \Faoxima\Services\Panels\PanelCapability::rx_cap_set($report, 'connection', 'failed', $apiKey === '' ? 'کلید API برای این پنل تنظیم نشده است.' : 'آدرس پنل تنظیم نشده است.');
        \Faoxima\Services\Panels\PanelCapability::rx_cap_mark_untested_after_connection_failure($report);
        return;
    }
    $config = ['status' => true, 'panel' => array_merge($panel, ['url_panel' => $baseUrl]), 'api_key' => $apiKey];
    $adminResponse = self::rebeccaApiRequest($config, 'GET', '/api/admin');
    $adminStatus = (int) ($adminResponse['status'] ?? 0);
    $admin = \Faoxima\Services\Panels\PanelCapability::rx_cap_json($adminResponse);
    $adminAvailable = empty($adminResponse['error']) && $adminStatus >= 200 && $adminStatus < 300 && $admin !== null;
    if (!$adminAvailable && empty($adminResponse['error']) && in_array($adminStatus, [404, 405], true)) {
        $system = self::decodeSystemResponse(self::rebeccaApiRequest($config, 'GET', '/api/system'));
        if (!$system['status']) {
            \Faoxima\Services\Panels\PanelCapability::rx_cap_set($report, 'connection', 'failed', $system['msg']);
            \Faoxima\Services\Panels\PanelCapability::rx_cap_mark_untested_after_connection_failure($report);
            return;
        }
        \Faoxima\Services\Panels\PanelCapability::rx_cap_set($report, 'connection', 'verified', 'GET /api/system موفق بود؛ /api/admin در این نسخه در دسترس نیست.');
        \Faoxima\Services\Panels\PanelCapability::rx_cap_set_writes($report, 'unknown', 'این نسخه اطلاعات نقش و مجوز ادمین را ارائه نمی‌دهد.');
        $admin = [];
    }
    if (!$adminAvailable && $admin !== []) {
        $note = !empty($adminResponse['error'])
            ? \Faoxima\Services\Panels\PanelCapability::rx_cap_clean_text((string) $adminResponse['error'], 160)
            : ($admin === null && $adminStatus >= 200 && $adminStatus < 300 ? 'پاسخ /api/admin JSON معتبر نبود.' : \Faoxima\Services\Panels\PanelCapability::rx_cap_http_read($adminResponse)[1]);
        \Faoxima\Services\Panels\PanelCapability::rx_cap_set($report, 'connection', 'failed', $note);
        \Faoxima\Services\Panels\PanelCapability::rx_cap_mark_untested_after_connection_failure($report);
        return;
    }
    if ($adminAvailable) {
        \Faoxima\Services\Panels\PanelCapability::rx_cap_set($report, 'connection', 'verified', 'GET /api/admin موفق بود.');
        \Faoxima\Services\Panels\PanelCapability::rx_cap_info($report, 'ادمین متصل', (string) ($admin['username'] ?? ''));
        $perm = self::rebeccaCapabilityPermissions($admin);
        \Faoxima\Services\Panels\PanelCapability::rx_cap_info($report, 'نقش ادمین', $perm['role']);
        if ($perm['source'] === 'legacy') {
            \Faoxima\Services\Panels\PanelCapability::rx_cap_apply_marzban_family($report, $admin);
        } elseif ($perm['users'] === null) {
            \Faoxima\Services\Panels\PanelCapability::rx_cap_set_writes($report, 'unknown', 'پاسخ /api/admin شامل اطلاعات نقش یا مجوز نیست.');
        } else {
            $source = $perm['source'] === 'role_default' ? 'بر اساس پیش‌فرض نقش ' . $perm['role'] : 'بر اساس permissions.users';
            $map = ['create' => 'create', 'delete' => 'delete', 'reset' => 'reset_usage', 'revoke' => 'revoke'];
            foreach ($map as $key => $field) {
                $value = $perm['users'][$field] ?? null;
                if ($value === true) {
                    \Faoxima\Services\Panels\PanelCapability::rx_cap_set($report, $key, 'allowed', $source . '.');
                } elseif ($value === false) {
                    \Faoxima\Services\Panels\PanelCapability::rx_cap_set($report, $key, 'denied', $source . '.');
                } else {
                    \Faoxima\Services\Panels\PanelCapability::rx_cap_set($report, $key, 'unknown', 'فیلد users.' . $field . ' در پاسخ پنل نیست.');
                }
            }
            \Faoxima\Services\Panels\PanelCapability::rx_cap_set($report, 'update', 'unknown', 'Rebecca مجوز جداگانه‌ای برای ویرایش/تمدید کاربر اعلام نمی‌کند.');
        }
    }
    $usersLimit = $admin['users_limit'] ?? null;
    if ($usersLimit !== null) {
        \Faoxima\Services\Panels\PanelCapability::rx_cap_info($report, 'سقف تعداد کاربر', (int) $usersLimit);
    }
    $status = $admin['status'] ?? null;
    if (is_string($status) && $status !== '' && $status !== 'active') {
        \Faoxima\Services\Panels\PanelCapability::rx_cap_info($report, 'وضعیت ادمین', $status);
        if ($report['checks']['create']['status'] === 'allowed') {
            \Faoxima\Services\Panels\PanelCapability::rx_cap_set($report, 'create', 'unknown', 'مجوز ساخت اعلام شده، اما وضعیت ادمین «' . $status . '» است و ممکن است ساخت کاربر مسدود باشد.');
        }
    }

    $listResponse = self::rebeccaApiRequest($config, 'GET', '/api/users?limit=1');
    $list = \Faoxima\Services\Panels\PanelCapability::rx_cap_http_read($listResponse);
    if ($list[0] === 'verified') {
        $listData = \Faoxima\Services\Panels\PanelCapability::rx_cap_json($listResponse);
        $total = is_array($listData) && isset($listData['total']) ? (int) $listData['total'] : null;
        $list[1] = 'GET /api/users موفق بود' . ($total !== null ? '؛ تعداد قابل مشاهده: ' . $total : '') . '.';
    }
    \Faoxima\Services\Panels\PanelCapability::rx_cap_set($report, 'list_users', $list[0], $list[1]);

    \Faoxima\Services\Panels\PanelCapability::rx_cap_probe_sample_user_via_manager($panel, $report);

    $services = self::rebeccaGetServices($config);
    if (($services['status'] ?? false) === false) {
        $message = \Faoxima\Services\Panels\PanelCapability::rx_cap_clean_text((string) ($services['msg'] ?? ''), 120);
        \Faoxima\Services\Panels\PanelCapability::rx_cap_set($report, 'resources', preg_match('/\b403\b|not allowed/i', $message) ? 'denied' : 'failed', 'GET /api/v2/services: ' . $message);
    } else {
        $ids = [];
        foreach ($services['services'] as $service) {
            if (is_array($service) && isset($service['id'])) {
                $ids[] = (string) intval($service['id']);
            }
        }
        $configured = trim((string) ($panel['rebecca_service_id'] ?? ''));
        $note = count($ids) . ' سرویس قابل مشاهده.';
        $ok = true;
        if ($configured !== '') {
            $ok = in_array($configured, $ids, true);
            $note .= $ok ? ' سرویس پیش‌فرض تنظیم‌شده موجود است.' : ' سرویس پیش‌فرض تنظیم‌شده (' . $configured . ') در دسترس نیست.';
        }
        \Faoxima\Services\Panels\PanelCapability::rx_cap_set($report, 'resources', $ok ? 'verified' : 'failed', $note);
    }
}
}
