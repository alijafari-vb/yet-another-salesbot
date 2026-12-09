<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers {
    // The test drives the handler in CLI subprocesses. No HTTP or Telegram calls leave the fixture.
    function is_uploaded_file(string $path): bool
    {
        return $path === ($GLOBALS['ticketFixtureUpload'] ?? '') && is_file($path);
    }

    function file_get_contents(string $url): string
    {
        \ticketExpect($url === 'https://api.telegram.org/file/botfixture-token/synthetic.png', 'Unexpected fixture download');
        \ticketLog('download');
        return 'synthetic image payload';
    }
}

namespace {
    use Faoxima\Api\Handlers\TicketsHandler;
    use Faoxima\Telegram\Support\TicketReplies;

    require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
    restore_exception_handler();

    function ticketFixtureConnection(): PDO
    {
        return new PDO(
            getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('An empty fixture database is required.'),
            getenv('FAOXIMA_TEST_DB_USER') ?: 'root',
            getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false],
        );
    }

    function ticketExpect(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    function ticketLog(string $operation): void
    {
        $GLOBALS['pdo']->prepare('INSERT INTO ticket_fixture_calls (operation) VALUES (?)')->execute([$operation]);
    }

    function telegram(string $method, array $parameters): array
    {
        $operation = strtolower($method);
        ticketLog($operation);
        if ($operation === 'getfile') {
            ticketExpect($parameters['file_id'] === 'fixture-photo', 'Download used another message file');
            return ['result' => ['file_path' => 'synthetic.png']];
        }
        if ($operation === 'sendphoto') {
            if ($GLOBALS['ticketFixtureCloseDuringUpload'] ?? false) {
                // Commit a close in a separate connection between reply preflight and reply write.
                ticketExpect(TicketReplies::close(ticketFixtureConnection(), 'close-race', '101') !== null, 'Close did not commit');
            }
            return ['result' => ['photo' => [['file_id' => 'fixture-uploaded']]]];
        }
        ticketExpect($operation === 'sendmessage', 'Unexpected fixture Telegram method');
        return ['ok' => true];
    }

    function jdate(string $format, mixed ...$unused): string
    {
        return 'fixture time';
    }

    if (($argv[1] ?? '') === '--handler') {
        $request = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
        $GLOBALS['pdo'] = ticketFixtureConnection();
        $GLOBALS['APIKEY'] = 'fixture-token';
        $GLOBALS['ticketFixtureCloseDuringUpload'] = $request['closeDuringUpload'];
        register_shutdown_function(static function (): void {
            if (isset($GLOBALS['ticketFixtureUpload'])) {
                unlink($GLOBALS['ticketFixtureUpload']);
            }
            fwrite(STDERR, (string) (http_response_code() ?: 200));
        });
        if ($request['withUpload']) {
            $upload = tempnam(sys_get_temp_dir(), 'ticket-fixture-');
            $GLOBALS['ticketFixtureUpload'] = $upload;
            file_put_contents($upload, 'synthetic upload');
            $_FILES['media'] = ['tmp_name' => $upload, 'error' => UPLOAD_ERR_OK, 'name' => 'fixture.png'];
        }
        $_SERVER['REQUEST_METHOD'] = in_array($request['mode'], ['reply', 'close', 'react'], true) ? 'POST' : 'GET';
        $handler = new TicketsHandler(['id' => $request['owner']], $request['data']);
        $handler->mode = $request['mode'];
        $handler->handle();
        exit;
    }

    function ticketRequest(
        string $mode,
        array $data = [],
        string $owner = '101',
        bool $withUpload = false,
        bool $closeDuringUpload = false,
    ): array {
        $process = proc_open([PHP_BINARY, __FILE__, '--handler'], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes);
        ticketExpect(is_resource($process), 'Could not start handler fixture');
        fwrite($pipes[0], json_encode(compact('mode', 'data', 'owner', 'withUpload', 'closeDuringUpload'), JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $body = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        ticketExpect($exit === 0 && ctype_digit($status), "Handler $mode failed: $status $body");
        return [(int) $status, $body];
    }

    $pdo = ticketFixtureConnection();
    $pdo->exec("CREATE TABLE setting (Channel_Report VARCHAR(100), redis_enabled VARCHAR(10))");
    $pdo->exec("INSERT INTO setting VALUES ('', 'off')");
    $pdo->exec("CREATE TABLE topicid (idreport VARCHAR(100), report VARCHAR(100))");
    $pdo->exec("CREATE TABLE ticket_fixture_calls (id INT AUTO_INCREMENT PRIMARY KEY, operation VARCHAR(50))");
    $pdo->exec("CREATE TABLE support_message (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, Tracking VARCHAR(100) NOT NULL,
        idsupport VARCHAR(100) NOT NULL, iduser VARCHAR(100) NOT NULL, name_departman VARCHAR(100) NOT NULL,
        text TEXT NOT NULL, result TEXT NOT NULL, time VARCHAR(200) NOT NULL,
        status ENUM('Answered','Pending','Unseen','Customerresponse','close') NOT NULL,
        seen_by_user TINYINT NOT NULL DEFAULT 0, seen_by_admin TINYINT NOT NULL DEFAULT 0, reply_to_id INT UNSIGNED,
        KEY idx_sm_tracking (Tracking), KEY idx_sm_iduser (iduser)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE support_message_reaction (
        message_id INT UNSIGNED NOT NULL, actor VARCHAR(20) NOT NULL, actor_id VARCHAR(100) NOT NULL,
        emoji VARCHAR(20) NOT NULL, time VARCHAR(200) NOT NULL, UNIQUE KEY uniq_smr_msg_actor (message_id, actor_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $message = $pdo->prepare("INSERT INTO support_message
        (id, Tracking, iduser, text, result, status, reply_to_id, idsupport, name_departman, time)
        VALUES (?, ?, ?, ?, ?, ?, ?, '303', 'fixture support', '2026-01-01 00:00:00')");
    foreach ([
        [10, 'first-ticket', '101', "[[subj:First subject]]\nFirst question", 'user', 'Unseen', null],
        [11, 'first-ticket', '101', "First admin reply\n[[photo:fixture-photo]]", 'admin', 'Answered', 10],
        [12, 'first-ticket', '101', 'Historical invalid quote', 'user', 'Customerresponse', 21],
        [20, 'second-ticket', '202', 'Second question', 'user', 'Answered', null],
        [21, 'second-ticket', '202', "Second admin reply\n[[photo:second-fixture-photo]]", 'admin', 'Answered', 20],
        [30, 'review-needed', '101', 'Unresolved first', 'user', 'Unseen', null],
        [31, 'review-needed', '202', 'Unresolved second', 'admin', 'Answered', null],
        [40, 'closed-ticket', '101', 'Closed ticket', 'user', 'Unseen', null],
        [41, 'closed-ticket', '101', 'Closed by support', 'admin', 'close', 40],
        [50, 'close-race', '101', 'Close and reply fixture', 'user', 'Unseen', null],
    ] as $row) {
        $message->execute($row);
    }

    $pdo->exec("INSERT INTO support_message_reaction VALUES
        (11, 'user', '202', '🙏', 'fixture time'), (11, 'admin', '303', '❤️', 'fixture time')");
    $initialReactions = $pdo->query('SELECT * FROM support_message_reaction ORDER BY message_id, actor_id')->fetchAll(PDO::FETCH_ASSOC);
    $initialMessages = $pdo->query('SELECT * FROM support_message ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $missingThread = ticketRequest('thread', ['t' => 'deleted-ticket']);
    $missingReaction = ticketRequest('react', ['message_id' => 999, 'emoji' => '👍']);
    $missingMedia = ticketRequest('media', ['id' => 999]);
    $missingReply = ticketRequest('reply', ['t' => 'deleted-ticket', 'text' => 'Fixture reply'], withUpload: true);
    $missingClose = ticketRequest('close', ['t' => 'deleted-ticket']);
    foreach ([$missingThread, $missingReaction, $missingMedia, $missingReply, $missingClose] as $response) {
        ticketExpect($response[0] === 404, 'Missing object did not return 404');
    }

    foreach (['first-ticket' => '202', 'second-ticket' => '101', 'review-needed' => '101'] as $tracking => $owner) {
        ticketExpect(ticketRequest('thread', ['t' => $tracking], $owner) === $missingThread, 'Thread policy did not fail closed');
        ticketExpect(ticketRequest('close', ['t' => $tracking], $owner) === $missingClose, 'Close policy did not fail closed');
        ticketExpect(ticketRequest('reply', ['t' => $tracking, 'text' => 'Fixture reply'], $owner, true) === $missingReply, 'Reply policy did not fail closed');
    }
    ticketExpect(ticketRequest('thread', ['t' => 'review-needed'], '202') === $missingThread, 'Mixed thread was available to second owner');
    foreach ([21, 31] as $messageId) {
        ticketExpect(ticketRequest('react', ['message_id' => $messageId, 'emoji' => '👍']) === $missingReaction, 'Reaction policy did not fail closed');
        ticketExpect(ticketRequest('media', ['id' => $messageId]) === $missingMedia, 'Media policy did not fail closed');
        ticketExpect(ticketRequest('reply', ['t' => 'first-ticket', 'text' => 'Fixture reply', 'reply_to_id' => $messageId], withUpload: true)
            === $missingReply, 'Quote policy did not fail closed');
    }
    ticketExpect(TicketReplies::record($pdo, 'review-needed', '101', 'Fixture reply') === 'missing', 'Shared reply accepted an ambiguous thread');
    ticketExpect(TicketReplies::record($pdo, 'second-ticket', '101', 'Fixture reply') === 'missing', 'Shared reply accepted another owner');
    ticketExpect(TicketReplies::record($pdo, 'first-ticket', '101', 'Fixture reply', 21) === 'missing', 'Shared reply accepted an unrelated quote');
    ticketExpect(TicketReplies::record($pdo, 'closed-ticket', '101', 'Fixture reply') === 'closed', 'Shared reply reopened a closed thread');
    ticketExpect(ticketRequest('reply', ['t' => 'closed-ticket', 'text' => 'Fixture reply'], withUpload: true)[0] === 409,
        'Closed ticket did not reject the reply');
    ticketExpect($pdo->query('SELECT * FROM support_message ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) === $initialMessages,
        'Denied calls changed fixtures, including seen or status, or inserted messages');
    ticketExpect($pdo->query('SELECT * FROM support_message_reaction ORDER BY message_id, actor_id')->fetchAll(PDO::FETCH_ASSOC) === $initialReactions,
        'Denied calls changed reactions');
    ticketExpect((int) $pdo->query('SELECT COUNT(*) FROM ticket_fixture_calls')->fetchColumn() === 0, 'Denied calls reached Telegram or download');

    [$status, $body] = ticketRequest('list');
    $items = array_column(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['obj']['items'], null, 'tracking');
    ticketExpect($status === 200 && count($items) === 3 && ($items['first-ticket']['subject'] ?? null) === 'First subject'
        && ($items['closed-ticket']['status'] ?? null) === 'close', 'List scope or status was incorrect');

    [$status, $body] = ticketRequest('thread', ['t' => 'first-ticket']);
    $messages = array_column(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['obj']['messages'], null, 'id');
    ticketExpect($status === 200 && array_keys($messages) === [10, 11, 12], 'Owner thread did not contain exactly its messages');
    ticketExpect($messages[11]['sender'] === 'admin' && $messages[11]['reply_to']['id'] === 10, 'Admin reply or owned quote was lost');
    ticketExpect($messages[11]['reactions'] === [['emoji' => '❤️', 'actor' => 'admin', 'mine' => false]],
        'Thread hid the admin reaction or exposed a historical foreign reaction');
    ticketExpect($messages[12]['reply_to'] === null, 'Out-of-scope historical quote should be hidden');
    ticketExpect($pdo->query('SELECT id FROM support_message WHERE seen_by_user = 1')->fetchAll(PDO::FETCH_COLUMN) === [11], 'Seen updated an unexpected message');

    ticketExpect(ticketRequest('media', ['id' => 11]) === [200, 'synthetic image payload'], 'Authorized media failed');
    ticketExpect(ticketRequest('react', ['message_id' => 11, 'emoji' => '👍'])[0] === 200, 'Authorized reaction failed');
    ticketExpect((int) $pdo->query("SELECT message_id FROM support_message_reaction WHERE actor_id = '101'")->fetchColumn() === 11, 'Reaction landed on the wrong message');
    ticketExpect(ticketRequest('react', ['message_id' => 11, 'emoji' => ''])[0] === 200, 'Reaction removal failed');
    ticketExpect($pdo->query('SELECT * FROM support_message_reaction ORDER BY message_id, actor_id')->fetchAll(PDO::FETCH_ASSOC) === $initialReactions,
        'Reaction removal did not preserve existing reactions');
    ticketExpect(ticketRequest('reply', ['t' => 'first-ticket', 'text' => 'Valid reply', 'reply_to_id' => 11], withUpload: true)[0] === 200,
        'Authorized reply with attachment failed');
    $reply = $pdo->query("SELECT iduser, text, reply_to_id FROM support_message WHERE Tracking = 'first-ticket' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    ticketExpect($reply['iduser'] === '101' && (int) $reply['reply_to_id'] === 11 && str_contains($reply['text'], '[[photo:fixture-uploaded]]'),
        'Reply lost ownership, quote, or attachment');
    ticketExpect(ticketRequest('close', ['t' => 'first-ticket'])[0] === 200, 'Authorized close failed');
    ticketExpect((int) $pdo->query("SELECT COUNT(*) FROM support_message WHERE Tracking = 'first-ticket' AND status = 'close'")->fetchColumn() === 4,
        'Close did not update its entire owned thread');

    $notificationCount = (int) $pdo->query("SELECT COUNT(*) FROM ticket_fixture_calls WHERE operation = 'sendmessage'")->fetchColumn();
    $race = ticketRequest('reply', ['t' => 'close-race', 'text' => 'Concurrent reply'], withUpload: true, closeDuringUpload: true);
    ticketExpect($race[0] === 409, 'Reply did not recheck after concurrent close');
    ticketExpect($pdo->query("SELECT status FROM support_message WHERE Tracking = 'close-race'")->fetchAll(PDO::FETCH_COLUMN) === ['close'],
        'Reply inserted a message or modified the closed thread');
    ticketExpect((int) $pdo->query("SELECT COUNT(*) FROM ticket_fixture_calls WHERE operation = 'sendmessage'")->fetchColumn() === $notificationCount,
        'Rejected concurrent reply sent a notification');

    echo "Ticket ownership, ambiguous threads, media, seen, reactions, replies and close race passed.\n";
}
