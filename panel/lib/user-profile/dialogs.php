<dialog id="modal-send-msg" class="user-profile-dialog" aria-labelledby="modal-send-msg-title">
    <div class="modal-box">
        <div class="modal-head">
            <span class="modal-head__title" id="modal-send-msg-title">ارسال پیام خصوصی</span>
            <button type="button" class="modal-close" data-profile-close aria-label="بستن">&times;</button>
        </div>
        <p class="user-profile-muted">این پیام از طریق ربات به حساب همین کاربر ارسال می‌شود.</p>
        <form action="<?= $escape($profileAction) ?>" method="POST">
            <input type="hidden" name="_csrf" value="<?php echo htmlspecialchars($_csrf, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="_action" value="user_message">
            <div class="form-group">
                <label class="form-label" for="modal-send-msg-textmessage">متن پیام</label>
                <textarea id="modal-send-msg-textmessage" name="textmessage" class="form-control" rows="4" placeholder="پیام خود را بنویسید..." required></textarea>
            </div>
            <button type="submit" class="btn btn-outline btn-block">ارسال پیام</button>
        </form>
    </div>
</dialog>

<?php if ($__hdr_can_manage_subscriptions && in_array($profileView, ['overview', 'wallet'], true)): ?>
<dialog id="modal-add-balance" class="user-profile-dialog" aria-labelledby="modal-add-balance-title">
    <div class="modal-box">
        <div class="modal-head">
            <span class="modal-head__title" id="modal-add-balance-title">افزایش موجودی کاربر</span>
            <button type="button" class="modal-close" data-profile-close aria-label="بستن">&times;</button>
        </div>
        <form action="<?= $escape($profileAction) ?>" method="post" data-wallet-adjustment="credit" data-balance="<?= $balance ?>">
            <input type="hidden" name="_csrf" value="<?php echo htmlspecialchars($_csrf, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="_action" value="user_balance_add">
            <input type="hidden" name="adjustment" value="<?= bin2hex(random_bytes(16)) ?>">
            <div class="form-group">
                <label for="wallet-reason-add" class="form-label">دلیل تغییر موجودی</label>
                <input id="wallet-reason-add" type="text" name="reason" class="form-control" maxlength="300" required>
            </div>
            <div class="form-group">
                <label class="form-label" for="modal-add-balance-priceadd">مبلغ (تومان)</label>
                <input type="text" id="modal-add-balance-priceadd" name="priceadd" class="form-control" data-money placeholder="مثلا 50000" required>
            </div>
            <p class="user-profile-wallet-preview" hidden><span>ماندهٔ احتمالی پس از ثبت</span> <output></output></p>
            <button type="submit" class="btn btn-primary btn-block">افزایش موجودی</button>
        </form>
    </div>
</dialog>
<dialog id="modal-low-balance" class="user-profile-dialog" aria-labelledby="modal-low-balance-title" aria-describedby="wallet-debit-hint">
    <div class="modal-box">
        <div class="modal-head">
            <span class="modal-head__title" id="modal-low-balance-title">کسر موجودی کاربر</span>
            <button type="button" class="modal-close" data-profile-close aria-label="بستن">&times;</button>
        </div>
        <p id="wallet-debit-hint" class="user-profile-muted">کسر مبلغی بیشتر از مانده، برای کاربر بدهی ثبت می‌کند. اگر حساب بدهی داشته باشد، مبلغ کسر به بدهی اضافه می‌شود.</p>
        <form action="<?= $escape($profileAction) ?>" method="post" data-wallet-adjustment="debit" data-balance="<?= $balance ?>">
            <input type="hidden" name="_csrf" value="<?php echo htmlspecialchars($_csrf, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="_action" value="user_balance_lower">
            <input type="hidden" name="adjustment" value="<?= bin2hex(random_bytes(16)) ?>">
            <div class="form-group">
                <label for="wallet-reason-lower" class="form-label">دلیل تغییر موجودی</label>
                <input id="wallet-reason-lower" type="text" name="reason" class="form-control" maxlength="300" required>
            </div>
            <div class="form-group">
                <label class="form-label" for="modal-low-balance-pricelow">مبلغ کسر (تومان)</label>
                <input type="text" id="modal-low-balance-pricelow" name="pricelow" class="form-control" data-money placeholder="مثلا 10000" required>
            </div>
            <p class="user-profile-wallet-preview" hidden><span>ماندهٔ احتمالی پس از ثبت</span> <output></output></p>
            <button type="submit" class="btn btn-soft-warning btn-block">ثبت کسر موجودی</button>
        </form>
    </div>
