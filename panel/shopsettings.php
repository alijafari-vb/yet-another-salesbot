<?php

use Faoxima\Admin\Web\Support\Csrf;

require_once __DIR__ . '/../src/bootstrap.php';
$adminWebPage = 'shopsettings.php';

// legacy runtime bootstrap (global scope): session settings, config.php, ad_boot.php and library loads
if (!defined('FAOXIMA_SKIP_BOTAPI_ROUTER')) {
    define('FAOXIMA_SKIP_BOTAPI_ROUTER', true);
}


if (!defined('FAOXIMA_SKIP_BOTAPI_ROUTER')) {
    define('FAOXIMA_SKIP_BOTAPI_ROUTER', true);
}
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.cookie_httponly', '1');
\Faoxima\Admin\Web\Support\Csrf::fx_session_start();
require_once __DIR__ . '/../config.php';
if (!@include_once __DIR__ . '/lib/ad_boot.php') { http_response_code(503); header('Retry-After: 3600'); exit; }
Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);

if (\Faoxima\Admin\Web\Pages\ShopsettingsRequest::handle(
        SHOP_GROUPS: $SHOP_GROUPS,
        _csrf: $_csrf,
        pdo: $pdo ?? null,
        query: $query,
        r: $r,
        row: $row,
        savedNum: $savedNum,
        shopRows: $shopRows,
        showSaved: $showSaved,
        tableMissing: $tableMissing,
        sellerReviews: $sellerReviews,
        botRegistrations: $botRegistrations,
        sellerMemberships: $sellerMemberships
    ) !== true) {
    unset($adminWebPage);
    return;
}

unset($adminWebPage);
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>قابلیت‌های فروشگاه | پنل فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/admin-extra.css?v=flat43">
    <script src="js/theme.js?v=contrast1" defer>

</script>
</head>
<body>

