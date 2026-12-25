<?php

declare(strict_types=1);

namespace Faoxima\Api\Endpoints;

use Faoxima\Api\Runtime\StorefrontDomain;
use Faoxima\Api\Runtime\BankFundingWorkspace;
use Faoxima\Api\Runtime\OwnerCustomerWorkspace;
use Faoxima\Api\Runtime\OwnerReportWorkspace;
use Faoxima\Api\Runtime\SellerCreditWorkspace;
use Faoxima\Api\Runtime\SellerManagementWorkspace;
use Faoxima\Api\Runtime\SellerPlanWorkspace;
use Faoxima\Api\Runtime\SellerReceiptWorkspace;
use Faoxima\Telegram\Runtime\SellerBotRegistry;
use Faoxima\Api\Runtime\Auth;
use Faoxima\Api\Runtime\Response;
use Faoxima\Api\Runtime\SellerPublication;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\CheckoutDraftCache;
use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutDeliveryRouter;
use Faoxima\Orders\Checkout\CheckoutFunnel;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\CheckoutOffers;
use Faoxima\Orders\Checkout\OwnerCustomers;
use Faoxima\Orders\Checkout\OwnerOrder;
use Faoxima\Orders\Checkout\OwnerReport;
use Faoxima\Orders\Checkout\OwnerQuote;
use Faoxima\Orders\Checkout\SubscriptionTransfer;
use Faoxima\Orders\Checkout\CheckoutSubscriptions;
use Faoxima\Orders\Checkout\CheckoutRenewals;
use Faoxima\Orders\Checkout\CustomerWallet;
use Faoxima\Orders\Checkout\BankFunding;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Orders\Checkout\SellerCampaigns;
use Faoxima\Orders\Checkout\SellerTransfer;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\SellerCreditConflict;
use Faoxima\Orders\Checkout\SellerCheckoutReadiness;
use Faoxima\Orders\Checkout\SellerPaymentUnavailable;
use Faoxima\Orders\Checkout\SellerLoyalty;
use Faoxima\Orders\Checkout\SellerMembership;
use Faoxima\Orders\Checkout\SellerLocalPolicy;
use Faoxima\Orders\Checkout\ResellerCardPolicy;
use Faoxima\Orders\Checkout\StorePolicy;
use Faoxima\Orders\Checkout\TransferDestination;
use Faoxima\Orders\Checkout\StorefrontIdentityLink;
use Faoxima\Support\StorefrontTickets;
use DomainException;
use InvalidArgumentException;
use JsonException;
use PDO;
use RuntimeException;
use Throwable;

