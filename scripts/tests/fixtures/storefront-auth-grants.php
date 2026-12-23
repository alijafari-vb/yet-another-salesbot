<?php

declare(strict_types=1);

use Faoxima\Api\Runtime\StorefrontAccounts;
use Faoxima\Api\Runtime\StorefrontTelegramAuth;
use Faoxima\Orders\Checkout\StorefrontIdentityLink;

// Called only inside seller-bots.php's disposable CLI fixture.
if (PHP_SAPI !== 'cli' || !isset($db, $shop)) {
    exit(1);
}
$check = static function (bool $ok, string $reason): void {
    if (!$ok) throw new RuntimeException($reason);
};
$reject = static function (callable $attempt) use ($check): void {
    try {
        $attempt();
    } catch (DomainException) {
        return;
    }
    $check(false, 'Invalid proof succeeded');
};
$id = bin2hex(random_bytes(16));
$db->prepare("INSERT INTO storefront_account (id,login_key,password_hash) VALUES (UNHEX(?),?,'disabled')")
    ->execute([$id, $id]);
$account = ['id' => $id, 'revision' => 1];
$web = StorefrontAccounts::customer($db, 21, $id);
$sender = '710000010008';
$link = new StorefrontIdentityLink($db, 21, 'alpha', $shop['botToken']);
$auth = new StorefrontTelegramAuth($db, 'alpha', $shop);
session_id(bin2hex(random_bytes(16)));
$browser = hash('sha256', session_id());
$pair = static function (bool $grant) use ($link, $web, $browser, $sender, $account, $reject): void {
    $proof = $link->begin($web, $browser, '0', $grant);
    if ($grant) $reject(fn () => $link->confirm($sender, $proof));
    $link->confirm($sender, $proof, true);
    $history = $link->preview($web, $browser, $proof);
    $link->redeem($web, $browser, $proof, $history['digest'], $grant ? $account : null);
};
$approve = static function (string $purpose) use ($auth, $sender, $reject): array {
    $r = $auth->begin($purpose);
    $challenge = $r['challenge'];
    $reject(fn () => $auth->bot($sender, $challenge, true));
    $auth->bot($sender, $challenge, false);
    $reject(fn () => $auth->bot('710000010009', $challenge, true));
    $auth->bot($sender, $challenge, true);
    $reject(fn () => $auth->bot($sender, $challenge, true));
    return $r;
};
$pair(false);
$check(!$link->allowsLogin($web), 'Existing history link gained authority');
$check($auth->finish('tg-poll', $approve('reset'))['state'] === 'unlinked', 'Legacy reset allowed');
$link->disconnect($web);
$pair(true);
$login = $approve('login');
$issued = $auth->finish('tg-poll', $login)['account'];
$check($issued['id'] === $id && StorefrontAccounts::current($db, $issued), 'Wrong derived account');
$reject(fn () => $auth->finish('tg-poll', $login));
$stale = $approve('reset');
$link->disconnect($web);
$pair(true);
$reject(fn () => $auth->finish('tg-poll', $stale));
$check(!StorefrontAccounts::current($db, $issued), 'Relink restored an old session');
$expired = $approve('login');
$db->prepare('UPDATE storefront_auth_request SET expires_at=1 WHERE challenge_hash=UNHEX(?)')
    ->execute([hash('sha256', $expired['challenge'])]);
$reject(fn () => $auth->finish('tg-poll', $expired));
$first = $approve('reset');
$second = $approve('reset');
$check($auth->finish('tg-reset', $first + ['password' => bin2hex(random_bytes(16))]) === ['authenticated' => false], 'Reset failed');
$reject(fn () => $auth->finish('tg-poll', $second));
$reject(fn () => $auth->finish('tg-poll', $first));
$link->disconnect($web);
