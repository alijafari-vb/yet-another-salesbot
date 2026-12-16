<?php

declare(strict_types=1);

use Faoxima\Api\Runtime\Auth;

$fixtureKey = getenv('FAOXIMA_IDENTITY_FIXTURE_KEY');
$dsn = getenv('FAOXIMA_TEST_DSN');
if (PHP_SAPI !== 'cli-server' || !$fixtureKey || !$dsn) {
    http_response_code(404);
    return;
}

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';
require_once dirname(__DIR__, 3) . '/docs/recovery/spike/customer-identity-link.php';

const FIXTURE_BOT_KEY = 'customer-identity-fixture-bot';

function telegram(string $method, array $parameters): array
{
    if ($method !== 'getChatMember' || $parameters['chat_id'] !== '@identity_fixture') {
        throw new LogicException('Unexpected fixture Telegram call.');
    }
    $query = $GLOBALS['pdo']->prepare('SELECT status FROM fixture_membership WHERE user_id = ?');
    $query->execute([(string) $parameters['user_id']]);
    $status = $query->fetchColumn();
    return $status === 'unavailable'
        ? ['ok' => false, 'error_code' => 400, 'description' => 'Fixture lookup unavailable']
        : ['ok' => true, 'result' => ['status' => $status ?: 'left']];
}

function respond(int $status, array $payload = []): void
{
    http_response_code($status);
    if ($status !== 204) {
        echo json_encode($payload, JSON_THROW_ON_ERROR);
    }
}

header('Content-Type: application/json');
header('Cache-Control: no-store');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

try {
    $pdo = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $link = new CustomerIdentityLink('https://identity.example.test', FIXTURE_BOT_KEY);
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['CONTENT_TYPE'] ?? '') !== 'application/json') {
        respond(405);
        return;
    }
    $input = json_decode(file_get_contents('php://input') ?: '{}', true, 16, JSON_THROW_ON_ERROR);
    if ($path === '/webview/confirm') {
        $link->confirmFromTelegram($input['initData'] ?? '');
        respond(204);
        return;
    }

    session_name('identity_fixture');
    session_start(['use_strict_mode' => 1, 'use_only_cookies' => 1, 'cookie_httponly' => 1, 'cookie_samesite' => 'Lax']);
    if ($path === '/browser/login' && hash_equals($fixtureKey, $_SERVER['HTTP_X_FIXTURE_KEY'] ?? '')) {
        session_regenerate_id(true);
        $_SESSION = ['subject' => $input['subject'], 'binding' => bin2hex(random_bytes(32))];
        respond(204);
        return;
    }
    $subject = $_SESSION['subject'] ?? null;
    if (!is_string($subject)) {
        respond(401);
        return;
    }

    switch ($path) {
        case '/browser/begin':
            respond(201, ['challenge' => $link->begin($subject, $_SESSION['binding'], $input['telegramId'])]);
            break;
        case '/browser/redeem':
            $_SESSION['customer_token'] = $link->redeem($subject, $_SESSION['binding'], $input['challenge']);
            respond(204);
            break;
        case '/browser/issue':
            $_SESSION['customer_token'] = $link->issueSession($subject);
            respond(204);
            break;
        case '/browser/customer':
            $user = Auth::userFromToken($_SESSION['customer_token'] ?? '');
            respond($user === null ? 401 : 200, $user === null ? [] : ['id' => $user['id']]);
            break;
        default:
            respond(404);
    }
} catch (DomainException) {
    respond(403);
} catch (InvalidArgumentException | TypeError | JsonException) {
    respond(400);
} catch (PDOException $e) {
    error_log($e->getMessage());
    respond(500);
}
