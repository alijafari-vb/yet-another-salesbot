<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use DomainException;

/** Encrypts dynamic channel credentials at rest with a server-held key. */
final class ChannelSecrets
{
    private const PREFIX = 'v1:';

    public static function encrypt(string $plaintext): string
    {
        $key = self::key();
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'yasb-channel-v1', 16);
        if (!is_string($cipher) || strlen($tag) !== 16) {
            throw new DomainException('Channel secret encryption failed.');
        }
        return self::PREFIX . base64_encode($iv . $tag . $cipher);
    }

    public static function decrypt(string $encoded): string
    {
        if (!str_starts_with($encoded, self::PREFIX)) {
            throw new DomainException('Channel secret format is invalid.');
        }
        $raw = base64_decode(substr($encoded, strlen(self::PREFIX)), true);
        if (!is_string($raw) || strlen($raw) < 29) {
            throw new DomainException('Channel secret format is invalid.');
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $cipher = substr($raw, 28);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag, 'yasb-channel-v1');
        if (!is_string($plain)) {
            throw new DomainException('Channel secret could not be decrypted.');
        }
        return $plain;
    }

    private static function key(): string
    {
        static $cached = null;
        if (is_string($cached)) return $cached;
        $secret = '';
        $raw = getenv('FAOXIMA_CHANNEL_KEY', true);
        if (is_string($raw) && trim($raw) !== '') {
            $raw = trim($raw);
            if (preg_match('/\A[0-9a-f]{64}\z/iD', $raw)) {
                $cached = hex2bin($raw);
                return $cached;
            }
            $decoded = base64_decode($raw, true);
            if (is_string($decoded) && strlen($decoded) === 32) {
                $cached = $decoded;
                return $cached;
            }
            $secret = $raw;
        }
        if ($secret === '') {
            foreach (['channelKey', 'APIKEY'] as $name) {
                $value = $GLOBALS[$name] ?? null;
                if (is_string($value) && trim($value) !== '') {
                    $secret = trim($value);
                    break;
                }
            }
        }
        if ($secret === '') {
            $base = getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS', true);
            if (is_string($base) && $base !== '') {
                $channels = json_decode($base, true);
                if (is_array($channels)) {
                    $primary = getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true) ?: 'primary';
                    $candidate = $channels[$primary]['botToken'] ?? null;
                    if (!is_string($candidate) || $candidate === '') {
                        foreach ($channels as $channel) {
                            if (is_array($channel) && is_string($channel['botToken'] ?? null) && $channel['botToken'] !== '') {
                                $candidate = $channel['botToken'];
                                break;
                            }
                        }
                    }
                    if (is_string($candidate) && $candidate !== '') $secret = $candidate;
                }
            }
        }
        if ($secret === '') {
            throw new DomainException('Channel encryption key is unavailable.');
        }
        $cached = hash_hkdf('sha256', $secret, 32, 'yasb.checkout.channel-secrets.v1');
        return $cached;
    }
}
