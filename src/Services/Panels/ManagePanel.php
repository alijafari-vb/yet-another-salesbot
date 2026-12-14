<?php

namespace Faoxima\Services\Panels;

use Faoxima\Core\Database\Db;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;
use PDO;
use Throwable;

/**
 * Panel provider facade used by the Telegram bot, the web panel, the Mini App API, the payment callbacks and Cron.
 * The operations live in the Panel* traits next to this file; the provider drivers are in Drivers/. The root panels.php
 * registers this class under its historical global name `ManagePanel`.
 */
class ManagePanel
{
    use PanelInspection;
    use PanelProvisioning;
    use PanelLifecycle;
    use PanelRenewal;
    use PanelExtras;

    public $pdo, $domainhosts, $name_panel;



    private static $panelRowCache = [];

    private function blocksAliasWriter(string $panel): bool
    {
        try {
            $pdo = Db::getDatabaseConnection();
            if (!$pdo instanceof PDO) {
                return false;
            }
            $loaded = $this->loadPanel($panel);
            return ($loaded['type'] ?? '') === 'rebecca'
                ? RebeccaAccountClaims::available($pdo)
                : RebeccaAccountClaims::stagedPanel($pdo, $panel);
        } catch (Throwable) {
            return true;
        }
    }

}
