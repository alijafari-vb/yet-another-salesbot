<?php

use Faoxima\Admin\Reporting\ManualSalesAssignments as Assignments;
use Faoxima\Admin\Reporting\ManualSalesDossier;
use Faoxima\Admin\Reporting\ManualSalesDossierSchema;

$assign = $input('assign');
$targetId = $input('id');
$assignmentArgs = ['assign' => $assign, 'id' => $targetId];
$action = $post('_action');
$target = $candidates = $review = null;
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$peopleWriteReady = ManualSalesDossierSchema::writable($pdo);

if ($assign !== '') {
    $target = Assignments::target($pdo, $assign, $targetId);
    if (!$peopleWriteReady) {
        http_response_code(503);
        $error = 'ثبت انتساب هنوز برای این نصب آماده نیست. پس از آماده‌سازی جدول‌های پرونده دوباره تلاش کنید.';
        return;
    }
}

if (!$isPost) {
    if ($target !== null && $search !== '') {
        $candidates = ManualSalesDossier::people($pdo, $search, (int) $input('page'));
    }
    return;
}

if (!$peopleWriteReady) {
    http_response_code(503);
    $error = 'جدول‌های پرونده برای ثبت تغییر آماده نیستند.';
    return;
}

if ($personId === '' && $action === 'create_person') {
    $createToken = $_SESSION['fx_dossier_create'] ?? '';
    if ($createToken === '' || !hash_equals($createToken, $post('create_token'))) {
        throw new InvalidArgumentException('فرم ایجاد پرونده منقضی شده است. دوباره فرم را باز کنید.');
    }
    $id = Assignments::createPerson($pdo, $post('name'), $actorId, $createToken);
    unset($_SESSION['fx_dossier_create']);
    $_SESSION['fx_dossier_notice'] = 'پروندهٔ مشتری ایجاد شد.';
    $destination = $target === null ? ['person' => $id] : $assignmentArgs + ['q' => $id];
    header('Location: ' . $url($destination), true, 303);
    exit;
}
if ($target === null) {
    throw new InvalidArgumentException('درخواست برای این صفحه معتبر نیست.');
}

if ($action === 'preview') {
    $candidates = $search === '' ? null : ManualSalesDossier::people($pdo, $search, (int) $input('page'));
    $review = Assignments::preview($pdo, $assign, $targetId, $post('person_id'), $post('reason'));
    $target = $review['target'];
    $confirmToken = bin2hex(random_bytes(16));
    $pending = array_filter($_SESSION['fx_dossier_previews'] ?? [], static fn (array $entry): bool => $entry['until'] >= time());
    $pending[$confirmToken] = ['review' => $review, 'actor' => $actorId, 'args' => $assignmentArgs, 'until' => time() + 600];
    $_SESSION['fx_dossier_previews'] = array_slice($pending, -6, null, true);
    return;
}
if ($action !== 'confirm') {
    throw new InvalidArgumentException('روش ثبت انتساب معتبر نیست.');
}
$token = $post('preview_token');
$entry = $_SESSION['fx_dossier_previews'][$token] ?? null;
if ($entry === null || $entry['until'] < time() || $entry['actor'] !== $actorId || $entry['args'] !== $assignmentArgs) {
    throw new InvalidArgumentException('پیش‌نمایش منقضی شده یا به این صفحه تعلق ندارد. دوباره پیش‌نمایش بگیرید.');
}
// Consume the review before attempting the write; any retry needs a fresh review.
unset($_SESSION['fx_dossier_previews'][$token]);
Assignments::confirm($pdo, $entry['review'], $actorId, $token);
$_SESSION['fx_dossier_notice'] = $assign === 'debtor' ? 'بدهکار سفارش ثبت شد.' : 'مالک فعلی اشتراک ثبت شد.';
header('Location: ' . $url(['person' => $entry['review']['customer']['id']]), true, 303);
exit;
