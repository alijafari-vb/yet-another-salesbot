<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers;

final class ConfigFileHandler extends \Faoxima\Api\Handlers\BaseHandler
{
    private const DOWNLOAD_TOKEN_TTL = 300;
    private const DOWNLOAD_SIGNATURE_LENGTH = 32;

    public $mode = null;

    public static function signDownloadToken(int $userId, int $ttl = self::DOWNLOAD_TOKEN_TTL): ?string
    {
        $secret = self::downloadSigningKey();
        $now = time();
        $ttl = max(60, $ttl);
        if ($secret === null || $userId <= 0 || $ttl > PHP_INT_MAX - $now) {
            return null;
        }

        $payload = $userId . '.' . ($now + $ttl);
        return $payload . '.' . self::downloadSignature($payload, $secret);
    }

    public static function verifyDownloadToken(string $token): ?int
    {
        $secret = self::downloadSigningKey();
        $maxLength = 2 * strlen((string) PHP_INT_MAX) + 2 + self::DOWNLOAD_SIGNATURE_LENGTH;
        if ($secret === null || strlen($token) > $maxLength) {
            return null;
        }

        $parts = explode('.', $token, 4);
        if (count($parts) !== 3) {
            return null;
        }
        [$userId, $exp, $sig] = $parts;
        $uid = self::positiveInteger($userId);
        $expiry = self::positiveInteger($exp);
        if ($uid === null || $expiry === null || $expiry < time() || strlen($sig) !== self::DOWNLOAD_SIGNATURE_LENGTH) {
            return null;
        }

        $expected = self::downloadSignature($userId . '.' . $exp, $secret);
        return hash_equals($expected, $sig) ? $uid : null;
    }

    private static function downloadSigningKey(): ?string
    {
        $secret = $GLOBALS['APIKEY'] ?? null;
        // APIKEY is the Telegram bot token on both installer and Docker deployments.
        if (!is_string($secret) || !preg_match('/\A[1-9][0-9]*:[A-Za-z0-9_-]{35}\z/', $secret)) {
            return null;
        }
        return $secret;
    }

    private static function downloadSignature(string $payload, string $secret): string
    {
        return substr(hash_hmac('sha256', $payload, $secret), 0, self::DOWNLOAD_SIGNATURE_LENGTH);
    }

    private static function positiveInteger(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (!is_string($value) || strlen($value) > strlen((string) PHP_INT_MAX) || !preg_match('/\A[1-9][0-9]*\z/', $value)) {
            return null;
        }
        $number = (int) $value;
        return (string) $number === $value ? $number : null;
    }

    private static function downloadIndex(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (!is_string($value) || !ctype_digit($value)) {
            return null;
        }

        $digits = ltrim($value, '0');
        $max = (string) PHP_INT_MAX;
        if (strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
            return null;
        }
        return (int) $digits;
    }

