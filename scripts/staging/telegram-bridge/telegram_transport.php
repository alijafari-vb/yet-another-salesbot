<?php
/** Staging auto_prepend_file: only use in the verified networkless clone. */
if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') {
    http_response_code(403);
    exit;
}
$_SERVER['HTTPS'] = 'on';
function faoxima_apply_curl_proxy(CurlHandle $handle, string $service): void
{
    $url = curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
    if ($service !== 'telegram' || !is_string($url)) {
        return; // the clone has no external network; other services cannot connect
    }
    if (preg_match('~\Ahttps://api\.telegram\.org/bot([1-9][0-9]{0,15}:[A-Za-z0-9_-]{20,128})/([A-Za-z]+)\z~D', $url, $parts)) {
        curl_setopt_array($handle, [
            CURLOPT_URL => 'http://127.0.0.1:8765/bot' . $parts[1] . '/' . $parts[2],
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '127.0.0.1',
            CURLOPT_FOLLOWLOCATION => false,
        ]);
    }
}
