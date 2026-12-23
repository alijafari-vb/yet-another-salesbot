<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

use Faoxima\Api\Runtime\StorefrontAssets;

header('Content-Type: application/javascript; charset=utf-8');
header('Cache-Control: no-cache, max-age=0, must-revalidate');
echo 'const graph = ', json_encode(StorefrontAssets::graph(), JSON_THROW_ON_ERROR), ";\n";
readfile(__DIR__ . '/' . StorefrontAssets::WORKER);