final class CheckoutDraft
{
    public static function run(
        string $channelConfig,
        callable $connect,
        ?callable $webCustomer = null,
        ?string $gatewayBody = null,
        ?string $gatewayChannel = null,
        bool $gatewaySupport = false,
        bool $gatewayPlans = false,
        array $gatewayCardTesters = [],
    ): void
    {
        if (!in_array($_SERVER['HTTPS'] ?? '', ['on', '1'], true)) {
            Response::forbidden();
        }
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        if ($method !== 'GET' && $method !== 'POST') {
            header('Allow: GET, POST');
            Response::methodNotAllowed('GET or POST');
        }

        try {
            $channels = CheckoutChannels::parse($channelConfig);
            $name = $_GET['channel'] ?? null;
            if (!is_string($name) || !isset($channels[$name])) {
                Response::notFound();
            }
            if (array_key_exists('workspace', $_GET)
                && ($method !== 'POST' || count($_GET) !== 2 || $_GET['workspace'] !== '1')) Response::badRequest();
            $channel = $channels[$name];
            if ($webCustomer !== null && !StorefrontDomain::allows($name, $channel['sellerId'])) {
                Response::notFound();
            }
            if (isset($channel['publicationSource'])) {
                $channel = SellerPublication::storefront($connect(), $name, $channels);
                if (!$channel) Response::notFound();
            }
            if (($_GET['event'] ?? null) === 'payment') {
                self::acceptPayment($method, $name, $channel, $connect);
                return;
            }
            if (in_array($_GET['export'] ?? null, ['seller-invoices', 'seller-credit', 'seller-funnel', 'seller-cohorts', 'seller-loyalty'], true)) {
                self::sendSellerExport($method, $connect, $channel, $name);
                return;
            }
            if ($webCustomer === null && !isset($channel['botToken']) && ($_GET['tickets'] ?? null) !== 'seller') {
                Response::notFound();
            }
            if ($webCustomer === null && isset($channel['registrationOwner']) && ($_GET['tickets'] ?? null) !== 'seller'
                && !SellerBotRegistry::active($connect(), $name, $channel)) {
                Response::notFound();
            }
            header('X-YASB-Checkout-Version: 1');
            if (($_SERVER['HTTP_X_YASB_CHECKOUT_VERSION'] ?? '1') !== '1') {
                Response::badRequest('Unsupported checkout contract version');
            }
            $sellerId = $channel['sellerId'];
            if (array_key_exists('tickets', $_GET)) {
                // Keep authenticated reads of known historical threads, without opening new tickets.
                if (CheckoutChannels::directSupport($channel)
                    && ($method !== 'GET' || !isset($_GET['ticketId']))) Response::notFound();
                $role = $_GET['tickets'];
                if (!isset($channel['supportKey']) || $gatewayChannel !== null
                    || !in_array($role, ['customer', 'seller'], true)) {
                    Response::notFound();
                }
                $operator = null;
                if ($role === 'seller') {
                    if ($webCustomer !== null) {
                        Response::notFound();
                    }
                    $proof = Auth::extractBearerToken();
                    $operator = SellerMembership::tenant($connect(), $sellerId)['support'] ?? 'seller';
                    $key = $operator === 'platform' ? ($channel['platformSupportKey'] ?? null) : $channel['supportKey'];
                    if ($proof === null || !is_string($key) || !hash_equals($key, $proof)) {
                        Response::unauthorized('Invalid seller support credential');
                    }
                    $customer = null;
                } else {
                    $customer = $webCustomer === null
                        ? self::authenticateCustomer($channel['botToken']) : $webCustomer($name, $channel);
                }
                $db = $connect();
                $linked = $customer === null ? null : self::linkedCustomer($db, $name, $channel, $customer);
                StorefrontTicketRequest::serve(new StorefrontTickets($db, $sellerId, $customer, $linked, $operator), $method, $role === 'seller');
                return;
            }
            $webOwner = null;
            $customerId = $webCustomer === null
                ? self::authenticateCustomer($channel['botToken'])
                : $webCustomer($name, $channel, $webOwner);
            if (OwnerCustomers::blocked($connect(), $sellerId, $customerId)) {
                Response::forbidden('Customer access is blocked');
            }

            $templates = $channel;
            if (CheckoutChannels::directSupport($channel)) {
                $channel = \Faoxima\Orders\Checkout\SellerPlans::channel($connect(), $channel);
            }
            if (array_key_exists('support', $_GET)) {
                if ($webCustomer !== null || ($gatewayChannel !== null && (!$gatewaySupport || $gatewayBody === null))
                    || $method !== 'POST' || count($_GET) !== 2 || $_GET['support'] !== 'direct'
                    || !CheckoutChannels::directSupport($channel)) Response::notFound();
                if ($customerId !== (string) $channel['registrationOwner']) Response::forbidden();
                $data = self::decodePayload($gatewayBody ?? self::readPostBody());
                if (count($data) !== 1 || !is_string($data['username'] ?? null)) Response::badRequest();
                header('Cache-Control: private, no-store');
                try {
                    $username = \Faoxima\Telegram\Runtime\AgentShop::setSupport($connect(), $name, $channel, $customerId, $data['username']);
                    Response::ok(['username' => $username]);
                } catch (\DomainException) {
                    Response::fail(409, 'Invalid support setting');
                }
                return;
            }

            $gatewayCards = $gatewayChannel !== null && in_array($customerId, $gatewayCardTesters, true);
            $bankOwner = $webCustomer === null && ($gatewayChannel === null || $gatewayCards)
                && !empty($channel['manualCardOnly']) && CheckoutChannels::directSupport($channel)
                && (string) ($channel['registrationOwner'] ?? '') === $customerId;
            // A web account linked to the store owner's Telegram identity gets the same
            // management authority as the owner in Telegram. A record-sharing link alone
            // never grants access to another account.
            $linkedOwner = false;
            $linkedTelegram = null;
            if ($webCustomer !== null && empty($channel['manualCardOnly']) === false
                && CheckoutChannels::directSupport($channel) && !empty($channel['registrationOwner'])) {
                $linkedTelegram = self::linkedCustomer($connect(), $name, $channel, $customerId);
                $linkedOwner = $linkedTelegram !== null && $linkedTelegram === (string) $channel['registrationOwner'];
            }
            $telegramOwner = $bankOwner || $linkedOwner;
            $ownerActor = $telegramOwner ? ($bankOwner ? (int) $customerId : (int) $linkedTelegram) : null;
            $centralActor = empty($channel['manualCardOnly']) && $webCustomer === null && $gatewayChannel === null
                && $name === getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true);
            $fundingRoutes = [];
            if (($_GET['view'] ?? null) === 'brand'
                || (($method === 'POST') && ($_GET['workspace'] ?? null) === '1' && ($webOwner || $telegramOwner))) {
                $primaryName = getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true) ?: 'primary';
                if (BankFunding::destination($primaryName,$channels[$primaryName] ?? [])) {
                    $fundingRoutes = BankFundingWorkspace::routes($connect(),$name,$channels,$customerId,$webOwner,
                        $ownerActor);
                }
            }
            if (array_key_exists('workspace', $_GET)) {
                header('Cache-Control: private, no-store');
                if ((!$telegramOwner && !$webOwner && !$centralActor) || ($gatewayChannel !== null && $gatewayBody === null)) Response::forbidden();
                $payload = self::decodePayload($gatewayBody ?? self::readPostBody());
                if (($payload['route'] ?? null) === ResellerCardPolicy::ROUTE) {
                    if (!$centralActor) Response::forbidden();
                    self::validatePolicyRequest($payload, true);
                    try {
                        $result = ResellerCardPolicy::handle($connect(), $customerId, $name, $payload, $channels);
                    } catch (DomainException) {
                        Response::fail(409, 'Review current reseller rules');
                        return;
                    }
                    if (!$result) Response::forbidden();
                    Response::ok($result);
                    return;
                }
                if (!$telegramOwner && !$webOwner) Response::forbidden();
                if (in_array($payload['route'] ?? null, OwnerCustomerWorkspace::ROUTES, true)) {
                    $db = $connect();
                    if (!$telegramOwner || !OwnerCustomerWorkspace::available($db, (int) $sellerId)) Response::forbidden();
                    try {
                        Response::ok(OwnerCustomerWorkspace::handle($db, $name, $channel, (int) $ownerActor, $payload));
                    } catch (InvalidArgumentException) {
                        Response::badRequest();
                    } catch (DomainException) {
                        Response::fail(409, 'Review current customer');
                    }
                    return;
                }
                if (in_array($payload['route'] ?? null, OwnerReportWorkspace::ROUTES, true)) {
                    if (!$telegramOwner) Response::forbidden();
                    parse_str($_SERVER['HTTP_X_TELEGRAM_INIT_DATA'] ?? '', $ownerSession);
                    $sessionStart = isset($ownerSession['auth_date']) ? (int) $ownerSession['auth_date'] : null;
                    if (($payload['route'] ?? null) === OwnerReportWorkspace::REPORT
                        && ($payload['context'] ?? null) === []) {
                        // The immutable Telegram auth_date is a new session each time the
                        // Mini App opens. Use a useful default window instead of an empty one.
                        $payload['context'] = ['days' => 7];
                    }
                    try {
                        Response::ok(OwnerReportWorkspace::handle($connect(), $name, $channel, (int) $ownerActor, $payload, $sessionStart));
                    } catch (InvalidArgumentException) {
                        Response::badRequest();
                    } catch (DomainException) {
                        Response::fail(409, 'Review current report or expense');
                    }
                    return;
                }
                if (in_array($payload['route'] ?? null, SellerReceiptWorkspace::ROUTES, true)) {
                    if (!$telegramOwner) Response::forbidden();
                    try {
                        Response::ok(SellerReceiptWorkspace::handle($connect(), $name, $channel, (int) $ownerActor, $payload));
                    } catch (DomainException) {
                        Response::fail(409, 'Review current receipt');
                    } catch (InvalidArgumentException) {
                        Response::badRequest();
                    }
                    return;
                }
                if (in_array($payload['route'] ?? null, [SellerPlanWorkspace::PRODUCTS, SellerPlanWorkspace::EDITOR], true)) {
                    if (!$telegramOwner || ($gatewayChannel !== null && !$gatewayPlans)) Response::forbidden();
                    try {
                        Response::ok(SellerPlanWorkspace::handle($connect(), $name, $templates, (string) $ownerActor, $payload));
                    } catch (DomainException) {
                        Response::fail(409, 'Review current plan and pricing');
                    } catch (InvalidArgumentException) {
                        Response::badRequest();
                    }
                    return;
                }
                if (in_array($payload['route'] ?? null, [SellerManagementWorkspace::ROUTE, SellerManagementWorkspace::SETTINGS,
                    SellerManagementWorkspace::OWNER_VIEW, SellerManagementWorkspace::ORDERS], true)) {
                    if (!$telegramOwner) Response::forbidden();
                    $orderStatus = 'all';
                    if (($payload['phase'] ?? null) !== 'read' || ($payload['context'] ?? null) !== []) {
                        Response::badRequest();
                    }
                    if (($payload['route'] ?? null) === SellerManagementWorkspace::ORDERS
                        && isset($payload['intent'])) {
                        $filters = ['all' => 'all', 'problem' => 'problem', 'delivered' => 'delivered'];
                        if ($payload['intent'] !== 'inb3' || ($payload['values'] ?? null) !== []
                            || !in_array($payload['slot'] ?? null, ['n7', 'n8', 'n10'], true)
                            || !isset($filters[$payload['id'] ?? null])
                            || array_diff(array_keys($payload), ['route', 'phase', 'context', 'intent', 'slot', 'id', 'values'])) {
                            Response::badRequest();
                        }
                        $orderStatus = $filters[$payload['id']];
                    } elseif (count($payload) !== 3) {
                        Response::badRequest();
                    }
                    // This is the same proof already validated above for this channel and owner.
                    parse_str($_SERVER['HTTP_X_TELEGRAM_INIT_DATA'] ?? '', $session);
                    $dashboard = SellerManagementWorkspace::read($connect(), $name, $channel, (int) $ownerActor,
                        (int) ($session['auth_date'] ?? time()), $payload['route'],
                        $gatewayChannel === null || $gatewayPlans,
                        in_array(BankFunding::AGENCY, $fundingRoutes, true)
                            || in_array(BankFunding::AGENCY_WEB, $fundingRoutes, true), $orderStatus);
                    if (!$dashboard) Response::forbidden();
                    Response::ok($dashboard);
                    return;
                }
                if (($payload['route'] ?? null) === SellerCreditWorkspace::ROUTE) {
                    if (($payload['phase'] ?? null) !== 'read' || ($payload['context'] ?? null) !== [] || count($payload) !== 3) {
                        Response::badRequest();
                    }
                    $credit = SellerCreditWorkspace::read($connect(), $name, $channels, $webOwner,
                        $ownerActor, in_array(BankFunding::AGENCY,$fundingRoutes,true)
                            || in_array(BankFunding::AGENCY_WEB,$fundingRoutes,true));
                    if (!$credit) Response::forbidden();
                    Response::ok($credit);
                    return;
                }
                if (($payload['route'] ?? null) === SellerLocalPolicy::ROUTE) {
                    self::validatePolicyRequest($payload);
                    try {
                        $result = SellerLocalPolicy::handle($connect(),$name,$channels,$webOwner,
                            $bankOwner ? (int)$customerId : null,$payload);
                    } catch (DomainException) {
                        Response::fail(409, 'Review current seller policy');
                        return;
                    }
                    if (!$result) Response::forbidden();
                    Response::ok($result);
                    return;
                }
                $deadRoute = $payload['route'] ?? null;
                if (in_array($deadRoute, ['owner/crm', 'owner/analytics', 'owner/payg'], true)) {
                    if (!$telegramOwner) Response::forbidden();
                    if (($payload['phase'] ?? null) !== 'read' || ($payload['context'] ?? null) !== [] || count($payload) !== 3) {
                        Response::badRequest();
                    }
                    $db = $connect();
                    $until = time() + 1;
                    $report = OwnerReport::report($db, (int) $sellerId, max(1, $until - 30 * 86400), $until, 'all');
                    $prefix = $deadRoute === 'owner/crm' ? 'crm' : ($deadRoute === 'owner/analytics' ? 'analytics' : 'payg');
                    $sales = $report['sales'];
                    if ($deadRoute === 'owner/crm') {
                        $customers = OwnerCustomers::search($db, (int) $sellerId, '', 'all');
                        $rows = [];
                        foreach ($customers as $row) {
                            $rows[] = ['label' => OwnerCustomerWorkspace::labelFor((string) $row['customer']),
                                'detail' => OwnerCustomerWorkspace::shortIdFor((string) $row['customer']),
                                'value' => self::amount((int) $row['balance']) . ' تومان'];
                        }
                        Response::ok(['route' => $deadRoute, 'layout' => 'v32', 'rows' => $rows,
                            'values' => ['t2' => 'مشتریان همین فروشگاه', 't3' => self::amount(count($rows)) . ' مشتری',
                                't55' => self::amount((int) $sales['orderCount']) . ' سفارش در ۳۰ روز',
                                't56' => 'فقط مشتریان همین فروشگاه', 't57' => '۰ مورد',
                                't58' => 'پیام‌رسانی از پروندهٔ مشتری و صندوق فروشگاه انجام می‌شود.']]);
                        return;
                    }
                    if ($deadRoute === 'owner/analytics') {
                        Response::ok(['route' => $deadRoute, 'layout' => 'v32',
                            'values' => ['t1' => 'بازهٔ ۳۰ روز اخیر',
                                't2' => self::amount((int) $sales['orderCount']) . ' سفارش',
                                't3' => self::amount((int) $sales['orderCount']) . ' فاکتور',
                                't4' => self::amount((int) $sales['retailGrossToman']) . ' تومان فروش',
                                't5' => self::amount((int) $sales['retailNetToman']) . ' تومان خالص',
                                't6' => self::amount((int) $report['marginToman']) . ' تومان حاشیه',
                                't7' => self::amount((int) $report['orders']['problemCount']) . ' سفارش مشکل‌دار',
                                't8' => self::amount((int) $report['services']['total']) . ' سرویس',
                                't9' => self::amount((int) $report['services']['active']) . ' فعال',
                                't10' => 'بر اساس دادهٔ واقعی فروشگاه',
                                't11' => self::amount((int) $report['receipts']['problemCount']) . ' رسید مشکل‌دار',
                                't12' => 'ریز سفارش‌ها در گزارش مالی']]);
                        return;
                    }
                    Response::ok(['route' => $deadRoute, 'layout' => 'v32',
                        'values' => ['t1' => 'مصرف و هزینه', 't2' => 'گزارش ۳۰ روز اخیر',
                            't3' => self::amount((int) $sales['retailGrossToman']) . ' تومان',
                            't4' => self::amount((int) $report['cost']['totalToman']) . ' تومان',
                            't5' => self::amount((int) $sales['orderCount']) . ' سفارش',
                            't6' => 'سقف روز محاسبه نشده', 't7' => 'سقف دوره محاسبه نشده',
                            't8' => 'از فروش‌های ثبت‌شده', 't9' => 'در دسترس',
                            't10' => 'اثر مالی دوره', 't11' => 'جمع فروش',
                            't12' => self::amount((int) $sales['retailNetToman']) . ' تومان',
                            't13' => self::amount((int) $sales['orderCount']),
                            't14' => 'فروشگاه', 't15' => self::amount((int) $report['credit']['availableToman'] ?? 0) . ' تومان']]);
                    return;
                }
                if (!$telegramOwner || ($payload['route'] ?? null) !== 'owner/bank') Response::forbidden();
                self::validateBankRequest($payload);
                try {
                    Response::ok(TransferDestination::bank($connect(), $name, $channel, (int) $ownerActor, $payload));
                } catch (DomainException $error) {
                    $reason = in_array($error->getMessage(), ['invalid_card','invalid_holder','unchanged'], true) ? $error->getMessage() : 'conflict';
                    $message = match ($reason) {
                        'invalid_card' => 'شماره کارت باید ۱۶ رقم و معتبر باشد (رقم کنترلی کارت را بررسی کنید).',
                        'invalid_holder' => 'نام صاحب کارت را فقط با حروف فارسی یا لاتین و بدون رقم وارد کنید.',
                        'unchanged' => 'مشخصات جدید با کارت و صاحب کارت فعلی یکسان است؛ تغییری وارد کنید.',
                        default => 'درخواست تأیید کارت معتبر نیست؛ دوباره تلاش کنید.',
                    };
                    Response::fail(409, $message, ['reason' => $reason]);
                }
                return;
            }
            if (array_key_exists('card', $_GET)) {
                if ($gatewayChannel !== null && (!$gatewayCards || $gatewayBody === null)) Response::forbidden();
                if (empty($channel['manualCardOnly']) || $method !== 'POST'
                    || count($_GET) !== 2 || !is_string($_GET['card'])) Response::notFound();
                $action = $_GET['card'];
                $db = $connect();
                header('Cache-Control: private, no-store');
                try {
                    if ($action === 'upload') {
                        $data = self::decodePayload($gatewayBody ?? self::readPostBody(1450000));
                        if (count($data) !== 2 || !is_string($data['invoice'] ?? null)
                            || !is_string($data['photo'] ?? null)) Response::badRequest();
                        SellerTransfer::upload($db, $sellerId, $customerId,
                            self::linkedCustomer($db, $name, $channel, $customerId), $data['invoice'], $data['photo'], CheckoutChannels::directSupport($channel));
                        Response::ok(['status' => 'pending']);
                        return;
                    }
                    $owner = $channel['registrationOwner'] ?? $channel['cardOwner'] ?? null;
                    if ($webCustomer !== null || !is_int($owner) || (string) $owner !== $customerId) Response::forbidden();
                    $data = self::decodePayload($gatewayBody ?? self::readPostBody());
                    if ($action === 'rotate') {
                        if (count($data) !== 2 || !is_string($data['card'] ?? null) || !is_string($data['holder'] ?? null)) {
                            Response::badRequest();
                        }
                        Response::ok(\Faoxima\Orders\Checkout\TransferDestination::request(
                            $db, $name, $channel, $owner, $data['card'], $data['holder']));
                        return;
                    }
                    if ($action === 'register') {
                        if (!is_string($data['card'] ?? null)) Response::badRequest();
                        if (CheckoutChannels::directSupport($channel)) {
                            if (!is_string($data['holder'] ?? null)) Response::badRequest();
                            TransferDestination::register($db, $name, $channel, $owner, $data['card'], $data['holder']);
                        } else {
                            SellerTransfer::register($db, $sellerId, 'tg/' . $owner, $data['card']);
                        }
                        Response::ok(['registered' => true]);
                        return;
                    }
                    $result = SellerTransfer::owner($db, $sellerId, 'tg/' . $owner, $action, $data,
                        CheckoutChannels::directSupport($channel));
                    Response::ok($result);
                } catch (\DomainException) {
                    Response::fail(409, 'Review transfer details');
                }
                return;
            }
            if (array_key_exists('preference', $_GET)) {
                if ($webCustomer !== null || $gatewayChannel !== null || $_GET['preference'] !== 'campaign' || count($_GET) !== 2) {
                    Response::notFound();
                }
                self::campaignPreference($method, $connect, $sellerId, strstr($channel['botToken'], ':', true), (int) $customerId);
                return;
            }

