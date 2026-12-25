<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\BankFunding;
use Faoxima\Orders\Checkout\CheckoutRefunds;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\SellerMembership;
use Faoxima\Orders\Checkout\SellerCreditConflict;
use Faoxima\Orders\Checkout\SellerPeriodClose;
use Faoxima\Orders\Checkout\SellerPeriodJournal;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$action = $argv[1] ?? '';
$channel = $argv[2] ?? '';
$amountIndex = match ($action) {
    'configure' => 3,
    'refund', 'refund-wallet', 'verify-funding', 'resolve-late-funding', 'verify-funding-part' => 6,
    default => 4,
};
$amount = filter_var($argv[$amountIndex] ?? '', FILTER_VALIDATE_INT);
$state = $argv[4] ?? '';
if (!match ($action) {
    'configure' => $argc === 5 && $amount !== false && $amount >= 0 && in_array($state, ['active', 'suspended'], true),
    'verify-funding', 'resolve-late-funding', 'verify-funding-part' => $argc === 7 && $amount !== false && $amount > 0
        && preg_match('/\A[a-f0-9]{32}\z/', $argv[3])
        && preg_match('/\Abank:[a-z0-9][a-z0-9._-]{0,108}\z/', $argv[4])
        && preg_match('/\A[a-z0-9][a-z0-9._-]{0,63}\z/', $argv[5]),
    'funding-parts' => $argc === 4 && preg_match('/\A[a-f0-9]{32}\z/', $argv[3]),
    'resolve-funding-parts' => $argc === 5 && $amount !== false && $amount > 0 && preg_match('/\A[a-f0-9]{32}\z/', $argv[3]),
    'late-funding' => $argc === 3 || ($argc === 4 && preg_match('/\A[a-f0-9]{32}\z/', $argv[3])),
    'deposit' => $argc === 5 && $amount !== false && $amount > 0 && preg_match('/\Aagency:[a-z0-9][a-z0-9._-]{0,119}\z/', $argv[3]),
    'settle' => $argc === 5 && $amount !== false && $amount > 0 && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $argv[3]),
    'refund', 'refund-wallet' => $argc === 7 && (($action === 'refund-wallet') === str_starts_with($argv[4], 'wallet/')) && $amount !== false && $amount > 0 && preg_match('/\A[0-9a-f]{32}\z/', $argv[3])
        && $argv[4] !== '' && strlen($argv[4]) <= 128 && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $argv[5]),
    'bind-membership' => $argc === 4 && preg_match('/^[0-9a-fA-F]{32}$/D', $argv[3]),
    'statement' => $argc === 3,
    'reconcile', 'close-period' => $argc === 4,
    'closed-period' => $argc === 4 && filter_var($argv[3], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false,
    'journal' => $argc === 3 || ($argc === 5 && match ($argv[3]) {
        'capture' => preg_match('/\A[0-9a-f]{32}\z/', $argv[4]),
        'settlement', 'refund', 'deposit' => preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $argv[4]),
        default => false,
    }),
    default => false,
}) {
    fwrite(STDERR, "Usage: php scripts/checkout-seller-credit.php configure <channel> <limit-toman> <active|suspended>\n"
        . "       php scripts/checkout-seller-credit.php verify-funding <primary-channel> <funding-id> <bank:receipt> <destination-id> <amount-toman>\n"
        . "       php scripts/checkout-seller-credit.php late-funding <primary-channel> [<after-funding-id>]\n"
        . "       php scripts/checkout-seller-credit.php resolve-late-funding <primary-channel> <funding-id> <bank:receipt> <destination-id> <amount-toman>\n"
        . "       php scripts/checkout-seller-credit.php verify-funding-part <primary-channel> <funding-id> <bank:receipt> <destination-id> <amount-toman>\n"
        . "       php scripts/checkout-seller-credit.php funding-parts <primary-channel> <funding-id>\n"
        . "       php scripts/checkout-seller-credit.php resolve-funding-parts <primary-channel> <funding-id> <expected-total-toman>\n"
        . "       php scripts/checkout-seller-credit.php deposit <channel> <agency:verified-receipt-reference> <amount-toman>\n"
        . "       php scripts/checkout-seller-credit.php settle <channel> <receipt-reference> <amount-toman>\n"
        . "       php scripts/checkout-seller-credit.php refund <channel> <invoice-id> <payment-reference> <receipt-reference> <amount-toman>\n"
        . "       php scripts/checkout-seller-credit.php refund-wallet <channel> <invoice-id> wallet/<invoice-id> <reference> <amount-toman>\n"
        . "       php scripts/checkout-seller-credit.php bind-membership <channel> <accepted-reference>\n"
        . "       php scripts/checkout-seller-credit.php statement <channel>\n"
        . "       php scripts/checkout-seller-credit.php journal <channel> [<capture|settlement|refund|deposit> <reference>]\n"
        . "       php scripts/checkout-seller-credit.php reconcile <channel> <statement.json>\n"
        . "       php scripts/checkout-seller-credit.php close-period <channel> <statement.json>\n"
        . "       php scripts/checkout-seller-credit.php closed-period <channel> <until-utc>\n");
    exit(2);
}

define('RX_INSTALLER_RUNNING', true);
define('FAOXIMA_LAZY_MYSQLI', true);
require dirname(__DIR__) . '/src/bootstrap.php';