</dialog>
<?php endif; ?>
<?php if ($profileView === 'settings'): ?>
<dialog id="modal-user-discount" class="user-profile-dialog" aria-labelledby="modal-user-discount-title">
    <div class="modal-box">
        <div class="modal-head">
            <span class="modal-head__title" id="modal-user-discount-title">کد تخفیف اختصاصی برای کاربر <?php echo htmlspecialchars((string)($user['id'] ?? ''), ENT_QUOTES); ?></span>
            <button type="button" class="modal-close" data-profile-close aria-label="بستن">&times;</button>
        </div>
        <form method="POST" action="<?= $escape($profileAction) ?>">
            <input type="hidden" name="_csrf" value="<?php echo htmlspecialchars($_csrf, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="_action" value="user_discount_add">
            <div class="form-group">
                <label class="form-label" for="modal-user-discount-codeDiscount">کد تخفیف</label>
                <input type="text" id="modal-user-discount-codeDiscount" name="codeDiscount" class="form-control" style="direction:ltr;" required>
            </div>
            <div class="form-group">
                <label class="form-label" for="add_d_vt">نوع تخفیف</label>
                <select id="add_d_vt" name="value_type" class="form-control" data-discount-money="add_d_price" data-native-select>
                    <option value="percent">درصدی</option>
                    <option value="amount">مبلغی (تومان)</option>
                    <option value="free">رایگان</option>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label" for="modal-user-discount-section">بخش کد</label>
                <select id="modal-user-discount-section" name="section" class="form-control" data-native-select>
                    <option value="all">همه بخش‌ها</option>
                    <option value="buy">خرید</option>
                    <option value="extend">تمدید</option>
                    <option value="volume">حجم اضافه</option>
                    <option value="time">زمان اضافه</option>
                    <option value="charge">شارژ کیف پول</option>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label" for="add_d_price">مقدار</label>
                <input type="text" id="add_d_price" name="price" class="form-control" value="0" min="0">
            </div>
            <div class="form-group">
                <label class="form-label" for="modal-user-discount-limitDiscount">سقف کل استفاده <small>(۰ = نامحدود)</small></label>
                <input type="number" id="modal-user-discount-limitDiscount" name="limitDiscount" class="form-control" value="0" min="0">
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline btn-sm" data-profile-close>انصراف</button>
                <button type="submit" class="btn btn-primary btn-sm">ثبت کد</button>
            </div>
        </form>
    </div>
</dialog>

<dialog id="modal-user-gift" class="user-profile-dialog" aria-labelledby="modal-user-gift-title">
    <div class="modal-box">
        <div class="modal-head">
            <span class="modal-head__title" id="modal-user-gift-title">کد هدیه اختصاصی برای کاربر <?php echo htmlspecialchars((string)($user['id'] ?? ''), ENT_QUOTES); ?></span>
            <button type="button" class="modal-close" data-profile-close aria-label="بستن">&times;</button>
        </div>
        <form method="POST" action="<?= $escape($profileAction) ?>">
            <input type="hidden" name="_csrf" value="<?php echo htmlspecialchars($_csrf, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="_action" value="user_gift_add">
            <div class="form-group">
                <label class="form-label" for="modal-user-gift-code">کد هدیه</label>
                <input type="text" id="modal-user-gift-code" name="code" class="form-control" style="direction:ltr;" required>
            </div>
            <div class="form-group">
                <label class="form-label" for="modal-user-gift-gift_price">مبلغ (تومان)</label>
                <input type="text" id="modal-user-gift-gift_price" name="gift_price" class="form-control" data-money min="1" required>
            </div>
            <div class="form-group">
                <label class="form-label" for="modal-user-gift-gift_limit">سقف کل استفاده <small>(۰ = نامحدود)</small></label>
                <input type="number" id="modal-user-gift-gift_limit" name="gift_limit" class="form-control" value="0" min="0">
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline btn-sm" data-profile-close>انصراف</button>
                <button type="submit" class="btn btn-primary btn-sm">ثبت کد</button>
            </div>
        </form>
    </div>
</dialog>

<dialog id="modal-change-agent" class="user-profile-dialog" aria-labelledby="modal-change-agent-title">
    <div class="modal-box">
        <div class="modal-head">
            <span class="modal-head__title" id="modal-change-agent-title">تغییر سطح کاربری</span>
            <button type="button" class="modal-close" data-profile-close aria-label="بستن">&times;</button>
        </div>
        <form action="<?= $escape($profileAction) ?>" method="POST">
            <input type="hidden" name="_csrf" value="<?php echo htmlspecialchars($_csrf, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="_action" value="user_agent">
            <div class="form-group">
                <label class="form-label" for="modal-change-agent-agent">انتخاب سطح</label>
                <select id="modal-change-agent-agent" name="agent" class="form-control" data-native-select required>
                    <?php if (!in_array($user['agent'], ['f', 'n', 'n2'], true)): ?><option value="" selected disabled>سطح کاربری را انتخاب کنید</option><?php endif; ?>
                    <option value="f"  <?php if ($user['agent']=='f')  echo 'selected'; ?>>کاربر عادی</option>
                    <option value="n"  <?php if ($user['agent']=='n')  echo 'selected'; ?>>نماینده معمولی</option>
                    <option value="n2" <?php if ($user['agent']=='n2') echo 'selected'; ?>>نماینده پیشرفته</option>
                </select>
            </div>
            <button type="submit" class="btn btn-primary btn-block">ذخیرهٔ سطح</button>
        </form>
    </div>
</dialog>

