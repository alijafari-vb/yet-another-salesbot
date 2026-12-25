<?php

namespace Faoxima\Services\Panels\Drivers;

use Faoxima\Core\Http\CurlRequest;

final class Rebecca
{
    public const ERR_INCOMPLETE_RESPONSE = 'incomplete_response';
    public const ERR_INCOMPATIBLE_VERSION = 'incompatible_version';
    public const ERR_CAPABILITY_MISSING = 'capability_missing';
    public const ERR_INSUFFICIENT_ROLE = 'insufficient_role';
    public const ERR_NOT_FOUND = 'not_found';
    public const ERR_CONFLICT = 'conflict';
    public const ERR_IDENTITY_MISMATCH = 'identity_mismatch';
    public const ERR_RECONCILIATION_REQUIRED = 'reconciliation_required';
    public const ERR_UNAVAILABLE = 'unavailable';
    public const ERR_INVALID_REQUEST = 'invalid_request';
    public const CONTRACT_LEGACY = 'legacy';
    public const CONTRACT_BY_ID = 'by_id';

    public static function rebeccaError(string $code, string $message, ?int $httpCode = null, array $extra = []): array
    {
        $result = array_merge($extra, [
            'status' => false,
            'msg' => $message,
            'code' => $code,
            'type' => $code,
            'error_code' => $code,
            'http_code' => $httpCode,
        ]);
        return $result;
    }

    private static function rebeccaSuccess(mixed $data, array $extra = []): array
    {
        return array_merge(['status' => true, 'data' => $data], $extra);
    }

    private static function rebeccaConfig($namePanelOrConfig): array
    {
        if (!is_array($namePanelOrConfig)) {
            return self::getRebeccaPanelConfig($namePanelOrConfig);
        }
        $config = $namePanelOrConfig;
        if (!array_key_exists('status', $config)) {
            $config['status'] = is_array($config['panel'] ?? null);
        }
        if (!isset($config['api_key']) && is_array($config['panel'] ?? null)) {
            $config['api_key'] = (string) ($config['panel']['api_key'] ?? '');
        }
        return $config;
    }

    private static function rebeccaVersionMarkerNew(string $value): bool
    {
        $value = trim($value);
        if ($value === '') {
            return false;
        }
        return (bool) preg_match('/\A(?:2|v2|new|byid|by[-_]?id|id)\z/i', $value)
            || (bool) preg_match('/9a12b9|f23b634|feature\/user-id|by[-_]?id|rename/i', $value);
    }

    private static function rebeccaSystemContract(array $data): array
    {
        $capabilities = [];
        $explicit = null;
        $walk = static function ($value, string $key = '') use (&$walk, &$capabilities, &$explicit): void {
            if (is_string($value)) {
                $clean = trim($value);
                if ($clean === '') {
                    return;
                }
                $lowerKey = strtolower($key);
                $lowerValue = strtolower($clean);
                if (in_array($lowerKey, ['contract', 'api_contract', 'user_api_contract'], true)) {
                    if (self::rebeccaVersionMarkerNew($clean) || in_array($lowerValue, ['username', 'legacy', 'old'], true)) {
                        $explicit = self::rebeccaVersionMarkerNew($clean) ? self::CONTRACT_BY_ID : self::CONTRACT_LEGACY;
                    } else {
                        $explicit = 'incompatible';
                    }
                    return;
                }
                if (in_array($lowerKey, ['api_version', 'api_major'], true)) {
                    if (preg_match('/\A[0-9]+\z/', $clean)) {
                        $major = (int) $clean;
                        if ($major >= 3) {
                            $explicit = 'incompatible';
                        } elseif ($major === 2 && $explicit === null) {
                            $explicit = self::CONTRACT_BY_ID;
                        }
                    } elseif (preg_match('/\A(?:v?3|v?4|v[0-9]{2,})\b/i', $clean)) {
                        $explicit = 'incompatible';
                    }
                    return;
                }
                if (in_array($lowerKey, ['version', 'build', 'commit', 'branch'], true)) {
                    if (preg_match('/9a12b9|f23b634|feature\/user-id|by[-_]?id|rename/i', $clean)) {
                        $explicit = self::CONTRACT_BY_ID;
                    } elseif (preg_match('/d367873|\b(?:legacy|master|old)\b/i', $clean)) {
                        $explicit = self::CONTRACT_LEGACY;
                    }
                    return;
                }
                if (str_contains($lowerValue, 'by-id') || str_contains($lowerValue, 'by_id')
                    || str_contains($lowerValue, 'users.rename') || str_contains($lowerValue, 'user.rename')
                    || str_contains($lowerValue, 'rename_username') || str_contains($lowerValue, 'rename-username')
                    || in_array($lowerValue, ['users.by_id', 'users.by-id', 'by-id', 'by_id', 'user_by_id'], true)) {
                    $capabilities[] = $lowerValue;
                }
                return;
            }
            if (is_bool($value)) {
                $lowerKey = strtolower($key);
                if (in_array($lowerKey, ['by_id', 'by-id', 'byid', 'supports_by_id', 'user_by_id', 'id_routes'], true)) {
                    $explicit = $value ? self::CONTRACT_BY_ID : self::CONTRACT_LEGACY;
                }
                return;
            }
            if (is_array($value)) {
                foreach ($value as $childKey => $childValue) {
                    $walk($childValue, is_string($childKey) ? $childKey : '');
                }
            }
        };
        $walk($data);
        if ($explicit === 'incompatible') {
            return ['status' => false] + self::rebeccaError(self::ERR_INCOMPATIBLE_VERSION, 'Unsupported Rebecca API version');
        }
        if ($explicit === self::CONTRACT_BY_ID || $capabilities !== []) {
            return ['status' => true, 'contract' => self::CONTRACT_BY_ID, 'source' => 'system'];
        }
        if ($explicit === self::CONTRACT_LEGACY) {
            return ['status' => true, 'contract' => self::CONTRACT_LEGACY, 'source' => 'system'];
        }
        return ['status' => true, 'contract' => null, 'source' => 'system'];
    }

