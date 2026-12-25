<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

use DomainException;
use Faoxima\Admin\Agents\AgentRequests;
use Faoxima\Admin\Agents\LegacyAgentReview;
use Faoxima\Wallet\Balance\ResellerCredit;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Telegram\Gateway\AgentNotices;
use PDO;

/** Read the live main-bot role. Never turn a detachable Telegram link into permanent shop ownership. */
final class MainAgentEnrollment
{
    public static function process(PDO $db, string $owner, array $policy, string $action, array $data, bool $localDraft): array
    {
        if (!$db->inTransaction() || !in_array($action, ['seller', 'seller-apply', 'seller-agent'], true)) throw new DomainException();
        $apply = $action === 'seller-apply';
        $scope = $policy['agentScope'];
        if ($scope[0] !== $policy['source']) throw new DomainException();
        $review = LegacyAgentReview::forOwner($db, $owner, $scope[0]);
        $extra = $review ? ['legacyReview' => $review] : [];
        $grant = $db->prepare('SELECT g.telegram_customer, HEX(g.grant_id) AS approval
            FROM storefront_auth_grant g JOIN checkout_identity_link l
            USING (tenant_id,channel,bot_id,web_customer,telegram_customer)
            WHERE g.tenant_id=? AND g.channel=? AND g.bot_id=? AND g.account_id=UNHEX(?)
            AND g.web_customer=? FOR UPDATE');
        $grant->execute([...$scope, $owner, StorefrontAccounts::customer($db, $scope[0], $owner)]);
        $pair = $grant->fetch(PDO::FETCH_ASSOC);
        if (!$pair) {
            if ($action !== 'seller') throw new DomainException();
            return ['state' => 'agent-link'] + $extra;
        }
        if ($action === 'seller-agent') {
            return \Faoxima\Orders\Checkout\AgentServices::run($db, $pair['telegram_customer'], $data, $scope);
        }
        return self::forUser($db, $pair['telegram_customer'], $pair['approval'], $apply, $data, $scope, $review !== null, $localDraft) + $extra;
    }

    /** Resolve the live main-bot account for a seller web session before a network bot action. */
    public static function ownerForBot(PDO $db, array $account, array $policy): ?string
    {
        if (!isset($policy['agentScope']) || !StorefrontAccounts::current($db, $account)) return null;
        $scope = $policy['agentScope'];
        if ($scope[0] !== $policy['source']) return null;
        $grant = $db->prepare('SELECT g.telegram_customer FROM storefront_auth_grant g JOIN checkout_identity_link l
            USING (tenant_id,channel,bot_id,web_customer,telegram_customer)
            WHERE g.tenant_id=? AND g.channel=? AND g.bot_id=? AND g.account_id=UNHEX(?)
            AND g.web_customer=?');
        $grant->execute([...$scope, $account['id'], StorefrontAccounts::customer($db, $scope[0], $account['id'])]);
        $owner = $grant->fetchColumn();
        return is_string($owner) && preg_match('/\A[1-9][0-9]{0,15}\z/', $owner) ? $owner : null;
    }

    /** The Mini App handler supplies only the authenticated main account. */
    public static function miniApp(PDO $db, string $id, bool $apply, array $data): array
    {
        if ($apply) self::prepare($db);
        return Store::tx($db, static fn () => self::forUser($db, $id, 'miniapp/' . $id, $apply, $data));
    }

    public static function prepare(PDO $db): void
    {
        AgentRequests::ensureSchema($db);
        AgentNotices::prepare($db);
    }

    private static function forUser(PDO $db, string $id, string $approval, bool $apply, array $data, ?array $webScope = null, ?bool $legacy = null, bool $localDraft = false): array
    {
        if (!preg_match('/^[1-9][0-9]{0,15}$/D', $id)) throw new DomainException();
        $read = $db->prepare('SELECT agent, expire, User_Status, Balance, username FROM user WHERE id=? FOR UPDATE');
        $read->execute([$id]);
        $user = $read->fetch(PDO::FETCH_ASSOC);
        if (!$user || strtolower((string) $user['User_Status']) === 'block') {
            // Access to local records depends on web ownership, never on a blocked main role.
            if (!$apply && $webScope && ($legacy || $localDraft)) return ['state' => 'agent-closed'];
            throw new DomainException();
        }
        if (isset(ResellerCredit::LEVELS[$user['agent']])) {
            if ($apply) throw new DomainException();
            $until = isset($user['expire']) ? (int) $user['expire'] : null;
            return ['state' => 'agent-member', 'level' => $user['agent'],
                'expired' => $until !== null && $until <= time()];
        }
        if ($user['agent'] !== 'f') throw new DomainException();
        $previous = $db->prepare('SELECT status, time FROM Requestagent WHERE id=? FOR UPDATE');
        $previous->execute([$id]);
        $last = $previous->fetch(PDO::FETCH_ASSOC);
        if (($last['status'] ?? '') === 'waiting') return ['state' => 'agent-pending'];

        if ($legacy ?? LegacyAgentReview::blocks($db, $id)) {
            if ($apply) throw new DomainException();
            return ['state' => 'agent-review'];
        }
        if ($db->query('SELECT statusagentrequest FROM setting LIMIT 1 LOCK IN SHARE MODE')->fetchColumn() !== 'onrequestagent') {
            if ($apply) throw new DomainException();
            return ['state' => 'agent-closed'];
        }
        $fee = AgentRequests::fee($db);
        // Bind confirmation to this grant and request generation, including after a refund.
        $terms = hash('sha256', json_encode([$approval, $last['time'] ?? null, $fee], JSON_THROW_ON_ERROR));
        if (!$apply) {
            return ['state' => 'agent-eligible', 'terms' => $terms, 'fee' => $fee,
                'sufficient' => (int) $user['Balance'] >= $fee, 'rejected' => ($last['status'] ?? '') === 'reject'];
        }
        if (($data['terms'] ?? null) !== $terms || ($data['fee'] ?? null) !== (string) $fee) throw new DomainException();
        $token = AgentRequests::submitInTransaction($db, $id, (string) $user['username'],
            trim($data['description'] ?? ''), 'storefront/' . $terms, $fee);
        if ($token === null) throw new DomainException();
        AgentNotices::enqueue($db, $token, $webScope);
        return ['state' => 'agent-pending'];
    }
}
