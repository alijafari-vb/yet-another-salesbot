<?php

declare(strict_types=1);

use Faoxima\Telegram\Keyboard\NativeWorkspace;

require_once dirname(__DIR__, 2) . '/src/Telegram/Keyboard/NativeWorkspace.php';

function checkNative(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException($test);
    }
}

function rejectNative(string $route, array $model): void
{
    try {
        NativeWorkspace::message($route, $model);
    } catch (InvalidArgumentException | LengthException) {
        return;
    }
    throw new RuntimeException("Accepted invalid presentation on $route");
}

$routes = NativeWorkspace::routes();
$counts = [];
foreach ($routes as $route) {
    [$role] = explode('/', $route);
    $counts[$role] = ($counts[$role] ?? 0) + 1;
    $screen = NativeWorkspace::definition($route);
    $buttons = [];
    foreach ($screen['actions'] as $name => $label) {
        $buttons[$name] = $name === 'wcMethod' ? ['method' => 'manual', 'token' => 'manual'] : 'a' . count($buttons);
    }
    foreach ($screen['inputs'] as $name => $label) {
        $buttons['input:' . $name] = 'f' . count($buttons);
        $prompt = NativeWorkspace::message($route, ['prompt' => $name]);
        checkNative(str_contains($prompt['text'], $label), "$route input $name");
    }
    $buttons['back'] = 'back';
    $message = NativeWorkspace::message($route, ['store' => '<test>', 'actions' => $buttons]);
    checkNative(str_contains($message['text'], $screen['title']), "$route title");
    checkNative(!str_contains($message['text'], '<test>'), "$route escaping");
    $seen = [];
    foreach ($message['reply_markup']['inline_keyboard'] as $row) {
        checkNative(count($row) >= 1 && count($row) <= 2, "$route layout");
        foreach ($row as $button) {
            $value = $button['callback_data'];
            checkNative(strlen($value) <= 64 && str_starts_with($value, 'v3:'), "$route token");
            checkNative(!isset($seen[$value]) && $button['text'] !== '', "$route collision");
            $seen[$value] = true;
        }
    }
    checkNative(count($seen) === count($buttons), "$route missing button");
    $denied = NativeWorkspace::message($route, ['state' => 'denied', 'facts' => ['order' => 'secret'], 'actions' => $buttons]);
    checkNative(!str_contains($denied['text'], 'secret'), "$route hidden data");
    checkNative(count($denied['reply_markup']['inline_keyboard']) === 1, "$route hidden actions");
}
checkNative($counts === ['adminBot' => 19, 'mainBot' => 25, 'ownerBot' => 13, 'sellerBot' => 19], 'Route coverage');
$phone = NativeWorkspace::message('mainBot/phone', ['privateContact' => true]);
checkNative($phone['reply_markup']['keyboard'][0][0]['request_contact'] === true, 'Contact request');
$invalid = NativeWorkspace::message('sellerBot/crypto', ['facts' => ['address' => 'redacted'], 'actions' => ['crypto' => 'x']]);
checkNative(!isset($invalid['reply_markup']) && !str_contains($invalid['text'], 'redacted'), 'Seller provider isolation');
$payment = ['facts' => ['card' => 'protected', 'total' => '۱۲ تومان'], 'canPay' => true];
checkNative(str_contains(NativeWorkspace::message('mainBot/card', $payment)['text'], 'protected'), 'Current payment');
foreach (['unknown', 'expired', 'pending', 'offline'] as $state) {
    $outcome = NativeWorkspace::message('mainBot/card', $payment + ['state' => $state]);
    checkNative(!str_contains($outcome['text'], 'protected'), "Card visible in $state");
}
$review = NativeWorkspace::message('ownerBot/agencyFund', [
    'state' => 'confirm', 'facts' => ['method' => 'instant', 'total' => '۱۲ تومان'],
    'actions' => ['confirm' => 'unique1', 'cancel' => 'unique2'],
]);
checkNative(str_contains($review['text'], 'تأیید فوری'), 'Public method title');
rejectNative('ownerBot/agencyFund', ['state' => 'confirm']);
rejectNative('mainBot/chat', ['actions' => ['buy' => str_repeat('x', 62)]]);
rejectNative('mainBot/chat', ['actions' => ['buy' => 'same', 'wallet' => 'same']]);
rejectNative('mainBot/chat', ['actions' => ['buy' => 'x:y']]);
rejectNative('adminBot/finance', ['lines' => [str_repeat('x', 4100)]]);
rejectNative('mainBot/phone', ['prompt' => 'ref']);
rejectNative('mainBot/card', ['actions' => ['samplePhoto' => 'fake']]);
rejectNative('mainBot/methods', ['state' => 'unknown', 'actions' => ['pay3' => 'retry']]);
rejectNative('sellerBot/methods', ['actions' => ['gateway' => 'x']]);
rejectNative('sellerBot/wallet', ['facts' => ['agency' => 'x']]);
rejectNative('ownerBot/customer', ['actions' => ['manual' => 'x']]);
rejectNative('adminBot/persons', ['actions' => ['walletEdit' => 'x']]);
rejectNative('unknown/chat', []);
echo "Native presentation: 76 Telegram routes, scoped controls and failure cases passed.\n";

