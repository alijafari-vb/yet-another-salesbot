<?php

use Faoxima\Admin\Reporting\ManualSaleReceipts;
use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Web\Support\Icons;

$received = ManualSales::collected($order);
$balance = (int) $order['amount'] - $received;
$retryReceipt = $input($_POST, '_action') === 'receive_part';
?>
<section class="aw-card ms-receipt-card" aria-labelledby="ms-receipt-title">
    <header class="aw-card__head ms-dossier-section-head">
        <span class="ms-dossier-metric-icon"><?= Icons::icon('wallet') ?></span>
        <div><h2 id="ms-receipt-title">دریافت‌های سفارش</h2><p>سفارش <bdi><?= $escape($order['id']) ?></bdi></p></div>
    </header>
    <dl class="ms-receipt-metrics">
        <div><dt>مبلغ سفارش</dt><dd><bdi><?= $number($order['amount']) ?></bdi> <small>تومان</small></dd></div>
        <div><dt>دریافت‌شده</dt><dd><bdi><?= $number($received) ?></bdi> <small>تومان</small></dd></div>
        <div class="ms-receipt-metrics__balance"><dt>مانده</dt><dd><bdi><?= $number($balance) ?></bdi> <small>تومان</small></dd></div>
    </dl>
    <?php if ($receiptGeneration === null): ?>
        <p class="ms-receipt-paused" role="status"><?= Icons::icon('clock') ?>
            <span><strong>ثبت و ابطال موقتاً متوقف است</strong><small>مانده و سوابق دریافت همچنان قابل مشاهده‌اند.</small></span>
        </p>
    <?php elseif ($balance > 0): ?>
        <form class="aw-form ms-receipt-form" method="post" action="<?= $escape($url($orderHref)) ?>">
            <?= $csrf ?>
            <input type="hidden" name="revision" value="<?= (int) $order['payment_revision'] ?>">
            <?php $commandKey = bin2hex(random_bytes(16)); ?>
            <input type="hidden" name="command_key" value="<?= $commandKey ?>">
            <input type="hidden" name="receipt_generation" value="<?= $receiptGeneration ?>">
            <input type="hidden" name="receipt_scope" value="<?= $signReceipt($order['id'], (int) $order['payment_revision'], $commandKey, null, $receiptGeneration) ?>">
            <div class="aw-field-grid">
                <label class="aw-field">مبلغ دریافت به تومان <input name="amount" inputmode="numeric" maxlength="20" required value="<?= $escape($retryReceipt ? $input($_POST, 'amount') : '') ?>"></label>
                <label class="aw-field">روش دریافت
                    <select name="receipt_method" data-native-select required>
                        <option value="">انتخاب روش</option>
                        <?php foreach (ManualSaleReceipts::METHODS as $key => $label): ?>
                            <option value="<?= $escape($key) ?>"<?= $retryReceipt && $input($_POST, 'receipt_method') === $key ? ' selected' : '' ?>><?= $escape($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
            <label class="aw-field">شمارهٔ پیگیری یا توضیح دریافت <input name="reason" maxlength="250" required value="<?= $escape($retryReceipt ? $input($_POST, 'reason') : '') ?>"></label>
            <footer><button class="btn btn-primary" type="submit" name="_action" value="receive_part"><?= Icons::icon('check') ?> ثبت دریافت</button></footer>
        </form>
    <?php else: ?>
        <p class="ms-receipt-settled">ماندهٔ سفارش صفر است.</p>
    <?php endif; ?>
</section>
