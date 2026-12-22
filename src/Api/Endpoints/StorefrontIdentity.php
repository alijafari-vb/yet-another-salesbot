<?php

declare(strict_types=1);

namespace Faoxima\Api\Endpoints;

use DomainException;
use Faoxima\Api\Runtime\StorefrontDomain;
use Faoxima\Api\Runtime\Auth;
use Faoxima\Api\Runtime\CustomerIdentityLink;
use Faoxima\Api\Runtime\Response;
use Faoxima\Api\Runtime\StorefrontSession;
use Faoxima\Api\Runtime\StorefrontAccounts;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\StorefrontIdentityLink;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;

final class StorefrontIdentity
{
    public static function run(string $registration, callable $connect): void
    {
        if (!in_array($_SERVER['HTTPS'] ?? '', ['1', 'on'], true)) {
            Response::forbidden();
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            Response::methodNotAllowed('POST');
        }
        if (trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]) !== 'application/json') {
            Response::fail(415, 'JSON required');
        }

        try {
            $name = $_GET['channel'] ?? null;
            $channel = is_string($name) && count($_GET) === 1 ? (CheckoutChannels::parse($registration)[$name] ?? null) : null;
            if (!isset($channel['identityApp'])) {
                Response::notFound();
            }
            if (isset($channel['registrationOwner'])
                && !\Faoxima\Telegram\Runtime\SellerBotRegistry::active($connect(), $name, $channel)) {
                Response::notFound();
            }
            $raw = file_get_contents('php://input', false, null, 0, 8193);
            if ($raw === false || strlen($raw) > 8192) {
                Response::fail(413, 'Invalid request size');
            }
            $input = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            $action = $input['action'] ?? null;
            $telegram = in_array($action, ['review', 'confirm', 'telegram-status', 'telegram-disconnect'], true);
            if (!$telegram && !StorefrontDomain::allows($name, $channel['sellerId'])) {
                Response::notFound();
            }
            $issuer = getenv('FAOXIMA_STOREFRONT_WEB_ISSUER', true);
            $origin = $telegram ? self::miniAppOrigin() : getenv('FAOXIMA_STOREFRONT_WEB_ORIGIN', true);
            if (!$origin || !preg_match('~\Ahttps://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?\z~', $origin)
                || ($_SERVER['HTTP_HOST'] ?? '') !== substr($origin, 8) || ($_SERVER['HTTP_ORIGIN'] ?? '') !== $origin) {
                Response::forbidden();
            }
            if ($telegram) {
                Response::ok(self::telegramAction(new StorefrontIdentityLink($connect(), $channel['sellerId'], $name, $channel['botToken']), $input, $channel['botToken']));
            }
            if (is_array($input) && array_key_exists('initData', $input)) {
                Response::forbidden();
            }
            if (!$issuer) {
                Response::notFound();
            }
            $result = StorefrontSession::withLinkSession($connect, $origin, $issuer, $name, $channel['sellerId'],
                static function (string $web, string $browser) use ($connect, $channel, $name, $action, $input): array {
                    if ($action === 'begin' && !isset($_SESSION['account']) && ($_SESSION['legacyUntil'] ?? 0) <= time()) {
                        Response::forbidden();
                    }
                    $direct = $action === 'begin' && ($input['direct'] ?? null) === true;
                    if (($direct || $action === 'complete' || $action === 'resume')
                        && !hash_equals(hash('sha256', 'storefront-view:' . session_id()), $_SERVER['HTTP_X_STORE_VIEW'] ?? '')) {
                        Response::forbidden();
                    }
                    if ($action === 'begin' && isset($_SESSION['account'])) {
                        if (!$direct || array_key_exists('password', $input)) {
                            StorefrontAccounts::reauthenticate($connect(), $_SESSION['account'], $channel['sellerId'], $input['password'] ?? null);
                        } elseif (($_SESSION['authenticatedAt'] ?? 0) <= time() - 300) {
                            Response::fail(428, 'Recent authentication required');
                        }
                    }
                    $link = new StorefrontIdentityLink($connect(), $channel['sellerId'], $name, $channel['botToken']);
                    return self::browserAction($link, $web, $browser, $action, $input, $channel['identityApp']);
                });
            Response::emitJson($action === 'begin' ? 201 : 200, ['status' => true, 'obj' => $result]);
        } catch (DomainException) {
            Response::fail(409, 'Link request is invalid, unauthorized, expired or already used');
        } catch (InvalidArgumentException | JsonException) {
            Response::badRequest('Invalid link request');
        } catch (Throwable $error) {
            error_log('[storefront-identity] ' . $error::class . ' ' . $error->getCode());
            Response::fail(503, 'Storefront identity service is unavailable');
        }
    }

    private static function miniAppOrigin(): ?string
    {
        $parts = parse_url(getenv('FAOXIMA_SELLER_MINIAPP_URL', true) ?: '');
        if (($parts['scheme'] ?? null) !== 'https' || !isset($parts['host']) || (isset($parts['user']) || isset($parts['pass']))) {
            return null;
        }
        return 'https://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    private static function telegramAction(StorefrontIdentityLink $link, array $input, string $token): array
    {
        $proof = $input['initData'] ?? null;
        if (!is_string($proof)) {
            throw new InvalidArgumentException('Telegram proof required');
        }
        parse_str($proof, $fields);
        try {
            $id = Auth::validateInitData($fields, $token)['id'];
        } catch (InvalidArgumentException | RuntimeException) {
            Response::unauthorized('Invalid Telegram session');
        }
        if (!is_int($id) || $id <= 0) {
            Response::unauthorized('Invalid Telegram customer');
        }
        $telegram = (string) $id;
        if ($input['action'] === 'telegram-status') {
            return ['telegramId' => $telegram, 'state' => $link->linkedCustomer($telegram) === null ? 'unlinked' : 'linked'];
        }
        if ($input['action'] === 'telegram-disconnect') {
            if (($input['approved'] ?? null) !== true) {
                throw new InvalidArgumentException('Explicit approval is required');
            }
            $web = $link->linkedCustomer($telegram);
            if ($web !== null) {
                $link->disconnect($web, $telegram);
            }
            return ['state' => 'unlinked'];
        }
        $param = $fields['start_param'] ?? null;
        if (!is_string($param) || !str_starts_with($param, StorefrontIdentityLink::PREFIX)) {
            throw new DomainException('A signed link challenge is required');
        }
        $challenge = self::challenge(substr($param, strlen(StorefrontIdentityLink::PREFIX)));
        if ($input['action'] === 'confirm') {
            if (($input['approved'] ?? null) !== true) {
                throw new InvalidArgumentException('Explicit approval is required');
            }
            $link->confirm($telegram, $challenge);
            return ['state' => 'approved'];
        }
        return $link->review($telegram, $challenge);
    }

    private static function browserAction(StorefrontIdentityLink $link, string $web, string $browser, mixed $action, array $input, string $app): array
    {
        switch ($action) {
            case 'later':
            case 'dismiss':
            case 'reminder':
                return ['state' => $link->reminder($web, $action)];
            case 'status':
                $telegram = $link->linkedCustomer($web);
                return $telegram === null ? ['state' => 'unlinked'] : ['state' => 'linked', 'telegramId' => $telegram, 'authEnabled' => $link->allowsLogin($web)];
            case 'begin':
                unset($_SESSION['linkPreview'], $_SESSION['directLink']);
                $id = $input['telegramId'] ?? '';
                if ($id !== '' && (!is_string($id) || !preg_match('/\A[1-9][0-9]{0,15}\z/', $id) || (int) $id > 9007199254740991)) {
                    throw new InvalidArgumentException('A Telegram account ID is required');
                }
                $consent = ($input['direct'] ?? null) === true && ($input['authConsent'] ?? null) === true && isset($_SESSION['account']);
                $challenge = $link->begin($web, $browser, $id ?: '0', $consent);
                $request = ['challenge' => $challenge, 'matchCode' => CustomerIdentityLink::matchCode($challenge),
                    'telegramUrl' => self::telegramUrl($app, $challenge)];
                // Consent originates in this authenticated browser, never in the deep link.
                if (($input['direct'] ?? null) === true) {
                    $_SESSION['directLink'] = $request + ['until' => time() + 300,
                        'authConsent' => $consent];
                }
                return $request;
            case 'resume':
                $profile = ['username' => $_SESSION['account']['username'] ?? null];
                if ($link->linkedCustomer($web) !== null) {
                    unset($_SESSION['directLink']);
                    return $profile + ['state' => 'linked', 'authEnabled' => $link->allowsLogin($web)];
                }
                if (($_SESSION['directLink']['until'] ?? 0) <= time()) {
                    unset($_SESSION['directLink']);
                    return $profile + ['state' => 'unlinked'];
                }
                $saved = $_SESSION['directLink'];
                $saved['telegramUrl'] = self::telegramUrl($app, $saved['challenge']);
                return $profile + ['state' => 'pending'] + $saved;
            case 'complete':
                $challenge = self::challenge($input['challenge'] ?? null);
                $saved = $_SESSION['directLink'] ?? null;
                if (!$saved || $saved['until'] <= time() || !hash_equals($saved['challenge'], $challenge)) {
                    throw new DomainException('No matching web consent');
                }
                try {
                    $approved = $link->approved($web, $browser, $challenge);
                } catch (DomainException $error) {
                    unset($_SESSION['directLink']);
                    throw $error;
                }
                if (!$approved) {
                    return ['state' => 'pending'];
                }
                // Consume before writing. A changed history or ambiguous result needs a fresh action.
                unset($_SESSION['directLink'], $_SESSION['linkPreview']);
                $preview = $link->preview($web, $browser, $challenge);
                $link->redeem($web, $browser, $challenge, $preview['digest'],
                    !empty($saved['authConsent']) ? $_SESSION['account'] : null);
                return ['state' => 'linked'];
            case 'preview':
                $preview = $link->preview($web, $browser, self::challenge($input['challenge'] ?? null));
                $_SESSION['linkPreview'] = ['digest' => $preview['digest'], 'nonce' => bin2hex(random_bytes(16))];
                $preview['digest'] = $_SESSION['linkPreview']['nonce'];
                return $preview;
            case 'redeem':
                $saved = $_SESSION['linkPreview'] ?? null;
                unset($_SESSION['linkPreview']);
                if (!is_array($saved) || ($input['digest'] ?? null) !== $saved['nonce'] || ($input['approved'] ?? null) !== true) {
                    throw new DomainException('Review both histories first');
                }
                return ['state' => 'linked', 'telegramId' => $link->redeem($web, $browser,
                    self::challenge($input['challenge'] ?? null), $saved['digest'])];
            case 'cancel':
                if (isset($input['challenge']) && ($_SESSION['directLink']['challenge'] ?? null) !== $input['challenge']) {
                    throw new DomainException('Request changed');
                }
                unset($_SESSION['directLink'], $_SESSION['linkPreview']);
                $link->cancel($web, $browser);
                return ['state' => 'unlinked'];
            case 'disconnect':
                unset($_SESSION['directLink'], $_SESSION['linkPreview']);
                $link->disconnect($web);
                return ['state' => 'unlinked'];
            default:
                throw new InvalidArgumentException('A link action is required');
        }
    }

    private static function telegramUrl(string $app, string $challenge): string
    {
        return 'https://t.me/' . explode('/', $app, 2)[0] . '?start=' . StorefrontIdentityLink::PREFIX . $challenge;
    }

    private static function challenge(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\A[0-9a-f]{48}\z/', $value)) {
            throw new DomainException('A valid link challenge is required');
        }
        return $value;
    }
}
