<?php

declare(strict_types=1);

namespace Faoxima\Services\Subscriptions;

use Faoxima\Core\Http\CurlRequest;
use Faoxima\Services\Panels\Drivers\Rebecca;
use Faoxima\Services\Panels\Drivers\XuiSingle;
use PDO;

final class ServiceSearch
{
    public const VISIBLE_STATUS = "Status IN ('active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold', 'disabled', 'disablebyadmin', 'limited', 'expired', 'on_hold')";
    public const ADMIN_STATUS = '(' . self::VISIBLE_STATUS . " OR Status = 'disabledn')";
    public const MAX_QUERY_LENGTH = 2048;
    public const TABLE_SORTS = ['recent', 'username', 'panel_user_id', 'days_remaining', 'remaining_bytes', 'expires_at'];
    private const REBECCA_CLIENT_FORMATS = [
        'clash', 'clash-meta', 'clashmeta', 'clash.meta', 'mihomo', 'clash-mihomo', 'clash-mi', 'clashmi',
        'sing-box', 'singbox', 'sing',
        'v2ray', 'v2ray-json', 'xray-json', 'json',
        'happ', 'hiddify', 'hiddify-next', 'hiddifynext', 'hiddifynextx',
        'v2raytun', 'v2ray-tun', 'v2ray-tunnel', 'v2raytun-plus',
        'throne', 'thron', 'throne-vpn', 'thronevpn', 'shadowrocket', 'karing', 'outline',
        'incy', 'passwall', 'passwall2', 'nekobox', 'nekobox-plus', 'nekoboxplus', 'nekobox+',
        'openvpn', 'wireguard', 'wg', 'amneziawg', 'awg', 'amnezia-wg',
    ];