    public function handle(): void
    {
        $this->requireMethod('GET');

        if (($this->mode ?? '') === 'token') {
            $uid = self::positiveInteger($this->user['id'] ?? null);
            if ($uid === null) {
                \Faoxima\Api\Runtime\Response::forbidden('Invalid user');
                return;
            }
            $token = self::signDownloadToken($uid);
            if ($token === null) {
                \Faoxima\Api\Runtime\Response::fail(503, 'Download token unavailable');
                return;
            }
            \Faoxima\Api\Runtime\Response::ok(['dl_token' => $token, 'ttl' => self::DOWNLOAD_TOKEN_TTL]);
            return;
        }

        $username = \Faoxima\Api\Runtime\Input::nullableString($this->data, 'username');
        if ($username === null || $username === '') {
            \Faoxima\Api\Runtime\Response::badRequest('username is required');
        }

        $hasIndex = array_key_exists('i', $this->data);
        $index = $hasIndex ? self::downloadIndex($this->data['i']) : 0;
        if ($index === null) {
            \Faoxima\Api\Runtime\Response::badRequest('Invalid download index');
            return;
        }

        $downloadType = array_key_exists('download_type', $this->data) ? $this->data['download_type'] : '';
        if (!in_array($downloadType, ['', 'file', 'config'], true)) {
            \Faoxima\Api\Runtime\Response::badRequest('Invalid download type');
            return;
        }

        $clientType = array_key_exists('client_type', $this->data) ? $this->data['client_type'] : '';
        if (!is_string($clientType)) {
            \Faoxima\Api\Runtime\Response::badRequest('Invalid client type');
            return;
        }
        $clientType = strtolower(trim($clientType));
        $requestedType = ServiceHandler::normalizeClientType($clientType);
        if ($clientType !== '' && $requestedType !== $clientType) {
            \Faoxima\Api\Runtime\Response::badRequest('Invalid client type');
            return;
        }

        $invoice = $this->subscriptionInvoice($username);
        $svcHandler = new ServiceHandler($this->user, $this->data);
        $payload = $svcHandler->buildPayloadFromInvoice($invoice, $requestedType);
        if ($payload === null) {
            \Faoxima\Api\Runtime\Response::fail(502, 'Service data unavailable');
        }

        $content = null;
        $filename = null;
        $customFilename = false;

        if ($requestedType !== 'links') {
            $documents = \Faoxima\Api\Handlers\ServiceHandler::clientDocumentsFromPayload($payload, $requestedType);
            $document = $documents[$index] ?? null;
            if (!is_string($document) || !\Faoxima\Api\Handlers\ServiceHandler::isValidClientDocument($requestedType, $document)) {
                \Faoxima\Api\Runtime\Response::notFound('Requested client configuration is not available');
            }
            $this->sendDownload($document, \Faoxima\Api\Handlers\ServiceHandler::clientDocumentFilename($requestedType, $index, count($documents)), (string)($payload['file_prefix'] ?? ''), false);
        }

        $legacyDefault = $downloadType === '' && !$hasIndex;
        $fileCount = 0;
        foreach ((array)($payload['service_output'] ?? []) as $entry) {
            if ($downloadType === 'config') {
                break;
            }
            if (strtolower((string)($entry['type'] ?? '')) !== 'file') {
                continue;
            }
            $position = $fileCount++;
            if (!$legacyDefault && $position !== $index) {
                continue;
            }
            $value = (string)($entry['value'] ?? '');
            if ($value === '') {
                if ($legacyDefault) {
                    continue;
                }
                break;
            }
            $content = $this->materialize($value);
            $filename = (string)($entry['filename'] ?? 'config.conf');
            $customFilename = !empty($entry['filename_custom']);
            break;
        }

        // Explicit config requests skip the file list. An automatic indexed
        // selection only uses config links if the file list is empty.
        if ($content === null && $downloadType !== 'file' && ($legacyDefault || $fileCount === 0)) {
            $links = [];
            $linkFilenames = [];
            foreach ((array)($payload['service_output'] ?? []) as $entry) {
                if (strtolower((string)($entry['type'] ?? '')) !== 'config') {
                    continue;
                }
                $val = $entry['value'] ?? null;
                if (is_array($val)) {
                    foreach (array_values($val) as $localIndex => $v) {
                        if (is_string($v) && $v !== '') {
                            $links[] = $v;
                            $linkFilenames[] = (string) ($entry['download_filenames'][$localIndex] ?? '');
                        }
                    }
                } elseif (is_string($val) && $val !== '') {
                    $links[] = $val;
                    $linkFilenames[] = (string) ($entry['download_filenames'][0] ?? '');
                }
            }
            $link = $links[$index] ?? null;
            if ($link !== null && method_exists(\Faoxima\Services\Panels\Drivers\XuiSingle::class, 'xui_wg_conf_from_link')) {
                $wg = \Faoxima\Services\Panels\Drivers\XuiSingle::xui_wg_conf_from_link($link);
                if (is_array($wg)) {
                    $content = $wg['conf'];
                    $filename = \Faoxima\Services\Panels\Drivers\XuiSingle::xui_wg_conf_filename($link, $wg['protocol'], $index);
                }
            }
            if ($content === null && is_string($link) && method_exists(\Faoxima\Services\Panels\Drivers\Rebecca::class, 'rebeccaConfigDownloadInfo')) {
                $downloadInfo = \Faoxima\Services\Panels\Drivers\Rebecca::rebeccaConfigDownloadInfo($link);
                if (is_array($downloadInfo)) {
                    $downloadTemp = tempnam(sys_get_temp_dir(), 'rxmini-');
                    if ($downloadTemp === false) {
                        \Faoxima\Api\Runtime\Response::fail(500, 'Unable to prepare download');
                    }
                    try {
                        if (\Faoxima\Services\Panels\Drivers\Rebecca::rebeccaDownloadConfigFile($downloadInfo['url'], $downloadTemp)) {
                            $downloadContent = file_get_contents($downloadTemp);
                            $content = is_string($downloadContent) ? $downloadContent : null;
                            $filename = $downloadInfo['filename'];
                        }
                    } finally {
                        @unlink($downloadTemp);
                    }
                }
            }
            if ($content !== null && ($linkFilenames[$index] ?? '') !== '') {
                $filename = $linkFilenames[$index];
                $customFilename = true;
            }
        }

        if ($content === null || $content === '') {
            \Faoxima\Api\Runtime\Response::notFound('Config file not available');
        }

        $wireguard = strtolower((string)pathinfo((string)$filename, PATHINFO_EXTENSION)) === 'conf'
            && stripos((string)$content, '[Interface]') !== false;
        $this->sendDownload((string)$content, (string)$filename, $customFilename ? '' : (string)($payload['file_prefix'] ?? ''), $wireguard);
    }

    private function sendDownload(string $content, string $filename, string $prefix, bool $wireguard): void
    {
        $filename = function_exists('normalizeConfigFilename')
            ? normalizeConfigFilename((string)$filename, $prefix, $wireguard)
            : $this->sanitizeFilename(($prefix !== '' ? $prefix . '-' : '') . (string)$filename);

        while (ob_get_level() > 0) {
            @ob_end_clean();
        }

        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $this->asciiFallback($filename) . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
        header('Content-Length: ' . strlen($content));
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        echo $content;
        $GLOBALS['__miniapp_response_sent'] = true;
        exit;
    }

    private function materialize(string $value): ?string
    {
        if (preg_match('#^data:([^;,]*)(;base64)?,(.*)$#is', $value, $m)) {
            $raw = $m[3];
            if (!empty($m[2])) {
                $decoded = base64_decode(strtr($raw, '-_', '+/'), true);
                return $decoded === false ? null : $decoded;
            }
            return rawurldecode($raw);
        }
        if (preg_match('#^https?://#i', $value)) {
            return null;
        }
        return $value;
    }

    private function sanitizeFilename(string $name): string
    {
        $name = preg_replace('#[\\/:*?"<>|\r\n_]+#u', '-', $name);
        $name = trim((string)preg_replace('/-+/', '-', $name), "- \t.");
        if ($name === '') {
            $name = 'config.conf';
        }
        if (strlen($name) > 120) {
            $name = substr($name, 0, 120);
        }
        return $name;
    }

    private function asciiFallback(string $name): string
    {
        $ascii = preg_replace('/[^A-Za-z0-9.-]+/', '-', str_replace('_', '-', $name));
        $ascii = trim((string)preg_replace('/-+/', '-', $ascii), '-');
        return $ascii === '' ? 'config.conf' : $ascii;
    }
}