    /** Resolve the user API contract from /api/system and version_panel, never from a 404/405 user guess. */
    public static function rebeccaDetectContract(array $panelConfig, bool $refresh = false): array
    {
        $panel = is_array($panelConfig['panel'] ?? null) ? $panelConfig['panel'] : [];
        $baseUrl = self::rebeccaGetBaseUrl($panel['url_panel'] ?? null);
        $apiKey = (string) ($panelConfig['api_key'] ?? ($panel['api_key'] ?? ''));
        $versionPanel = trim((string) ($panel['version_panel'] ?? ''));
        if ($baseUrl === '' || $apiKey === '') {
            return self::rebeccaError(self::ERR_UNAVAILABLE, 'Rebecca panel is not configured');
        }
        if (self::rebeccaVersionMarkerNew($versionPanel)) {
            return ['status' => true, 'contract' => self::CONTRACT_BY_ID, 'source' => 'version_panel', 'version' => $versionPanel];
        }
        $response = self::rebeccaApiRequest($panelConfig, 'GET', '/api/system', null, true, true, 5, self::rebeccaVerifyTls($panelConfig));
        $status = (int) ($response['status'] ?? 0);
        if (!empty($response['error']) && $status === 0) {
            $failure = self::rebeccaError(self::ERR_UNAVAILABLE, 'Rebecca system API is unavailable', null, ['curl_error' => (string) $response['error']]);
            return $failure;
        }
        if ($status === 401 || $status === 403) {
            return self::rebeccaError(self::ERR_INSUFFICIENT_ROLE, 'Rebecca API credentials were rejected', $status);
        }
        if ($status >= 200 && $status < 300) {
            $decoded = self::rebeccaDecodeResponse($response, true);
            if ($decoded['status'] === false) {
                return $decoded;
            }
            $system = $decoded['data'];
            if (!is_array($system) || $system === []) {
                return self::rebeccaError(self::ERR_INCOMPLETE_RESPONSE, 'Empty Rebecca system response', $status);
            }
            $detected = self::rebeccaSystemContract($system);
            if (($detected['status'] ?? true) === false) {
                return $detected;
            }
            if (($detected['contract'] ?? null) !== null) {
                return [
                    'status' => true,
                    'contract' => $detected['contract'],
                    'source' => $detected['source'] . ':' . (string) ($system['version'] ?? $system['api_version'] ?? 'unknown'),
                    'version' => $system['version'] ?? $system['api_version'] ?? null,
                ];
            }
        } elseif ($status !== 404 && $status !== 405) {
            if ($status >= 500) {
                return self::rebeccaError(self::ERR_UNAVAILABLE, 'Rebecca system API is unavailable', $status);
            }
        }
        $contract = self::rebeccaVersionMarkerNew($versionPanel) ? self::CONTRACT_BY_ID : self::CONTRACT_LEGACY;
        return ['status' => true, 'contract' => $contract, 'source' => $versionPanel === '' ? 'default' : 'version_panel', 'version' => $versionPanel ?: null];
    }

    private static function rebeccaResolveContract(array $panelConfig, bool $refresh = false): array
    {
        $result = self::rebeccaDetectContract($panelConfig, $refresh);
        if (($result['status'] ?? false) === false) {
            return $result;
        }
        if (!in_array($result['contract'] ?? '', [self::CONTRACT_LEGACY, self::CONTRACT_BY_ID], true)) {
            return self::rebeccaError(self::ERR_INCOMPATIBLE_VERSION, 'Unsupported Rebecca API contract');
        }
        return $result;
    }

    public static function rebeccaGetBaseUrl($panelUrl = null)
{
    return rtrim((string) $panelUrl, '/');
}

    public static function getRebeccaPanelConfig($namePanel)
{
    $panel = \Faoxima\Core\Database\Db::select("marzban_panel", "*", "name_panel", $namePanel, "select");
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
    if (($panel['url_panel'] ?? '') !== $baseUrl) {
        \Faoxima\Core\Database\Db::update("marzban_panel", "url_panel", $baseUrl, "id", $panel['id']);
    }
    return [
        'status' => true,
        'panel' => array_merge($panel, ['url_panel' => $baseUrl]),
        'api_key' => $panel['api_key']
    ];
}

    public static function rebeccaVerifyTls(array $panelConfig): bool
    {
        $sources = [$panelConfig];
        if (is_array($panelConfig['panel'] ?? null)) {
            $sources[] = $panelConfig['panel'];
        }
        foreach ($sources as $source) {
            if (array_key_exists('verify_tls', $source) && $source['verify_tls'] !== null && $source['verify_tls'] !== '') {
                return self::rebeccaTlsFlag($source['verify_tls']);
            }
        }
        foreach (['FAOXIMA_REBECCA_VERIFY_TLS', 'BOT_CURL_VERIFY_TLS'] as $name) {
            if (defined($name)) {
                return self::rebeccaTlsFlag(constant($name));
            }
            $value = getenv($name);
            if ($value !== false && trim((string) $value) !== '') {
                return self::rebeccaTlsFlag($value);
            }
        }
        return true;
    }

