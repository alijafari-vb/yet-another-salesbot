<?php
use Faoxima\Admin\Web\Support\Icons;

$walletFeedback = $_SESSION['wallet_adjustment_feedback'] ?? [];
if (($walletFeedback['user'] ?? null) === $userId) {
    unset($_SESSION['wallet_adjustment_feedback']);
} else {
    $walletFeedback = null;
}
?>
<?php if ($walletFeedback): ?>
<p class="user-profile-feedback" data-result="<?= $walletFeedback['ok'] ? 'ok' : 'error' ?>" role="status"><?= $escape($walletFeedback['message']) ?></p>
<?php endif; ?>
<section class="user-profile-card user-profile-wallet" aria-labelledby="profile-wallet-title">
    <div class="user-profile-account-balance">
        <h2 id="profile-wallet-title"><?= Icons::icon('wallet') ?> <?= $balance < 0 ? 'بدهی کیف پول' : 'ماندهٔ کیف پول' ?></h2>
        <strong data-negative="<?= $balance < 0 ? 'true' : 'false' ?>"><bdi><?= $balanceLabel ?></bdi> <small>تومان</small></strong>
    </div>
    <div class="user-profile-actions">
        <button type="button" class="btn btn-primary" data-profile-dialog="modal-add-balance" aria-haspopup="dialog"><?= Icons::icon('plus') ?> افزایش موجودی</button>
        <button type="button" class="btn btn-outline" data-profile-dialog="modal-low-balance" aria-haspopup="dialog"><?= Icons::icon('minus') ?> کسر موجودی</button>
    </div>
</section>
