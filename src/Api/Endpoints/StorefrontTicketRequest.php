<?php

declare(strict_types=1);

namespace Faoxima\Api\Endpoints;

use Faoxima\Api\Runtime\Response;
use Faoxima\Support\StorefrontTickets;
use JsonException;

final class StorefrontTicketRequest
{
    private const ATTACHMENT_LIMIT = 1048576;
    private const BODY_LIMIT = 1460000;
    private const ATTACHMENT_EXTENSIONS = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];

    public static function serve(StorefrontTickets $tickets, string $method, bool $seller): void
    {
        $rawId = $_GET['ticketId'] ?? null;
        $id = $rawId === null ? null : self::id($rawId);
        $after = $_GET['after'] ?? null;
        $rawAttachment = $_GET['attachmentId'] ?? null;
        if ($method === 'GET') {
            if ($rawAttachment !== null) {
                if ($id === null || count($_GET) !== 4) {
                    Response::badRequest('An attachment needs its ticket and message');
                }
                $row = $tickets->attachment($id, self::id($rawAttachment));
                if ($row === null) {
                    Response::notFound();
                }
                header('Cache-Control: no-store, max-age=0');
                header('Content-Type: application/octet-stream');
                header('X-Content-Type-Options: nosniff');
                header('Content-Disposition: attachment; filename="ticket-attachment.' . self::ATTACHMENT_EXTENSIONS[$row['attachment_type']] . '"');
                echo $row['attachment'];
                return;
            }

            if (count($_GET) !== 2 + (int) ($id !== null) + (int) ($after !== null)) {
                Response::badRequest('Unexpected ticket query fields');
            }
            if ($id === null) {
                Response::ok($tickets->listing($after === null ? '' : self::id($after)));
            }
            if ($after !== null && (!is_string($after) || !preg_match('/\A[1-9][0-9]{0,18}\z/', $after))) {
                Response::badRequest('Invalid message cursor');
            }
            $thread = $tickets->thread($id, $after ?? '0');
            if ($thread === null) {
                Response::notFound();
            }
            Response::ok($thread);
        }
        if (count($_GET) !== ($id === null ? 2 : 3)) {
            Response::badRequest('Unexpected ticket query fields');
        }

        $payload = self::payload();
        if ($id !== null && $payload === ['close' => true]) {
            $result = $tickets->close($id);
        } else {
            $allowed = $id === null ? ['id', 'subject', 'body', 'attachment'] : ['id', 'body', 'attachment'];
            if (array_diff(array_keys($payload), $allowed) !== []) {
                Response::badRequest('Unexpected ticket fields');
            }
            if ($id === null && $seller) {
                Response::forbidden();
            }
            $messageId = self::id($payload['id'] ?? null);
            $text = self::text($payload['body'] ?? null, 4000);
            $attachment = self::attachment($payload['attachment'] ?? null);
            $result = $id === null
                ? $tickets->create($messageId, self::text($payload['subject'] ?? null, 160), $text, $attachment)
                : $tickets->reply($id, $messageId, $text, $attachment);
        }

        if ($result === 'missing') {
            Response::notFound();
        }
        if ($result === 'conflict') {
            Response::fail(409, 'Ticket or message conflict');
        }
        Response::ok(['result' => $result]);
    }

    private static function id(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\A[0-9a-f]{32}\z/', $value)) {
            Response::badRequest('A valid ticket or message identifier is required');
        }
        return $value;
    }

    private static function text(mixed $value, int $limit): string
    {
        if (!is_string($value) || trim($value) === '' || mb_strlen($value, 'UTF-8') > $limit) {
            Response::badRequest('A valid ticket subject and message are required');
        }
        return trim($value);
    }

    private static function payload(): array
    {
        if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0])) !== 'application/json') {
            Response::fail(415, 'Use application/json');
        }
        $raw = file_get_contents('php://input', false, null, 0, self::BODY_LIMIT + 1);
        if ($raw === false || strlen($raw) > self::BODY_LIMIT) {
            Response::fail(413, 'Ticket request too large');
        }
        try {
            $payload = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            Response::badRequest('Invalid JSON');
        }
        if (!is_array($payload)) {
            Response::badRequest('An object is required');
        }
        return $payload;
    }

    private static function attachment(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        $decoded = is_string($value) ? base64_decode($value, true) : false;
        if ($decoded === false || $decoded === '' || strlen($decoded) > self::ATTACHMENT_LIMIT) {
            Response::badRequest('Invalid or oversized attachment');
        }
        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($decoded);
        if (!isset(self::ATTACHMENT_EXTENSIONS[$type])) {
            Response::fail(415, 'Supported attachments are PNG, JPEG, WebP and PDF');
        }
        return ['type' => $type, 'bytes' => $decoded];
    }
}
