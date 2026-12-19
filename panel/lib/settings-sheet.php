<?php

use Faoxima\Admin\Web\Pages\PanelSettings;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;

[$title, $description, , $fields] = $section;
if ($values === []):
    if ($error === ''): ?><p class="aw-notice">گزینه‌ای برای این بخش در پایگاه داده پیدا نشد.</p><?php endif;
    return;
endif;
?>
<form class="aw-sheet aw-form" method="post" action="<?= $escape($sectionUrl) ?>" autocomplete="off">
    <?= Csrf::fx_csrf_field() ?>
    <input type="hidden" name="revision" value="<?= $escape(PanelSettings::revision($values, $sessionKey)) ?>">
    <header class="aw-sheet__head">
        <div><h2><?= $escape($title) ?></h2><p><?= $escape($description) ?></p></div>
        <button type="submit" class="btn btn-primary"><?= Icons::icon('save') ?> ذخیره</button>
    </header>
    <?php if ($sheetNote !== ''): ?><p class="aw-sheet__note"><?= $escape($sheetNote) ?></p><?php endif; ?>
    <?php foreach ($fieldGroups as [$groupTitle, $groupFields, $advanced]): ?>
        <?php $available = array_intersect($groupFields, array_keys($values)); if ($available === []) continue; ?>
        <?php if ($advanced): ?>
            <details class="aw-sheet__group aw-sheet__group--advanced">
                <summary><?= $escape($groupTitle) ?></summary>
        <?php else: ?>
            <section class="aw-sheet__group">
                <?php if ($groupTitle !== ''): ?>
                    <h3<?= in_array('removedayc', $groupFields, true) ? ' id="cleanup-settings" tabindex="-1"' : '' ?>><?= $escape($groupTitle) ?></h3>
                <?php endif; ?>
        <?php endif; ?>
        <div class="aw-edit-grid">
            <?php foreach ($available as $field): require __DIR__ . '/settings-field.php'; endforeach; ?>
        </div>
        <?= $advanced ? '</details>' : '</section>' ?>
    <?php endforeach; ?>
</form>
