<?php

declare(strict_types=1);

use Faoxima\Api\Endpoints\CustomerIdentity;
use Faoxima\Api\Runtime\CustomerIdentityLink;

$fixtureKey = getenv('FAOXIMA_IDENTITY_FIXTURE_KEY');
$dsn = getenv('FAOXIMA_TEST_DSN');
if (PHP_SAPI !== 'cli-server' || !$fixtureKey || !$dsn) {
    http_response_code(404);
    return;
}

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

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

if ($_SERVER['REQUEST_URI'] === '/default-off') {
    putenv('FAOXIMA_CUSTOMER_IDENTITY_STAGING');
    require dirname(__DIR__, 3) . '/api/customer-identity.php';
}

$pdo = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$_SERVER['HTTPS'] = 'on';
unset($_SERVER['FAOXIMA_AUTHENTICATED_SUBJECT']);
if (hash_equals($fixtureKey, $_SERVER['HTTP_X_FIXTURE_KEY'] ?? '')) {
    $_SERVER['FAOXIMA_AUTHENTICATED_SUBJECT'] = $_SERVER['HTTP_X_FIXTURE_SUBJECT'] ?? null;
}
CustomerIdentity::run(new CustomerIdentityLink($pdo, 'https://identity.example.test', FIXTURE_BOT_KEY),
    'https://storefront.example.test');
