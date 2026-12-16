<?php

use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;

$source = $target['order_id'] === null ? ['subscription' => $target['subscription_id']] : ['order' => $target['order_id']];
$searchArgs = $assignmentArgs + ['q' => $search, 'page' => $input('page')];
?>
<div class="ms-assignment">
    <section class="aw-card">
        <header class="aw-card__head ms-dossier-section-head">
            <span class="ms-dossier-metric-icon"><?= Icons::icon($assign === 'debtor' ? 'receipt' : 'server-stack') ?></span>
            <div><h2>مورد انتخاب‌شده</h2><p><?= $escape($target['panel_name']) ?></p></div>
        </header>
        <dl class="ms-facts">
            <div><dt>نام اشتراک</dt><dd><bdi><?= $escape($target['username']) ?></bdi></dd></div>
            <div><dt>شناسهٔ اشتراک</dt><dd><bdi><?= $escape($target['subscription_id']) ?></bdi></dd></div>
            <?php if ($target['order_id'] !== null): ?>
                <div><dt>شناسهٔ سفارش</dt><dd><bdi><?= $escape($target['order_id']) ?></bdi></dd></div>
                <div><dt>مبلغ سفارش</dt><dd><bdi><?= $number($target['amount']) ?></bdi> تومان</dd></div>
            <?php endif; ?>
            <div><dt><?= $assign === 'debtor' ? 'بدهکار ثبت‌شده' : 'مالک فعلی' ?></dt>
                <dd><?= $escape($target['previous_name'] ?? 'بدون انتساب') ?>
                    <?php if ($target['person_id'] !== null): ?><small><bdi><?= $escape($target['person_id']) ?></bdi></small><?php endif; ?>
                </dd>
            </div>
        </dl>
        <a class="btn btn-outline" href="<?= $escape('manual_sales.php?' . http_build_query($source)) ?>">بازگشت به جزئیات</a>
    </section>
    <?php if ($review !== null): ?>
        <section class="aw-card ms-assignment__review">
            <header class="aw-card__head ms-dossier-section-head">
                <span class="ms-dossier-metric-icon"><?= Icons::icon('check') ?></span>
                <div><h2>پیش‌نمایش انتساب</h2><p>پرونده و نتیجه را پیش از ثبت بررسی کنید.</p></div>
            </header>
            <dl class="ms-facts">
                <div><dt>پروندهٔ انتخاب‌شده</dt><dd><strong><?= $escape($review['customer']['display_name']) ?></strong>
                    <small><bdi><?= $escape($review['customer']['id']) ?></bdi></small></dd></div>
                <div><dt>علت ثبت</dt><dd><?= $escape($review['reason']) ?></dd></div>
            </dl>
            <p class="ms-assignment__impact"><?= $assign === 'debtor'
                ? ($target['paid_at'] === null ? 'ماندهٔ این سفارش در پروندهٔ انتخاب‌شده دیده می‌شود.' : 'این سفارش پرداخت‌شده در سوابق پروندهٔ انتخاب‌شده دیده می‌شود.')
                : 'اشتراک به فهرست اشتراک‌های فعلی این پرونده می‌رود. بدهکار سفارش‌های پیشین همان فرد ثبت‌شده باقی می‌ماند.' ?></p>
            <form method="post" action="<?= $escape($url($assignmentArgs)) ?>" class="aw-filter__actions">
                <?= Csrf::fx_csrf_field() ?>
                <input type="hidden" name="preview_token" value="<?= $escape($confirmToken) ?>">
                <button class="btn btn-primary" type="submit" name="_action" value="confirm">تأیید و ثبت انتساب</button>
                <a class="btn btn-outline" href="<?= $escape($url($searchArgs)) ?>">بازگشت به انتخاب پرونده</a>
            </form>
        </section>
    <?php elseif ($assign === 'debtor' && $target['person_id'] !== null): ?>
        <p class="aw-notice" role="status">این سفارش قبلاً بدهکار ثبت‌شده دارد.</p>
    <?php else: ?>
        <section class="aw-card">
            <header class="aw-card__head ms-dossier-section-head">
                <span class="ms-dossier-metric-icon"><?= Icons::icon('users') ?></span>
                <div><h2>انتخاب پروندهٔ مشتری</h2><p>برای تشخیص افراد هم‌نام، شناسهٔ هر پرونده را بررسی کنید.</p></div>
            </header>
            <form method="get" class="aw-filter">
                <input type="hidden" name="assign" value="<?= $escape($assign) ?>">
                <input type="hidden" name="id" value="<?= $escape($targetId) ?>">
                <label class="aw-field">نام یا شناسهٔ پرونده
                    <input type="search" name="q" maxlength="120" value="<?= $escape($search) ?>" required>
                </label>
                <button type="submit" class="btn btn-outline">یافتن پرونده</button>
            </form>
            <?php if ($candidates !== null && $candidates['items'] === []): ?>
                <p class="aw-note">پرونده‌ای پیدا نشد.</p>
            <?php elseif ($candidates !== null): ?>
                <form method="post" action="<?= $escape($url($searchArgs)) ?>" class="aw-form ms-assignment__form">
                    <?= Csrf::fx_csrf_field() ?>
                    <fieldset class="ms-assignment__matches">
                        <legend>نتیجهٔ جست‌وجو</legend>
                        <?php foreach ($candidates['items'] as $candidate): ?>
                            <label>
                                <input type="radio" name="person_id" value="<?= $escape($candidate['id']) ?>" required<?= $post('person_id') === $candidate['id'] ? ' checked' : '' ?>>
                                <span><strong><?= $escape($candidate['display_name']) ?></strong><small>شناسه <bdi><?= $escape($candidate['id']) ?></bdi></small></span>
                            </label>
                        <?php endforeach; ?>
                    </fieldset>
                    <label class="aw-field">علت انتساب <input type="text" name="reason" maxlength="250" required value="<?= $escape($post('reason')) ?>"></label>
                    <div class="aw-filter__actions"><button type="submit" class="btn btn-primary" name="_action" value="preview">بررسی پیش‌نمایش</button></div>
                </form>
                <?php $pager($candidates, 'page', $assignmentArgs + ['q' => $search]); ?>
            <?php endif; ?>
        </section>
        <?php $newPersonUrl = $url($searchArgs); require __DIR__ . '/manual-sales-person-form.php'; ?>
    <?php endif; ?>
</div>