// Secondary interactions are resolved under the original route, never globally.
$cases = [
    'mainBot/agency' => 'wcAlert rates3 wcEntry',
    'ownerBot/creditHub' => 'wcAlert rates3 wcEntry',
    'ownerBot/customer' => 'clientOrders3 direct3 block3',
    'adminBot/realUser' => 'userDM realBlock',
    'mainBot/services' => 'subFilter',
    'sellerBot/services' => 'subFilter',
    'mainBot/chatService' => 'subFilter labelMulti exportMulti',
    'sellerBot/chatService' => 'subFilter labelMulti exportMulti',
    'mainBot/methods' => 'pay3',
    'ownerBot/chatBulk' => 'bulkAccept',
    'ownerBot/chatReceipt' => 'deny3',
    'mainBot/wallet' => 'ledger3',
    'sellerBot/wallet' => 'ledger3',
    'mainBot/payg' => 'mtCustom mtExplain',
    'ownerBot/payg' => 'mtCustom mtExplain',
];
$cases['ownerBot/subOps'] = $cases['adminBot/subOps'] = 'sendSub3 admName admDays admGB admLoc admPause admLink admTransfer admReserve';
foreach ($cases as $route => $expected) {
    $available = NativeWorkspace::panels($route);
    foreach (explode(' ', $expected) as $key) {
        checkNative(isset($available[$key]), "$route missing $key");
    }
}
$panelCount = 0;
foreach ($routes as $route) {
    foreach (NativeWorkspace::panels($route) as $key => $panel) {
        $panelCount++;
        $actions = ['cancel' => 'cancel'];
        foreach ($panel['actions'] as $name => $label) {
            $actions[$name] = $name === 'wcMethod' ? ['method' => 'instant', 'token' => 'instant'] : 'opt' . count($actions);
        }
        foreach ($panel['inputs'] as $name => $label) {
            $actions['input:' . $name] = 'prompt' . count($actions);
            $prompt = NativeWorkspace::message($route, ['panel' => $key, 'prompt' => $name, 'actions' => ['cancel' => 'leave']]);
            checkNative(str_contains($prompt['text'], $label), "$route $key $name prompt");
        }
        $view = NativeWorkspace::message($route, ['panel' => $key, 'actions' => $actions]);
        checkNative(str_contains($view['text'], $panel['title']), "$route $key title");
        checkNative(count(array_merge(...$view['reply_markup']['inline_keyboard'])) === count($actions), "$route $key options");
    }
}
$page = NativeWorkspace::message('adminBot/users', [
    'pagination' => ['number' => 2, 'pages' => 3],
    'actions' => ['previous' => 'p1', 'next' => 'p3', 'openRow' => [['token' => 'one', 'label' => 'کاربر']]],
]);
checkNative(str_contains($page['text'], '۲ از ۳'), 'Persian page position');
$change = ['panel' => 'admDays'];
$review = NativeWorkspace::message('adminBot/subOps', $change + [
    'state' => 'confirm', 'facts' => ['service' => 'A', 'expiry' => 'پایان دوره'],
    'actions' => ['confirm' => 'write', 'cancel' => 'leave', 'editDraft' => 'revise'],
]);
checkNative(count(array_merge(...$review['reply_markup']['inline_keyboard'])) === 3, 'Review, cancel and revise');
foreach (['offline' => 'retry', 'partial' => 'retryFailed', 'unknown' => 'refresh'] as $state => $key) {
    $result = NativeWorkspace::message('ownerBot/subOps', $change + ['state' => $state, 'actions' => [$key => 'one']]);
    checkNative($result['reply_markup']['inline_keyboard'][0][0]['callback_data'] === 'v3:one', "Recovery $state");
}
rejectNative('ownerBot/subOps', ['panel' => 'admTransfer', 'actions' => ['input:accepted3' => 'x']]);
rejectNative('adminBot/users', ['pagination' => ['number' => 1, 'pages' => 2], 'actions' => ['previous' => 'p']]);
rejectNative('adminBot/users', ['pagination' => ['number' => 3, 'pages' => 3], 'actions' => ['next' => 'p']]);
rejectNative('sellerBot/services', ['panel' => 'admName']);
rejectNative('sellerBot/charge', ['panel' => 'wcMethod']);
rejectNative('adminBot/persons', ['panel' => 'adjust']);
rejectNative('mainBot/methods', ['panel' => 'pay3', 'state' => 'unknown', 'actions' => ['spend3' => 'x']]);
rejectNative('mainBot/methods', ['panel' => 'pay3', 'state' => 'partial', 'actions' => ['spend3' => 'x']]);
echo "Native secondary panels: $panelCount scoped presentations checked.\n";
