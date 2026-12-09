<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\Writer\PngWriter;
use Faoxima\Api\Endpoints\Qr;
use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Telegram\Support\QrAndKeys;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../../src/Core/Bootstrap/Autoloader.php';
require __DIR__ . '/../../src/Core/Bootstrap/constants.php';
Autoloader::register();

function checkDependency(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

function checkDependencyPng(string $png, int $size): void
{
    $dimensions = getimagesizefromstring($png);
    checkDependency($dimensions !== false && $dimensions[0] === $size && $dimensions[1] === $size
        && $dimensions['mime'] === 'image/png', 'QR has unexpected format or dimensions');
}

if (($argv[1] ?? '') === '--product-qr') {
    // This probe is separate so both the PNG assertions and the process exit are observable.
    $_GET['bg'] = '0';
    $c = $cur = $g = $r = $result = $url = null;
    ob_start();
    $handled = Qr::handle(0, $c, $cur, $g, false, 0, 'synthetic-qr', $r, $result, 128, 'plain', 0, 0, 0, $url);
    $png = ob_get_clean();
    checkDependency($handled === 1 && $url === null && is_string($png), 'QR endpoint did not render locally');
    checkDependencyPng($png, 132);
    $telegram = QrAndKeys::createqrcode('synthetic-qr');
    checkDependency($telegram !== null, 'Telegram QR did not render locally');
    checkDependencyPng($telegram->getString(), 504);
    echo "REL-005 product QR PNG assertions passed.\n";
    exit;
}

foreach ([
    'phpoffice/phpspreadsheet' => '5.10.0', 'maennchen/zipstream-php' => '3.0.2',
    'endroid/qr-code' => '6.0.5', 'paragonie/sodium_compat' => 'v1.25.5',
] as $package => $version) {
    checkDependency(InstalledVersions::getPrettyVersion($package) === $version, "$package does not match the reviewed lock");
}
checkDependency(!InstalledVersions::isInstalled('psr/http-client') && !InstalledVersions::isInstalled('psr/http-factory')
    && !InstalledVersions::isInstalled('psr/http-message'), 'Removed HTTP packages should not remain in vendor');

$book = new Spreadsheet();
$file = tempnam(sys_get_temp_dir(), 'rel-005-xlsx-');
checkDependency($file !== false, 'Unable to allocate synthetic XLSX');
try {
    $sheet = $book->getActiveSheet();
    $sheet->setRightToLeft(true);
    $sheet->setCellValueExplicit([1, 1], 'آزمون فارسی', DataType::TYPE_STRING);
    $sheet->setCellValueExplicit([2, 1], '=1+2', DataType::TYPE_STRING);
    (new Xlsx($book))->save($file);

    $decoded = (new XlsxReader())->load($file);
    $sheet = $decoded->getActiveSheet();
    checkDependency($sheet->getRightToLeft() && $sheet->getCell('A1')->getValue() === 'آزمون فارسی', 'Persian RTL workbook round trip');
    checkDependency($sheet->getCell('B1')->getValue() === '=1+2' && $sheet->getCell('B1')->getDataType() === DataType::TYPE_STRING,
        'Formula-like export value must remain text');
    $decoded->disconnectWorksheets();
} finally {
    $book->disconnectWorksheets();
    unlink($file);
}

checkDependency(function_exists('sodium_crypto_box_keypair'), 'Native sodium required by this compatibility fixture');
$keys = QrAndKeys::publickey();
foreach (['private_key', 'public_key', 'preshared_key'] as $name) {
    $value = base64_decode($keys[$name] ?? '', true);
    checkDependency(is_string($value) && strlen($value) === 32, 'Native key generation returned an invalid size');
}

// Exercise the installed PNG writer without the independent GD palette regression.
$writer = new Builder(writer: new PngWriter(), writerOptions: [PngWriter::WRITER_OPTION_NUMBER_OF_COLORS => null],
    data: 'synthetic-qr', encoding: new Encoding('UTF-8'), errorCorrectionLevel: ErrorCorrectionLevel::Medium,
    size: 128, margin: 2);
$png = $writer->build()->getString();
checkDependencyPng($png, 132);
$image = imagecreatefromstring($png);
checkDependency($image !== false && imageistruecolor($image), 'Dependency QR smoke should use truecolor');
echo "REL-005 dependency versions, Persian RTL XLSX, native keys and truecolor QR passed.\n";
