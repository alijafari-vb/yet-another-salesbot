<?php
use Faoxima\Admin\Web\Support\Icons;

$levelFeedback = $_SESSION['user_agent_feedback'] ?? null;
if (($levelFeedback[0] ?? null) === (string) $user['id']) {
    unset($_SESSION['user_agent_feedback']);
} else {
    $levelFeedback = null;
}
?>

<div class="user-profile-settings">
    <section class="user-profile-card" id="profile-terms" aria-labelledby="profile-terms-title">
        <h2 id="profile-terms-title"><?= Icons::icon('user-tag') ?> سطح کاربری و تخفیف</h2>
        <?php if ($levelFeedback): ?>
            <p class="user-profile-feedback" data-result="<?= $levelFeedback[1] ? 'ok' : 'error' ?>" role="status"><?= $escape($levelFeedback[2]) ?></p>
        <?php endif; ?>
        <dl class="user-profile-facts">
            <div><dt>سطح کاربری</dt><dd><?= $escape($agent_display) ?></dd></div>
            <div><dt>تخفیف اختصاصی</dt><dd><?= $num((int) ($user['pricediscount'] ?? 0)) ?>٪</dd></div>
        </dl>
        <div class="user-profile-actions">
            <button type="button" class="btn btn-outline" data-profile-dialog="modal-change-agent" aria-haspopup="dialog">تغییر سطح</button>
            <button type="button" class="btn btn-outline" data-profile-dialog="modal-user-discount-percent" aria-haspopup="dialog">تغییر تخفیف</button>
        </div>
    </section>
    <?php
    $accessFeedback = $_SESSION['user_access_feedback'] ?? null;
    if (($accessFeedback[0] ?? null) === (string) $user['id']) {
        unset($_SESSION['user_access_feedback']);
    } else {
        $accessFeedback = null;
    }
    ?>
    <section class="user-profile-card" id="user-access" aria-labelledby="user-access-title">
        <h2 id="user-access-title"><?= Icons::icon('shield') ?> احراز هویت و سهمیهٔ تست</h2>
        <?php if ($accessFeedback): ?>
            <p role="status" class="alert <?= $accessFeedback[1] ? 'alert-success' : 'alert-danger' ?>"><?= htmlspecialchars($accessFeedback[2], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
        <?php endif; ?>
        <form method="post" action="<?= $escape($profileAction) ?>">
            <?= \Faoxima\Admin\Web\Support\Csrf::fx_csrf_field() ?>
            <input type="hidden" name="_action" value="user_access_policy">
            <input type="hidden" name="previous_quota" value="<?= htmlspecialchars((string) $user['limit_usertest'], ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="previous_verify" value="<?= htmlspecialchars((string) $user['verify'], ENT_QUOTES, 'UTF-8') ?>">
            <div class="form-row">
                <label class="form-group">وضعیت احراز هویت
                    <select class="form-control" name="verified">
                        <option value="0">احراز نشده</option>
                        <option value="1"<?= (string) $user['verify'] === '1' ? ' selected' : '' ?>>احراز شده</option>
                    </select>
                </label>
                <label class="form-group">سهمیهٔ باقی‌ماندهٔ تست
                    <input class="form-control" name="test_quota" dir="ltr" inputmode="numeric" maxlength="6" required
                        value="<?= htmlspecialchars((string) $user['limit_usertest'], ENT_QUOTES, 'UTF-8') ?>">
                </label>
            </div>
            <button class="btn btn-primary" type="submit">ذخیرهٔ دسترسی کاربر</button>
        </form>
    </section>
    <?php if (isset(\Faoxima\Wallet\Balance\ResellerCredit::LEVELS[$user['agent'] ?? ''])):
        $creditOverride = \Faoxima\Wallet\Balance\ResellerCredit::override($user);
        $creditFeedback = $_SESSION['reseller_credit_feedback'] ?? null;
        if (($creditFeedback[0] ?? null) !== (string) $user['id']) {
            $creditFeedback = null;
        } else {
            unset($_SESSION['reseller_credit_feedback']);
        }
        $creditMode = in_array($creditOverride, ['inherit', 'unlimited'], true) ? $creditOverride : 'fixed';
        $creditLimit = null;
        try {
            $creditDefaults = \Faoxima\Wallet\Balance\ResellerCredit::defaults(\Faoxima\Wallet\Balance\ResellerCredit::settings($pdo));
            $creditLimit = \Faoxima\Wallet\Balance\ResellerCredit::limit($user, $creditDefaults);
        } catch (Throwable $error) {
            error_log('[user reseller credit] ' . $error->getCode());
        }
    ?>
        <section class="user-profile-card" id="reseller-credit" aria-labelledby="reseller-credit-title">
            <h2 id="reseller-credit-title"><?= Icons::icon('wallet') ?> اعتبار نمایندگی</h2>
            <p class="user-profile-muted">سقف فعلی <strong><?= $creditLimit === null ? 'نامشخص' : \Faoxima\Wallet\Balance\ResellerCredit::label($creditLimit) ?></strong></p>
            <?php if ($creditFeedback): ?>
                <p role="status" class="alert <?= $creditFeedback[1] ? 'alert-success' : 'alert-danger' ?>"><?= htmlspecialchars($creditFeedback[2], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
            <?php endif; ?>
            <form method="post" action="<?= $escape($profileAction) ?>">
                <?= \Faoxima\Admin\Web\Support\Csrf::fx_csrf_field() ?>
                <input type="hidden" name="_action" value="user_reseller_credit">
                <div class="form-row">
                    <label class="form-group">روش تعیین سقف
                        <select class="form-control" name="credit_mode">
                            <?php foreach (['inherit' => 'طبق سطح نمایندگی', 'fixed' => 'سقف اختصاصی', 'unlimited' => 'نامحدود'] as $key => $label): ?>
                                <option value="<?= $key ?>"<?= $key === $creditMode ? ' selected' : '' ?>><?= $label ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="form-group">مبلغ سقف اختصاصی (تومان)
                        <input class="form-control" name="credit_amount" inputmode="numeric" dir="ltr" maxlength="10" value="<?= ctype_digit($creditOverride) ? $creditOverride : ($creditOverride === 'off' ? '0' : '') ?>">
                    </label>
                </div>
                <p class="text-muted">در حالت سقف اختصاصی، صفر خرید با بدهی را می‌بندد.</p>
                <button class="btn btn-primary" type="submit">ذخیرهٔ سقف کاربر</button>
                <a class="btn btn-outline" href="reseller_credit.php">سقف سطح‌ها</a>
            </form>
        </section>
    <?php endif; ?>
    <section class="user-profile-card user-private-codes" id="user-private-codes" aria-labelledby="user-private-codes-title">
        <h2 id="user-private-codes-title"><?= Icons::icon('gift') ?> کدهای اختصاصی</h2>
        <div class="user-profile-actions">
            <button type="button" data-profile-dialog="modal-user-discount" aria-haspopup="dialog" class="btn btn-soft-info btn-sm">
                <?php echo \Faoxima\Admin\Web\Support\Icons::icon('plus', 'svg-icon'); ?> کد تخفیف اختصاصی
            </button>
            <button type="button" data-profile-dialog="modal-user-gift" aria-haspopup="dialog" class="btn btn-soft-success btn-sm">
                <?php echo \Faoxima\Admin\Web\Support\Icons::icon('plus', 'svg-icon'); ?> کد هدیه اختصاصی
            </button>
        </div>
        <div class="table-wrap">
            <table id="userCodesTable" class="app-table">
                <thead><tr><th>کد</th><th>نوع</th><th>مقدار</th><th>بخش/کاربرد</th><th>عملیات</th></tr></thead>
                <tbody>
                <?php
                $__sectionFa = ['all'=>'همه','buy'=>'خرید','extend'=>'تمدید','volume'=>'حجم','time'=>'زمان','charge'=>'شارژ'];
                $__vtFa = ['percent'=>'درصدی','amount'=>'مبلغی','free'=>'رایگان'];
                if (empty($userCodes) && empty($userGiftCodes)): ?>
                    <tr><td colspan="5" style="text-align:center; padding:22px 0; color:var(--text-muted);">کد اختصاصی‌ای برای این کاربر ثبت نشده است.</td></tr>
                <?php else:
                    foreach ($userCodes as $c):
                        $vt = $c['value_type'] ?? 'percent';
                        if (!isset($__vtFa[$vt])) $vt = 'percent';
                        $sec = $c['section'] ?? 'all';
                        if (!isset($__sectionFa[$sec])) $sec = 'all';
                        $val = $vt === 'free' ? 'رایگان' : ($vt === 'amount' ? number_format((int)$c['price']) . ' <small class="currency-unit">تومان</small>' : ((string)$c['price'] . '٪'));
                ?>
                    <tr>
                        <td data-label="کد"><code style="direction:ltr"><?php echo htmlspecialchars($c['codeDiscount'], ENT_QUOTES); ?></code></td>
                        <td data-label="نوع"><span class="badge badge-info">تخفیف · <?php echo $__vtFa[$vt]; ?></span></td>
                        <td data-label="مقدار"><?php echo $val; ?></td>
                        <td data-label="بخش/کاربرد"><?php echo $__sectionFa[$sec]; ?></td>
                        <td data-label="عملیات">
                            <div class="user-profile-code-actions">
                                <button type="button" class="btn btn-sm btn-soft-info" aria-label="ویرایش کد تخفیف"
                                    data-id="<?php echo (int)$c['id']; ?>"
                                    data-code="<?php echo htmlspecialchars($c['codeDiscount'], ENT_QUOTES); ?>"
                                    data-vt="<?php echo htmlspecialchars($vt, ENT_QUOTES); ?>"
                                    data-section="<?php echo htmlspecialchars($sec, ENT_QUOTES); ?>"
                                    data-price="<?php echo htmlspecialchars((string)$c['price'], ENT_QUOTES); ?>"
                                    data-limit="<?php echo (int)($c['limitDiscount'] ?? 0); ?>"
                                    data-edit-discount data-profile-dialog="modal-user-discount-edit" aria-haspopup="dialog">
                                    <?php echo \Faoxima\Admin\Web\Support\Icons::icon('pen-to-square', 'svg-icon'); ?>
                                </button>
                                <form method="post" action="<?= $escape($profileAction) ?>" onsubmit="return confirm('این کد حذف شود؟');">
                                    <input type="hidden" name="_csrf" value="<?php echo htmlspecialchars($_csrf, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="_action" value="user_code_delete">
                                    <input type="hidden" name="kind" value="discount">
                                    <input type="hidden" name="id" value="<?php echo (int)$c['id']; ?>">
                                    <button type="submit" aria-label="حذف کد" class="btn btn-sm btn-soft-danger"><?php echo \Faoxima\Admin\Web\Support\Icons::icon('trash', 'svg-icon'); ?></button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach;
                    foreach ($userGiftCodes as $g): ?>
                    <tr>
                        <td data-label="کد"><code style="direction:ltr"><?php echo htmlspecialchars((string)$g['code'], ENT_QUOTES); ?></code></td>
                        <td data-label="نوع"><span class="badge badge-success">هدیه</span></td>
                        <td data-label="مقدار"><?php echo number_format((int)($g['price'] ?? 0)); ?> <small class="currency-unit">تومان</small></td>
                        <td data-label="بخش/کاربرد">شارژ کیف پول</td>
                        <td data-label="عملیات">
                            <div class="user-profile-code-actions">
                                <button type="button" class="btn btn-sm btn-soft-info" aria-label="ویرایش کد هدیه"
                                    data-id="<?php echo (int)$g['id']; ?>"
                                    data-code="<?php echo htmlspecialchars((string)$g['code'], ENT_QUOTES); ?>"
                                    data-price="<?php echo (int)($g['price'] ?? 0); ?>"
                                    data-limit="<?php echo (int)($g['limituse'] ?? 0); ?>"
                                    data-edit-gift data-profile-dialog="modal-user-gift-edit" aria-haspopup="dialog">
                                    <?php echo \Faoxima\Admin\Web\Support\Icons::icon('pen-to-square', 'svg-icon'); ?>
                                </button>
                                <form method="post" action="<?= $escape($profileAction) ?>" onsubmit="return confirm('این کد حذف شود؟');">
                                    <input type="hidden" name="_csrf" value="<?php echo htmlspecialchars($_csrf, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="_action" value="user_code_delete">
                                    <input type="hidden" name="kind" value="gift">
                                    <input type="hidden" name="id" value="<?php echo (int)$g['id']; ?>">
                                    <button type="submit" aria-label="حذف کد" class="btn btn-sm btn-soft-danger"><?php echo \Faoxima\Admin\Web\Support\Icons::icon('trash', 'svg-icon'); ?></button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="user-profile-card user-profile-account-state" id="account-state" aria-labelledby="account-state-title">
        <div>
            <h2 id="account-state-title"><?= Icons::icon('ban') ?> دسترسی به ربات</h2>
            <p class="user-profile-muted"><?= $user['User_Status'] === 'block' ? 'این کاربر در حال حاضر مسدود است.' : 'مسدود کردن، دسترسی کاربر به ربات را قطع می‌کند.' ?></p>
        </div>
        <form method="post" action="<?= $escape($profileAction) ?>"<?php if ($user['User_Status'] !== 'block'): ?> onsubmit="return confirm('دسترسی این کاربر به ربات قطع شود؟')"<?php endif; ?>>
            <?= \Faoxima\Admin\Web\Support\Csrf::fx_csrf_field() ?>
            <input type="hidden" name="_action" value="user_status">
            <input type="hidden" name="status" value="<?= $user['User_Status'] === 'block' ? 'active' : 'block' ?>">
            <button type="submit" class="btn <?= $user['User_Status'] === 'block' ? 'btn-soft-success' : 'btn-soft-danger' ?>">
                <?= Icons::icon($user['User_Status'] === 'block' ? 'check' : 'ban') ?>
                <?= $user['User_Status'] === 'block' ? 'رفع مسدودی' : 'مسدود کردن کاربر' ?>
            </button>
        </form>
    </section>
</div>