            if ($method === 'GET') {
                if (($_GET['view'] ?? null) === 'subscriptions') {
                    $after = $_GET['after'] ?? null;
                    if (count($_GET) !== ($after === null ? 2 : 3)
                        || ($after !== null && (!is_string($after) || !preg_match('/\A[1-9][0-9]{0,18}-[ipt][a-f0-9]{32}\z/', $after)))) {
                        Response::badRequest('Invalid subscription cursor');
                    }
                    $pdo = $connect();
                    $linked = self::linkedCustomer($pdo, $name, $channel, $customerId);
                    Response::ok(CheckoutSubscriptions::page($pdo, $sellerId, $customerId, $linked, $after,
                        registeredOwner: $webCustomer === null ? ($channel['registrationOwner'] ?? null) : null));
                    return;
                }
                if (($_GET['view'] ?? null) === 'loyalty-history') {
                    $before = $_GET['before'] ?? null;
                    if (count($_GET) !== ($before === null ? 2 : 3)
                        || ($before !== null && (!is_string($before) || !preg_match('/\A[1-9][0-9]{0,18}\z/', $before)))) {
                        Response::badRequest('Invalid loyalty history query');
                    }
                    $db = $connect();
                    Response::ok(SellerLoyalty::history($db, $sellerId, $customerId, $before,
                        self::linkedCustomer($db, $name, $channel, $customerId)));
                    return;
                }
                if (($_GET['view'] ?? null) === 'loyalty') {
                    if (count($_GET) !== 2) {
                        Response::badRequest('Unexpected query fields');
                    }
                    $db = $connect();
                    Response::ok(SellerLoyalty::summary($db, $sellerId, $customerId, null,
                        self::linkedCustomer($db, $name, $channel, $customerId)));
                    return;
                }
                if (($_GET['view'] ?? null) === 'guide') {
                    if (count($_GET) !== 2) Response::badRequest('Unexpected query fields');
                    Response::ok(\Faoxima\Support\StorefrontConnectionGuide::read($connect()));
                    return;
                }
                if (in_array($_GET['view'] ?? null, ['brand', 'offers'], true)) {
                    if (count($_GET) !== 2) {
                        Response::badRequest('Unexpected query fields');
                    }
                    $result = $_GET['view'] === 'brand' ? CheckoutChannels::brand($channel) : CheckoutChannels::catalog($channel);
                    if ($_GET['view'] === 'offers' && ($_SERVER['HTTP_X_YASB_DESIGN'] ?? '') === '3'
                        && ($routes = getenv('FAOXIMA_CHECKOUT_DELIVERY_ROUTES', true))) {
                        foreach ($result as $index => $item) {
                            $target = $channel['offers'][$item['offer']]['target'];
                            $plan = CheckoutDeliveryRouter::plan($routes, $sellerId, $target);
                            if ($plan !== null) {
                                $result[$index]['durationDays'] = $plan['durationDays'];
                                $result[$index]['dataLimitBytes'] = $plan['dataLimitBytes'];
                            }
                        }
                    }
                    if ($result === null) {
                        Response::notFound();
                    }
                    if ($_GET['view'] === 'brand' && $webCustomer !== null && ($_SERVER['HTTP_X_YASB_DESIGN'] ?? '') === '3') {
                        $result['webSales'] = StorePolicy::effective($connect(),$sellerId,!empty($channel['manualCardOnly']))['web'];
                    }
                    if ($_GET['view'] === 'brand' && ($_SERVER['HTTP_X_YASB_DESIGN'] ?? '') === '3'
                        && ($channel['customerWallet'] ?? false) === true) {
                        $result['walletToman'] = CustomerWallet::balance($connect(), $sellerId, $customerId);
                    }
                    if ($_GET['view'] === 'brand' && $webCustomer === null
                        && (string) ($channel['registrationOwner'] ?? $channel['cardOwner'] ?? '') === $customerId) {
                        if ($gatewayChannel !== null && CheckoutChannels::directSupport($channel)) {
                            $result['gatewaySupport'] = $gatewaySupport;
                        }
                        if ($gatewayChannel === null || !CheckoutChannels::directSupport($channel) || $gatewayCards) {
                            $result['pendingReceipts'] = SellerTransfer::pending($connect(), $sellerId);
                        }
                    }
                    if ($_GET['view'] === 'brand' && !empty($channel['registrationOwner'])) {
                        $result = \Faoxima\Telegram\Runtime\AgentShop::brand($connect(), $channel, $result);
                        if ($gatewayChannel !== null && CheckoutChannels::directSupport($channel)) {
                            $result['gatewayCards'] = $gatewayCards;
                        }
                        $result['handoff'] = $gatewayChannel === null;
                    }
                    $ownerIdentity = $webCustomer === null
                        && (string) ($channel['registrationOwner'] ?? $channel['cardOwner'] ?? '') === $customerId;
                    if ($ownerIdentity) {
                        if ($_GET['view'] === 'brand') {
                            $result['ownerPurchase'] = true;
                            if ($bankOwner) {
                                try {
                                    TransferDestination::bank($connect(), $name, $channel, (int) $ownerActor, ['phase' => 'read']);
                                    $result['workspace'] = array_values(array_unique(array_merge($result['workspace'] ?? [], ['owner/bank'])));
                                } catch (DomainException) {
                                    // Initial registration and suspended shops cannot rotate a destination.
                                }
                            }
                        } else {
                            foreach ($result as $index => $plan) {
                                if (isset($channel['offers'][$plan['offer']]['wholesalePrice'])) $result[$index]['ownerPurchase'] = true;
                            }
                        }
                    }
                    if ($_GET['view'] === 'brand' && ($ownerIdentity || $telegramOwner)
                        && CheckoutChannels::directSupport($channel) && ($gatewayChannel === null || $gatewayPlans)) {
                        $result['managePlans'] = true;
                    }
                    if ($_GET['view'] === 'brand' && ($webOwner || $telegramOwner)) {
                        $policy = SellerLocalPolicy::handle($connect(),$name,$channels,$webOwner,
                            $ownerActor,['phase'=>'read']);
                        if ($policy) $result['workspace'][] = SellerLocalPolicy::ROUTE;
                    }
                    if ($_GET['view'] === 'brand' && ($webOwner || $telegramOwner)
                        && SellerCreditWorkspace::read($connect(), $name, $channels, $webOwner, $ownerActor)) {
                        $result['workspace'][] = SellerCreditWorkspace::ROUTE;
                    }
                    if ($_GET['view'] === 'brand' && $telegramOwner
                        && SellerManagementWorkspace::available($connect(), $name, $channel, (int) $ownerActor)) {
                        $result['workspace'][] = SellerManagementWorkspace::ROUTE;
                        $result['workspace'][] = SellerManagementWorkspace::SETTINGS;
                        $result['workspace'][] = SellerManagementWorkspace::ORDERS;
                        $result['workspace'][] = SellerManagementWorkspace::OWNER_VIEW;
                        $result['workspace'][] = 'owner/setup';
                        array_push($result['workspace'], ...SellerReceiptWorkspace::ROUTES);
                        if (OwnerCustomerWorkspace::available($connect(), (int) $sellerId)) {
                            array_push($result['workspace'], ...OwnerCustomerWorkspace::ROUTES);
                        }
                        array_push($result['workspace'], ...OwnerReportWorkspace::ROUTES);
                        if (!empty($result['managePlans'])) {
                            $result['workspace'][] = SellerPlanWorkspace::PRODUCTS;
                            $result['workspace'][] = SellerPlanWorkspace::EDITOR;
                        }
                    }
                    if ($_GET['view'] === 'brand' && $centralActor
                        && ResellerCardPolicy::handle($connect(), $customerId, $name, ['phase'=>'read'])) {
                        $result['workspace'][] = ResellerCardPolicy::ROUTE;
                    }
                    if ($_GET['view'] === 'brand' && $fundingRoutes) {
                        $result['workspace'] = array_values(array_unique(array_merge($result['workspace'] ?? [],$fundingRoutes)));
                    }
                    if ($_GET['view'] === 'brand' && isset($result['workspace'])) {
                        $result['workspace'] = array_values(array_unique($result['workspace']));
                    }
                    if ($_GET['view'] === 'brand' && ($_SERVER['HTTP_X_YASB_DESIGN'] ?? '') === '3') {
                        try {
                            $flags = StorePolicy::effective($connect(), $sellerId, !empty($channel['manualCardOnly']));
                        } catch (Throwable) {
                            $flags = [];
                        }
                        foreach (['wallet','deposit','spend','card','online','crypto','web','channel','phone','trial',
                            'bulk','transfer','extra','reserve','pause','rotate','changes'] as $flagKey) {
                            $flags[$flagKey] = ($flags[$flagKey] ?? false) === true;
                        }
                        if (!empty($channel['manualCardOnly']) || ($channel['customerWallet'] ?? false) !== true) {
                            $flags['wallet'] = $flags['deposit'] = $flags['spend'] = false;
                        }
                        if (!empty($channel['manualCardOnly'])) {
                            $flags['online'] = $flags['crypto'] = false;
                        }
                        $result['flags'] = $flags;
                        $result['subscriptionNames'] = true;
                    }
                    CheckoutFunnel::observe($connect, $sellerId, $customerId, $webCustomer === null ? 'miniapp' : 'web',
                        $_GET['view'] === 'offers');
                    Response::ok($result);
                    return;
                }
                if (array_key_exists('export', $_GET)) {
                    $services = $_GET['export'] === 'services';
                    $after = self::exportCursor($services ? 'services' : 'invoices');
                    $pdo = $connect();
                    $linked = self::linkedCustomer($pdo, $name, $channel, $customerId);
                    self::sendExportPage($services
                        ? CheckoutInvoices::services($pdo, $sellerId, $customerId, $after, $linked)
                        : CheckoutInvoices::exportPage($pdo, $sellerId, $customerId, $after, $linked), false, $channel);
                    return;
                }
                if (array_key_exists('invoiceId', $_GET)) {
                    $invoiceId = $_GET['invoiceId'];
                    if (count($_GET) !== 2 || !is_string($invoiceId) || !preg_match('/\A[0-9a-f]{32}\z/', $invoiceId)) {
                        Response::badRequest('An invoice ID is required');
                    }
                    $pdo = $connect();
                    $linked = self::linkedCustomer($pdo, $name, $channel, $customerId);
                    $invoice = CheckoutInvoices::find($pdo, $sellerId, $customerId, $invoiceId, $linked);
                    $owner = $invoice['customer_id'] ?? null;
                    $link = ($invoice['state'] ?? null) === 'delivered'
                        ? CheckoutInvoices::subscriptionUrl($pdo, $sellerId, $owner, $invoiceId) : null;
                    $renewal = $invoice !== null && $invoice['state'] === 'delivered'
                        ? CheckoutOffers::renewal($pdo, $sellerId, $owner, $invoiceId, $channel) : null;
                    if (($_SERVER['HTTP_X_YASB_DESIGN'] ?? '') === 'qr') {
                        if (!$link) Response::notFound();
                        self::sendQr($link);
                        return;
                    }
                    $walletCustomer = $owner === $customerId && self::walletEnabled($name, $channel) ? $customerId : null;
                    self::sendInvoice($pdo, $invoice, $channel, $link, $renewal['summary'] ?? null, $walletCustomer);
                    return;
                }
                $id = filter_var($_GET['draftId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (count($_GET) !== 2 || $id === false) {
                    Response::badRequest('A draft ID is required');
                }
                $db = $connect();
                $draft = CheckoutDraftCache::find($db, $sellerId, $customerId, $id);
                if ($draft === null && ($linked = self::linkedCustomer($db, $name, $channel, $customerId)) !== null) {
                    $draft = CheckoutDraftCache::find($db, $sellerId, $linked, $id);
                }
                if ($draft === null) {
                    Response::notFound();
                }
            } else {
                if (count($_GET) !== 1) {
                    Response::badRequest('Unexpected query fields');
                }
                $payload = self::decodePayload($gatewayBody ?? self::readPostBody());
                if (array_key_exists('funding', $payload)) {
                    header('Cache-Control: private, no-store');
                    if ($webCustomer !== null && !isset($_SERVER['HTTP_X_STORE_VIEW'])) Response::forbidden();
                    try {
                        $model = BankFundingWorkspace::handle($connect(),$name,$channels,$customerId,$webOwner,
                            $ownerActor,$payload);
                        if (!$model) Response::forbidden();
                        Response::ok($model);
                    } catch (DomainException | SellerCreditConflict) {
                        Response::fail(409,'Funding request requires review');
                    }
                    return;
                }
                if (array_key_exists('payFromWallet', $payload)) {
                    if (!self::walletEnabled($name, $channel)) Response::notFound();
                    if ($webCustomer !== null && !isset($_SERVER['HTTP_X_STORE_VIEW'])) Response::forbidden();
                    $invoice = $payload['payFromWallet'];
                    if (count($payload) !== 1 || !is_string($invoice) || !preg_match('/\A[a-f0-9]{32}\z/', $invoice)) {
                        Response::badRequest('An invoice ID is required');
                    }
                    $db = $connect();
                    // A linked customer's invoice can be read, but its wallet cannot be debited through this session.
                    $result = CustomerWallet::pay($db, $sellerId, $customerId, $invoice);
                    if ($result === 'not_found') Response::notFound();
                    if (!in_array($result, ['paid', 'replayed'], true)) {
                        Response::fail(409, 'Wallet payment unavailable', ['reason' => $result]);
                    }
                    Response::ok(['invoiceId' => $invoice, 'status' => $result,
                        'walletToman' => CustomerWallet::balance($db, $sellerId, $customerId)]);
                    return;
                }
                if (array_key_exists('planAction', $payload)) {
                    header('Cache-Control: private, no-store');
                    if ($webCustomer !== null || !CheckoutChannels::directSupport($templates)
                        || ($gatewayChannel !== null && !$gatewayPlans)
                        || (string) $templates['registrationOwner'] !== $customerId) Response::forbidden();
                    try {
                        Response::ok(\Faoxima\Orders\Checkout\SellerPlans::handle($connect(), $name, $templates, $customerId, $payload));
                    } catch (DomainException) {
                        Response::fail(409, 'Review plan and current rates');
                    }
                    return;
                }
                if (array_key_exists('handoff', $payload)) {
                    header('Cache-Control: private, no-store');
                    if ($webCustomer !== null || $gatewayChannel !== null || empty($channel['registrationOwner'])) {
                        Response::forbidden();
                    }
                    try {
                        Response::ok(SubscriptionTransfer::handle($connect(), $name, (int) $customerId, $payload));
                    } catch (DomainException) {
                        Response::fail(409, 'Transfer unavailable');
                    }
                    return;
                }
                if (array_key_exists('ownerAction', $payload)) {
                    header('Cache-Control: private, no-store');
                    if ($webCustomer !== null || (string) ($channel['registrationOwner'] ?? '') !== $customerId) {
                        Response::forbidden();
                    }
                    self::ownerPurchase($connect(), $name, (int) $customerId, $payload);
                    return;
                }
                if (array_key_exists('refreshSubscription', $payload)) {
                    $invoice = $payload['refreshSubscription'];
                    if (count($payload) !== 1 || !is_string($invoice) || !preg_match('/\A[a-f0-9]{32}\z/', $invoice)) {
                        Response::badRequest('A subscription reference is required');
                    }
                    $db = $connect();
                    $owner = CheckoutInvoices::find($db, $sellerId, $customerId, $invoice,
                        self::linkedCustomer($db, $name, $channel, $customerId))['customer_id'] ?? $customerId;
                    $router = new CheckoutDeliveryRouter($db, getenv('FAOXIMA_CHECKOUT_DELIVERY_ROUTES', true) ?: '');
                    if (!$router->refresh($sellerId, $owner, $invoice)) {
                        Response::notFound();
                    }
                    Response::ok(['refreshed' => true]);
                    return;
                }
                if (array_key_exists('draftId', $payload)) {
                    $draftId = $payload['draftId'];
                    if (count($payload) !== 1 || (!is_string($draftId) && !is_int($draftId))
                        || ($id = filter_var($draftId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) === false) {
                        Response::badRequest('Only a draft ID is accepted');
                    }
                    $db = $connect();
                    $linked = self::linkedCustomer($db, $name, $channel, $customerId);
                    if ($linked !== null && CheckoutDrafts::find($db, $sellerId, $linked, $id) !== null) {
                        $customerId = $linked;
                    }
                    self::sendInvoice($db, SellerCheckoutReadiness::issue($db, $channel, $customerId, $id, time(), $gatewayChannel, $webCustomer !== null),
                        $channel);
                    return;
                }
                [$reference, $offerName, $source, $subscriptionName, $requestedVersion] = self::quoteRequest($payload);
                if (!isset($channel['offers'][$offerName])) {
                    Response::notFound();
                }
                $db = $connect();
                if ($source !== null) {
                    $customerId = CheckoutInvoices::find($db, $sellerId, $customerId, $source,
                        self::linkedCustomer($db, $name, $channel, $customerId))['customer_id'] ?? $customerId;
                }
                $quote = CheckoutOffers::quote($db, $channel, $customerId, $reference, $offerName, $source, time(), $subscriptionName, $requestedVersion);
                if ($quote['status'] === 'stale_version') {
                    Response::fail(409, 'نرخ تغییر کرده است؛ پیش‌فاکتور را دوباره بگیرید.', [
                        'code' => 'stale_rate_version', 'rateVersion' => $quote['rateVersion'] ?? null,
                    ]);
                }
                if ($quote['status'] === 'not_found') {
                    Response::notFound();
                }
                if ($quote['status'] === 'unavailable') {
                    Response::fail(503, 'Delivery is unavailable for this offer');
                }
                if ($quote['status'] === 'conflict') {
                    Response::fail(409, 'Request reference already belongs to a different quote');
                }
                $draft = $quote['draft'];
            }

            $draftResponse = ['draftId' => (string) $draft['id'], 'finalPrice' => (int) $draft['final_price'],
                'expiresAt' => (int) $draft['expires_at']];
            $draftVersion = \Faoxima\Orders\Checkout\CheckoutDrafts::rateVersion($draft);
            if ($draftVersion !== null) {
                $draftResponse['rateVersion'] = $draftVersion;
                $draftResponse['version'] = $draftVersion;
            }
            Response::ok($draftResponse);
        } catch (\Faoxima\Orders\Checkout\MembershipUnavailable) {
            Response::fail(503, 'Channel verification unavailable', ['reason'=>'membership_unavailable']);
        } catch (SellerPaymentUnavailable) {
            Response::fail(409, 'Seller payment unavailable', ['reason' => 'payment_unavailable']);
        } catch (DomainException $error) {
            Response::fail(409, 'Renewal unavailable for this subscription');
        } catch (SellerCreditConflict $error) {
            Response::fail(503, 'Seller credit is unavailable for this invoice', ['reason' => $error->getMessage()]);
        } catch (Throwable $error) {
            error_log('[checkout-draft] ' . $error::class . ' ' . $error->getCode());
            Response::fail(503, 'Checkout drafts unavailable');
        }
    }

