<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Runtime;

use DomainException;
use Faoxima\Orders\Checkout\CheckoutChannels;
use PDO;
use Throwable;

/** Prepare the existing two-channel staging configuration for a first-time managed bot. */
final class ManagedBotProvisioning
{
    public static function prepare(PDO $db, string $config, string $origin, string $miniAppUrl, callable $telegram): array
    {
        $validated = CheckoutChannels::parse($config);
        $channels = json_decode($config, true, 8, JSON_THROW_ON_ERROR);
        $primary = $channels['primary'] ?? [];
        $seller = $channels['seller'] ?? [];
        if ((getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true) ?: 'primary') !== 'primary'
            || !isset($primary['botToken'], $primary['webhookSecret'], $seller['managedOwner'])
            || ($seller['webOnly'] ?? false) !== true || isset($seller['publicationSource'])) {
            throw new DomainException('Expected an empty managed seller slot and a configured staging primary bot.');
        }
        $origin = rtrim($origin, '/');
        $address = parse_url($origin);
        if (!filter_var($origin, FILTER_VALIDATE_URL) || ($address['scheme'] ?? null) !== 'https'
            || !isset($address['host']) || array_intersect(['user', 'pass', 'path', 'query', 'fragment'], array_keys($address))) {
            throw new DomainException('Set the approved HTTPS staging storefront origin.');
        }
        if (!str_starts_with($miniAppUrl, $origin . '/')) {
            throw new DomainException('The core Mini App URL must use the approved staging origin.');
        }
        $sellerUrl = CheckoutConversation::miniAppLink($miniAppUrl, 'seller');
        $reserved = self::reservation($db, $seller);
        $tester = (string) $reserved['owner_id'];
        $testers = json_decode(getenv('FAOXIMA_STAGING_TELEGRAM_TESTERS', true) ?: '{}', true);
        $miniAppTesters = json_decode(getenv('FAOXIMA_STAGING_PRIMARY_MINIAPP_TESTERS', true) ?: '[]', true);
        foreach ([$testers['primary'] ?? null, $testers['seller'] ?? null, $miniAppTesters] as $allowed) {
            if (!is_array($allowed) || !array_is_list($allowed) || !in_array($tester, $allowed, true)
                || array_filter($allowed, static fn ($id) => !is_string($id) || !preg_match('/\A[1-9][0-9]{0,15}\z/', $id))) {
                throw new DomainException('The owner must be authorized for both staging bots and the primary Mini App.');
            }
        }
        $botId = $reserved['bot_id'];
        foreach ($validated as $channel) {
            if (isset($channel['botToken']) && strstr($channel['botToken'], ':', true) === (string) $botId) {
                throw new DomainException('Reserved bot already belongs to a configured channel.');
            }
        }

        $manager = $telegram($primary['botToken'], 'getMe', []);
        if (!is_array($manager) || ($manager['is_bot'] ?? null) !== true || ($manager['can_manage_bots'] ?? null) !== true
            || !is_int($manager['id'] ?? null) || (string) $manager['id'] !== strstr($primary['botToken'], ':', true)) {
            throw new DomainException('The staging primary bot must be the configured bot manager.');
        }
        $childToken = $telegram($primary['botToken'], 'getManagedBotToken', ['user_id' => $botId]);
        if (!is_string($childToken) || !preg_match('/\A' . $botId . ':[A-Za-z0-9_-]+\z/', $childToken)) {
            throw new DomainException('Telegram did not return a credential for the reserved bot.');
        }
        $child = $telegram($childToken, 'getMe', []);
        $username = $child['username'] ?? null;
        if (!is_array($child) || ($child['id'] ?? null) !== $botId || ($child['is_bot'] ?? null) !== true
            || !is_string($username) || !preg_match('/\A[A-Za-z][A-Za-z0-9_]{4,31}\z/', $username)) {
            throw new DomainException('Telegram child identity does not match the reserved bot.');
        }
        $webhook = $telegram($childToken, 'getWebhookInfo', []);
        if (!is_array($webhook) || ($webhook['url'] ?? null) !== '') {
            throw new DomainException('Choose a fresh managed bot with no existing webhook.');
        }
        if (self::reservation($db, $seller) !== $reserved) {
            throw new DomainException('The confirmed managed reservation changed during preparation.');
        }