    public static function numericId($value): ?string
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }
        $digits = self::asciiDigits(ltrim(trim((string) $value), '#'));
        $id = ltrim($digits, '0');
        return ctype_digit($digits) && $id !== '' && strlen($id) <= 19 ? $id : null;
    }

    public static function asciiDigits(string $value): string
    {
        return strtr($value, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
    }

    public static function ownerReference(string $query): ?string
    {
        return str_starts_with(strtolower($query), 'tg:') ? self::numericId(substr($query, 3)) : null;
    }

    public static function isNumericQuery(string $query): bool
    {
        return ctype_digit(ltrim(self::asciiDigits(trim($query)), '#'));
    }

    public static function telegramUsername(string $query): ?string
    {
        $query = preg_replace('~^https?://(?:www\.)?(?:t\.me|telegram\.me)/([a-z0-9_]{1,32})/?$~iD', '@$1', trim($query));
        if (!preg_match('/^@?([a-z0-9_]{1,32})$/iD', $query, $match)
            || in_array(strtolower($match[1]), ['not_username', 'none'], true)) {
            return null;
        }
        return $match[1];
    }

    private static function uuid($value): ?string
    {
        if (!is_string($value) || !preg_match('/^(?:[a-f0-9]{32}|[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})$/iD', $value)) {
            return null;
        }
        return strtolower(str_replace('-', '', $value));
    }

    public static function isPrivate(string $query): bool
    {
        return preg_match('~^https?://~i', $query) === 1 || self::uuid($query) !== null;
    }

    /**
     * $scope is supplied by the authenticated entry point and is reapplied to the final invoice query.
     * Returns a WHERE fragment and its new parameters, using the unaliased invoice table.
     */
    public static function condition(PDO $pdo, string $query, string $scope, array $scopeParams, array $textColumns = ['username']): array
    {
        $query = trim($query);
        if ($query === '' || strlen($query) > self::MAX_QUERY_LENGTH) {
            return ['0 = 1', []];
        }

        if (preg_match('/^order:\h*([A-Za-z0-9_-]{1,200})$/iD', self::asciiDigits($query), $order)) {
            return ['BINARY id_invoice = :svc_order', [':svc_order' => $order[1]]];
        }
        $isUrl = preg_match('~^https?://~i', $query) === 1;
        $uuid = self::uuid($query);
        $number = $uuid === null ? self::numericId($query) : null;
        if (!$isUrl && $uuid === null && $number === null) {
            return self::isNumericQuery($query) ? ['0 = 1', []] : self::textCondition($pdo, $query, $scope, $scopeParams, $textColumns);
        }

        $exact = [];
        $exactParams = [];
        $url = null;
        if ($isUrl) {
            $url = self::url($query);
            if ($url === null) {
                return ['0 = 1', []];
            }
            $localId = self::localSubscriptionId($query);
            if ($localId !== null) {
                $invoice = SubscriptionAccess::lookup($pdo, $localId, $scope, $scopeParams);
                return $invoice === null ? ['0 = 1', []] : ['BINARY id_invoice = :svc_order', [':svc_order' => $invoice['id_invoice']]];
            }
            $exact[] = '(BINARY user_info = :svc_raw_url OR BINARY JSON_UNQUOTE(JSON_EXTRACT('
                . "IF(JSON_VALID(user_info), user_info, NULL), '$.subscription_url')) = :svc_cached_url)";
            $exactParams[':svc_raw_url'] = $query;
            $exactParams[':svc_cached_url'] = $query;
        } elseif ($uuid !== null) {
            $exact[] = "(LOWER(REPLACE(uuid, '-', '')) = :svc_uuid OR "
                . "LOWER(REPLACE(JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(user_info), user_info, NULL), '$.uuid')), '-', '')) = :svc_cached_uuid)";
            $exactParams[':svc_uuid'] = $uuid;
            $exactParams[':svc_cached_uuid'] = $uuid;
        }

        $panels = $pdo->prepare("SELECT DISTINCT Service_location FROM invoice WHERE ($scope)
            AND CONVERT(Service_location USING utf8mb4) COLLATE utf8mb4_unicode_ci IN (
                SELECT CONVERT(name_panel USING utf8mb4) COLLATE utf8mb4_unicode_ci FROM marzban_panel WHERE type = 'rebecca'
            )");
        $panels->execute($scopeParams);
        $panelNames = $panels->fetchAll(PDO::FETCH_COLUMN);
        $stagedPanels = self::presentationPanels($pdo, $panelNames);
        foreach ($panelNames as $panel) {
            if (array_key_exists($panel, $stagedPanels)) {
                try {
                    $owner = $number === null ? null : $stagedPanels[$panel]?->presentationInvoice($number);
                } catch (\Throwable) {
                    $owner = null;
                }
                if ($owner !== null) {
                    $index = count($exact);
                    $exact[] = "(BINARY Service_location=:svc_panel_$index AND BINARY id_invoice=:svc_id_$index AND BINARY username=:svc_user_$index)";
                    $exactParams[":svc_panel_$index"] = $panel;
                    $exactParams[":svc_id_$index"] = $owner['owner_id'];
                    $exactParams[":svc_user_$index"] = $owner['username'];
                }
                continue;
            }
            $matches = array_column(iterator_to_array(self::rebeccaMatchingUsers($panel, $query, $url, $number, $uuid), false), 'username');
            if ($number !== null && $matches === []) {
                $matches = self::rebeccaIdFromScopedNames($pdo, $panel, $number, $scope, $scopeParams);
            }
            foreach (array_unique($matches) as $username) {
                $index = count($exact);
                $exact[] = "(Service_location = :svc_panel_$index AND BINARY username = :svc_user_$index
                    AND JSON_EXTRACT(IF(JSON_VALID(user_info),user_info,NULL),'$._rebecca_invoice_binding') IS NULL)";
                $exactParams[":svc_panel_$index"] = $panel;
                $exactParams[":svc_user_$index"] = $username;
            }
        }
        return $exact === [] ? ['0 = 1', []] : ['(' . implode(' OR ', $exact) . ')', $exactParams];
    }

    private static function textCondition(PDO $pdo, string $query, string $scope, array $scopeParams, array $columns): array
    {
        $explicitName = str_starts_with($query, '@');
        $name = $explicitName ? substr($query, 1) : $query;
        $params = [':svc_name' => $name];
        $condition = 'username = :svc_name';
        if ($explicitName) {
            return $name === '' ? ['0 = 1', []] : [$condition, $params];
        }
        $stmt = $pdo->prepare("SELECT 1 FROM invoice WHERE ($scope) AND $condition LIMIT 1");
        $stmt->execute($scopeParams + $params);
        if ($stmt->fetchColumn() !== false) {
            return [$condition, $params];
        }
        $like = '%' . strtr($query, ['!' => '!!', '_' => '!_', '%' => '!%']) . '%';
        $text = [];
        $params = [];
        foreach ($columns as $index => $column) {
            $param = ':svc_text_' . $index;
            $text[] = "$column LIKE $param ESCAPE '!'";
            $params[$param] = $like;
        }
        return $text === [] ? ['0 = 1', []] : ['(' . implode(' OR ', $text) . ')', $params];
    }

    private static function rebeccaIdFromScopedNames(PDO $pdo, string $panel, string $number, string $scope, array $params): array
    {
        // Older Rebecca releases may only search text. Keep the compatibility lookup bounded.
        $stmt = $pdo->prepare("SELECT DISTINCT username FROM invoice WHERE ($scope) AND Service_location = :svc_fallback_panel
            AND username <> '' LIMIT 51");
        $stmt->execute($params + [':svc_fallback_panel' => $panel]);
        $names = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (count($names) > 50) {
            // A stored ID narrows the request. Only the live ID can confirm the match.
            $idField = "JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(user_info), user_info, NULL), '$.panel_user_id'))";
            $stmt = $pdo->prepare("SELECT DISTINCT username FROM invoice WHERE ($scope) AND Service_location = :svc_fallback_panel
                AND BINARY $idField = :svc_fallback_id AND username <> '' LIMIT 50");
            $stmt->execute($params + [':svc_fallback_panel' => $panel, ':svc_fallback_id' => $number]);
            $names = $stmt->fetchAll(PDO::FETCH_COLUMN);
        }
        if ($names !== []) {
            foreach (array_chunk($names, 25) as $batch) {
                foreach (Rebecca::rebeccaListUsers($panel, usernames: $batch) as $user) {
                    $username = $user['username'] ?? null;
                    if (in_array($username, $batch, true) && self::numericId($user['id'] ?? null) === $number) {
                        return [$username];
                    }
                }
            }
        }
        return [];
    }

    /** Resolve a reference on a configured panel for the optional lookup outside the invoice list. */
    public static function externalPanelUsername(array $panel, string $query): ?string
    {
        $url = self::url($query);
        if ($url !== null && self::localSubscriptionId($query) !== null) {
            return null;
        }
        if ($panel['type'] === 'rebecca' && $url !== null) {
            $usernames = array_unique(array_column(iterator_to_array(self::rebeccaMatchingUsers($panel['name_panel'], $query, $url, null, null), false), 'username'));
            return count($usernames) === 1 ? reset($usernames) : null;
        }
        if ($url === null || $panel['type'] === 'rebecca') {
            return null;
        }

        $panelUrl = rtrim((string) ($panel['url_panel'] ?? ''), '/');
        $subscriptionUrl = rtrim((string) ($panel['linksubx'] ?? ''), '/');
        $token = basename($url[1]);
        if (!preg_match('/^[A-Za-z0-9_-][A-Za-z0-9_.-]{0,1023}$/D', $token)) {
            return null;
        }
        foreach ([$subscriptionUrl !== $panelUrl ? $subscriptionUrl : '', $panelUrl . '/sub'] as $baseUrl) {
            $base = self::url($baseUrl);
            if ($base !== [$url[0], dirname($url[1])] || parse_url($baseUrl, PHP_URL_SCHEME) !== parse_url($query, PHP_URL_SCHEME)) {
                continue;
            }
            $request = new CurlRequest($baseUrl . '/' . $token . '/info');
            $request->setTimeout(2);
            $request->redactUrl();
            $request->setHeaders(['Accept: application/json']);
            $response = $request->get();
            if (($response['status'] ?? 0) !== 200) {
                continue;
            }
            $info = json_decode((string) ($response['body'] ?? ''), true);
            $username = $info['username'] ?? null;
            if (is_string($username) && $username !== '') {
                return $username;
            }
        }
        return null;
    }

    /** Look up exact remote accounts when the administrator cannot find a local subscription. */
    public static function adminRebeccaMatches(PDO $pdo, string $query): array
    {
        $query = trim($query);
        if ($query === '' || strlen($query) > self::MAX_QUERY_LENGTH || preg_match('/^order:/i', $query)) {
            return [];
        }
        $url = self::url($query);
        $uuid = self::uuid($query);
        $number = $uuid === null ? self::numericId($query) : null;
        if ($url === null && $uuid === null && $number === null
            && (!preg_match('/^[\p{L}\p{N}_.@-]{1,128}$/uD', $query) || self::isNumericQuery($query))) {
            return [];
        }
        $matches = [];
        $panels = $pdo->query("SELECT name_panel FROM marzban_panel WHERE type = 'rebecca'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($panels as $panel) {
            $isUsername = $url === null && $number === null && $uuid === null;
            $accounts = $isUsername
                ? Rebecca::rebeccaListUsers($panel, usernames: [$query])
                : self::rebeccaMatchingUsers($panel, $query, $url, $number, $uuid);
            foreach ($accounts as $account) {
                if (!$isUsername || ($account['username'] ?? null) === $query) {
                    $matches[$panel . "\0" . $account['username']] = ['panel' => $panel, 'account' => $account];
                }
            }
        }
        return array_values($matches);
    }

    private static function rebeccaMatchingUsers(string $panel, string $query, ?array $url, ?string $number, ?string $uuid): iterable
    {
        $links = [$url];
        if ($url !== null && in_array(str_replace('_', '-', strtolower(rawurldecode(basename($url[1])))), self::REBECCA_CLIENT_FORMATS, true)) {
            $basePath = dirname($url[1]);
            if ($basePath !== '/' && $basePath !== '.') {
                array_unshift($links, [$url[0], $basePath]);
            }
        }
        foreach ($links as $link) {
            $needle = $link === null ? ($number ?? $query) : rawurldecode(basename($link[1]));
            if ($needle === '') {
                continue;
            }
            $matched = false;
            foreach (Rebecca::rebeccaListUsers($panel, search: $needle, links: $uuid !== null) as $user) {
                $username = (string) ($user['username'] ?? '');
                if ($username === '' || !self::matchesRebecca($panel, $user, $link, $number, $uuid)) {
                    continue;
                }
                $matched = true;
                yield $user;
                if ($number !== null) {
                    return;
                }
            }
            if ($matched) {
                return;
            }
        }
    }

    private static function url(string $url, string $panelUrl = ''): ?array
    {
        if (str_starts_with($url, '/') && !str_starts_with($url, '//') && $panelUrl !== '') {
            $base = parse_url($panelUrl);
            if (empty($base['scheme']) || empty($base['host'])) {
                return null;
            }
            $url = $base['scheme'] . '://' . $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '') . $url;
        }
        $parts = parse_url($url);
        if (!in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || preg_match('/[\x00-\x20\\\\]/', $url)) {
            return null;
        }
        $path = $parts['path'] ?? '/';
        $port = $parts['port'] ?? (strtolower($parts['scheme']) === 'https' ? 443 : 80);
        return [strtolower($parts['host']) . ':' . $port, rtrim($path, '/')];
    }

    private static function localSubscriptionId(string $query): ?string
    {
        $domain = $GLOBALS['domainhosts'] ?? '';
        $local = $domain !== '' ? self::url((str_contains($domain, '://') ? $domain : 'https://' . $domain) . '/sub') : null;
        $input = self::url($query);
        if ($local === null || $input === null || $local[0] !== $input[0]) {
            return null;
        }
        $prefix = $local[1] . '/';
        if (!str_starts_with($input[1], $prefix)) {
            return null;
        }
        $token = substr($input[1], strlen($prefix));
        return preg_match('/^[A-Za-z0-9_-]{1,200}$/D', $token) ? $token : null;
    }

    private static function matchesRebecca(string $panel, array $user, ?array $input, ?string $number, ?string $uuid): bool
    {
        if ($number !== null) {
            return self::numericId($user['id'] ?? null) === $number;
        }
        $urls = (array) ($user['subscription_urls'] ?? []);
        if ($input !== null) {
            $config = Rebecca::getRebeccaPanelConfig($panel);
            $panelUrl = (string) ($config['panel']['url_panel'] ?? '');
            $urls['primary'] = $user['subscription_url'] ?? '';
            foreach ($urls as $kind => $url) {
                if (!is_string($url) || ($known = self::url($url, $panelUrl)) === null) {
                    continue;
                }
                if ($input === $known) {
                    return true;
                }
                // Signed links are regenerated with each response. Verify the supplied token
                // through Rebecca, using the trusted link only to establish the host and path.
                if (($config['status'] ?? false) && explode('@', (string) $kind, 2)[0] === 'token' && $input[0] === $known[0]) {
                    $token = basename($input[1]);
                    if (preg_match('/^[A-Za-z0-9_.-]{15,512}$/D', $token)
                        && dirname($input[1]) === dirname($known[1])) {
                        $endpoint = rtrim(dirname($known[1]), '/') . '/' . rawurlencode($token) . '/info';
                        $panelPath = rtrim((string) parse_url($panelUrl, PHP_URL_PATH), '/');
                        if ($panelPath !== '' && str_starts_with($endpoint, $panelPath . '/')) {
                            $endpoint = substr($endpoint, strlen($panelPath));
                        }
                        $result = Rebecca::rebeccaDecodeResponse(Rebecca::rebeccaApiRequest($config, 'GET', $endpoint, redactUrl: true));
                        if (($result['data']['user']['username'] ?? null) === $user['username']) {
                            return true;
                        }
                    }
                }
            }
            return false;
        }

        foreach ($urls as $kind => $url) {
            if (is_string($url) && in_array(explode('@', (string) $kind, 2)[0], ['key', 'username-key'], true)
                && self::uuid(basename((string) parse_url($url, PHP_URL_PATH))) === $uuid) {
                return true;
            }
        }
        foreach ((array) ($user['links'] ?? []) as $link) {
            if (!is_string($link)) {
                continue;
            }
            if (stripos($link, 'vless://') === 0) {
                $credential = parse_url($link, PHP_URL_USER);
            } elseif (stripos($link, 'vmess://') === 0) {
                $payload = explode('#', substr($link, 8), 2)[0];
                $config = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);
                $credential = $config['id'] ?? $config['uuid'] ?? null;
            } else {
                continue;
            }
            if (self::uuid($credential) === $uuid) {
                return true;
            }
        }
        return false;
    }

    /** Match reported online accounts by both panel and username. */
    public static function onlineScope(PDO $pdo, string $scope = '1=1', array $params = []): array
    {
        $select = $pdo->prepare("SELECT * FROM marzban_panel WHERE CONVERT(name_panel USING utf8mb4) COLLATE utf8mb4_unicode_ci IN (
            SELECT CONVERT(Service_location USING utf8mb4) COLLATE utf8mb4_unicode_ci
            FROM invoice WHERE Status IN ('active', 'sendedwarn') AND ($scope))");
        $select->execute($params);
        $panels = $select->fetchAll(PDO::FETCH_ASSOC);
        $stagedPanels = self::presentationPanels($pdo, array_column(array_filter($panels,
            static fn (array $panel): bool => $panel['type'] === 'rebecca'), 'name_panel'));
        $conditions = [];
        $params = [];
        $unavailable = 0;
        $unsupported = 0;
        $deadline = microtime(true) + 5;
        foreach ($panels as $index => $panel) {
            if (array_key_exists($panel['name_panel'], $stagedPanels)) {
                $unavailable++;
                continue;
            }
            if (!in_array($panel['type'], ['rebecca', 'x-ui_single'], true)) {
                $unsupported++;
                continue;
            }
            $users = self::cachedOnlineUsernames($panel, $deadline);
            if ($users === null) {
                $unavailable++;
                continue;
            }
            if ($users !== []) {
                $conditions[] = "(Service_location = :online_panel_$index AND JSON_CONTAINS(:online_users_$index, JSON_QUOTE(username)) = 1)";
                $params[":online_panel_$index"] = $panel['name_panel'];
                $params[":online_users_$index"] = json_encode($users, JSON_INVALID_UTF8_SUBSTITUTE);
            }
        }
        return [$conditions === [] ? '0 = 1' : "Status IN ('active', 'sendedwarn') AND (" . implode(' OR ', $conditions) . ')', $params, $unavailable + $unsupported, $unsupported];
    }

    private static function cachedOnlineUsernames(array $panel, float $deadline): ?array
    {
        $cache = \Faoxima\Core\Cache\RedisCache::class;
        $key = 'faoxima:online-users:' . hash('sha256', $panel['type'] . '|' . $panel['name_panel'] . '|' . ($panel['url_panel'] ?? ''));
        $previous = json_decode((string) $cache::rx_redis_get($key), true);
        if (is_array($previous) && array_is_list($previous)) {
            return $previous;
        }
        if (microtime(true) >= $deadline) {
            return null;
        }
        $users = self::onlineUsernames($panel);
        if ($users !== null) {
            $cache::rx_redis_set($key, json_encode($users, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), 15);
        }
        return $users;
    }

    private static function onlineUsernames(array $panel): ?array
    {
        if ($panel['type'] === 'rebecca') {
            $config = Rebecca::getRebeccaPanelConfig($panel['name_panel']);
            $response = ($config['status'] ?? false)
                ? Rebecca::rebeccaDecodeResponse(Rebecca::rebeccaApiRequest($config, 'GET', '/api/users/onlines', redactUrl: true, timeout: 2), true)
                : [];
            $users = $response['data'] ?? null;
        } elseif ($panel['type'] === 'x-ui_single') {
            $response = XuiSingle::xui_clients_onlines($panel, 2, true);
            $users = $response['emails'] ?? null;
        } else {
            return null;
        }
        if (($response['status'] ?? false) !== true || !is_array($users) || !array_is_list($users)) {
            return null;
        }
        return array_values(array_filter($users, 'is_string'));
    }

    public static function invoicePage(PDO $pdo, string $scope, array $params, int $limit, int $offset, ?string $sort = null, bool $ascending = false, string $columns = '*', bool $liveUsage = true, bool $enrichPage = true): array
    {
        $sqlOrder = 'time_sell DESC, id_invoice DESC';
        if ($sort === 'username') {
            $sqlOrder = ($ascending ? 'username ASC, ' : 'username DESC, ') . $sqlOrder;
        }
        $sortByUsage = $sort !== null && !in_array($sort, ['recent', 'username'], true);
        $sortInPhp = $sortByUsage && $liveUsage;
        if ($sortByUsage && !$sortInPhp) {
            $metric = self::cachedSortExpression($sort);
            $sqlOrder = "($metric) IS NULL, ($metric) " . ($ascending ? 'ASC, ' : 'DESC, ') . $sqlOrder;
        }
        $pagination = $sortInPhp ? '' : 'LIMIT :limit OFFSET :offset';
        $stmt = $pdo->prepare("SELECT {$columns} FROM invoice WHERE {$scope} ORDER BY {$sqlOrder} {$pagination}");
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, $value === null ? PDO::PARAM_NULL : (is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR));
        }
        if (!$sortInPhp) {
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($liveUsage) {
            $rows = self::addPanelIds($pdo, $rows, includeUsage: $sort !== null);
        } else {
            $rows = self::addPanelIds($pdo, $rows,
                useCachedId: $enrichPage || $sort === 'panel_user_id', stagedOnly: !$enrichPage || $sort === 'panel_user_id');
        }
        if ($sort !== null) {
            $now = time();
            foreach ($rows as &$row) {
                $row += self::usage($row, $now);
            }
            unset($row);
            if ($sortInPhp) {
                usort($rows, static fn(array $left, array $right): int => self::compare($left[$sort] ?? null, $right[$sort] ?? null, $sort, $ascending));
                $rows = array_slice($rows, $offset, $limit);
            }
        }
        return $rows;
    }

    public static function cachedListStateSql(): string
    {
        $json = "IF(JSON_VALID(user_info), user_info, '{}')";
        $number = static function (string $field) use ($json): string {
            $raw = "JSON_UNQUOTE(JSON_EXTRACT($json, '$.$field'))";
            return "CASE WHEN $raw REGEXP '^[0-9]{1,18}$' THEN CAST($raw AS UNSIGNED) END";
        };
        $expire = $number('expire');
        $limit = $number('data_limit');
        $used = $number('used_traffic');
        return "CASE WHEN Status IN ('active', 'sendedwarn') THEN
            CASE WHEN ($expire) > 0 AND ($expire) <= UNIX_TIMESTAMP() THEN 'end_of_time'
                 WHEN ($limit) > 0 AND ($used) >= ($limit) THEN 'end_of_volume'
                 ELSE Status END
            WHEN Status = 'on_hold' THEN 'send_on_hold'
            WHEN Status = 'expired' THEN 'end_of_time'
            WHEN Status = 'limited' THEN 'end_of_volume'
            ELSE Status END";
    }

    public static function adminListScope(string $filter): string
    {
        if ($filter === 'expired') {
            return "Status IN ('active','sendedwarn','end_of_time','end_of_volume','expired','limited') AND ("
                . self::cachedListStateSql() . ") IN ('end_of_time','end_of_volume')";
        }
        if ($filter === 'ending') {
            $days = self::cachedSortExpression('days_remaining');
            $bytes = self::cachedSortExpression('remaining_bytes');
            return "Status IN ('active','sendedwarn') AND (" . self::cachedListStateSql() . ") IN ('active','sendedwarn')
                AND (($days) BETWEEN 1 AND 5 OR ($bytes) BETWEEN 1 AND 1073741823)";
        }
        return self::ADMIN_STATUS;
    }

    public static function cachedMaximumCondition(string $metric): string
    {
        return match ($metric) {
            'days_remaining', 'remaining_bytes' => self::cachedSortExpression($metric) . ' <= :maximum_' . $metric,
        };
    }

    private static function cachedSortExpression(string $sort): string
    {
        $json = "CASE WHEN JSON_VALID(user_info) THEN user_info ELSE '{}' END";
        $jsonNumber = static function (string $field, string $type = 'SIGNED') use ($json): string {
            $value = "JSON_UNQUOTE(JSON_EXTRACT($json, '$.$field'))";
            return "CASE WHEN $value REGEXP '^[0-9]{1,19}$' THEN CAST($value AS $type) END";
        };
        $expires = "CASE WHEN JSON_TYPE(JSON_EXTRACT($json, '$.expire')) = 'NULL' THEN 0 ELSE " . $jsonNumber('expire') . ' END';
        $limit = "CASE WHEN JSON_TYPE(JSON_EXTRACT($json, '$.data_limit')) = 'NULL' THEN 0 ELSE " . $jsonNumber('data_limit') . ' END';
        $used = $jsonNumber('used_traffic');
        $notStarted = "Status IN ('on_hold', 'send_on_hold')";
        return match ($sort) {
            'panel_user_id' => $jsonNumber('panel_user_id', 'UNSIGNED'),
            'expires_at' => "CASE WHEN NOT ($notStarted) THEN NULLIF(($expires), 0) END",
            'days_remaining' => "CASE WHEN Status IN ('expired', 'end_of_time') THEN 0
                WHEN $notStarted THEN NULL WHEN ($expires) = 0 THEN 9223372036854775807
                ELSE CEIL(GREATEST(0, ($expires) - UNIX_TIMESTAMP()) / 86400) END",
            'remaining_bytes' => "CASE WHEN Status IN ('limited', 'end_of_volume') THEN 0
                WHEN ($limit) = 0 THEN 9223372036854775807 ELSE GREATEST(0, ($limit) - ($used)) END",
        };
    }

    public static function usage(array $row, int $now): array
    {
        $cached = json_decode((string) ($row['user_info'] ?? ''), true);
        $info = $row['panel_usage'] ?? (is_array($cached) ? $cached : []);
        $status = self::listStatus($row, $now);
        $onHold = in_array($status, ['on_hold', 'send_on_hold'], true);
        $expired = in_array($status, ['expired', 'end_of_time'], true);
        $depleted = in_array($status, ['limited', 'end_of_volume'], true);
        $expires = !$onHold && array_key_exists('expire', $info) && ($info['expire'] === null || is_numeric($info['expire']))
            ? max(0, (int) $info['expire']) : null;
        $limit = array_key_exists('data_limit', $info) && ($info['data_limit'] === null || is_numeric($info['data_limit']))
            ? (int) $info['data_limit'] : null;
        $used = is_numeric($info['used_traffic'] ?? null) ? max(0, (int) $info['used_traffic']) : null;
        return [
            'expires_at' => $expires,
            'days_remaining' => $expired ? 0 : ($expires === null ? null : ($expires === 0 ? -1 : (int) ceil(max(0, $expires - $now) / 86400))),
            'remaining_bytes' => $depleted ? 0 : ($limit === 0 ? -1 : ($limit > 0 && $used !== null ? max(0, $limit - $used) : null)),
        ];
    }

    public static function listStatus(array $row, int $now): string
    {
        if (isset($row['cached_list_state'])) {
            return (string) $row['cached_list_state'];
        }
        $status = $row['Status'];
        if (in_array($status, ['disabled', 'disablebyadmin'], true)) {
            return $status;
        }
        return SubscriptionStatus::observed($status, SubscriptionStatus::providerState($row['panel_usage'] ?? [], $now));
    }

    private static function compare($left, $right, string $sort, bool $ascending): int
    {
        if ($sort === 'expires_at') {
            $left = $left ?: null;
            $right = $right ?: null;
        }
        if ($left === null || $right === null) {
            return ($left === null) <=> ($right === null);
        }
        if ($sort === 'panel_user_id') {
            $order = (strlen($left) <=> strlen($right)) ?: strcmp($left, $right);
        } else {
            $order = ($left === -1 ? PHP_INT_MAX : $left) <=> ($right === -1 ? PHP_INT_MAX : $right);
        }
        return $ascending ? $order : -$order;
    }

    public static function cachedPanelUserId(array $row): ?string
    {
        $cached = json_decode((string) ($row['user_info'] ?? ''), true);
        if (isset($cached['username']) && $cached['username'] !== ($row['username'] ?? null)) {
            return null;
        }
        return self::numericId($cached['panel_user_id'] ?? null);
    }

    public static function preservePanelUserId(array $invoice, array $panelData): array
    {
        if (!isset($panelData['panel_user_id'])
            && ($panelData['username'] ?? $invoice['username']) === $invoice['username']
            && ($id = self::cachedPanelUserId($invoice)) !== null) {
            $panelData['panel_user_id'] = $id;
        }
        return $panelData;
    }

    public static function detailPanelUserId(PDO $pdo, array $invoice, mixed $liveId = null): ?string
    {
        if ($liveId !== null) {
            return self::livePanelUserId($pdo, $invoice, $liveId) ?? self::cachedPanelUserId($invoice);
        }
        [$row] = self::addPanelIds($pdo, [$invoice]);
        return $row['panel_user_id'] ?? null;
    }

    public static function livePanelUserId(PDO $pdo, array $invoice, mixed $liveId = null): ?string
    {
        $id = self::numericId($liveId);
        if ($id !== null) {
            return $id;
        }

        // Rebecca may omit the numeric ID in an individual response.
        [$enriched] = self::addPanelIds($pdo, [$invoice], useCachedId: false);
        return $enriched['panel_user_id'] ?? null;
    }

    /** Load numeric IDs by exact username in batches grouped by panel. */
    public static function addPanelIds(PDO $pdo, array $rows, bool $includeUsage = false, bool $useCachedId = true, bool $stagedOnly = false): array
    {
        $byPanel = [];
        $legacyNames = [];
        foreach ($rows as $row) {
            if (!empty($row['Service_location']) && isset($row['username']) && $row['username'] !== '') {
                $byPanel[$row['Service_location']] = true;
                if (!$stagedOnly && !RebeccaAccountClaims::hasPresentationProof($row)) {
                    $legacyNames[$row['Service_location']][] = (string) $row['username'];
                }
            }
        }
        if ($byPanel === []) {
            return $rows;
        }

        $marks = implode(',', array_fill(0, count($byPanel), '?'));
        $stmt = $pdo->prepare("SELECT name_panel FROM marzban_panel WHERE type = 'rebecca' AND name_panel IN ($marks)");
        $stmt->execute(array_keys($byPanel));
        $panels = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $stagedPanels = self::presentationPanels($pdo, $panels);
        $accounts = [];
        $claimIds = [];
        $stagedRows = [];
        foreach ($rows as $row) {
            if (array_key_exists($row['Service_location'] ?? '', $stagedPanels)) {
                $stagedRows[$row['Service_location']][] = $row;
            }
        }
        foreach ($panels as $panel) {
            if (array_key_exists($panel, $stagedPanels)) {
                try {
                    $claimIds[$panel] = $stagedPanels[$panel]?->presentationIds($stagedRows[$panel] ?? []) ?? [];
                } catch (\Throwable) {
                    $claimIds[$panel] = [];
                }
                continue;
            }
            if ($stagedOnly) {
                continue;
            }
            foreach (array_chunk(array_values(array_unique($legacyNames[$panel] ?? [])), 25) as $usernames) {
                foreach (Rebecca::rebeccaListUsers($panel, usernames: $usernames) as $user) {
                    $account = ['panel_user_id' => self::numericId($user['id'] ?? null)];
                    if ($includeUsage) {
                        $account['panel_usage'] = array_intersect_key($user, array_flip(['expire', 'data_limit', 'used_traffic', 'status']));
                    }
                    $accounts[$panel][(string) ($user['username'] ?? '')] = $account;
                }
            }
        }
        foreach ($rows as &$row) {
            if (array_key_exists($row['Service_location'] ?? '', $stagedPanels) || RebeccaAccountClaims::hasPresentationProof($row)) {
                $id = $claimIds[$row['Service_location'] ?? ''][$row['id_invoice'] ?? ''] ?? null;
                $cache = $id === null ? [] : json_decode((string) $row['user_info'], true);
                $row['panel_user_id'] = $id;
                $row['panel_usage'] = array_intersect_key($cache, ['expire' => true, 'data_limit' => true, 'used_traffic' => true]);
                unset($row['cached_list_state']);
                continue;
            }
            if ($stagedOnly) {
                if ($useCachedId) {
                    $row['panel_user_id'] = self::cachedPanelUserId($row);
                }
                continue;
            }
            $account = $accounts[$row['Service_location'] ?? ''][$row['username'] ?? ''] ?? [];
            if (!isset($account['panel_user_id'])) {
                $account['panel_user_id'] = $useCachedId ? self::cachedPanelUserId($row) : null;
            }
            $usage = $account['panel_usage'] ?? [];
            if (isset($row['id_user'], $row['id_invoice'], $row['Status']) && array_key_exists('user_info', $row)
                && in_array($row['Status'], ['send_on_hold', 'on_hold'], true)
                && in_array($usage['status'] ?? '', ['active', 'expired', 'limited', 'disabled'], true)
                && array_key_exists('expire', $usage) && ($usage['expire'] === null || is_numeric($usage['expire']))) {
                try {
                    $row['Status'] = SubscriptionInvoice::savePanelSnapshot($pdo, $row, $usage + [
                        'panel_user_id' => $account['panel_user_id'],
                        'username' => $row['username'],
                        'on_hold_expire_duration' => null,
                    ], usageOnly: true);
                } catch (\Throwable $error) {
                    error_log('[subscription list] provider snapshot persistence failed (' . $error::class . ')');
                }
            }
            $row = array_replace($row, $account);
        }
        unset($row);
        return $rows;
    }

    /** A staged panel with an invalid binding stays present with no usable claim. */
    private static function presentationPanels(PDO $pdo, array $panels): array
    {
        if ($panels === []) {
            return [];
        }
        try {
            if (!RebeccaAccountClaims::available($pdo)) {
                return [];
            }
            $marks = implode(',', array_fill(0, count($panels), '?'));
            $stmt = $pdo->prepare("SELECT * FROM marzban_panel WHERE type='rebecca' AND name_panel IN ($marks)");
            $stmt->execute($panels);
            $staged = array_fill_keys($panels, null);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $panel) {
                try {
                    $staged[$panel['name_panel']] = RebeccaAccountClaims::forPanel($pdo, $panel);
                } catch (\Throwable) {
                    $staged[$panel['name_panel']] = null;
                }
            }
            return $staged;
        } catch (\Throwable) {
            return array_fill_keys($panels, null);
        }
    }
}
