<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers;

use CURLFile;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Telegram\Support\TicketReplies;
use PDO;

final class TicketsHandler extends \Faoxima\Api\Handlers\BaseHandler
{
    public $mode = 'list';

    private const REACTION_EMOJI = ['👍', '❤️', '😂', '😮', '😢', '🙏'];

    private const NO_OTHER_OWNER = 'NOT EXISTS (
        SELECT 1 FROM support_message other
        WHERE other.Tracking = s.Tracking AND NOT (BINARY other.iduser <=> BINARY s.iduser)
    )';

    public function handle(): void
    {
        if ($this->uid() === '') {
            \Faoxima\Api\Runtime\Response::unauthorized();
        }
        switch ($this->mode) {
            case 'thread':       $this->handleThread(); break;
            case 'departments':  $this->handleDepartments(); break;
            case 'create':       $this->handleCreate(); break;
            case 'reply':        $this->handleReply(); break;
            case 'close':        $this->handleClose(); break;
            case 'media':        $this->handleMedia(); break;
            case 'react':        $this->handleReact(); break;
            default:             $this->handleList(); break;
        }
    }

    private function toJalaliTime(string $raw): string
    {
        if ($raw === '') return '';
        $ts = strtotime($raw);
        if ($ts === false) return $raw;
        if (!function_exists('jdate')) return $raw;
        return jdate('Y/m/d H:i', $ts, '', 'Asia/Tehran', 'en');
    }

    private function parseMedia($text): array
    {
        $t = (string)$text;
        $media = [];
        if (preg_match_all('/\[\[(photo|video):([^\]]+)\]\]/', $t, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $m) {
                if (count($media) >= 5) break;
                $media[] = ['type' => $m[1], 'file_id' => $m[2]];
                $t = str_replace($m[0], '', $t);
            }
        }
        $t = preg_replace('/\[\[subj:[^\]]*\]\]/u', '', $t);
        return ['media' => $media, 'body' => trim((string)$t)];
    }

    private function parseSubject($text): string
    {
        if (preg_match('/\[\[subj:([^\]]*)\]\]/u', (string)$text, $m)) {
            return trim($m[1]);
        }
        return '';
    }

    private function uid(): string
    {
        return (string)($this->user['id'] ?? '');
    }

    private function handleList(): void
    {
        $this->requireMethod('GET');
        $uid = $this->uid();

        $limit = \Faoxima\Api\Runtime\Input::intRange($this->data, 'limit', 1, 50, 10);
        $page  = \Faoxima\Api\Runtime\Input::intMin($this->data, 'page', 1, 1);
        $offset = ($page - 1) * $limit;

        $owned = 's.iduser = :u AND BINARY s.iduser = :owner AND ' . self::NO_OTHER_OWNER;
        $params = [':u' => $uid, ':owner' => $uid];
        $totalItems = (int) \Faoxima\Api\Runtime\Db::fetchScalar(
            "SELECT COUNT(*) FROM (
                SELECT s.Tracking FROM support_message s WHERE $owned GROUP BY s.Tracking, s.name_departman
             ) t",
            $params
        );
        $totalPages = $totalItems > 0 ? (int) ceil($totalItems / $limit) : 0;

        $rows = \Faoxima\Api\Runtime\Db::fetchAll(
            "SELECT t.*, first_message.text AS subject_text, last_message.status
               FROM (
                   SELECT s.Tracking, s.name_departman, MIN(s.id) AS first_id, MAX(s.id) AS last_id,
                          MAX(s.time) AS last_time, COUNT(*) AS cnt
                     FROM support_message s WHERE $owned
                    GROUP BY s.Tracking, s.name_departman
                    ORDER BY last_id DESC LIMIT :limit OFFSET :offset
               ) t
               JOIN support_message first_message ON first_message.id = t.first_id
               JOIN support_message last_message ON last_message.id = t.last_id
              ORDER BY t.last_id DESC",
            $params + [':limit' => $limit, ':offset' => $offset]
        );

        $items = [];
        foreach ($rows as $r) {
            $st = (string)$r['status'];
            $items[] = [
                'tracking'   => (string)$r['Tracking'],
                'department' => (string)$r['name_departman'],
                'subject'    => $this->parseSubject($r['subject_text']),
                'status'     => $st,
                'open'       => $st !== 'close',
                'last_time'  => $this->toJalaliTime((string)$r['last_time']),
                'count'      => (int)$r['cnt'],
            ];
        }

        \Faoxima\Api\Runtime\Response::ok([
            'items'       => $items,
            'total'       => $totalItems,
            'total_pages' => $totalPages,
            'page'        => $page,
            'limit'       => $limit,
        ]);
    }

    private function handleThread(): void
    {
        $this->requireMethod('GET');
        $uid = $this->uid();
        $T = \Faoxima\Api\Runtime\Input::string($this->data, 't');
        if ($T === '') {
            \Faoxima\Api\Runtime\Response::badRequest('t is required');
        }

        $result = Store::tx(\Faoxima\Api\Runtime\Db::pdo(), function (PDO $pdo) use ($T, $uid): ?array {
            $thread = TicketReplies::ownedThread($pdo, $T, $uid, true);
            if ($thread === null) {
                return null;
            }
            $bounds = [$T, $uid, $thread['root']['id'], $thread['latest']['id']];
            $all = \Faoxima\Api\Runtime\Db::fetchAll(
                'SELECT * FROM support_message WHERE Tracking = ? AND BINARY iduser = ?
                   AND id BETWEEN ? AND ? ORDER BY id',
                $bounds
            );
            $reactions = $this->fetchReactions(array_keys($thread['messages']));
            \Faoxima\Api\Runtime\Db::execute(
                "UPDATE support_message SET seen_by_user = 1 WHERE Tracking = ? AND BINARY iduser = ?
                   AND id BETWEEN ? AND ? AND result = 'admin' AND seen_by_user = 0",
                $bounds
            );
            return [$all, $reactions];
        });
        if ($result === null) {
            \Faoxima\Api\Runtime\Response::notFound('ticket not found');
        }
        [$all, $reactionsByMsg] = $result;
        $head = $all[0];

        $bodyById = [];
        foreach ($all as $m) {
            $bodyById[(int)$m['id']] = $this->parseMedia($m['text'])['body'];
        }

        $messages = [];
        $status = (string)$head['status'];
        foreach ($all as $m) {
            $info = $this->parseMedia($m['text']);
            $mediaList = [];
            foreach ($info['media'] as $mm) {
                $mediaList[] = ['type' => $mm['type']];
            }
            $mid = (int)$m['id'];
            $replyToId = isset($m['reply_to_id']) ? (int)$m['reply_to_id'] : 0;
            $messages[] = [
                'id'          => $mid,
                'sender'      => ($m['result'] === 'admin') ? 'admin' : 'user',
                'body'        => $info['body'],
                'media'       => $mediaList,
                'media_count' => count($mediaList),
                'time'        => $this->toJalaliTime((string)$m['time']),
                'seen'        => ($m['result'] === 'admin') ? true : ((int)($m['seen_by_admin'] ?? 0) === 1),
                'reply_to'    => isset($bodyById[$replyToId]) ? [
                    'id'   => $replyToId,
                    'body' => $bodyById[$replyToId],
                ] : null,
                'reactions'   => $reactionsByMsg[$mid] ?? [],
            ];
            $status = (string)$m['status'];
        }

        \Faoxima\Api\Runtime\Response::ok([
            'tracking'   => $T,
            'department' => (string)$head['name_departman'],
            'subject'    => $this->parseSubject($head['text']),
            'status'     => $status,
            'open'       => $status !== 'close',
            'messages'   => $messages,
        ]);
    }

    private function fetchReactions(array $messageIds): array
    {
        $messageIds = array_values(array_unique(array_filter($messageIds, function ($v) { return (int)$v > 0; })));
        if (count($messageIds) === 0) return [];
        $placeholders = [];
        $params = [':owner' => $this->uid()];
        foreach ($messageIds as $i => $id) {
            $key = ":m$i";
            $placeholders[] = $key;
            $params[$key] = $id;
        }
        $rows = \Faoxima\Api\Runtime\Db::fetchAll(
            "SELECT message_id, actor, actor_id, emoji FROM support_message_reaction
              WHERE (actor = 'admin' OR (actor = 'user' AND BINARY actor_id = :owner))
                AND message_id IN (" . implode(',', $placeholders) . ")",
            $params
        );
        $out = [];
        foreach ($rows as $r) {
            $mid = (int)$r['message_id'];
            if (!isset($out[$mid])) $out[$mid] = [];
            $out[$mid][] = [
                'emoji' => (string)$r['emoji'],
                'actor' => (string)$r['actor'],
                'mine'  => ($r['actor'] === 'user' && (string)$r['actor_id'] === $this->uid()),
            ];
        }
        return $out;
    }

    private function handleReact(): void
    {
        $this->requireMethod('POST');
        $uid = $this->uid();
        $messageId = \Faoxima\Api\Runtime\Input::int($this->data, 'message_id');
        $emoji = trim(\Faoxima\Api\Runtime\Input::string($this->data, 'emoji'));
        if ($messageId <= 0) {
            \Faoxima\Api\Runtime\Response::badRequest('message_id is required');
        }
        if ($emoji !== '' && !in_array($emoji, self::REACTION_EMOJI, true)) {
            \Faoxima\Api\Runtime\Response::badRequest('invalid emoji');
        }

        $reactions = Store::tx(\Faoxima\Api\Runtime\Db::pdo(), function (PDO $pdo) use ($messageId, $uid, $emoji): ?array {
            $tracking = \Faoxima\Api\Runtime\Db::fetchScalar(
                'SELECT Tracking FROM support_message WHERE id = ? AND BINARY iduser = ?',
                [$messageId, $uid]
            );
            if ($tracking === null) {
                return null;
            }
            $thread = TicketReplies::ownedThread($pdo, (string) $tracking, $uid, true);
            $msg = $thread['messages'][$messageId] ?? null;
            if ($msg === null) {
                return null;
            }
            if ($msg['result'] !== 'admin') {
                return ['own_message' => true];
            }
            if ($emoji === '') {
                \Faoxima\Api\Runtime\Db::execute(
                    "DELETE FROM support_message_reaction WHERE message_id = ? AND BINARY actor_id = ? AND actor = 'user'",
                    [$messageId, $uid]
                );
            } else {
                \Faoxima\Api\Runtime\Db::execute(
                    "INSERT INTO support_message_reaction (message_id, actor, actor_id, emoji, time)
                     VALUES (?, 'user', ?, ?, ?)
                     ON DUPLICATE KEY UPDATE
                         emoji = IF(actor = 'user' AND BINARY actor_id = BINARY VALUES(actor_id), VALUES(emoji), emoji),
                         time = IF(actor = 'user' AND BINARY actor_id = BINARY VALUES(actor_id), VALUES(time), time)",
                    [$messageId, $uid, $emoji, date('Y/m/d H:i:s')]
                );
            }
            return $this->fetchReactions([$messageId]);
        });
        if ($reactions === null) {
            \Faoxima\Api\Runtime\Response::notFound('message not found');
        }
        if (isset($reactions['own_message'])) {
            \Faoxima\Api\Runtime\Response::fail(403, 'نمی‌توانید به پیام خودتان واکنش بدهید');
        }
        \Faoxima\Api\Runtime\Response::ok(['reactions' => $reactions[$messageId] ?? []]);
    }

    private function handleDepartments(): void
    {
        $this->requireMethod('GET');
        $rows = \Faoxima\Api\Runtime\Db::fetchAll("SELECT id, name_departman FROM departman ORDER BY id ASC", []);
        $items = [];
        foreach ($rows as $d) {
            $items[] = ['id' => (int)$d['id'], 'name' => (string)$d['name_departman']];
        }
        \Faoxima\Api\Runtime\Response::ok(['items' => $items]);
    }

    private function handleCreate(): void
    {
        $this->requireMethod('POST');
        $uid = $this->uid();

        $order = \Faoxima\Api\Runtime\Input::string($this->data, 'order_id');
        $linked = null;
        if ($order !== '') {
            $linked = \Faoxima\Api\Runtime\Db::fetchOne(
                'SELECT id_invoice, username, Service_location FROM invoice WHERE id_user = ? AND BINARY id_invoice = ?',
                [$uid, $order]
            );
            if ($linked === null) {
                \Faoxima\Api\Runtime\Response::notFound('اشتراک مرتبط با این تیکت پیدا نشد.');
            }
        }
        $depId = \Faoxima\Api\Runtime\Input::int($this->data, 'department_id');
        $subject = trim(\Faoxima\Api\Runtime\Input::string($this->data, 'subject'));
        $text = \Faoxima\Api\Runtime\Input::string($this->data, 'text');

        $dep = $depId > 0 ? \Faoxima\Core\Database\Db::select('departman', '*', 'id', $depId, 'select') : \Faoxima\Core\Database\Db::select('departman', '*', null, null, 'select');
        if (!is_array($dep)) {
            \Faoxima\Api\Runtime\Response::badRequest('department invalid');
        }

        $uploads = $this->collectUploads();
        if ($text === '' && count($uploads) === 0) {
            \Faoxima\Api\Runtime\Response::badRequest('text or media is required');
        }

        $idsupport = (string)($dep['idsupport'] ?? '');
        $mediaArr = [];
        $uploadTarget = '';
        if (count($uploads) > 0) {
            $up = $this->uploadMediaMulti($idsupport, $uploads);
            $mediaArr = $up['media'];
            $uploadTarget = $up['target'];
        }

        $T = bin2hex(random_bytes(4));
        $subjToken = $subject !== '' ? "[[subj:$subject]]\n" : '';
        $context = $linked === null ? '' : sprintf("شمارهٔ سفارش %s\nاشتراک %s\nموقعیت %s\n\n",
            $linked['id_invoice'], $linked['username'], $linked['Service_location']);
        $body = trim($subjToken . $context . $text . $this->mediaTokens($mediaArr));
        $time = date('Y/m/d H:i:s');

        \Faoxima\Api\Runtime\Db::execute(
            "INSERT IGNORE INTO support_message (Tracking,idsupport,iduser,name_departman,text,result,time,status)
             VALUES (:t,:s,:u,:n,:x,'user',:tm,'Unseen')",
            [':t' => $T, ':s' => $idsupport, ':u' => $uid, ':n' => (string)$dep['name_departman'], ':x' => $body, ':tm' => $time]
        );

        $report = "🎫 تیکت جدید پشتیبانی (مینی‌اپ)\n\nکاربر : <a href=\"tg://user?id=$uid\">$uid</a>\nدپارتمان : " . (string)$dep['name_departman'] . "\nموضوع : " . ($subject !== '' ? $subject : '—') . "\nکد پیگیری : <code>$T</code>\nزمان : " . jdate('Y/m/d H:i:s') . "\n\nمتن : " . htmlspecialchars($context . $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $this->notifyAdmins($idsupport, $report, $mediaArr, $uploadTarget, $T);

        \Faoxima\Api\Runtime\Response::ok(['tracking' => $T, 'message' => '✅ تیکت شما ثبت شد و پس از بررسی پاسخ داده می‌شود.']);
    }

    private function handleReply(): void
    {
        $this->requireMethod('POST');
        $uid = $this->uid();
        $T = \Faoxima\Api\Runtime\Input::string($this->data, 't');
        if ($T === '') {
            \Faoxima\Api\Runtime\Response::badRequest('t is required');
        }

        $pdo = \Faoxima\Api\Runtime\Db::pdo();
        $replyToId = \Faoxima\Api\Runtime\Input::int($this->data, 'reply_to_id');
        $thread = TicketReplies::ownedThread($pdo, $T, $uid);
        if ($thread === null || ($replyToId > 0 && !isset($thread['messages'][$replyToId]))) {
            \Faoxima\Api\Runtime\Response::notFound('ticket not found');
        }
        if ($thread['latest']['status'] === 'close') {
            \Faoxima\Api\Runtime\Response::fail(409, 'این تیکت بسته است؛ تا زمانی که پشتیبانی پاسخ ندهد یا آن را باز نکند نمی‌توانید پیام ارسال کنید.');
        }
        $tk = $thread['root'];

        $text = \Faoxima\Api\Runtime\Input::string($this->data, 'text');
        $uploads = $this->collectUploads();
        if ($text === '' && count($uploads) === 0) {
            \Faoxima\Api\Runtime\Response::badRequest('text or media is required');
        }

        $idsupport = (string)($tk['idsupport'] ?? '');
        $mediaArr = [];
        $uploadTarget = '';
        if (count($uploads) > 0) {
            $up = $this->uploadMediaMulti($idsupport, $uploads);
            $mediaArr = $up['media'];
            $uploadTarget = $up['target'];
        }

        $body = trim($text . $this->mediaTokens($mediaArr));
        $outcome = TicketReplies::record($pdo, $T, $uid, $body, $replyToId, (int) $tk['id']);
        if ($outcome === 'missing') {
            \Faoxima\Api\Runtime\Response::notFound('ticket not found');
        }
        if ($outcome !== 'recorded') {
            \Faoxima\Api\Runtime\Response::fail(409, 'امکان پاسخ به این تیکت وجود ندارد. وضعیت تیکت را به‌روز کنید.');
        }

        $report = "💬 پاسخ جدید کاربر در تیکت (مینی‌اپ)\n\nکاربر : <a href=\"tg://user?id=$uid\">$uid</a>\nدپارتمان : " . (string)$tk['name_departman'] . "\nکد پیگیری : <code>$T</code>\nزمان : " . jdate('Y/m/d H:i:s') . "\n\nمتن : " . $text;
        $this->notifyAdmins($idsupport, $report, $mediaArr, $uploadTarget, $T);

        \Faoxima\Api\Runtime\Response::ok(['message' => '✅ پاسخ شما ثبت شد و پس از بررسی پاسخ داده می‌شود.']);
    }

    private function handleClose(): void
    {
        $this->requireMethod('POST');
        $uid = $this->uid();
        $T = \Faoxima\Api\Runtime\Input::string($this->data, 't');
        if ($T === '') {
            \Faoxima\Api\Runtime\Response::badRequest('t is required');
        }
        $tk = TicketReplies::close(\Faoxima\Api\Runtime\Db::pdo(), $T, $uid);
        if ($tk === null) {
            \Faoxima\Api\Runtime\Response::notFound('ticket not found');
        }
        $report = "🔒 کاربر <a href=\"tg://user?id=$uid\">$uid</a> تیکت <code>$T</code> را از مینی‌اپ بست.";
        $this->notifyAdmins((string)($tk['idsupport'] ?? ''), $report, [], '');
        \Faoxima\Api\Runtime\Response::ok(['message' => '🔒 تیکت بسته شد.']);
    }

    private function handleMedia(): void
    {
        $uid = $this->uid();
        $id = \Faoxima\Api\Runtime\Input::int($this->data, 'id');
        $row = \Faoxima\Api\Runtime\Db::fetchOne(
            'SELECT s.text FROM support_message s WHERE s.id = ? AND BINARY s.iduser = ? AND ' . self::NO_OTHER_OWNER,
            [$id, $uid]
        );
        if ($row === null) {
            http_response_code(404);
            exit;
        }
        $info = $this->parseMedia($row['text']);
        $idx = \Faoxima\Api\Runtime\Input::int($this->data, 'i');
        if ($idx < 0) $idx = 0;
        $item = $info['media'][$idx] ?? null;
        if ($item === null) {
            http_response_code(404);
            exit;
        }
        global $APIKEY;
        $f = telegram('getFile', ['file_id' => $item['file_id']]);
        $path = $f['result']['file_path'] ?? '';
        if ($path === '') {
            http_response_code(404);
            exit;
        }
        $bin = @file_get_contents("https://api.telegram.org/file/bot{$APIKEY}/{$path}");
        if ($bin === false) {
            http_response_code(502);
            exit;
        }
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        $ext = strtolower((string)pathinfo($path, PATHINFO_EXTENSION));
        $ct = $item['type'] === 'video' ? 'video/mp4' : ($ext === 'png' ? 'image/png' : ($ext === 'gif' ? 'image/gif' : 'image/jpeg'));
        header('Content-Type: ' . $ct);
        header('Cache-Control: private, no-store');
        echo $bin;
        exit;
    }

    private function mediaTokens(array $mediaArr): string
    {
        $out = '';
        foreach ($mediaArr as $m) {
            $out .= "\n[[{$m['type']}:{$m['file_id']}]]";
        }
        return $out;
    }

    private function collectUploads(): array
    {
        if (!isset($_FILES['media'])) return [];
        $F = $_FILES['media'];
        $list = [];
        if (is_array($F['tmp_name'] ?? null)) {
            $n = count($F['tmp_name']);
            for ($i = 0; $i < $n && count($list) < 5; $i++) {
                if ((int)($F['error'][$i] ?? 1) !== 0) continue;
                $tmp = (string)($F['tmp_name'][$i] ?? '');
                if ($tmp === '' || !is_uploaded_file($tmp)) continue;
                $mime = function_exists('mime_content_type') ? (string)(mime_content_type($tmp) ?: '') : (string)($F['type'][$i] ?? '');
                $list[] = ['tmp' => $tmp, 'mime' => $mime, 'name' => (string)($F['name'][$i] ?? 'file'), 'video' => stripos($mime, 'video') === 0];
            }
        } else {
            if ((int)($F['error'] ?? 1) === 0 && is_uploaded_file((string)($F['tmp_name'] ?? ''))) {
                $tmp = (string)$F['tmp_name'];
                $mime = function_exists('mime_content_type') ? (string)(mime_content_type($tmp) ?: '') : (string)($F['type'] ?? '');
                $list[] = ['tmp' => $tmp, 'mime' => $mime, 'name' => (string)($F['name'] ?? 'file'), 'video' => stripos($mime, 'video') === 0];
            }
        }
        return $list;
    }

    private function uploadMediaMulti(string $preferred, array $uploads): array
    {
        $channel = (string)($this->setting['Channel_Report'] ?? '');
        $main = trim((string)($GLOBALS['adminnumber'] ?? ''));
        $target = ($main !== '' && $main !== '0')
            ? $main
            : ($channel !== '' ? $channel : (($preferred !== '' && $preferred !== '0') ? $preferred : $this->uid()));
        $media = [];
        if (count($uploads) === 1) {
            $u = $uploads[0];
            $cf = new CURLFile($u['tmp'], $u['mime'] !== '' ? $u['mime'] : ($u['video'] ? 'video/mp4' : 'image/jpeg'), $u['name']);
            if ($u['video']) {
                $res = telegram('sendVideo', ['chat_id' => $target, 'video' => $cf]);
                $fid = $res['result']['video']['file_id'] ?? '';
                if ($fid !== '') $media[] = ['type' => 'video', 'file_id' => (string)$fid];
            } else {
                $res = telegram('sendPhoto', ['chat_id' => $target, 'photo' => $cf]);
                $ph = $res['result']['photo'] ?? [];
                $fid = (is_array($ph) && $ph) ? (end($ph)['file_id'] ?? '') : '';
                if ($fid !== '') $media[] = ['type' => 'photo', 'file_id' => (string)$fid];
            }
        } elseif (count($uploads) >= 2) {
            $arr = [];
            $payload = [];
            foreach ($uploads as $i => $u) {
                $key = 'tkf' . $i;
                $arr[] = ['type' => $u['video'] ? 'video' : 'photo', 'media' => 'attach://' . $key];
                $payload[$key] = new CURLFile($u['tmp'], $u['mime'] !== '' ? $u['mime'] : ($u['video'] ? 'video/mp4' : 'image/jpeg'), $u['name']);
            }
            $res = telegram('sendMediaGroup', array_merge(['chat_id' => $target, 'media' => $arr], $payload));
            foreach (($res['result'] ?? []) as $r) {
                if (isset($r['photo']) && is_array($r['photo'])) {
                    $fid = end($r['photo'])['file_id'] ?? '';
                    if ($fid !== '') $media[] = ['type' => 'photo', 'file_id' => (string)$fid];
                } elseif (isset($r['video']['file_id'])) {
                    $media[] = ['type' => 'video', 'file_id' => (string)$r['video']['file_id']];
                }
            }
        }
        return ['media' => $media, 'target' => $target];
    }

    private function notifyAdmins(string $idsupport, string $text, array $mediaArr, string $uploadTarget, string $tracking = ''): void
    {
        $channel = (string)($this->setting['Channel_Report'] ?? '');
        $topicRow = \Faoxima\Core\Database\Db::select('topicid', 'idreport', 'report', 'otherservice', 'select');
        $topic = is_array($topicRow) ? (string)($topicRow['idreport'] ?? '') : '';
        $miniappOnly = (string)($this->setting['miniapp_ticket_mode'] ?? '0') === '1';
        if ($miniappOnly) {
            $text .= "\n\n⚠️ پاسخ به این تیکت فقط از طریق پنل وب مدیریت امکان‌پذیر است.";
        }
        $replyKb = ($tracking !== '' && !$miniappOnly) ? json_encode(['inline_keyboard' => [[['text' => '💬 پاسخ به تیکت', 'callback_data' => 'ticketadminreply_' . $tracking]]]], JSON_UNESCAPED_UNICODE) : '';

        $sendAlbum = function (string $chat, ?string $topicId) use ($mediaArr) {
            if (count($mediaArr) === 0) return;
            if (count($mediaArr) === 1) {
                $m = $mediaArr[0];
                $p = ['chat_id' => $chat, $m['type'] => $m['file_id']];
                if ($topicId !== null) $p['message_thread_id'] = $topicId;
                telegram($m['type'] === 'video' ? 'sendvideo' : 'sendphoto', $p);
            } else {
                $arr = [];
                foreach ($mediaArr as $m) {
                    $arr[] = ['type' => $m['type'], 'media' => $m['file_id']];
                }
                $p = ['chat_id' => $chat, 'media' => $arr];
                if ($topicId !== null) $p['message_thread_id'] = $topicId;
                telegram('sendMediaGroup', $p);
            }
        };

        $deliver = function (string $chat, bool $useTopic, bool $withButton) use ($text, $replyKb, $topic, $uploadTarget, $mediaArr, $sendAlbum) {
            $tid = ($useTopic && $topic !== '') ? $topic : null;
            $p = ['chat_id' => $chat, 'text' => $text, 'parse_mode' => 'HTML'];
            if ($tid !== null) $p['message_thread_id'] = $tid;
            if ($withButton && $replyKb !== '') $p['reply_markup'] = $replyKb;
            telegram('sendmessage', $p);
            if (count($mediaArr) > 0 && $chat !== $uploadTarget) {
                $sendAlbum($chat, $tid);
            }
        };

        $main = trim((string)($GLOBALS['adminnumber'] ?? ''));
        $pv = [];
        if ($idsupport !== '' && $idsupport !== '0') $pv[$idsupport] = true;
        if ($main !== '' && $main !== '0') $pv[$main] = true;
        if (count($pv) === 0) {
            foreach (\Faoxima\Api\Runtime\Db::fetchAll("SELECT id_admin FROM admin WHERE id_admin IS NOT NULL AND id_admin <> '' AND id_admin <> '0'", []) as $a) {
                $aid = (string)($a['id_admin'] ?? '');
                if ($aid !== '') $pv[$aid] = true;
            }
        }
        foreach (array_keys($pv) as $chat) {
            $deliver((string)$chat, false, true);
        }
        if ($channel !== '') {
            $deliver((string)$channel, true, false);
        }
    }
}