        unset($seller['webOnly'], $seller['managedOwner']);
        $seller = [
            'registrationOwner' => $reserved['owner_id'],
            'agentSetup' => true,
            'botToken' => $childToken,
            'webhookSecret' => bin2hex(random_bytes(32)),
            'identityApp' => $username,
            'brand' => CheckoutChannels::brand($seller) ?? ['name' => $username, 'mark' => 'ن', 'accent' => '#155e75'],
        ] + $seller;
        CheckoutChannels::parse(json_encode(['seller' => $seller] + $channels, JSON_THROW_ON_ERROR));
        return [
            'reservation' => $reserved + ['channel' => 'seller', 'username' => $username],
            'coreChannel' => ['seller' => $seller],
            'workerChannel' => [
                'seller' => ['botToken' => $seller['botToken'], 'webhookSecret' => $seller['webhookSecret'], 'storeUrl' => $sellerUrl],
            ],
        ];
    }

    /**
     * Prepare the confirmed reservation and configure its own bot for the approved staging edge.
     * Any partial Telegram change is compensated before the failure is reported.
     */
    public static function connect(PDO $db, string $config, string $origin, string $miniAppUrl, string $edgeOrigin,
        callable $telegram, ?callable $commit = null): array
    {
        $webhookUrl = self::webhookUrl($edgeOrigin);
        $prepared = self::prepare($db, $config, $origin, $miniAppUrl, $telegram);
        $seller = $prepared['coreChannel']['seller'];
        $transport = $prepared['workerChannel']['seller'];
        $token = $seller['botToken'];
        $ownerId = $prepared['reservation']['owner_id'];
        $webhookSecret = $transport['webhookSecret'];
        $storeUrl = $transport['storeUrl'];
        $allowedUpdates = ['message', 'callback_query'];
        $menu = ['type' => 'web_app', 'text' => 'باز کردن فروشگاه', 'web_app' => ['url' => $storeUrl]];
        $webhookTouched = false;
        $menuTouched = false;
        try {
            // Repeat the read immediately before writing so a webhook registered after preparation is never replaced.
            $fresh = $telegram($token, 'getWebhookInfo', []);
            if (!is_array($fresh) || ($fresh['url'] ?? null) !== '') {
                throw new DomainException('Choose a fresh managed bot with no existing webhook.');
            }
            $webhookTouched = true;
            if ($telegram($token, 'setWebhook', ['url' => $webhookUrl, 'secret_token' => $webhookSecret,
                'allowed_updates' => $allowedUpdates]) !== true) {
                throw new DomainException('Telegram did not register the managed bot webhook.');
            }
            $webhook = $telegram($token, 'getWebhookInfo', []);
            if (!is_array($webhook) || ($webhook['url'] ?? null) !== $webhookUrl) {
                throw new DomainException('The managed bot webhook did not match the approved Worker.');
            }
            $menuTouched = true;
            if ($telegram($token, 'setChatMenuButton', ['chat_id' => $ownerId, 'menu_button' => $menu]) !== true) {
                throw new DomainException('Telegram did not set the managed bot Mini App menu.');
            }
            $button = $telegram($token, 'getChatMenuButton', ['chat_id' => $ownerId]);
            if (!is_array($button) || ($button['type'] ?? null) !== 'web_app'
                || ($button['text'] ?? null) !== $menu['text']
                || ($button['web_app']['url'] ?? null) !== $storeUrl) {
                throw new DomainException('The managed bot Mini App menu did not match the approved storefront.');
            }
            $result = $prepared + ['setup' => [
                'webhook' => ['url' => $webhookUrl, 'allowedUpdates' => $allowedUpdates, 'verified' => true],
                'menu' => ['type' => 'web_app', 'text' => $menu['text'], 'url' => $storeUrl, 'verified' => true],
            ]];
            if ($commit !== null) $commit($result);
            return $result;
        } catch (Throwable $error) {
            if ($menuTouched) {
                try {
                    $telegram($token, 'setChatMenuButton', ['chat_id' => $ownerId,
                        'menu_button' => ['type' => 'default']]);
                } catch (Throwable) {
                }
            }
            if ($webhookTouched) {
                try {
                    $telegram($token, 'setWebhook', ['url' => '']);
                } catch (Throwable) {
                }
            }
            throw $error instanceof DomainException ? $error
                : new DomainException('Could not configure the managed bot connection.', 0, $error);
        }
    }

    private static function webhookUrl(string $edgeOrigin): string
    {
        $edgeOrigin = rtrim($edgeOrigin, '/');
        $address = parse_url($edgeOrigin);
        if (!filter_var($edgeOrigin, FILTER_VALIDATE_URL) || ($address['scheme'] ?? null) !== 'https'
            || !isset($address['host']) || array_intersect(['user', 'pass', 'path', 'query', 'fragment'], array_keys($address))) {
            throw new DomainException('Set the approved HTTPS staging Worker origin.');
        }
        return $edgeOrigin . '/webhook?channel=seller';
    }

    private static function reservation(PDO $db, array $seller): array
    {
        $stmt = $db->prepare("SELECT r.bot_id, r.tenant_id, r.owner_id, r.confirmed_at, u.id AS user_id
            FROM seller_bot_registry r JOIN user u ON u.id=?
            WHERE r.channel='seller' AND r.tenant_id=? AND r.owner_id=? AND r.confirmed_at IS NOT NULL
            AND r.requested_by='managed-bot' AND r.profile_confirmed=0
            AND u.agent IN ('n','n2') AND LOWER(u.User_Status)<>'block'
            AND (u.expire IS NULL OR (u.expire REGEXP '^[0-9]+$' AND CAST(u.expire AS UNSIGNED)>?))
            AND NOT EXISTS (SELECT 1 FROM seller_bot_credential c WHERE c.bot_id=r.bot_id)");
        $owner = (string) $seller['managedOwner'];
        $stmt->execute([$owner, $seller['sellerId'], $seller['managedOwner'], time()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['user_id'] !== $owner || (int) $row['bot_id'] < 1 || (int) $row['bot_id'] > 9007199254740991) {
            throw new DomainException('No confirmed first-time managed reservation for this staging seller.');
        }
        return ['bot_id' => (int) $row['bot_id'], 'tenant_id' => (int) $row['tenant_id'],
            'owner_id' => (int) $row['owner_id'], 'confirmed_at' => $row['confirmed_at']];
    }
}
