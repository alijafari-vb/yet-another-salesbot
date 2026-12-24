<?php

declare(strict_types=1);

$file = getenv('FAOXIMA_MARZBAN_FIXTURE_STATE');
$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$respond = static function (int $status, array $data): never {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_THROW_ON_ERROR);
    exit;
};
$respondRaw = static function (int $status, string $body): never {
    http_response_code($status);
    header('Content-Type: application/json');
    echo $body;
    exit;
};
$load = static function () use ($file): array {
    return json_decode(file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
};
$save = static function (array $state) use ($file): void {
    file_put_contents($file, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);
};
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if ($method === 'GET' && preg_match('~\A/(alpha|beta|gamma)/sub/([a-z0-9-]+)\z~', $path, $parts)) {
    $fixture = $load();
    $links = array_column($fixture[$parts[1]]['accounts'], 'subscription_url');
    if (!empty($fixture[$parts[1]]['oldStillActive'])) $respond(200, []);
    $respond($auth === '' && in_array($path, $links, true) ? 200 : 410, []);
}
if (!preg_match('/\ABearer fixture-(alpha|beta|gamma|global)\z/', $auth, $identity)) {
    $respond(401, ['detail' => 'Invalid API key']);
}
$seller = $identity[1];
$adminId = ['alpha' => 51, 'beta' => 52, 'gamma' => 53, 'global' => 51][$seller];
$state = $load();
$panelState = $state[$seller] ?? [];
$recordCall = static function (string $entry) use (&$state, $seller, $save): void {
    if (!empty($state[$seller]['recordCalls'])) {
        $state[$seller]['calls'][] = $entry;
        if (count($state[$seller]['calls']) > 160) {
            $state[$seller]['calls'] = array_slice($state[$seller]['calls'], -160);
        }
        $save($state);
    }
};
$findById = static function (array &$state, string $seller, int $id): ?string {
    foreach (($state[$seller]['accounts'] ?? []) as $name => $account) {
        if ((int) ($account['id'] ?? 0) === $id) {
            return (string) $name;
        }
    }
    return null;
};
$findAnyUsername = static function (array $state, string $name): bool {
    foreach ($state as $panel) {
        if (is_array($panel) && isset($panel['accounts'][$name])) {
            return true;
        }
    }
    return false;
};
$consumeReadUnavailable = static function () use (&$state, $seller, $save): bool {
    if (!empty($state[$seller]['readUnavailable'])) {
        $state[$seller]['readUnavailable'] = false;
        $save($state);
        return true;
    }
    return false;
};
$wrongOwner = static function (array $account) use (&$state, $seller): array {
    if (!empty($state[$seller]['wrongReadOwner'])) {
        $account['admin_id'] = $seller === 'alpha' ? 52 : 51;
    }
    return $account;
};

if ($method === 'GET' && $path === '/api/system') {
    $recordCall('GET /api/system');
    $mode = (string) ($panelState['systemMode'] ?? ($panelState['contract'] ?? 'legacy'));
    if ($mode === '404') {
        $respond(404, ['detail' => 'not found']);
    }
    if ($mode === 'error') {
        $respond(503, ['detail' => 'Fixture system unavailable']);
    }
    if ($mode === 'incomplete') {
        $respondRaw(200, '{"version":');
    }
    if ($mode === 'empty') {
        $respondRaw(200, '');
    }
    if ($mode === 'incompatible') {
        $respond(200, ['version' => '0.4.0', 'api_version' => 3, 'contract' => 'v3']);
    }
    if (in_array($mode, ['by-id', 'by_id'], true)) {
        $respond(200, [
            'version' => '0.3.0+9a12b9fa143fb753ca1a2fb15c32606c396c2c9f',
            'api_version' => 2,
            'contract' => 'by_id',
            'capabilities' => ['users.by_id', 'user.rename_username', 'usage', 'reset', 'revoke_sub'],
        ]);
    }
    if ($mode === 'commit-only') {
        $respond(200, ['version' => '9a12b9fa143fb753ca1a2fb15c32606c396c2c9f']);
    }
    $respond(200, ['version' => '0.3.0', 'api_version' => 1, 'contract' => 'legacy']);
}
if ($path === '/api/admin' && $method === 'GET') {
    $recordCall('GET /api/admin');
    $role = (string) ($panelState['adminRole'] ?? ($seller === 'global' ? 'full_access' : 'reseller'));
    $status = (string) ($panelState['adminStatus'] ?? 'active');
    $respond(200, ['id' => $adminId, 'role' => $role, 'status' => $status]);
}
if ($seller === 'global' || (($panelState['adminRole'] ?? 'reseller') === 'full_access')) {
    $respond(403, ['detail' => 'Permission denied']);
}

$contract = (string) ($panelState['contract'] ?? 'legacy');
$byId = in_array($contract, ['by-id', 'by_id'], true);
$byIdDisabled = !empty($panelState['disableById']);
if ($contract !== 'legacy' && !$byId) {
    $respond(404, ['detail' => 'not found']);
}

$revoke = static function (string $name) use (&$state, $seller, $save, $respond, $adminId, $contract, $recordCall): never {
    $recordCall(($contract === 'legacy' ? 'POST /api/user/{name}/revoke_sub' : 'POST /api/users/by-id/{id}/revoke_sub'));
    if (!isset($state[$seller]['accounts'][$name])) $respond(404, ['detail' => 'User not found']);
    $state[$seller]['rotations'] = ($state[$seller]['rotations'] ?? 0) + 1;
    $state[$seller]['accounts'][$name]['subscription_url'] = "/$seller/sub/" . bin2hex(random_bytes(16));
    $state[$seller]['readUnavailable'] = !empty($state[$seller]['loseRotation']);
    $save($state);
    $respond(!empty($state[$seller]['readUnavailable']) ? 503 : 200, []);
};

// Old username routes are kept for legacy panels and compatibility checks.
if ($method === 'PATCH' && preg_match('~\A/api/user/([a-z0-9-]{1,100})\z~', $path)) {
    $respond(405, ['detail' => 'Method Not Allowed']);
}
if ($method === 'POST' && preg_match('~\A/api/user/([a-z0-9-]{1,100})/revoke_sub\z~', $path, $match)) {
    $revoke($match[1]);
}
if ($method === 'POST' && preg_match('~\A/api/user/([a-z0-9-]{1,100})/(reset|revoke_sub)\z~', $path, $match)) {
    $name = $match[1];
    if (!isset($state[$seller]['accounts'][$name])) $respond(404, ['detail' => 'User not found']);
    if ($match[2] === 'reset') {
        $recordCall('POST /api/user/{name}/reset');
        $state[$seller]['accounts'][$name]['used_traffic'] = 0;
        $state[$seller]['resets'] = ($state[$seller]['resets'] ?? 0) + 1;
        $save($state);
        $respond(200, []);
    }
}
if ($method === 'GET' && preg_match('~\A/api/user/([a-z0-9-]{1,100})/usage\z~', $path, $match)) {
    $recordCall('GET /api/user/{name}/usage');
    $account = $state[$seller]['accounts'][$match[1]] ?? null;
    if ($account === null) $respond(404, ['detail' => 'User not found']);
    $respond(200, ['id' => $account['id'], 'used_traffic' => $account['used_traffic'], 'data_limit' => $account['data_limit'], 'expire' => $account['expire']]);
}
if ($path === '/api/v2/users' && $method === 'POST') {
    $recordCall('POST /api/v2/users');
    $service = json_decode(file_get_contents('php://input'), true, 16, JSON_THROW_ON_ERROR);
    $name = $service['username'];
    if (($service['service_id'] ?? null) !== $adminId + 20 || ($service['data_limit_reset_strategy'] ?? null) !== 'no_reset') {
        $respond(403, ['detail' => 'Unexpected service or quota policy']);
    }
    if ($findAnyUsername($state, $name)) {
        $save($state);
        $respond(409, ['detail' => 'User username already exists']);
    }
    $state[$seller]['creates']++;
    $state[$seller]['accounts'][$name] = $service + ['used_traffic' => 2147483648, 'id' => 1000 * $adminId + $state[$seller]['creates'], 'admin_id' => $adminId, 'subscription_url' => "/$seller/sub/$name"];
    $loseReply = isset($state[$seller]['loseCreateFor'])
        ? $state[$seller]['loseCreateFor'] === $name : $seller === 'alpha';
    $state[$seller]['readUnavailable'] = $loseReply;
    $save($state);
    if ($loseReply) {
        for ($count = 0; $count < 80 && !file_exists($file . '.release'); $count++) {
            usleep(25000);
        }
        $respond(503, ['detail' => 'Fixture response lost after provisioning']);
    }
    if (!empty($state[$seller]['createIncomplete'])) {
        $respondRaw(200, '{"username":');
    }
    $respond(200, $state[$seller]['accounts'][$name]);
}
if ($method === 'GET' && $path === '/api/users') {
    $recordCall('GET /api/users');
    $name = $_GET['username'] ?? null;
    $account = is_string($name) ? ($state[$seller]['accounts'][$name] ?? null) : null;
    $respond(200, ['users' => $account === null ? [] : [$account]]);
}
if ($method === 'PUT' && preg_match('~\A/api/v2/users/([a-z0-9-]{1,100})\z~', $path, $userRoute)) {
    $recordCall('PUT /api/v2/users/{name}');
    $account = $state[$seller]['accounts'][$userRoute[1]] ?? null;
    if ($account === null) {
        $respond(404, ['detail' => 'User not found']);
    }
    $change = json_decode(file_get_contents('php://input'), true, 16, JSON_THROW_ON_ERROR);
    if (array_keys($change) === ['expire']) {
        if (!is_int($change['expire']) || $change['expire'] <= $account['expire']) {
            $respond(409, ['detail' => 'Unexpected renewal']);
        }
        $account['expire'] = $change['expire'];
    } else {
        foreach ($change as $key => $value) {
            if (!in_array($key, ['username'], true)) $account[$key] = $value;
        }
    }
    $state[$seller]['accounts'][$userRoute[1]] = $account;
    if (array_keys($change) === ['expire']) $state[$seller]['renewals'] = ($state[$seller]['renewals'] ?? 0) + 1;
    $loseReply = ($state[$seller]['loseRenewalReply'] ?? false) || ($state[$seller]['loseRenewalFor'] ?? null) === $userRoute[1];
    if (array_keys($change) === ['expire']) $state[$seller]['readUnavailable'] = $loseReply;
    $save($state);
    if (!empty($state[$seller]['updateIncomplete'])) {
        $respondRaw(200, '{"username":');
    }
    $respond($loseReply ? 503 : 200, $loseReply ? ['detail' => 'Fixture response lost after renewal'] : $account);
}
if ($method === 'GET' && preg_match('~\A/api/user/([a-z0-9-]{1,100})\z~', $path, $userRoute)) {
    $recordCall('GET /api/user/{name}');
    if ($consumeReadUnavailable()) {
        $respond(503, ['detail' => 'Fixture read-back temporarily unavailable']);
    }
    if (!empty($panelState['legacyIncompleteRead'])) {
        $respondRaw(200, '{"username":');
    }
    $account = $state[$seller]['accounts'][$userRoute[1]] ?? null;
    if ($account !== null) $account = $wrongOwner($account);
    $respond($account === null ? 404 : 200, $account ?? ['detail' => 'User not found']);
}

// New by-id routes. Old panels return a route error; capability handling must not call that "User not found".
if (preg_match('~\A/api/users/by-id/([0-9]+)(?:/(usage|reset|revoke_sub))?\z~', $path, $match)) {
    if (!$byId || $byIdDisabled || $contract === 'legacy' || !empty($panelState['byIdStatus'])) {
        $recordCall("$method /api/users/by-id/{id}" . (isset($match[2]) ? '/'.$match[2] : ''));
        $respond(!empty($panelState['byIdStatus']) ? (int) $panelState['byIdStatus'] : 404, ['detail' => 'not found']);
    }
    $id = (int) $match[1];
    $action = $match[2] ?? null;
    $name = $findById($state, $seller, $id);
    $recordCall($method . ' /api/users/by-id/{id}' . ($action ? '/' . $action : ''));
    if ($action === 'usage' && $method === 'GET') {
        if ($name === null) $respond(404, ['detail' => 'User not found']);
        $account = $state[$seller]['accounts'][$name];
        if (!empty($panelState['usageIncomplete'])) $respond(200, []);
        if (($panelState['usageMode'] ?? '') === 'truncated') $respondRaw(200, '{"used_traffic":');
        if (($panelState['usageMode'] ?? '') === 'wrong_id') $account['id'] = $id + 1;
        $respond(200, ['id' => $account['id'], 'used_traffic' => $account['used_traffic'], 'data_limit' => $account['data_limit'], 'expire' => $account['expire']]);
    }
    if ($action === 'reset' && $method === 'POST') {
        if ($name === null) $respond(404, ['detail' => 'User not found']);
        if (!empty($panelState['resetForbidden'])) $respond(403, ['detail' => 'Not enough permissions']);
        $state[$seller]['accounts'][$name]['used_traffic'] = 0;
        $state[$seller]['resets'] = ($state[$seller]['resets'] ?? 0) + 1;
        $save($state);
        $respond(200, []);
    }
    if ($action === 'revoke_sub' && $method === 'POST') {
        if ($name === null) $respond(404, ['detail' => 'User not found']);
        $state[$seller]['rotations'] = ($state[$seller]['rotations'] ?? 0) + 1;
        $state[$seller]['accounts'][$name]['subscription_url'] = "/$seller/sub/" . bin2hex(random_bytes(16));
        $state[$seller]['readUnavailable'] = !empty($state[$seller]['loseRotation']);
        $save($state);
        $respond(!empty($state[$seller]['readUnavailable']) ? 503 : 200, []);
    }
    if ($method === 'GET' && $action === null) {
        if ($consumeReadUnavailable()) {
            $respond(503, ['detail' => 'Fixture read-back temporarily unavailable']);
        }
        $readMode = (string) ($panelState['byIdReadMode'] ?? '');
        if ($readMode === 'truncated') $respondRaw(200, '{"id":');
        if ($readMode === 'empty_body') $respondRaw(200, '');
        if ($readMode === 'empty_object') $respond(200, []);
        if ($readMode === 'scalar') $respondRaw(200, '"not-an-object"');
        if ($name === null) $respond(404, ['detail' => 'User not found']);
        $account = $wrongOwner($state[$seller]['accounts'][$name]);
        $respond(200, $account);
    }
    if ($method === 'PUT' && $action === null) {
        if ($name === null) $respond(404, ['detail' => 'User not found']);
        $change = json_decode(file_get_contents('php://input'), true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($change)) $respond(422, ['detail' => 'Invalid body']);
        $account = $state[$seller]['accounts'][$name];
        if (array_keys($change) === ['expire']) {
            if (!is_int($change['expire']) || $change['expire'] <= $account['expire']) {
                $respond(409, ['detail' => 'Unexpected renewal']);
            }
            $account['expire'] = $change['expire'];
            $state[$seller]['renewals'] = ($state[$seller]['renewals'] ?? 0) + 1;
        } else {
            foreach ($change as $key => $value) {
                if ($key !== 'username') $account[$key] = $value;
            }
        }
        $state[$seller]['accounts'][$name] = $account;
        $loseReply = ($state[$seller]['loseRenewalReply'] ?? false) || ($state[$seller]['loseRenewalFor'] ?? null) === $name;
        if (array_keys($change) === ['expire']) $state[$seller]['readUnavailable'] = $loseReply;
        $save($state);
        if (!empty($panelState['byIdUpdateMode'])) {
            $mode = (string) $panelState['byIdUpdateMode'];
            if ($mode === 'truncated') $respondRaw(200, '{"id":');
            if ($mode === 'empty_object') $respond(200, []);
            if ($mode === 'missing_username') $respond(200, ['id' => $id]);
            if ($mode === 'empty_body') $respondRaw(200, '');
        }
        $respond($loseReply ? 503 : 200, $loseReply ? ['detail' => 'Fixture response lost after renewal'] : $account);
    }
    if ($method === 'PATCH' && $action === null) {
        if ($name === null) $respond(404, ['detail' => 'User not found']);
        $change = json_decode(file_get_contents('php://input'), true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($change) || array_keys($change) !== ['username']) $respond(422, ['detail' => 'Only username can be patched']);
        $newName = $change['username'];
        if (!is_string($newName) || strlen($newName) < 3 || strlen($newName) > 32 || !preg_match('/\A[A-Za-z0-9._@-]+\z/D', $newName)) {
            $respond(422, ['detail' => 'Invalid username']);
        }
        if (!empty($panelState['renameForcedConflict'])) {
            $respond(409, ['detail' => 'Rename conflict']);
        }
        if ($findAnyUsername($state, $newName)) {
            $respond(409, ['detail' => 'User username already exists']);
        }
        $mode = (string) ($panelState['renameIncompleteMode'] ?? '');
        if ($mode === 'not_applied') {
            $respondRaw(200, '{"id":');
        }
        $account = $state[$seller]['accounts'][$name];
        unset($state[$seller]['accounts'][$name]);
        $account['username'] = $newName;
        $state[$seller]['accounts'][$newName] = $account;
        $state[$seller]['renames'] = ($state[$seller]['renames'] ?? 0) + 1;
        $lost = !empty($panelState['loseRenameReply']) || ($panelState['loseRenameFor'] ?? null) === $name;
        if ($lost) {
            $state[$seller]['readUnavailable'] = !empty($panelState['loseRenameReadFail']);
        }
        $save($state);
        if ($mode === 'applied') {
            $respondRaw(200, '{"id":');
        }
        if ($mode === 'empty_object') {
            $respond(200, []);
        }
        if (!empty($panelState['renameWrongGuard'])) {
            $key = (string) $panelState['renameWrongGuard'];
            $current = $state[$seller]['accounts'][$newName][$key] ?? null;
            $state[$seller]['accounts'][$newName][$key] = is_int($current) ? $current + 7 : 'tampered';
            $save($state);
        }
        if ($lost) {
            $respond(503, ['detail' => 'Fixture response lost after rename']);
        }
        $respond(200, $state[$seller]['accounts'][$newName]);
    }
    if ($method === 'DELETE' && $action === null) {
        if ($name === null) $respond(404, ['detail' => 'User not found']);
        unset($state[$seller]['accounts'][$name]);
        $state[$seller]['deletes'] = ($state[$seller]['deletes'] ?? 0) + 1;
        $save($state);
        $respond(200, ['deleted' => true]);
    }
    $respond(404, ['detail' => 'not found']);
}

$respond(404, ['detail' => 'not found']);