    private static function ownerPurchase(PDO $db, string $channel, int $actor, array $data): void
    {
        $action = $data['ownerAction'];
        $reference = $data['reference'] ?? null;
        try {
            if ($action === 'qr' && count($data) === 3 && is_string($reference)
                && is_int($data['index'] ?? null) && $data['index'] >= 0) {
                $order = OwnerOrder::status($db, $channel, $actor, $reference);
                $link = $order['items'][$data['index']]['link'] ?? null;
                if (!$link) throw new DomainException();
                self::sendQr($link);
            } elseif ($action === 'renew' && is_string($reference)
                && (count($data) === 2 || (count($data) === 3 && is_int($data['index'] ?? null) && $data['index'] >= 0))) {
                Response::ok(OwnerQuote::renew($db, $channel, $actor, $reference, $data['index'] ?? null));
            } elseif ($action === 'recent' && count($data) === 1) {
                Response::ok(OwnerOrder::recent($db, $channel, $actor));
            } elseif ($action === 'quote' && count($data) === 5 && is_string($data['requestReference'] ?? null)
                && preg_match('/\A[a-zA-Z0-9_-]{1,96}\z/', $data['requestReference'])
                && is_string($data['offer'] ?? null) && is_string($data['base'] ?? null) && is_int($data['quantity'] ?? null)) {
                Response::ok(OwnerQuote::open($db, $channel, $actor, 'mini:' . $data['requestReference'],
                    $data['offer'], $data['base'], $data['quantity']));
            } elseif (count($data) === 2 && is_string($reference) && preg_match('/\A[0-9a-f]{32}\z/', $reference)
                && in_array($action, ['confirm', 'status'], true)) {
                Response::ok($action === 'confirm' ? OwnerOrder::confirm($db, $channel, $actor, $reference)
                    : OwnerOrder::status($db, $channel, $actor, $reference));
            } else {
                Response::badRequest('Invalid owner order');
            }
        } catch (DomainException | SellerCreditConflict) {
            Response::fail(409, 'Owner order unavailable');
        }
    }