<dialog id="modal-user-discount-percent" class="user-profile-dialog" aria-labelledby="modal-user-discount-percent-title">
    <div class="modal-box">
        <div class="modal-head">
            <span class="modal-head__title" id="modal-user-discount-percent-title">درصد تخفیف اختصاصی کاربر</span>
            <button type="button" class="modal-close" data-profile-close aria-label="بستن">&times;</button>
        </div>
        <form method="POST" action="<?= $escape($profileAction) ?>">
            <input type="hidden" name="_csrf" value="<?php echo htmlspecialchars($_csrf, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="_action" value="user_set_discount">
            <div class="form-group">
                <label class="form-label" for="modal-user-discount-percent-pricediscount">درصد تخفیف (۰ تا ۱۰۰)</label>
                <input type="number" id="modal-user-discount-percent-pricediscount" name="pricediscount" min="0" max="100" value="<?php echo (int)($user['pricediscount'] ?? 0); ?>" class="form-control" style="direction:ltr" required>
                <small style="opacity:.75">روی تمام خریدها و تمدیدهای کاربر اعمال می‌شود (به‌جز شارژ کیف پول). با مقدار بزرگ‌تر از صفر، کاربر نمی‌تواند از کد تخفیف استفاده کند.</small>
            </div>
            <button type="submit" class="btn btn-primary btn-block">ذخیره</button>
        </form>
    </div>
</dialog>

<dialog id="modal-user-discount-edit" class="user-profile-dialog" aria-labelledby="modal-user-discount-edit-title">
    <div class="modal-box">
        <div class="modal-head">
            <span class="modal-head__title" id="modal-user-discount-edit-title">ویرایش کد تخفیف اختصاصی</span>
            <button type="button" class="modal-close" data-profile-close aria-label="بستن">&times;</button>
        </div>
        <form method="POST" action="<?= $escape($profileAction) ?>">
            <input type="hidden" name="_csrf" value="<?php echo htmlspecialchars($_csrf, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="_action" value="user_discount_edit">
            <input type="hidden" name="id" id="eu_d_id">
            <div class="form-group">
                <label class="form-label" for="eu_d_code">کد تخفیف</label>
                <input type="text" id="eu_d_code" name="codeDiscount" class="form-control" style="direction:ltr;" required>
            </div>
            <div class="form-group">
                <label class="form-label" for="eu_d_vt">نوع تخفیف</label>
                <select id="eu_d_vt" name="value_type" class="form-control" data-discount-money="eu_d_price" data-native-select>
                    <option value="percent">درصدی</option>
                    <option value="amount">مبلغی (تومان)</option>
                    <option value="free">رایگان</option>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label" for="eu_d_section">بخش کد</label>
                <select id="eu_d_section" name="section" class="form-control" data-native-select>
                    <option value="all">همه بخش‌ها</option>
                    <option value="buy">خرید</option>
                    <option value="extend">تمدید</option>
                    <option value="volume">حجم اضافه</option>
                    <option value="time">زمان اضافه</option>
                    <option value="charge">شارژ کیف پول</option>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label" for="eu_d_price">مقدار</label>
                <input type="text" id="eu_d_price" name="price" class="form-control" min="0">
            </div>
            <div class="form-group">
                <label class="form-label" for="eu_d_limit">سقف کل استفاده <small>(۰ = نامحدود)</small></label>
                <input type="number" id="eu_d_limit" name="limitDiscount" class="form-control" min="0">
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline btn-sm" data-profile-close>انصراف</button>
                <button type="submit" class="btn btn-primary btn-sm">ذخیره تغییرات</button>
            </div>
        </form>
    </div>
</dialog>

<dialog id="modal-user-gift-edit" class="user-profile-dialog" aria-labelledby="modal-user-gift-edit-title">
    <div class="modal-box">
        <div class="modal-head">
            <span class="modal-head__title" id="modal-user-gift-edit-title">ویرایش کد هدیه اختصاصی</span>
            <button type="button" class="modal-close" data-profile-close aria-label="بستن">&times;</button>
        </div>
        <form method="POST" action="<?= $escape($profileAction) ?>">
            <input type="hidden" name="_csrf" value="<?php echo htmlspecialchars($_csrf, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="_action" value="user_gift_edit">
            <input type="hidden" name="id" id="eu_g_id">
            <div class="form-group">
                <label class="form-label" for="eu_g_code">کد هدیه</label>
                <input type="text" id="eu_g_code" name="code" class="form-control" style="direction:ltr;" required>
            </div>
            <div class="form-group">
                <label class="form-label" for="eu_g_price">مبلغ (تومان)</label>
                <input type="text" id="eu_g_price" name="gift_price" class="form-control" data-money min="1" required>
            </div>
            <div class="form-group">
                <label class="form-label" for="eu_g_limit">سقف کل استفاده <small>(۰ = نامحدود)</small></label>
                <input type="number" id="eu_g_limit" name="gift_limit" class="form-control" min="0">
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline btn-sm" data-profile-close>انصراف</button>
                <button type="submit" class="btn btn-primary btn-sm">ذخیره تغییرات</button>
            </div>
        </form>
    </div>
</dialog>
<?php endif; ?>
