<?php

use Faoxima\Admin\Web\Pages\PanelSettings;
use Faoxima\Core\Cron\Crontab;
use Faoxima\Payments\Gateways\Credentials;

[$type, $label, $limits] = $fields[$field];
$name = 'settings[' . $field . ']';
$value = $values[$field];
if ($field === 'card_display_mode') {
    $value ??= 'random';
}
?>
<?php if ($type === 'flags' || $type === 'role_money'): ?>
    <fieldset id="setting-<?= $escape($field) ?>" class="aw-fieldset">
        <legend><?= $escape($label) ?></legend>
        <div class="aw-subfields">
            <?php
                $subFields = $type === 'flags' ? $limits : PanelSettings::ROLES;
                $subValues = $type === 'flags' ? Crontab::normalizeCronStatus($value) : PanelSettings::roleAmounts($value);
                foreach ($subFields as $sub => $item):
                    $subName = $name . '[' . $sub . ']';
            ?>
            <label id="setting-<?= $escape($field . '-' . $sub) ?>" class="aw-field<?= $type === 'flags' ? ' aw-toggle' : '' ?>">
                <span><?= $escape($item) ?></span>
                <?php if ($type === 'flags'): ?>
                    <input type="hidden" name="<?= $escape($subName) ?>" value="0">
                    <input type="checkbox" role="switch" name="<?= $escape($subName) ?>" value="1" <?= !empty($subValues[$sub]) ? 'checked' : '' ?>>
                <?php else: ?>
                    <input name="<?= $escape($subName) ?>" value="<?= $escape($subValues[$sub]) ?>" dir="ltr" inputmode="numeric" maxlength="10" required>
                <?php endif; ?>
            </label>
            <?php endforeach; ?>
        </div>
    </fieldset>
<?php elseif ($type === 'select' && array_values($limits) === ['فعال', 'غیرفعال'] && array_key_exists((string) $value, $limits)): ?>
    <?php [$on, $off] = array_keys($limits); ?>
    <label id="setting-<?= $escape($field) ?>" class="aw-field aw-toggle">
        <span><?= $escape($label) ?></span>
        <input type="hidden" name="<?= $escape($name) ?>" value="<?= $escape($off) ?>">
        <input type="checkbox" role="switch" name="<?= $escape($name) ?>" value="<?= $escape($on) ?>" <?= (string) $value === (string) $on ? 'checked' : '' ?>>
    </label>
<?php else: ?>
    <label id="setting-<?= $escape($field) ?>" class="aw-field">
        <span><?= $escape($label) ?></span>
        <?php if ($type === 'select'): ?>
            <select name="<?= $escape($name) ?>" data-native-select>
                <?php if (!array_key_exists((string) $value, $limits)): ?><option value="">بدون تغییر</option><?php endif; ?>
                <?php foreach ($limits as $option => $item): ?>
                    <option value="<?= $escape($option) ?>" <?= (string) $value === (string) $option ? 'selected' : '' ?>><?= $escape($item) ?></option>
                <?php endforeach; ?>
            </select>
        <?php elseif ($type === 'secret'): ?>
            <input type="password" dir="ltr" name="<?= $escape($name) ?>" autocomplete="new-password" maxlength="<?= (int) $limits ?>"
                   placeholder="<?= Credentials::configured($value) ? 'مقدار ذخیره شده است' : 'مقداری ثبت نشده است' ?>">
        <?php else: ?>
            <input type="text" name="<?= $escape($name) ?>" value="<?= $escape($value) ?>" dir="ltr"
                   maxlength="<?= $type === 'number' ? 10 : (int) $limits ?>"<?= $type === 'number' ? ' inputmode="numeric"' : '' ?>>
        <?php endif; ?>
    </label>
<?php endif; ?>