    private static function campaignPreference(string $method, callable $connect, int $seller, string $bot, int $chat): void
    {
        if ($method === 'GET') {
            Response::ok(SellerCampaigns::preference($connect(), $seller, $bot, $chat));
            return;
        }
        $payload = self::decodePayload(self::readPostBody());
        $subscribe = $payload['subscribed'] ?? null;
        $revision = $payload['revision'] ?? null;
        if (count($payload) !== 2 || !is_bool($subscribe) || !is_int($revision) || $revision < 0) {
            Response::badRequest('A subscription choice and preference revision are required');
        }
        try {
            Response::ok(SellerCampaigns::setPreference($connect(), $seller, $bot, $chat, $subscribe, $revision));
        } catch (DomainException) {
            Response::fail(409, 'Read the latest campaign preference before changing it');
        }
    }

    private static function acceptPayment(string $method, string $name, array $channel, callable $connect): void
    {
        $key = $channel['paymentSigningKey'] ?? null;
        if ($key === null) {
            Response::notFound();
        }
        if ($method !== 'POST') {
            header('Allow: POST');
            Response::methodNotAllowed('POST');
        }
        if (count($_GET) !== 2) {
            Response::badRequest('Unexpected query fields');
        }

        $raw = self::readPostBody();
        $signature = $_SERVER['HTTP_X_CHECKOUT_PAYMENT_SIGNATURE'] ?? '';
        $expected = hash_hmac('sha256', "yasb.checkout.payment.v1\n$name\n" . $raw, hex2bin($key));
        if (!hash_equals($expected, $signature)) {
            Response::unauthorized('Invalid payment signature');
        }

        $payload = self::decodePayload($raw);
        if (array_key_exists('fundingId',$payload)) {
            $primary = getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true) ?: 'primary';
            if ($name !== $primary || !empty($channel['manualCardOnly'])) Response::notFound();
            $id = $payload['fundingId'];
            $receipt = $payload['paymentId'] ?? null;
            $dest = $payload['destinationId'] ?? null;
            $amount = $payload['amountToman'] ?? null;
            $part = array_key_exists('fundingPart',$payload);
            if (count($payload) !== ($part ? 5 : 4) || ($part && $payload['fundingPart'] !== true) || !is_string($id) || !preg_match('/\A[a-f0-9]{32}\z/',$id)
                || !is_string($receipt) || !BankFunding::receiptValid($receipt)
                || !is_string($dest) || !preg_match('/\A[a-z0-9][a-z0-9._-]{0,63}\z/',$dest)
                || !is_int($amount) || $amount <= 0) {
                Response::badRequest('A funding ID, trusted receipt, receiving account and exact amount are required');
            }
            try {
                $status = BankFunding::verify($connect(),$channel['sellerId'],$id,$receipt,$dest,$amount,time(),part:$part);
                Response::ok(['fundingId'=>$id,'status'=>$status]);
            } catch (DomainException | SellerCreditConflict) {
                Response::fail(409,'Receipt does not match an active funding request');
            }
            return;
        }
        $invoiceId = $payload['invoiceId'] ?? null;
        $paymentId = $payload['paymentId'] ?? null;
        $amount = $payload['amountToman'] ?? null;
        if (count($payload) !== 3 || !is_string($invoiceId) || !preg_match('/\A[0-9a-f]{32}\z/', $invoiceId)
            || !is_string($paymentId) || (!preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $paymentId) || str_starts_with($paymentId, 'forapp:'))
            || !is_int($amount) || $amount <= 0) {
            Response::badRequest('An invoice, payment reference and exact amount in toman are required');
        }

        $db = $connect();
        if (BankFunding::receiptValid($paymentId)) {
            try {
                $result = Store::tx($db,static function () use ($db,$channel,$invoiceId,$paymentId,$amount): string {
                    $tenant = $channel['sellerId'];
                    if (!BankFunding::claim($db,$tenant,$paymentId,'invoice',$invoiceId)) {
                        throw new DomainException('conflict');
                    }
                    $result = CheckoutInvoices::recordVerifiedPayment($db,$tenant,$invoiceId,$paymentId,$amount);
                    if (in_array($result,['conflict','not_found'],true)) throw new DomainException($result);
                    return $result;
                });
            } catch (DomainException $error) {
                $result = $error->getMessage();
            }
        } else {
            $result = CheckoutInvoices::acceptVerifiedPayment($db, $channel['sellerId'], $invoiceId, $paymentId, $amount);
        }
        if ($result === 'not_found') {
            Response::notFound();
        }
        if ($result === 'conflict') {
            Response::fail(409, 'Payment does not match an active invoice or its recorded payment');
        }
        Response::ok(['invoiceId' => $invoiceId, 'status' => $result]);
    }

    private static function sendQr(string $link): void
    {
        require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
        $writer = new \Endroid\QrCode\Writer\BinaryWriter();
        Response::ok(['matrix' => trim($writer->write(new \Endroid\QrCode\QrCode($link))->getString())]);
    }

    private static function walletEnabled(string $name, array $channel): bool
    {
        return $name === getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true)
            && empty($channel['manualCardOnly']) && ($channel['customerWallet'] ?? false) === true;
    }

    private static function sendInvoice(PDO $db, ?array $invoice, array $channel, ?string $link = null,
        ?array $renewal = null, ?string $walletCustomer = null): void
    {
        if ($invoice === null) {
            Response::notFound();
        }
        $body = self::invoiceSummary($invoice, time(), $channel);
        if ($walletCustomer !== null && $body['status'] === 'awaiting_payment' && $body['finalPrice'] > 0) {
            $seller = $channel['sellerId'];
            $policy = StorePolicy::effective($db, $seller, false);
            if ($policy['wallet'] && $policy['spend'] && SellerTransfer::status($db, $seller, $invoice['invoice_id']) === null) {
                $body['walletToman'] = CustomerWallet::balance($db, $seller, $walletCustomer);
            }
        }
        if ($body['status'] === 'expired' && !empty($channel['manualCardOnly'])) {
            $receipt = SellerTransfer::status($db, $channel['sellerId'], $invoice['invoice_id']);
            $body += ['paymentMethod' => 'manual_card', 'receiptState' => $receipt, 'paymentBlocked' => true,
                'allowLateReceipt' => CheckoutChannels::directSupport($channel) && in_array($receipt, [null, 'rejected'], true),
                'paymentInstructions' => 'مهلت پرداخت پایان یافته است. فقط واریز قبلی را پیگیری کنید. دوباره واریز نکنید.'];
        }
        $card = null;
        $holder = null;
        $payment = $body['status'] === 'awaiting_payment'
            ? \Faoxima\Orders\Checkout\SellerTransfer::instructions($db, $channel, $card, $holder, $invoice['invoice_id']) : null;
        if ($body['status'] === 'awaiting_payment') {
            if (!empty($channel['manualCardOnly'])) {
                $body['paymentMethod'] = 'manual_card';
                $body['receiptState'] = SellerTransfer::status($db, $channel['sellerId'], $invoice['invoice_id']);
                if ($payment === null) {
                    $card = null;
                    $body['paymentBlocked'] = true;
                    $payment = 'کارت‌به‌کارت (تأیید دستی)\nشماره کارت ثبت نشده است. واریز نکنید و با نماینده تماس بگیرید.';
                }
                if (CheckoutChannels::directSupport($channel) && (!$card || $body['receiptState'] !== null
                    || !SellerCheckoutReadiness::payable($db, $channel['sellerId'], $invoice))) {
                    $card = null;
                    $body['paymentBlocked'] = true;
                    $payment = 'واریز نکنید. اگر پرداخت کرده‌اید، رسید را در همین سفارش پیگیری کنید.';
                }
                $body['transferCard'] = $card;
                if ($card && CheckoutChannels::directSupport($channel) && $body['receiptState'] === null) {
                    $body['transferAmountToman'] = (string) $invoice['final_price'];
                    if ($holder !== null) $body['transferHolder'] = $holder;
                }
                $body['paymentInstructions'] = $payment;
            } elseif ($payment !== null) {
                $body['paymentInstructions'] = $payment;
            }
        }
        if (in_array($body['receiptState'] ?? null, ['pending', 'rejected'], true)) {
            $body += SellerTransfer::reviewProgress($db, $channel['sellerId'], $invoice['invoice_id']);
        }
        if ($renewal !== null) {
            $body['renewalOffer'] = $renewal;
        }
        if ($link !== null) {
            $body['subscriptionUrl'] = $link;
        }
        Response::ok($body);
    }

    private static function linkedCustomer(PDO $pdo, string $name, array $channel, string $customerId): ?string
    {
        return isset($channel['identityApp'])
            ? (new StorefrontIdentityLink($pdo, $channel['sellerId'], $name, $channel['botToken']))->linkedCustomer($customerId) : null;
    }

    private static function sendSellerExport(string $method, callable $connect, array $channel, string $name): void
    {
        if (!isset($channel['reportKey']) && empty($channel['collaboratorReportKeys'])) {
            Response::notFound();
        }
        if ($method !== 'GET') {
            header('Allow: GET');
            Response::methodNotAllowed('GET');
        }
        $proof = Auth::extractBearerToken();
        if (!CheckoutChannels::acceptsReportKey($channel, $proof)) {
            Response::unauthorized('Invalid seller report credential');
        }
        if (in_array($_GET['export'], ['seller-funnel', 'seller-cohorts'], true)) {
            $scope = isset($channel['identityApp']) ? ['channel' => $name, 'bot' => explode(':', $channel['botToken'])[0]] : null;
            self::sendSellerAnalytics($connect, $channel['sellerId'], $_GET['export'], $scope);
            return;
        }
        if ($_GET['export'] === 'seller-loyalty') {
            $invoice = $_GET['invoiceId'] ?? null;
            if (count($_GET) !== ($invoice === null ? 2 : 3)
                || ($invoice !== null && (!is_string($invoice) || !preg_match('/\A[0-9a-f]{32}\z/', $invoice)))) {
                Response::badRequest('A loyalty export with an optional invoice ID is required');
            }
            $pdo = $connect();
            if ($invoice !== null && CheckoutInvoices::findSellerSale($pdo, $channel['sellerId'], $invoice) === null) {
                Response::notFound();
            }
            Response::ok(SellerLoyalty::summary($pdo, $channel['sellerId'], invoice: $invoice));
            return;
        }
        if ($_GET['export'] === 'seller-credit') {
            if (count($_GET) !== 2) {
                Response::badRequest('Unexpected query fields');
            }
            $statement = SellerCredit::statement($connect(), $channel['sellerId']);
            if ($statement === null) {
                Response::notFound();
            }
            Response::ok($statement);
        }
        if (array_key_exists('invoiceId', $_GET)) {
            $id = $_GET['invoiceId'];
            if (count($_GET) !== 3 || !is_string($id) || !preg_match('/\A[0-9a-f]{32}\z/', $id)) {
                Response::badRequest('An invoice ID is required');
            }
            $sale = CheckoutInvoices::findSellerSale($connect(), $channel['sellerId'], $id);
            if ($sale === null) {
                Response::notFound();
            }
            $hasPayment = $sale['payment_id'] !== null;
            $difference = $hasPayment ? (string) $sale['price_difference_toman'] : null;
            $net = (string) $sale['net_toman'];
            $awaiting = $sale['state'] === 'awaiting_payment';
            $reconciliation = 'review';
            if (isset($sale['owner_item'])) {
                $balanced = !$hasPayment && $sale['hold_amount'] !== null && $sale['hold_amount'] === $sale['wholesale_toman']
                    && (int) $sale['refunded_toman'] === 0;
                if ($balanced && $sale['hold_state'] === 'captured' && $sale['state'] === 'delivered'
                    && $sale['owner_sale'] === $sale['final_price'] && $sale['owner_cost'] === $sale['wholesale_toman']
                    && (int) $sale['owner_profit'] === (int) $sale['owner_sale'] - (int) $sale['owner_cost']) {
                    $reconciliation = 'owner_delivered';
                } elseif ($balanced && $sale['hold_state'] === 'reserved' && $sale['state'] !== 'delivered' && $sale['owner_sale'] === null) {
                    $reconciliation = 'owner_pending';
                }
            } elseif ($hasPayment && !$awaiting && $difference === '0' && !str_starts_with($net, '-')) {
                $reconciliation = 'matched';
            } elseif (!$hasPayment && $awaiting && $net === '0') {
                $reconciliation = 'unpaid';
            }
            Response::ok(self::invoiceSummary($sale, time(), $channel) + [
                'issuedAt' => (int) $sale['issued_at'],
                'customerId' => $sale['customer_id'],
                'payment' => !$hasPayment ? null : [
                    'reference' => $sale['payment_id'], 'amountToman' => (int) $sale['amount_toman'], 'receivedAt' => (int) $sale['received_at'],
                ],
                'reconciliation' => [
                    'unit' => 'whole_toman', 'status' => $reconciliation,
                    'wholesalePriceToman' => $sale['wholesale_toman'] === null ? null : (string) $sale['wholesale_toman'],
                    'priceDifferenceToman' => $difference, 'netToman' => $net,
                ],
            ]);
        }
        $after = self::exportCursor('seller-invoices');
        self::sendExportPage(CheckoutInvoices::exportSellerPage($connect(), $channel['sellerId'], $after), true, $channel);
    }

    private static function sendSellerAnalytics(callable $connect, int $seller, string $export, ?array $scope): void
    {
        $source = $_GET['source'] ?? null;
        $int = ['options' => ['min_range' => 1]];
        $from = filter_var($_GET['from'] ?? null, FILTER_VALIDATE_INT, $int);
        $until = filter_var($_GET['until'] ?? null, FILTER_VALIDATE_INT, $int);
        $asOf = filter_var($_GET['asOf'] ?? null, FILTER_VALIDATE_INT, $int);
        if (count($_GET) !== ($source === null ? 5 : 6) || $from === false || $until === false || $asOf === false
            || $from >= $until || $until > $asOf || $asOf > time()
            || ($source !== null && !in_array($source, CheckoutFunnel::SOURCES, true))) {
            Response::badRequest('A valid cohort window and observation cutoff are required');
        }
        $pdo = $connect();
        Response::ok($export === 'seller-cohorts'
            ? CheckoutFunnel::cohorts($pdo, $seller, $from, $until, $asOf, $source, $scope)
            : CheckoutFunnel::report($pdo, $seller, $from, $until, $asOf, $source, $scope));
    }

    private static function exportCursor(string $type): ?string
    {
        $after = $_GET['after'] ?? null;
        if ($_GET['export'] !== $type || count($_GET) !== ($after === null ? 2 : 3)
            || ($after !== null && (!is_string($after) || !preg_match('/\A[0-9a-f]{32}\z/', $after)))) {
            Response::badRequest('An invoice export with an optional invoice cursor is required');
        }
        return $after;
    }

    private static function sendExportPage(?array $page, bool $includeCustomer, ?array $channel = null): void
    {
        if ($page === null) {
            Response::notFound();
        }
        $now = time();
        $invoices = [];
        foreach ($page['invoices'] as $invoice) {
            $summary = self::invoiceSummary($invoice, $now, $channel) + ['issuedAt' => (int) $invoice['issued_at']];
            if ($includeCustomer) {
                $summary['customerId'] = $invoice['customer_id'];
            }
            $invoices[] = $summary;
        }
        Response::ok(['invoices' => $invoices, 'next' => $page['next']]);
    }

    private static function invoiceSummary(array $invoice, int $now, ?array $channel = null): array
    {
        $status = $invoice['state'];
        if ($status === 'awaiting_payment' && ($invoice['expired_at'] !== null || (int) $invoice['expires_at'] <= $now)) {
            $status = 'expired';
        }
        $amount = (int) $invoice['final_price'];
        $summary = ['invoiceId' => $invoice['invoice_id'], 'status' => $status,
            'finalPrice' => $amount, 'expiresAt' => (int) $invoice['expires_at']];
        $rateVersion = isset($invoice['delivery_terms']) ? \Faoxima\Orders\Checkout\CheckoutDrafts::rateVersion($invoice) : null;
        if ($rateVersion !== null) {
            $summary['rateVersion'] = $rateVersion;
            $summary['version'] = $rateVersion;
        }
        $manual = !empty($channel['manualCardOnly']);
        $receiptState = array_key_exists('receipt_state', $invoice) ? $invoice['receipt_state'] : null;
        if ($manual || $receiptState !== null) {
            if ($manual) $summary['paymentMethod'] = 'manual_card';
            if ($receiptState !== null) $summary['receiptState'] = $receiptState;
            elseif ($manual) $summary['receiptState'] = null;
            if (!empty($invoice['receipt_review_started_at'])) $summary['receiptReviewStarted'] = true;
            elseif ($manual) $summary['receiptReviewStarted'] = false;
            $reason = $invoice['receipt_review_reason'] ?? null;
            if (is_string($reason) && isset(SellerTransfer::REVIEW_REASONS[$reason])) {
                $summary['receiptReason'] = SellerTransfer::REVIEW_REASONS[$reason];
            }
            if ($manual) $summary['paymentBlocked'] = $status === 'expired' || $receiptState !== null;
        }
        if (str_starts_with($invoice['operation_key'], CheckoutRenewals::KEY)) {
            $summary['renewalOf'] = substr($invoice['operation_key'], strlen(CheckoutRenewals::KEY));
        }
        if (isset($invoice['owner_item'])) {
            $summary += ['orderType' => isset($summary['renewalOf']) ? 'تمدید ادمین' : 'دریافت ادمین', 'saleToman' => (int) $invoice['owner_sale'],
                'costToman' => (int) $invoice['owner_cost'], 'profitToman' => (int) $invoice['owner_profit']];
        }
        $refunded = (int) $invoice['refunded_toman'];
        if ($refunded > 0) {
            $summary['refund'] = ['status' => $refunded === $amount ? 'full' : 'partial', 'amountToman' => $refunded];
        }
        return $summary;
    }

    private static function authenticateCustomer(string $botToken): string
    {
        $proof = $_SERVER['HTTP_X_TELEGRAM_INIT_DATA'] ?? '';
        try {
            $id = Auth::validateInitData($proof, $botToken)['id'];
        } catch (InvalidArgumentException | RuntimeException) {
            Response::unauthorized('Invalid Telegram session');
        }
        if (!is_int($id) || $id <= 0) {
            Response::unauthorized('Invalid Telegram customer');
        }
        return (string) $id;
    }

    private static function validatePolicyRequest(array $data, bool $central = false): void
    {
        $phase = $data['phase'] ?? null;
        $context = $data['context'] ?? null;
        if ($context !== [] && (!$central || !is_array($context) || count($context) !== 1
            || !is_string($context['scope'] ?? null)
            || !preg_match('/\A(main|default|shop:[1-9][0-9]{0,18})\z/', $context['scope']))) Response::badRequest();
        $scope = $central ? ($context['scope'] ?? 'default') : 'local';
        if ($phase === 'read' && count($data) === 3) return;
        if (!is_string($data['reference'] ?? null)
            || !preg_match('/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/', $data['reference'])) Response::badRequest();
        if ($phase === 'commit' && count($data) === 5 && is_string($data['token'] ?? null)
            && preg_match('/\A[a-f0-9]{48}\z/', $data['token'])) return;
        if ($phase === 'review' && count($data) === 8 && ($data['intent'] ?? null) === 'preview3'
            && ($data['slot'] ?? null) === ($central ? 'n116' : 'n59') && is_string($data['id'] ?? null)
            && is_array($data['values'] ?? null) && StorePolicy::valid($data['values'],$scope)) return;
        Response::badRequest();
    }

    private static function validateBankRequest(array $data): void
    {
        $phase = $data['phase'] ?? null;
        if (($data['context'] ?? null) !== []) Response::badRequest();
        if ($phase === 'read' && count($data) === 3) return;
        if (!is_string($data['reference'] ?? null)
            || !preg_match('/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/', $data['reference'])) Response::badRequest();
        if ($phase === 'commit' && count($data) === 5 && is_string($data['token'] ?? null)
            && preg_match('/\A[a-f0-9]{32}\z/', $data['token'])) return;
        if ($phase === 'review' && count($data) === 7 && ($data['intent'] ?? null) === 'verify'
            && ($data['slot'] ?? null) === 'n16' && is_array($data['values'] ?? null) && count($data['values']) === 2
            && is_string($data['values']['cardNo'] ?? null) && is_string($data['values']['holder'] ?? null)) return;
        Response::badRequest();
    }

    private static function readPostBody(int $limit = 2048): string
    {
        $contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
        if ($contentType !== 'application/json') {
            Response::fail(415, 'Use application/json');
        }
        $raw = file_get_contents('php://input', false, null, 0, $limit + 1);
        if ($raw === false || strlen($raw) > $limit) {
            Response::fail(413, 'Checkout request too large');
        }
        return $raw;
    }

    private static function decodePayload(string $raw): array
    {
        try {
            $payload = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            Response::badRequest('Invalid JSON');
        }
        if (!is_array($payload)) {
            Response::badRequest('An object is required');
        }
        return $payload;
    }

    private static function quoteRequest(array $payload): array
    {
        $reference = $payload['requestReference'] ?? null;
        $offer = $payload['offer'] ?? null;
        $renew = array_key_exists('renewalOf', $payload);
        $source = $payload['renewalOf'] ?? null;
        $label = $payload['subscriptionName'] ?? null;
        $versionKeys = array_values(array_intersect(['rateVersion', 'version', 'planVersion'], array_keys($payload)));
        if (count($versionKeys) > 1) Response::badRequest('Only one rate version field is accepted');
        $rateVersion = $versionKeys === [] ? null : $payload[$versionKeys[0]];
        $nameCount = $label !== null ? 1 : 0;
        $versionCount = $rateVersion !== null ? 1 : 0;
        if (count($payload) !== ($renew ? 3 : 2) + $nameCount + $versionCount || !is_string($reference) || $reference === ''
            || strlen($reference) > 128 || !is_string($offer) || $offer === ''
            || ($renew && (!is_string($source) || !preg_match('/\A[0-9a-f]{32}\z/', $source)))
            || ($label !== null && ($renew || !is_string($label) || $label === ''
                || mb_strlen($label) > 38 || !preg_match('/\A[^\x00-\x1f\x7f<>]{1,38}\z/u', $label)))
            || ($rateVersion !== null && (!is_string($rateVersion) || !preg_match('/\A[a-zA-Z0-9_-]{4,64}\z/', $rateVersion)))) {
            Response::badRequest('A request reference and offer, with an optional subscription invoice, are required');
        }
        return [$reference, $offer, $source, $label !== null ? trim($label) : null,
            $rateVersion !== null ? $rateVersion : null];
    }
    private static function amount(int|string|null $toman): string
    {
        if ($toman === null) return 'نامعلوم';
        $grouped = preg_replace('/\B(?=(?:[0-9]{3})+\b)/', '٬', (string) $toman);
        return strtr($grouped, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
    }

}