    private static function rebeccaTlsFlag($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }
        return !in_array(strtolower(trim((string) $value)), ['0', 'false', 'off', 'no'], true);
    }

    public static function rebeccaApiRequest(array $panelConfig, string $method, string $endpoint, $payload = null, bool $asJson = true, bool $redactUrl = false, ?int $timeout = null, bool $verifyTls = true)
{
    if (func_num_args() < 8) {
        $verifyTls = self::rebeccaVerifyTls($panelConfig);
    }
    $panel = $panelConfig['panel'];
    $apiKey = $panelConfig['api_key'];
    $baseUrl = self::rebeccaGetBaseUrl($panel['url_panel'] ?? null);
    $url = rtrim($baseUrl, '/') . $endpoint;
    $request = new CurlRequest($url);
    if ($verifyTls) {
        $request->requireTlsVerification();
    } else {
        $request->setTlsVerification(false);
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
    $statusCode = isset($response['status']) ? (int) $response['status'] : 0;
    if (!empty($response['error']) && $statusCode === 0) {
        return self::rebeccaError(self::ERR_UNAVAILABLE, (string) $response['error'], null, [
            'curl_errno' => $response['errno'] ?? null,
            'uncertain' => !empty($response['uncertain']),
        ]);
    }

    $decodedBody = [];
    $jsonError = null;
    $body = isset($response['body']) && is_string($response['body']) ? $response['body'] : '';
    if (trim($body) !== '') {
        $decoded = json_decode($body, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            $decodedBody = $decoded;
        } else {
            $jsonError = json_last_error_msg();
        }
    }

    if ($statusCode >= 400) {
        $detail = null;
        $message = '';
        if (is_array($decodedBody) && isset($decodedBody['message'])) {
            $message = $decodedBody['message'];
        } elseif (is_array($decodedBody) && isset($decodedBody['detail'])) {
            $detail = $decodedBody['detail'];
            $message = is_array($detail) ? json_encode($detail, JSON_UNESCAPED_UNICODE) : (string) $detail;
        } elseif (!empty($response['error'])) {
            $message = (string) $response['error'];
        } else {
            $message = 'HTTP ' . $statusCode;
        }
        $code = match ($statusCode) {
            401, 403 => self::ERR_INSUFFICIENT_ROLE,
            404 => self::ERR_NOT_FOUND,
            405 => self::ERR_CAPABILITY_MISSING,
            409 => self::ERR_CONFLICT,
            default => $statusCode >= 500 ? self::ERR_UNAVAILABLE : self::ERR_INVALID_REQUEST,
        };
        return self::rebeccaError($code, (string) $message, $statusCode, [
            'detail' => $detail,
            'uncertain' => !empty($response['uncertain']),
        ]);
    }

    if ($statusCode === 0) {
        return self::rebeccaError(self::ERR_UNAVAILABLE, !empty($response['error']) ? (string) $response['error'] : 'Rebecca did not respond', null, [
            'uncertain' => !empty($response['uncertain']),
        ]);
    }

    if ($strictJson && (trim($body) === '' || $jsonError !== null || !is_array($decodedBody))) {
        return self::rebeccaError(
            self::ERR_INCOMPLETE_RESPONSE,
            $jsonError !== null ? 'Invalid JSON from panel: ' . $jsonError : 'Empty or non-object response from panel',
            $statusCode,
            ['invalid_response' => true]
        );
    }
    if (trim($body) !== '' && $jsonError !== null) {
        return self::rebeccaError(self::ERR_INCOMPLETE_RESPONSE, 'Invalid JSON from panel: ' . $jsonError, $statusCode, ['invalid_response' => true]);
    }
    if (trim($body) !== '' && !is_array($decodedBody)) {
        return self::rebeccaError(self::ERR_INCOMPLETE_RESPONSE, 'Non-object response from panel', $statusCode, ['invalid_response' => true]);
    }

    return [
        'status' => true,
        'data' => $decodedBody,
        'raw' => $response,
        'http_code' => $statusCode
    ];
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
    $code = (int) ($response['status'] ?? 0);
    $decoded = $requireJson && ($code < 200 || $code >= 300)
        ? ['status' => false, 'msg' => 'Unexpected HTTP status']
        : self::rebeccaDecodeResponse($response, $requireJson);

    if ($decoded['status'] === false) {
        $message = $decoded['msg'] ?? 'Unable to connect to Rebecca';
        if (!empty($response['status'])) {
            $message .= " (HTTP {$response['status']})";
        }
        return ['status' => false, 'msg' => $message, 'response' => $response];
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

    public static function rebeccaResolveUserId($namePanelOrConfig, string $username, ?int $adminId = null): array
    {
        $config = self::rebeccaConfig($namePanelOrConfig);
        if (($config['status'] ?? false) === false) {
            return self::rebeccaError(self::ERR_UNAVAILABLE, (string) ($config['msg'] ?? 'Rebecca panel not found'));
        }
        return self::rebeccaFindUserId($config, $username, $adminId);
    }

    public static function rebeccaCreateUser($namePanel, string $username, int $dataLimitBytes, int $expireTs, $serviceValue, $note = '', int $ipLimit = 0, ?int $onHoldExpireDurationSeconds = null, bool $strictJson = false)
{
    $config = self::rebeccaConfig($namePanel);
    if (($config['status'] ?? false) === false) {
        return self::rebeccaError(self::ERR_UNAVAILABLE, (string) ($config['msg'] ?? 'Rebecca panel not found'));
    }
    $serviceResult = self::rebeccaResolveServiceId($config, $serviceValue);
    if (($serviceResult['status'] ?? false) === false) {
        return $serviceResult;
    }
    $payload = [
        "username" => $username,
        "data_limit" => $dataLimitBytes,
        "service_id" => $serviceResult['service_id'],
        "note" => (string) $note,
        "ip_limit" => max(0, $ipLimit),
        "data_limit_reset_strategy" => "no_reset",
    ];
    if ($onHoldExpireDurationSeconds !== null && $onHoldExpireDurationSeconds > 0) {
        $payload["status"] = "on_hold";
        $payload["on_hold_expire_duration"] = $onHoldExpireDurationSeconds;
    } else {
        $payload["status"] = "active";
        $payload["expire"] = self::rebeccaNormalizeExpire($expireTs);
    }
    $result = self::rebeccaRequest($config, 'POST', '/api/v2/users', $payload, $strictJson, 8);
    if ($result['status'] === false) {
        return $result;
    }
    $data = $result['data'];
    if (!is_array($data) || !is_string($data['username'] ?? null) || trim($data['username']) === '') {
        return self::rebeccaError(self::ERR_INCOMPLETE_RESPONSE, 'Incomplete Rebecca create response', $result['http_code'] ?? null);
    }
    return $result;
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

    private static function rebeccaRequest(array $config, string $method, string $path, ?array $payload = null, bool $strictJson = false, ?int $timeout = 8): array
    {
        $response = self::rebeccaApiRequest($config, $method, $path, $payload, true, true, $timeout, self::rebeccaVerifyTls($config));
        return self::rebeccaDecodeResponse($response, $strictJson);
    }

    private static function rebeccaUserNotFoundDetail(array $result): bool
    {
        $detail = $result['detail'] ?? ($result['msg'] ?? '');
        if (is_array($detail)) {
            $detail = json_encode($detail, JSON_UNESCAPED_UNICODE);
        }
        return is_string($detail) && (bool) preg_match('/user.{0,24}not\s*found|not\s*found.{0,24}user|کاربر.{0,20}(?:یافت نشد|وجود ندارد)/iu', $detail);
    }

    private static function rebeccaMapRouteFailure(array $result): array
    {
        $http = (int) ($result['http_code'] ?? 0);
        if ($http === 405) {
            return self::rebeccaError(self::ERR_CAPABILITY_MISSING, (string) ($result['msg'] ?? 'Rebecca capability is not available'), 405);
        }
        if ($http === 404 && !self::rebeccaUserNotFoundDetail($result)) {
            return self::rebeccaError(self::ERR_CAPABILITY_MISSING, 'Rebecca route or capability is not available', 404);
        }
        return $result;
    }

    private static function rebeccaNum($value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[0-9]+\z/D', $value)) {
            return (int) $value;
        }
        return null;
    }

    private static function rebeccaValidateUser(array $data, bool $requireId = false, ?int $expectedId = null, ?string $expectedUsername = null, ?int $adminId = null): ?array
    {
        $required = ['username', 'status', 'data_limit', 'used_traffic', 'expire'];
        if ($requireId) {
            $required = array_merge($required, ['id', 'admin_id', 'service_id', 'note']);
        }
        foreach ($required as $key) {
            if (!array_key_exists($key, $data)) {
                return self::rebeccaError(self::ERR_INCOMPLETE_RESPONSE, 'Incomplete Rebecca user response: missing ' . $key);
            }
        }
        if (!is_string($data['username'] ?? null) || trim($data['username']) === ''
            || !is_string($data['status'] ?? null) || trim($data['status']) === '') {
            return self::rebeccaError(self::ERR_INCOMPLETE_RESPONSE, 'Incomplete Rebecca user response: invalid username or status');
        }
        foreach (['data_limit', 'used_traffic'] as $key) {
            if (self::rebeccaNum($data[$key] ?? null) === null || (int) self::rebeccaNum($data[$key]) < 0) {
                return self::rebeccaError(self::ERR_INCOMPLETE_RESPONSE, 'Incomplete Rebecca user response: invalid ' . $key);
            }
        }
        if ($data['expire'] !== null && self::rebeccaNum($data['expire']) === null) {
            return self::rebeccaError(self::ERR_INCOMPLETE_RESPONSE, 'Incomplete Rebecca user response: invalid expire');
        }
        foreach (['admin_id', 'service_id'] as $key) {
            if (array_key_exists($key, $data) && self::rebeccaNum($data[$key]) === null) {
                return self::rebeccaError(self::ERR_INCOMPLETE_RESPONSE, 'Incomplete Rebecca user response: invalid ' . $key);
            }
        }
        if (array_key_exists('note', $data) && !is_string($data['note'])) {
            return self::rebeccaError(self::ERR_INCOMPLETE_RESPONSE, 'Incomplete Rebecca user response: invalid note');
        }
        $id = self::rebeccaNum($data['id'] ?? null);
        if ($requireId && ($id === null || $id <= 0)) {
            return self::rebeccaError(self::ERR_INCOMPLETE_RESPONSE, 'Incomplete Rebecca user response: missing numeric id');
        }
        if ($expectedId !== null && $id !== null && $id !== $expectedId) {
            return self::rebeccaError(self::ERR_IDENTITY_MISMATCH, 'Rebecca user ID does not match the expected identity');
        }
        if ($expectedUsername !== null && $data['username'] !== $expectedUsername) {
            return self::rebeccaError(self::ERR_IDENTITY_MISMATCH, 'Rebecca username does not match the expected identity');
        }
        if ($adminId !== null && array_key_exists('admin_id', $data) && self::rebeccaNum($data['admin_id']) !== $adminId) {
            return self::rebeccaError(self::ERR_IDENTITY_MISMATCH, 'Rebecca user owner does not match the expected admin');
        }
        return null;
    }

    private static function rebeccaFindUserId(array $config, string $username, ?int $adminId = null): array
    {
        $result = self::rebeccaRequest($config, 'GET', '/api/users?username=' . rawurlencode($username) . '&limit=2&links=false', null, true, 8);
        if ($result['status'] === false) {
            return self::rebeccaMapRouteFailure($result);
        }
        $users = $result['data']['users'] ?? null;
        if (!is_array($users)) {
            return self::rebeccaError(self::ERR_INCOMPLETE_RESPONSE, 'Incomplete Rebecca user list response');
        }
        $matches = [];
        foreach ($users as $user) {
            if (!is_array($user) || ($user['username'] ?? null) !== $username) {
                continue;
            }
            $id = self::rebeccaNum($user['id'] ?? null);
            if ($id === null || $id <= 0) {
                return self::rebeccaError(self::ERR_INCOMPLETE_RESPONSE, 'Rebecca user list response is missing the numeric id');
            }
            if ($adminId !== null && self::rebeccaNum($user['admin_id'] ?? null) !== $adminId) {
                continue;
            }
            $matches[] = $id;
        }
        $matches = array_values(array_unique($matches));
        if ($matches === []) {
            return self::rebeccaError(self::ERR_NOT_FOUND, 'User not found');
        }
        if (count($matches) !== 1) {
            return self::rebeccaError(self::ERR_CONFLICT, 'Multiple Rebecca accounts match this username');
        }
        return self::rebeccaSuccess($matches[0], ['user_id' => $matches[0]]);
    }

    public static function rebeccaGetUserById($namePanelOrConfig, int $id, ?string $expectedUsername = null, ?int $adminId = null, ?array $contract = null): array
    {
        $config = self::rebeccaConfig($namePanelOrConfig);
        if (($config['status'] ?? false) === false) {
            return self::rebeccaError(self::ERR_UNAVAILABLE, (string) ($config['msg'] ?? 'Rebecca panel not found'));
        }
        if ($id <= 0) {
            return self::rebeccaError(self::ERR_INVALID_REQUEST, 'Invalid Rebecca user ID');
        }
        $contract ??= self::rebeccaResolveContract($config);
        if (($contract['status'] ?? false) === false) {
            return $contract;
        }
        if (($contract['contract'] ?? '') !== self::CONTRACT_BY_ID) {
            return self::rebeccaError(self::ERR_INCOMPATIBLE_VERSION, 'This Rebecca version does not expose by-id user routes');
        }
        $result = self::rebeccaRequest($config, 'GET', '/api/users/by-id/' . $id, null, true, 8);
        if ($result['status'] === false) {
            return self::rebeccaMapRouteFailure($result);
        }
        $data = $result['data'];
        if (!is_array($data)) {
            return self::rebeccaError(self::ERR_INCOMPLETE_RESPONSE, 'Incomplete Rebecca user response');
        }
        $invalid = self::rebeccaValidateUser($data, true, $id, $expectedUsername, $adminId);
        if ($invalid !== null) {
            return $invalid;
        }
        return ['status' => true, 'data' => $data, 'contract' => self::CONTRACT_BY_ID, 'version' => $contract['version'] ?? null];
    }

    public static function rebeccaGetUser($namePanelOrConfig, string $username, ?int $expectedId = null, ?int $adminId = null, ?array $contract = null): array
    {
        $config = self::rebeccaConfig($namePanelOrConfig);
        if (($config['status'] ?? false) === false) {
            return self::rebeccaError(self::ERR_UNAVAILABLE, (string) ($config['msg'] ?? 'Rebecca panel not found'));
        }
        $contract ??= self::rebeccaResolveContract($config);
        if (($contract['status'] ?? false) === false) {
            return $contract;
        }
        if (($contract['contract'] ?? '') === self::CONTRACT_BY_ID) {
            $id = $expectedId;
            if ($id === null) {
                $found = self::rebeccaFindUserId($config, $username, $adminId);
                if ($found['status'] === false) {
                    return $found;
                }
                $id = (int) $found['data'];
            }
            $result = self::rebeccaGetUserById($config, $id, $username, $adminId, $contract);
            if ($result['status'] === false) {
                return $result;
            }
            return $result;
        }
        $encodedUsername = rawurlencode($username);
        $result = self::rebeccaRequest($config, 'GET', "/api/user/{$encodedUsername}", null, true, 8);
        if ($result['status'] === false) {
            return self::rebeccaMapRouteFailure($result);
        }
        $data = $result['data'];
        if (!is_array($data)) {
            return self::rebeccaError(self::ERR_INCOMPLETE_RESPONSE, 'Incomplete Rebecca user response');
        }
        $invalid = self::rebeccaValidateUser($data, false, $expectedId, $username, $adminId);
        if ($invalid !== null) {
            return $invalid;
        }
        if ($expectedId !== null && self::rebeccaNum($data['id'] ?? null) === null) {
            $found = self::rebeccaFindUserId($config, $username, $adminId);
            if ($found['status'] === false) {
                return $found;
            }
            if ((int) $found['data'] !== $expectedId) {
                return self::rebeccaError(self::ERR_IDENTITY_MISMATCH, 'Rebecca user ID does not match the expected identity');
            }
        }
        return ['status' => true, 'data' => $data, 'contract' => self::CONTRACT_LEGACY, 'version' => $contract['version'] ?? null];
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
    $decoded = self::rebeccaDecodeResponse($response);
    if ($decoded['status'] === false) {
        return $decoded;
    }
    $users = is_array($decoded['data']['users'] ?? null) ? $decoded['data']['users'] : [];
    return ['status' => true, 'users' => $users];
}

    public static function rebeccaGetAdmin($namePanelOrConfig): array
    {
        $config = self::rebeccaConfig($namePanelOrConfig);
        if (($config['status'] ?? false) === false) {
            return self::rebeccaError(self::ERR_UNAVAILABLE, (string) ($config['msg'] ?? 'Rebecca panel not found'));
        }
        $result = self::rebeccaRequest($config, 'GET', '/api/admin', null, true, 8);
        if ($result['status'] === false) {
            return self::rebeccaMapRouteFailure($result);
        }
        $data = $result['data'];
        if (!is_array($data) || self::rebeccaNum($data['id'] ?? null) === null
            || !is_string($data['role'] ?? null) || trim($data['role']) === ''
            || !is_string($data['status'] ?? null) || trim($data['status']) === '') {
            return self::rebeccaError(self::ERR_INCOMPLETE_RESPONSE, 'Incomplete Rebecca admin response');
        }
        return ['status' => true, 'data' => $data];
    }

    public static function rebeccaVerifyReseller($namePanelOrConfig, int $expectedAdminId): array
    {
        if ($expectedAdminId <= 0) {
            return self::rebeccaError(self::ERR_INVALID_REQUEST, 'Invalid Rebecca reseller ID');
        }
        $admin = self::rebeccaGetAdmin($namePanelOrConfig);
        if ($admin['status'] === false) {
            return $admin;
        }
        $data = $admin['data'];
        $actualId = self::rebeccaNum($data['id'] ?? null);
        if ($actualId !== $expectedAdminId) {
            return self::rebeccaError(self::ERR_IDENTITY_MISMATCH, 'The Rebecca key does not identify the registered seller account');
        }
        if (strtolower($data['role']) !== 'reseller' || strtolower($data['status']) !== 'active') {
            return self::rebeccaError(self::ERR_INSUFFICIENT_ROLE, 'The Rebecca key does not have the required active reseller role');
        }
        return ['status' => true, 'data' => $data];
    }

    private static function rebeccaGuardFields(): array
    {
        return ['id', 'admin_id', 'service_id', 'note', 'used_traffic', 'expire', 'data_limit', 'status'];
    }

    private static function rebeccaGuardsEqual(array $before, array $after): bool
    {
        foreach (self::rebeccaGuardFields() as $key) {
            $a = $before[$key] ?? null;
            $b = $after[$key] ?? null;
            $aNum = self::rebeccaNum($a);
            $bNum = self::rebeccaNum($b);
            if ($aNum !== null || $bNum !== null) {
                if ($aNum === null || $bNum === null || $aNum !== $bNum) {
                    return false;
                }
                continue;
            }
            if ($a !== $b) {
                return false;
            }
        }
        return true;
    }

    private static function rebeccaValidateUsername(string $name): bool
    {
        return strlen($name) >= 3 && strlen($name) <= 32 && (bool) preg_match('/\A[A-Za-z0-9._@-]+\z/D', $name);
    }

    /** Verify a caller-provided id still belongs to the expected username/owner before a mutation. */
    private static function rebeccaTargetGuard(array $config, array $contract, bool $byId, int $id, string $username, ?int $adminId): ?array
    {
        $read = $byId
            ? self::rebeccaGetUserById($config, $id, $username, $adminId, $contract)
            : self::rebeccaGetUser($config, $username, $id, $adminId, $contract);
        return $read['status'] === false ? $read : null;
    }

    public static function rebeccaRenameUser($namePanelOrConfig, string $currentUsername, string $newUsername,
        ?int $expectedId = null, ?int $adminId = null, ?array $baseline = null, ?array $contract = null): array
    {
        if (!self::rebeccaValidateUsername($newUsername)) {
            return self::rebeccaError(self::ERR_INVALID_REQUEST, 'Rebecca username must be 3-32 characters using letters, digits, dot, underscore, at or hyphen');
        }
        $config = self::rebeccaConfig($namePanelOrConfig);
        if (($config['status'] ?? false) === false) {
            return self::rebeccaError(self::ERR_UNAVAILABLE, (string) ($config['msg'] ?? 'Rebecca panel not found'));
        }
        $contract ??= self::rebeccaResolveContract($config);
        if (($contract['status'] ?? false) === false) {
            return $contract;
        }
        if (($contract['contract'] ?? '') !== self::CONTRACT_BY_ID) {
            return self::rebeccaError(self::ERR_INCOMPATIBLE_VERSION, 'Rename requires Rebecca by-id user routes');
        }
        $id = $expectedId;
        if ($id === null || $id <= 0) {
            $found = self::rebeccaFindUserId($config, $currentUsername, $adminId);
            if ($found['status'] === false) {
                return $found;
            }
            $id = (int) $found['data'];
        }
        if ($baseline === null) {
            $beforeResult = self::rebeccaGetUserById($config, $id, null, $adminId, $contract);
            if ($beforeResult['status'] === false) {
                return $beforeResult;
            }
            $before = $beforeResult['data'];
        } else {
            $before = $baseline;
            $invalid = self::rebeccaValidateUser($before, true, $id, null, $adminId);
            if ($invalid !== null) {
                return $invalid;
            }
        }
        $remoteName = (string) ($before['username'] ?? '');
        $ownerAdmin = $adminId ?? self::rebeccaNum($before['admin_id'] ?? null);
        if ($remoteName === $newUsername && $currentUsername !== '' && $remoteName !== $currentUsername) {
            $invalid = self::rebeccaValidateUser($before, true, $id, $newUsername, $ownerAdmin);
            return $invalid ?? ['status' => true, 'data' => $before, 'before' => $before, 'code' => 'already_renamed',
                'renamed' => false, 'already' => true, 'applied' => true, 'readback_verified' => true, 'contract' => self::CONTRACT_BY_ID];
        }
        $invalid = self::rebeccaValidateUser($before, true, $id, $currentUsername, $ownerAdmin);
        if ($invalid !== null) {
            return $invalid;
        }
        if ($currentUsername === $newUsername) {
            return ['status' => true, 'data' => $before, 'before' => $before, 'code' => 'unchanged',
                'renamed' => false, 'applied' => false, 'readback_verified' => true, 'contract' => self::CONTRACT_BY_ID];
        }

        $path = '/api/users/by-id/' . $id;
        $raw = self::rebeccaApiRequest($config, 'PATCH', $path, ['username' => $newUsername], true, true, 8, self::rebeccaVerifyTls($config));
        $http = (int) ($raw['status'] ?? 0);
        $transportFailure = $http === 0 || $http >= 500 || (!empty($raw['error']) && $http >= 500);
        $patchFailure = null;
        if (!$transportFailure && $http >= 400) {
            $decoded = self::rebeccaDecodeResponse($raw, false);
            $decoded = self::rebeccaMapRouteFailure($decoded);
            return $decoded;
        }
        if (!$transportFailure) {
            $decoded = self::rebeccaDecodeResponse($raw, true);
            if ($decoded['status'] === false) {
                $patchFailure = $decoded;
            } else {
                $body = $decoded['data'];
                if (!is_array($body) || self::rebeccaNum($body['id'] ?? null) !== $id
                    || !is_string($body['username'] ?? null) || !in_array($body['username'], [$currentUsername, $newUsername], true)) {
                    $patchFailure = self::rebeccaError(self::ERR_INCOMPLETE_RESPONSE, 'Incomplete Rebecca rename response', $http);
                }
            }
        }

        // Independent read-back by the same immutable provider ID, even when the mutation reply was lost or malformed.
        $readback = self::rebeccaGetUserById($config, $id, null, $ownerAdmin, $contract);
        if ($readback['status'] === false) {
            return self::rebeccaError(self::ERR_RECONCILIATION_REQUIRED, 'Rename outcome requires reconciliation: independent read-back failed', $readback['http_code'] ?? null, [
                'applied' => null, 'before' => $before, 'patch_code' => $patchFailure['code'] ?? ($transportFailure ? self::ERR_UNAVAILABLE : null),
            ]);
        }
        $after = $readback['data'];
        $guardsEqual = self::rebeccaGuardsEqual($before, $after);
        $remoteAfter = (string) ($after['username'] ?? '');
        if (!$guardsEqual) {
            return self::rebeccaError(self::ERR_IDENTITY_MISMATCH, 'Rebecca identity, usage, expiry or ownership changed during rename', null, [
                'applied' => $remoteAfter === $newUsername, 'data' => $after, 'before' => $before,
            ]);
        }
        if ($remoteAfter === $newUsername) {
            if ($patchFailure !== null) {
                return self::rebeccaError(self::ERR_INCOMPLETE_RESPONSE, (string) ($patchFailure['msg'] ?? 'Incomplete Rebecca rename response'), $http, [
                    'applied' => true, 'renamed' => true, 'readback_verified' => true, 'response_incomplete' => true,
                    'data' => $after, 'before' => $before, 'contract' => self::CONTRACT_BY_ID,
                ]);
            }
            if ($transportFailure) {
                return ['status' => true, 'data' => $after, 'before' => $before, 'code' => 'renamed',
                    'renamed' => true, 'applied' => true, 'readback_verified' => true, 'response_lost' => true, 'contract' => self::CONTRACT_BY_ID];
            }
            return ['status' => true, 'data' => $after, 'before' => $before, 'code' => 'renamed',
                'renamed' => true, 'applied' => true, 'readback_verified' => true, 'contract' => self::CONTRACT_BY_ID];
        }
        if ($remoteAfter === $currentUsername) {
            if ($patchFailure !== null) {
                return self::rebeccaError(self::ERR_INCOMPLETE_RESPONSE, (string) ($patchFailure['msg'] ?? 'Incomplete Rebecca rename response'), $http, [
                    'applied' => false, 'renamed' => false, 'readback_verified' => true, 'data' => $after, 'before' => $before,
                ]);
            }
            if ($transportFailure) {
                return self::rebeccaError(self::ERR_UNAVAILABLE, 'Rebecca rename reply was lost before the account changed', null, [
                    'applied' => false, 'renamed' => false, 'readback_verified' => true, 'data' => $after, 'before' => $before,
                ]);
            }
            return self::rebeccaError(self::ERR_IDENTITY_MISMATCH, 'Rebecca reported a rename but the independent read-back kept the old name', $http, [
                'applied' => false, 'renamed' => false, 'readback_verified' => true, 'data' => $after, 'before' => $before,
            ]);
        }
        return self::rebeccaError(self::ERR_IDENTITY_MISMATCH, 'Unexpected username after Rebecca rename', null, [
            'applied' => false, 'renamed' => false, 'readback_verified' => true, 'data' => $after, 'before' => $before,
        ]);
    }

    public static function rebeccaUpdateUser($namePanelOrConfig, string $username, array $payload,
        ?int $expectedId = null, ?int $adminId = null, ?array $contract = null, bool $verified = false): array
    {
        if ($payload === []) {
            return self::rebeccaError(self::ERR_INVALID_REQUEST, 'Empty Rebecca update payload');
        }
        if (array_key_exists('username', $payload)) {
            if (array_keys($payload) !== ['username'] || !is_string($payload['username'])) {
                return self::rebeccaError(self::ERR_INVALID_REQUEST, 'Rebecca rename payload must contain only username');
            }
            return self::rebeccaRenameUser($namePanelOrConfig, $username, $payload['username'], $expectedId, $adminId, null, $contract);
        }
        $config = self::rebeccaConfig($namePanelOrConfig);
        if (($config['status'] ?? false) === false) {
            return self::rebeccaError(self::ERR_UNAVAILABLE, (string) ($config['msg'] ?? 'Rebecca panel not found'));
        }
        if (isset($payload['expire'])) {
            $payload['expire'] = self::rebeccaNormalizeExpire($payload['expire']);
        }
        $contract ??= self::rebeccaResolveContract($config);
        if (($contract['status'] ?? false) === false) {
            return $contract;
        }
        $byId = ($contract['contract'] ?? '') === self::CONTRACT_BY_ID;
        $id = $expectedId;
        if ($byId && ($id === null || $id <= 0)) {
            $found = self::rebeccaFindUserId($config, $username, $adminId);
            if ($found['status'] === false) {
                return $found;
            }
            $id = (int) $found['data'];
        }
        if ($expectedId !== null && !$verified) {
            $guard = self::rebeccaTargetGuard($config, $contract, $byId, (int) $id, $username, $adminId);
            if ($guard !== null) {
                return $guard;
            }
        }
        $path = $byId ? '/api/users/by-id/' . $id : '/api/v2/users/' . rawurlencode($username);
        $result = self::rebeccaRequest($config, 'PUT', $path, $payload, false, 8);
        if ($result['status'] === false) {
            return self::rebeccaMapRouteFailure($result);
        }
        $data = $result['data'];
        if (!is_array($data) || $data === []) {
            return self::rebeccaError(self::ERR_INCOMPLETE_RESPONSE, 'Empty or non-object Rebecca update response', $result['http_code'] ?? null);
        }
        if (!is_string($data['username'] ?? null) || trim($data['username']) === '') {
            return self::rebeccaError(self::ERR_INCOMPLETE_RESPONSE, 'Rebecca update response is missing the username', $result['http_code'] ?? null);
        }
        if ($data['username'] !== $username) {
            return self::rebeccaError(self::ERR_IDENTITY_MISMATCH, 'Rebecca update returned another username');
        }
        if ($byId && self::rebeccaNum($data['id'] ?? null) !== $id) {
            return self::rebeccaError(self::ERR_INCOMPLETE_RESPONSE, 'Rebecca update response is missing the matching ID', $result['http_code'] ?? null);
        }
        if ($expectedId !== null && !$byId && self::rebeccaNum($data['id'] ?? null) !== null && self::rebeccaNum($data['id']) !== $expectedId) {
            return self::rebeccaError(self::ERR_IDENTITY_MISMATCH, 'Rebecca update returned another ID');
        }
        if ($expectedId !== null && !$byId && self::rebeccaNum($data['id'] ?? null) === null) {
            $found = self::rebeccaFindUserId($config, $username, $adminId);
            if ($found['status'] === false) {
                return $found;
            }
            if ((int) $found['data'] !== $expectedId) {
                return self::rebeccaError(self::ERR_IDENTITY_MISMATCH, 'Rebecca update target ID mismatch');
            }
        }
        return ['status' => true, 'data' => $data, 'contract' => $contract['contract'], 'http_code' => $result['http_code'] ?? null];
    }

    public static function rebeccaRemoveUser($namePanelOrConfig, string $username, ?int $expectedId = null, ?int $adminId = null, ?array $contract = null, bool $verified = false): array
    {
        $config = self::rebeccaConfig($namePanelOrConfig);
        if (($config['status'] ?? false) === false) {
            return self::rebeccaError(self::ERR_UNAVAILABLE, (string) ($config['msg'] ?? 'Rebecca panel not found'));
        }
        $contract ??= self::rebeccaResolveContract($config);
        if (($contract['status'] ?? false) === false) {
            return $contract;
        }
        $byId = ($contract['contract'] ?? '') === self::CONTRACT_BY_ID;
        $id = $expectedId;
        if ($byId && ($id === null || $id <= 0)) {
            $found = self::rebeccaFindUserId($config, $username, $adminId);
            if ($found['status'] === false) {
                return $found;
            }
            $id = (int) $found['data'];
        }
        if ($expectedId !== null && !$verified) {
            $guard = self::rebeccaTargetGuard($config, $contract, $byId, (int) $id, $username, $adminId);
            if ($guard !== null) {
                return $guard;
            }
        }
        $path = $byId ? '/api/users/by-id/' . $id : '/api/user/' . rawurlencode($username);
        $result = self::rebeccaRequest($config, 'DELETE', $path, null, false, 8);
        if ($result['status'] === false) {
            return self::rebeccaMapRouteFailure($result);
        }
        $data = $result['data'];
        if (is_array($data) && isset($data['id']) && self::rebeccaNum($data['id']) !== ($byId ? $id : self::rebeccaNum($data['id']))) {
            return self::rebeccaError(self::ERR_IDENTITY_MISMATCH, 'Rebecca delete returned another ID');
        }
        return ['status' => true, 'data' => $data, 'contract' => $contract['contract']];
    }

    public static function rebeccaGetUserUsage($namePanelOrConfig, string $username, ?int $expectedId = null, ?int $adminId = null, ?array $contract = null, bool $verified = false): array
    {
        $config = self::rebeccaConfig($namePanelOrConfig);
        if (($config['status'] ?? false) === false) {
            return self::rebeccaError(self::ERR_UNAVAILABLE, (string) ($config['msg'] ?? 'Rebecca panel not found'));
        }
        $contract ??= self::rebeccaResolveContract($config);
        if (($contract['status'] ?? false) === false) {
            return $contract;
        }
        $byId = ($contract['contract'] ?? '') === self::CONTRACT_BY_ID;
        $id = $expectedId;
        if ($byId && ($id === null || $id <= 0)) {
            $found = self::rebeccaFindUserId($config, $username, $adminId);
            if ($found['status'] === false) {
                return $found;
            }
            $id = (int) $found['data'];
        }
        if ($expectedId !== null && !$verified) {
            $guard = self::rebeccaTargetGuard($config, $contract, $byId, (int) $id, $username, $adminId);
            if ($guard !== null) {
                return $guard;
            }
        }
        $path = $byId ? '/api/users/by-id/' . $id . '/usage' : '/api/user/' . rawurlencode($username) . '/usage';
        $result = self::rebeccaRequest($config, 'GET', $path, null, true, 8);
        if ($result['status'] === false) {
            return self::rebeccaMapRouteFailure($result);
        }
        $data = $result['data'];
        if (!is_array($data) || $data === []) {
            return self::rebeccaError(self::ERR_INCOMPLETE_RESPONSE, 'Empty or non-object Rebecca usage response', $result['http_code'] ?? null);
        }
        if ($byId) {
            $returnedId = $data['id'] ?? ($data['user_id'] ?? ($data['user']['id'] ?? null));
            if ($returnedId !== null && self::rebeccaNum($returnedId) !== $id) {
                return self::rebeccaError(self::ERR_IDENTITY_MISMATCH, 'Rebecca usage response ID mismatch');
            }
        }
        return ['status' => true, 'data' => $data, 'contract' => $contract['contract']];
    }

    private static function rebeccaSimpleMutation($namePanelOrConfig, string $username, string $action, ?int $expectedId, ?int $adminId, ?array $contract = null, bool $verified = false): array
    {
        $config = self::rebeccaConfig($namePanelOrConfig);
        if (($config['status'] ?? false) === false) {
            return self::rebeccaError(self::ERR_UNAVAILABLE, (string) ($config['msg'] ?? 'Rebecca panel not found'));
        }
        $contract ??= self::rebeccaResolveContract($config);
        if (($contract['status'] ?? false) === false) {
            return $contract;
        }
        $byId = ($contract['contract'] ?? '') === self::CONTRACT_BY_ID;
        $id = $expectedId;
        if ($byId && ($id === null || $id <= 0)) {
            $found = self::rebeccaFindUserId($config, $username, $adminId);
            if ($found['status'] === false) {
                return $found;
            }
            $id = (int) $found['data'];
        }
        if ($expectedId !== null && !$verified) {
            $guard = self::rebeccaTargetGuard($config, $contract, $byId, (int) $id, $username, $adminId);
            if ($guard !== null) {
                return $guard;
            }
        }
        $path = $byId ? '/api/users/by-id/' . $id . '/' . $action : '/api/user/' . rawurlencode($username) . '/' . $action;
        $result = self::rebeccaRequest($config, 'POST', $path, null, false, 8);
        if ($result['status'] === false) {
            return self::rebeccaMapRouteFailure($result);
        }
        return ['status' => true, 'data' => $result['data'], 'contract' => $contract['contract']];
    }

    public static function rebeccaResetUsage($namePanelOrConfig, string $username, ?int $expectedId = null, ?int $adminId = null, ?array $contract = null, bool $verified = false): array
    {
        return self::rebeccaSimpleMutation($namePanelOrConfig, $username, 'reset', $expectedId, $adminId, $contract, $verified);
    }

    public static function rebeccaRevokeSub($namePanelOrConfig, string $username, ?int $expectedId = null, ?int $adminId = null, ?array $contract = null, bool $verified = false): array
    {
        return self::rebeccaSimpleMutation($namePanelOrConfig, $username, 'revoke_sub', $expectedId, $adminId, $contract, $verified);
    }

    public static function rebeccaChangeStatus($namePanelOrConfig, string $username, bool $enable, ?int $expectedId = null, ?int $adminId = null, ?array $contract = null, bool $verified = false): array
    {
        $status = $enable ? 'active' : 'disabled';
        return self::rebeccaUpdateUser($namePanelOrConfig, $username, ['status' => $status], $expectedId, $adminId, $contract, $verified);
    }

    public static function rebeccaSystemStats($namePanel)
{
    $config = self::getRebeccaPanelConfig($namePanel);
    if ($config['status'] === false) {
        return $config;
    }
    $response = self::rebeccaApiRequest($config, 'GET', '/api/system');
    return self::rebeccaDecodeResponse($response);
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

    public static function rebeccaBuildDisplayLinks($namePanel, array $userData, string $username)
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

    $subInfoResponse = self::rebeccaGetSubInfo($namePanel, $username, $credentialKey);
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
        CURLOPT_SSL_VERIFYHOST => 2,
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
    $config = self::getRebeccaPanelConfig($namePanel);
    if ($config['status'] === false) {
        return ['status' => false, 'reason' => 'config_error', 'msg' => $config['msg'] ?? ''];
    }
    $response = self::rebeccaApiRequest($config, 'GET', '/api/core/access/insights');
    $httpStatus = $response['status'] ?? null;
    if ($httpStatus === 403) {
        return ['status' => false, 'reason' => 'forbidden', 'msg' => "You're not allowed"];
    }
    $decoded = self::rebeccaDecodeResponse($response);
    if ($decoded['status'] === false) {
        return ['status' => false, 'reason' => 'error', 'msg' => $decoded['msg'] ?? ''];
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
        $config = self::getRebeccaPanelConfig($namePanel);
        if ($config['status'] === false) {
            return $config;
        }
        $response = self::rebeccaApiRequest($config, 'GET', '/api/core/access/insights');
        $decoded = self::rebeccaDecodeResponse($response);
        if ($decoded['status'] === false) {
            return $decoded;
        }
        $items = $decoded['data']['items'] ?? null;
        if (!is_array($items)) {
            return ['status' => false, 'msg' => 'Invalid access insights'];
        }
        $users = [];
        foreach ($items as $item) {
            if (!is_array($item) || !is_array($item['sources'] ?? null)) {
                continue;
            }
            $names = array_unique([(string) ($item['user_key'] ?? ''), (string) ($item['user_label'] ?? '')]);
            foreach ($names as $name) {
                if ($name === '') {
                    continue;
                }
                foreach ($item['sources'] as $ip) {
                    if (is_string($ip) && $ip !== '') {
                        $users[$name][$ip] = $ip;
                    }
                }
            }
        }
        return ['status' => true, 'users' => array_map('array_values', $users)];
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
        $systemResponse = self::rebeccaApiRequest($config, 'GET', '/api/system');
        $systemStatus = (int) ($systemResponse['status'] ?? 0);
        if (empty($systemResponse['error']) && $systemStatus >= 200 && $systemStatus < 300) {
            \Faoxima\Services\Panels\PanelCapability::rx_cap_set($report, 'connection', 'verified', 'GET /api/system موفق بود؛ /api/admin در این نسخه در دسترس نیست.');
            \Faoxima\Services\Panels\PanelCapability::rx_cap_set_writes($report, 'unknown', 'این نسخه اطلاعات نقش و مجوز ادمین را ارائه نمی‌دهد.');
            $admin = [];
        } else {
            $adminResponse = $systemResponse;
            $adminStatus = $systemStatus;
        }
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
