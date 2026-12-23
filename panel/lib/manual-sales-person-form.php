<?php

use Faoxima\Admin\Web\Support\Csrf;

$createToken = $_SESSION['fx_dossier_create'] ??= bin2hex(random_bytes(16));
?>
<details class="aw-card aw-detail ms-dossier-new"<?= $post('_action') === 'create_person' ? ' open' : '' ?>>
    <summary>ایجاد پروندهٔ مشتری</summary>
    <form method="post" action="<?= $escape($newPersonUrl) ?>" class="aw-filter">
        <?= Csrf::fx_csrf_field() ?>
        <input type="hidden" name="create_token" value="<?= $escape($createToken) ?>">
        <label class="aw-field">نام پرونده <input name="name" maxlength="120" required value="<?= $escape($post('name')) ?>"></label>
        <button class="btn btn-primary" type="submit" name="_action" value="create_person">ایجاد پروندهٔ مستقل</button>
    </form>
</details>
