<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Gateway;

use InvalidArgumentException;

final class Protocol
{
    public static function peers(string $config): array
    {
        $peers = json_decode($config, true, 6, JSON_THROW_ON_ERROR);
        if (!is_array($peers) || $peers === []) {
            throw new InvalidArgumentException('Gateway peers are unavailable');
        }
        foreach ($peers as $name => $peer) {
            if (!self::name($name) || !is_string($peer['key'] ?? null) || !preg_match('/\A[0-9a-f]{64}\z/', $peer['key'])
                || !is_array($peer['channels'] ?? null) || !array_is_list($peer['channels']) || $peer['channels'] === []) {
                throw new InvalidArgumentException('Invalid gateway peer');
            }
            foreach ($peer['channels'] as $channel) {
                if (!self::name($channel)) {
                    throw new InvalidArgumentException('Invalid gateway channel');
                }
            }
        }
        return $peers;
    }

    public static function open(array $peers, array $envelope, ?callable $channelAllowed = null): ?array
    {
        $name = $envelope['peer'] ?? null;
        $packet = $envelope['packet'] ?? null;
        $mac = $envelope['mac'] ?? null;
        if (!is_string($name) || !isset($peers[$name]) || !is_string($packet) || strlen($packet) > 1470000 || !is_string($mac)
            || !hash_equals(self::mac($name, $peers[$name]['key'], 'core', $packet), $mac)) {
            return null;
        }
        $decoded = json_decode($packet, true, 10, JSON_THROW_ON_ERROR);
        $limit = match ($decoded['kind'] ?? null) {
            'seller-receipt', 'chat-receipt' => 1470000,
            'telegram-update' => 132000,
            default => 24000,
        };
        $channel = $decoded['channel'] ?? null;
        $kind = $decoded['kind'] ?? null;
        $control = in_array($kind, ['channel-registry', 'route-status'], true) && $channel === 'registry';
        $allowed = is_string($channel) && (in_array($channel, $peers[$name]['channels'], true) || $control
            || ($channelAllowed !== null && $channelAllowed($name, $channel, (string) $kind)));
        if (($decoded['version'] ?? null) !== 1 || !is_int($decoded['time'] ?? null) || abs(time() - $decoded['time']) > 60
            || strlen($packet) > $limit || !$allowed
            || !is_string($decoded['nonce'] ?? null) || !preg_match('/\A[0-9a-f-]{36}\z/', $decoded['nonce'])
            || !is_array($decoded['data'] ?? null)) {
            return null;
        }
        return $decoded;
    }

    public static function webhookTag(string $peerKey, string $secret): string
    {
        return hash_hmac('sha256', "yasb-telegram-webhook\n" . $secret, hex2bin($peerKey));
    }

    public static function notice(string $name, string $key, string $channel, string $id): array
    {
        $nonce = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));
        $packet = json_encode(['version' => 1, 'time' => time(), 'nonce' => $nonce, 'kind' => 'notice',
            'channel' => $channel, 'data' => ['id' => $id]], JSON_THROW_ON_ERROR);
        return ['peer' => $name, 'packet' => $packet, 'mac' => self::mac($name, $key, 'edge', $packet)];
    }

    private static function mac(string $name, string $key, string $side, string $packet): string
    {
        return hash_hmac('sha256', "yasb-gateway-v1\n$side\n$name\n" . $packet, hex2bin($key));
    }

    private static function name(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $value) === 1;
    }
}