<section id="container">
    <?php include("header.php"); ?>

    <section id="main-content">
        <div class="wrapper fx-page-settings">

            <div class="page-head">
                <div>
                    <div class="page-head__title">
                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('package', 'svg-icon svg-lg'); ?>
                        قابلیت‌های فروشگاه
                    </div>
                    <div class="page-head__sub">قابلیت‌های نمایش و خرید فروشگاه — مطابق منوی «🛒 وضعیت قابلیت‌های فروشگاه» در ربات</div>
                </div>
            </div>

            <?php if ($tableMissing): ?>
                <div class="alert alert-warning">
                    <?php echo \Faoxima\Admin\Web\Support\Icons::icon('circle-exclamation', 'svg-icon'); ?>
                    <span>خواندن تنظیمات فروشگاه از پایگاه داده امکان‌پذیر نشد.</span>
                </div>
            <?php endif; ?>

            <?php if (isset($_SESSION['shop_save_notice'])): ?>
                <p class="alert alert-success" role="status"><?= htmlspecialchars($_SESSION['shop_save_notice'], ENT_QUOTES, 'UTF-8') ?></p>
                <?php unset($_SESSION['shop_save_notice']); ?>
            <?php endif; ?>
            <?php if (isset($_SESSION['shop_save_error'])): ?>
                <p class="alert alert-warning" role="alert"><?= htmlspecialchars($_SESSION['shop_save_error'], ENT_QUOTES, 'UTF-8') ?></p>
                <?php unset($_SESSION['shop_save_error']); ?>
            <?php endif; ?>
            <?php if ($showSaved): ?>
                <div class="alert <?php echo $savedNum > 0 ? 'alert-success' : 'alert-warning'; ?>">
                    <?php echo \Faoxima\Admin\Web\Support\Icons::icon($savedNum > 0 ? 'circle-check' : 'circle-exclamation', 'svg-icon'); ?>
                    <span>
                        <?php echo $savedNum > 0 ? ($savedNum . ' تغییر ذخیره شد.') : 'هیچ تغییری انجام نشد.'; ?>
                    </span>
                </div>
            <?php endif; ?>

            <?php if ($botRegistrations): ?>
                <section id="seller-bots" class="card" aria-labelledby="seller-bot-title">
                    <div class="card__head"><h2 class="card__title" id="seller-bot-title">ثبت ربات نماینده</h2></div>
                    <?php foreach ($botRegistrations as $channel => $bot): ?>
                        <form class="card__body" method="post" action="shopsettings.php" autocomplete="off">
                            <input type="hidden" name="_csrf" value="<?= htmlspecialchars($_csrf, ENT_QUOTES) ?>">
                            <h3><?= htmlspecialchars($bot['name'], ENT_QUOTES) ?> · <bdi><?= htmlspecialchars($channel) ?></bdi></h3>
                            <p>شناسهٔ ربات <bdi><?= htmlspecialchars($bot['id']) ?></bdi></p>
                            <?php if ($bot['active'] || $bot['changed'] || !empty($bot['suspended'])): ?>
                                <p role="status"><?= $bot['active'] ? 'ثبت و تأیید شد' : (!empty($bot['suspended']) ? 'اتصال ربات معلق است و پیام‌های آن پردازش نمی‌شود.' : 'تنظیمات تغییر کرده است. ابتدا اتصال قبلی را قطع کنید.') ?></p>
                                <?php if ($bot['active']): ?>
                                    <p><a class="btn btn-outline" href="sensitive.php?action=suspend_bot&amp;channel=<?= rawurlencode($channel) ?>&amp;next=shopsettings.php">تعلیق اتصال (با احراز دوباره)</a></p>
                                <?php elseif (!empty($bot['suspended'])): ?>
                                    <p><a class="btn btn-primary" href="sensitive.php?action=restore_bot&amp;channel=<?= rawurlencode($channel) ?>&amp;next=shopsettings.php">بازیابی اتصال (با احراز دوباره)</a></p>
                                <?php endif; ?>
                                <details>
                                    <summary>تعویض توکن یا قطع اتصال</summary>
                                    <p>با قطع اتصال، دسترسی ربات و مینی‌اپ در این سامانه متوقف می‌شود. توکن قبلی را در تلگرام لغو کنید. برای اتصال دوباره، توکن و کلید وب‌هوک جدید را روی سرور و ورکر تنظیم کنید و از مالک تأیید بگیرید.</p>
                                    <button type="submit" class="btn btn-outline" name="revoke_bot" value="<?= htmlspecialchars($channel) ?>">قطع اتصال این ربات</button>
                                </details>
                            <?php else: ?>
                                <?php if ($bot['command']): ?>
                                    <p>صاحب مجاز فروشگاه تا پنج دقیقه فرصت دارد این دستور را در گفت‌وگوی خصوصی همین ربات بفرستد. سپس وضعیت را بررسی کنید.</p>
                                    <input dir="ltr" aria-label="دستور تأیید" readonly value="<?= htmlspecialchars($bot['command']) ?>" style="width:100%">
                                    <a class="btn btn-outline" href="shopsettings.php#seller-bots">بررسی وضعیت</a>
                                <?php endif; ?>
                                <button type="submit" class="btn btn-primary" name="register_bot" value="<?= htmlspecialchars($channel) ?>">
                                    <?= $bot['command'] ? 'جایگزینی دستور' : 'درخواست ثبت ربات' ?>
                                </button>
                            <?php endif; ?>
                        </form>
                    <?php endforeach; ?>
                </section>
            <?php endif; ?>
            <?php if (!$tableMissing): ?>
                <form method="POST" action="shopsettings.php" autocomplete="off">
                <input type="hidden" name="_csrf" value="<?php echo htmlspecialchars($_csrf, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="revision" value="<?= \Faoxima\Admin\Web\Pages\ShopsettingsRequestHelpers::revision($SHOP_GROUPS, $shopRows) ?>">
                    <input type="hidden" name="_save" value="1">
                    <div class="setting-grid">
                        <?php foreach ($SHOP_GROUPS as $gKey => $group): ?>
                            <div class="card">
                                <div class="card__head">
                                    <div class="card__title">
                                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon($group['icon'], 'svg-icon svg-md'); ?>
                                        <span><?php echo htmlspecialchars($group['title'], ENT_QUOTES, 'UTF-8'); ?></span>
                                    </div>
                                </div>
                                <?php foreach ($group['fields'] as $f):
                                    $key = $f['name'];
                                    $cur = $shopRows[$key] ?? '';
                                    $idAttr = 'f_' . htmlspecialchars($key, ENT_QUOTES);
                                ?>
                                    <div class="setting-row" id="setting-<?= htmlspecialchars($key, ENT_QUOTES) ?>">
                                        <label for="<?php echo $idAttr; ?>" class="setting-row__label">
                                            <?php echo htmlspecialchars($f['label'], ENT_QUOTES, 'UTF-8'); ?>
                                        </label>
                                        <div class="setting-row__control">
                                            <?php if ($f['type'] === 'toggle'): ?>
                                                <label class="switch" title="<?php echo htmlspecialchars($key); ?>">
                                                    <input type="checkbox" id="<?php echo $idAttr; ?>" name="<?php echo $idAttr; ?>"
                                                        <?php echo \Faoxima\Admin\Web\Pages\ShopsettingsRequestHelpers::faoxima_shop_is_on($cur, $f['on'], $f['off']) ? 'checked' : ''; ?>>
                                                    <span class="switch__slot"></span>
                                                </label>
                                            <?php else: ?>
                                                <input type="number" id="<?php echo $idAttr; ?>" name="<?php echo $idAttr; ?>"
                                                    value="<?php echo htmlspecialchars((string)$cur, ENT_QUOTES); ?>"
                                                    placeholder="<?php echo htmlspecialchars($f['placeholder'] ?? '', ENT_QUOTES); ?>"
                                                    style="direction:ltr; text-align:left;">
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <div class="save-bar">
                        <button type="reset" class="btn btn-outline">
                            <?php echo \Faoxima\Admin\Web\Support\Icons::icon('rotate-left', 'svg-icon svg-sm'); ?>
                            <span>بازنشانی</span>
                        </button>
                        <button type="submit" class="btn btn-primary">
                            <?php echo \Faoxima\Admin\Web\Support\Icons::icon('check', 'svg-icon svg-sm'); ?>
                            <span>ذخیره</span>
                        </button>
                    </div>
                </form>
            <?php endif; ?>

            <?php $reviewText = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
            <?php if (!empty($sellerReviews)): ?>
                <section id="seller-reviews" class="seller-reviews" aria-labelledby="seller-review-title">
                    <h2 class="card__title" id="seller-review-title">درخواست‌های فروشندگی</h2>
                    <p>دلیل تصمیم برای متقاضی نمایش داده می‌شود. در صورت رد درخواست، کل هزینه به اعتبار درخواست او برمی‌گردد.</p>
                    <div class="seller-review-grid">
                        <?php foreach ($sellerReviews as $review): ?>
                            <form method="post" class="card" action="shopsettings.php" autocomplete="off">
                                <input type="hidden" name="_csrf" value="<?= $reviewText($_csrf) ?>">
                                <input type="hidden" name="seller_review" value="<?= $reviewText($review['reference']) ?>">
                                <strong><bdi><?= $reviewText($review['username']) ?></bdi></strong>
                                <span>زمان ثبت به وقت جهانی · <bdi dir="ltr"><?= $reviewText($review['submittedAt']) ?></bdi></span>
                                <span>کد پیگیری · <bdi dir="ltr"><?= $reviewText($review['reference']) ?></bdi></span>
                                <span>هزینهٔ درخواست · <?= number_format((int) $review['fee']) ?> تومان</span>
                                <label>دلیل تصمیم
                                    <textarea name="reason" required rows="2" maxlength="180"></textarea>
                                </label>
                                <div class="seller-review-actions">
                                    <button class="btn btn-primary" type="submit" name="decision" value="approve">تأیید درخواست</button>
                                    <button class="btn btn-outline" type="submit" name="decision" value="reject">رد درخواست</button>
                                </div>
                            </form>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endif; ?>
            <?php if (!empty($sellerMemberships)):
                $membershipStatus = ['active' => 'فعال', 'suspended' => 'تعلیق‌شده', 'expired' => 'منقضی'];
            ?>
                <section id="seller-memberships" class="seller-reviews" aria-labelledby="membership-title">
                    <h2 class="card__title" id="membership-title">عضویت فروشندگان</h2>
                    <p>فروشگاه پلاس در دورهٔ فعال مسئول پشتیبانی است. در سطح استاندارد، تعلیق یا انقضا، پلتفرم پشتیبانی سفارش‌های قبلی را بر عهده دارد.</p>
                    <div class="seller-review-grid">
                        <?php foreach ($sellerMemberships as $member): ?>
                            <form method="post" class="card seller-membership-form" action="shopsettings.php" autocomplete="off">
                                <input type="hidden" name="_csrf" value="<?= $reviewText($_csrf) ?>">
                                <input type="hidden" name="seller_membership" value="<?= $reviewText($member['reference']) ?>">
                                <input type="hidden" name="revision" value="<?= $reviewText($member['revision']) ?>">
                                <strong><bdi><?= $reviewText($member['username']) ?></bdi> · <?= $member['level'] === 'plus' ? 'پلاس' : 'استاندارد' ?> · <?= $membershipStatus[$member['status']] ?? 'نامشخص' ?></strong>
                                <span>کد پیگیری · <bdi dir="ltr"><?= $reviewText($member['reference']) ?></bdi></span>
                                <span>پایان اعتبار · <?= $member['expiresAt'] === null ? 'بدون انقضا' : '<bdi dir="ltr">' . gmdate('Y-m-d H:i', (int) $member['expiresAt']) . ' UTC</bdi>' ?></span>
                                <span>سفارش‌های قبلی · <?= $member['support'] === 'seller' ? 'پشتیبانی فروشگاه' : 'پشتیبانی پلتفرم' ?></span>
                                <?php if (!empty($member['reason'])): ?>
                                    <span>آخرین تصمیم · <?= $reviewText($member['reason']) ?></span>
                                <?php endif; ?>
                                <label>تغییر عضویت
                                    <select name="operation" required>
                                        <option value="">انتخاب کنید</option>
                                        <option value="renew"><?= $member['expiresAt'] === null ? 'تبدیل عضویت بدون انقضا به دورهٔ ۳۰ روزه' : 'تمدید ۳۰ روزه' ?></option>
                                        <?php if ($member['level'] === 'plus'): ?>
                                            <option value="standard">تغییر به استاندارد</option>
                                        <?php else: ?>
                                            <option value="plus">تغییر به پلاس</option>
                                        <?php endif; ?>
                                        <?php if ($member['status'] === 'suspended'): ?>
                                            <option value="resume">رفع تعلیق</option>
                                        <?php else: ?>
                                            <option value="suspend">تعلیق فروش جدید</option>
                                        <?php endif; ?>
                                    </select>
                                </label>
                                <label>دلیل تغییر
                                    <textarea name="reason" required rows="2" maxlength="180" placeholder="برای فروشنده نمایش داده می‌شود"></textarea>
                                </label>
                                <button class="btn btn-primary" type="submit">ثبت تغییر عضویت</button>
                            </form>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endif; ?>
        </div>
    </section>
</section>

</body>
</html>


