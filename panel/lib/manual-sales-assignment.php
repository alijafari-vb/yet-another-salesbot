<?php

use Faoxima\Admin\Reporting\ManualSalesAssignments as Assignments;
use Faoxima\Admin\Reporting\ManualSalesDossier;
use Faoxima\Admin\Reporting\ManualSalesDossierSchema;

$assign = $input('assign');
$targetId = $input('id');
$assignmentArgs = ['assign' => $assign, 'id' => $targetId];
$action = $post('_action');
$target = $candidates = null;
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$peopleWriteReady = ManualSalesDossierSchema::writable($pdo);

if ($assign !== '') {
    $target = Assignments::target($pdo, $assign, $targetId);
    if (!$peopleWriteReady) {
        http_response_code(503);
        $error = 'ثبت انتساب هنوز برای این نصب آماده نیست. پس از آماده‌سازی جدول‌های پرونده دوباره تلاش کنید.';
        return;
    }
    if ($search !== '') {
        $candidates = ManualSalesDossier::people($pdo, $search, (int) $input('page'));
    }
}

if (!$isPost) {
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
if ($target === null || $action !== 'assign_person') {
    throw new InvalidArgumentException('درخواست برای این صفحه معتبر نیست.');
}

$token = $post('assignment_token');
$entry = $_SESSION['fx_dossier_forms'][$token] ?? null;
$personIdToAssign = $post('person_id');
if ($entry === null || $entry['until'] < time() || $entry['actor'] !== $actorId || $entry['args'] !== $assignmentArgs
    || !isset($entry['candidates'][$personIdToAssign])) {
    throw new InvalidArgumentException('فرم معتبر نیست. پرونده را دوباره از نتایج انتخاب کنید.');
}
unset($_SESSION['fx_dossier_forms'][$token]);

$assignment = Assignments::preview($pdo, $assign, $targetId, $personIdToAssign, $post('reason'));
$reviewedCustomer = array_intersect_key($entry['candidates'][$personIdToAssign], ['id' => true, 'display_name' => true]);
if ($assignment['target'] !== $entry['target'] || $assignment['customer'] !== $reviewedCustomer) {
    throw new InvalidArgumentException('اطلاعات سفارش، اشتراک یا پرونده تغییر کرده است. فرم را دوباره بررسی کنید.');
}
Assignments::confirm($pdo, $assignment, $actorId, $token);
$_SESSION['fx_dossier_notice'] = $assign === 'debtor' ? 'بدهکار سفارش ثبت شد.' : 'مالک فعلی اشتراک ثبت شد.';
header('Location: ' . $url(['person' => $personIdToAssign]), true, 303);
exit;
