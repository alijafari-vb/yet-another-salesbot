<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Support;

use Faoxima\Admin\Security\WebAccess;
use InvalidArgumentException;
use PDO;

final class PanelConfirmation
{
    public static function requireCurrent(PDO $pdo, array $admin): void
    {
        $statement = $pdo->prepare('SELECT username, password_hash, rule, iplogin FROM admin WHERE id_admin = ? FOR UPDATE');
        $statement->execute([$admin['id_admin']]);
        $current = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$current || !WebAccess::allowsRole($current, ['administrator'])
            || $current['password_hash'] !== $admin['password_hash'] || $current['rule'] !== $admin['rule']
            || $current['username'] !== $admin['username'] || !Csrf::fx_admin_ip_allowed($current['iplogin'])) {
            throw new InvalidArgumentException('دسترسی حساب تغییر کرده است. دوباره وارد پنل شوید.');
        }
    }
}