try {
    require dirname(__DIR__) . '/config.php';
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('database_unavailable');
    }
    $channels = \Faoxima\Orders\Checkout\CheckoutChannelStore::config($pdo);
    $seller = $channels ? (CheckoutChannels::parse($channels)[$channel]['sellerId'] ?? null) : null;
    if ($seller === null) {
        fwrite(STDERR, "Checkout seller is not configured.\n");
        exit(2);
    }

    if (in_array($action, ['verify-funding', 'late-funding', 'resolve-late-funding', 'verify-funding-part', 'funding-parts', 'resolve-funding-parts'], true)) {
        $primary = getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true) ?: 'primary';
        if ($channel !== $primary) throw new SellerCreditConflict('not_the_primary_channel');
        try {
            if ($action === 'late-funding') {
                echo json_encode(BankFunding::lateQueue($pdo,$seller,$argv[3] ?? null),JSON_THROW_ON_ERROR) . PHP_EOL;
                exit;
            }
            if ($action === 'funding-parts') {
                echo json_encode(['items'=>BankFunding::inspectParts($pdo,$seller,$argv[3])],JSON_THROW_ON_ERROR) . PHP_EOL;
                exit;
            }
            $result = $action === 'resolve-funding-parts'
                ? BankFunding::settleParts($pdo,$seller,$argv[3],$amount,time())
                : BankFunding::verify($pdo,$seller,$argv[3],$argv[4],$argv[5],$amount,time(),
                    resolveLate:$action === 'resolve-late-funding',part:$action === 'verify-funding-part');
            echo json_encode(['status'=>$result,'fundingId'=>$argv[3]],JSON_THROW_ON_ERROR) . PHP_EOL;
            exit;
        } catch (DomainException) {
            throw new SellerCreditConflict('funding_receipt_conflict');
        }
    }

    if ($action === 'bind-membership') {
        $config = CheckoutChannels::parse($channels)[$channel];
        if (!isset($config['platformSupportKey'], $config['supportKey'])) {
            throw new InvalidArgumentException('Both support roles must be configured');
        }
        SellerMembership::bind($pdo, $argv[3], $seller);
        echo json_encode(['status' => 'bound'], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit;
    }

    if ($action === 'reconcile' || $action === 'close-period') {
        $json = is_file($argv[3]) ? @file_get_contents($argv[3]) : false;
        if ($json === false) {
            throw new InvalidArgumentException('journal_statement_unreadable');
        }
        $statement = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($statement)) {
            throw new InvalidArgumentException('invalid_journal_statement');
        }
        if ($action === 'close-period') {
            $result = SellerPeriodClose::close($pdo, $seller, $statement, time());
            echo json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
            exit($result['status'] === 'mismatch' ? 3 : 0);
        }
        $report = SellerPeriodJournal::reconcile($pdo, $seller, $statement);
        echo json_encode($report, JSON_THROW_ON_ERROR) . PHP_EOL;
        exit($report['reconciled'] ? 0 : 3);
    }

    if ($action === 'closed-period') {
        $snapshot = SellerPeriodClose::snapshot($pdo, $seller, (int) $argv[3]);
        if ($snapshot === null) {
            throw new SellerCreditConflict('closed_period_not_found');
        }
        echo json_encode($snapshot, JSON_THROW_ON_ERROR) . PHP_EOL;
        exit;
    }

    if ($action === 'journal') {
        $journal = $argc === 3 ? SellerCredit::journal($pdo, $seller)
            : SellerCredit::journalDocument($pdo, $seller, $argv[3], $argv[4]);
        if ($journal === null) {
            throw new SellerCreditConflict($argc === 3 ? 'credit_terms_unavailable' : 'journal_document_not_found');
        }
        echo json_encode($journal, JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(($journal['reconciled'] ?? true) ? 0 : 3);
    }

    if (in_array($action, ['refund', 'refund-wallet'], true)) {
        $result = CheckoutRefunds::record($pdo, $seller, $argv[3], $argv[4], $argv[5], $amount, time());
        if (!in_array($result, ['recorded', 'replayed'], true)) {
            throw new SellerCreditConflict($result);
        }
        echo json_encode(['status' => $result], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit;
    }

    $result = null;
    if ($action === 'configure') {
        SellerCredit::configure($pdo, $seller, $amount, $state === 'suspended');
    } elseif ($action === 'deposit') {
        $config = CheckoutChannels::parse($channels)[$channel];
        if (empty($config['manualCardOnly'])) {
            throw new SellerCreditConflict('not_a_reseller_channel');
        }
        $result = SellerCredit::deposit($pdo, $seller, $argv[3], $amount, time());
    } elseif ($action === 'settle') {
        $result = SellerCredit::settle($pdo, $seller, $argv[3], $amount, time());
    }
    $statement = SellerCredit::statement($pdo, $seller);
    if ($statement === null) {
        throw new SellerCreditConflict('credit_terms_unavailable');
    }
    echo json_encode(['status' => $result ?? ($action === 'configure' ? 'configured' : 'ok'), 'statement' => $statement],
        JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (SellerCreditConflict $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(3);
} catch (InvalidArgumentException | JsonException $error) {
    if ($action !== 'reconcile' && $action !== 'close-period') {
        fwrite(STDERR, "Checkout seller credit is unavailable.\n");
        exit(1);
    }
    fwrite(STDERR, ($error instanceof JsonException ? 'invalid_journal_statement_json' : $error->getMessage()) . PHP_EOL);
    exit(2);
} catch (Throwable) {
    fwrite(STDERR, "Checkout seller credit is unavailable.\n");
    exit(1);
}
