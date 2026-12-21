<?php

declare(strict_types=1);

namespace Faoxima\Admin\Agents;

use DomainException;
use Faoxima\Core\Database\SelectCache;
use Faoxima\Wallet\Ledger\Ledger;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class AgentRequests
{
    public static function ensureSchema(PDO $pdo): void
    {
        try {
            $pdo->query('SELECT token FROM agent_request_finance LIMIT 0');
        } catch (PDOException $error) {
            if ($error->getCode() !== '42S02') throw $error;
            $pdo->exec("CREATE TABLE IF NOT EXISTS agent_request_finance (
                token CHAR(20) CHARACTER SET ascii PRIMARY KEY, user_id VARCHAR(40) NOT NULL,
                requested_at BIGINT UNSIGNED NOT NULL, paid_amount BIGINT UNSIGNED NULL,
                outcome VARCHAR(12) NOT NULL, decided_at BIGINT UNSIGNED NULL,
                decided_by VARCHAR(200) NULL, evidence VARCHAR(500) NULL, decision_reason VARCHAR(500) NULL,
                UNIQUE KEY user_request(user_id, requested_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }
        if (!$pdo->query("SHOW COLUMNS FROM agent_request_finance LIKE 'decision_reason'")->fetchColumn()) {
            try {
                $pdo->exec('ALTER TABLE agent_request_finance ADD COLUMN decision_reason VARCHAR(500) NULL');
            } catch (PDOException $error) {
                if ((int) ($error->errorInfo[1] ?? 0) !== 1060) throw $error;
            }
        }
    }

    private static function lockUser(PDO $pdo, string $id): array
    {
        $lock = $pdo->prepare('SELECT agent, Balance FROM user WHERE id = ? FOR UPDATE');
        $lock->execute([$id]);
        return $lock->fetch(PDO::FETCH_ASSOC) ?: throw new DomainException('حساب کاربر پیدا نشد.');
    }

    public static function submit(PDO $pdo, string $id, string $username, string $description, string $event): ?string
    {
        self::ensureSchema($pdo);
        $pdo->beginTransaction();
        try {
            $token = self::submitInTransaction($pdo, $id, $username, $description, $event);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        return $token;
    }

    public static function fee(PDO $pdo): int
    {
        $raw = $pdo->query('SELECT agentreqprice FROM setting LIMIT 1 LOCK IN SHARE MODE')->fetchColumn();
        $raw = $raw === null || $raw === '' ? '0' : trim((string)$raw);
        if (!ctype_digit($raw) || (float)$raw > 2147483647) throw new DomainException('تعرفهٔ درخواست نمایندگی معتبر نیست.');
        return (int)$raw;
    }

    /** Caller owns the transaction and must prepare the schema before acquiring locks. */
    public static function submitInTransaction(PDO $pdo, string $id, string $username, string $description,
        string $event, ?int $expectedFee = null): ?string
    {
        if (!$pdo->inTransaction()) throw new RuntimeException('Missing application transaction');
        if ($event === '' || $description === '' || mb_strlen($description) > 500) {
            throw new DomainException('توضیح درخواست را در یک پیام، حداکثر در ۵۰۰ نویسه بنویسید.');
        }
        $token = substr(hash('sha256', "agent-request/$id/$event"), 0, 20);
        $user = self::lockUser($pdo, $id);
        $previous = $pdo->prepare('SELECT status, time FROM Requestagent WHERE id = ? FOR UPDATE');
        $previous->execute([$id]);
        $old = $previous->fetch(PDO::FETCH_ASSOC);
        $replay = $pdo->prepare('SELECT token FROM agent_request_finance WHERE token = ?');
        $replay->execute([$token]);
        if (($old['status'] ?? '') === 'waiting' || $replay->fetchColumn() !== false) {
            return null;
        }
        if ($user['agent'] !== 'f') throw new DomainException('این حساب در حال حاضر نماینده است.');
        if (LegacyAgentReview::blocks($pdo, $id)) {
            throw new DomainException('ابتدا وضعیت درخواست قبلی را در حساب وب اصلی یا از طریق پشتیبانی بررسی کنید.');
        }
        $fee = self::fee($pdo);
        if ($expectedFee !== null && $fee !== $expectedFee) throw new DomainException('تعرفه تغییر کرده است.');
        if ((int)$user['Balance'] < $fee) throw new DomainException('موجودی برای هزینهٔ درخواست نمایندگی کافی نیست.');
        $stamp = max(time(), 1 + (int)($old['time'] ?? 0));
        $pdo->prepare("INSERT INTO agent_request_finance (token,user_id,requested_at,paid_amount,outcome) VALUES (?,?,?,?,'waiting')")
            ->execute([$token, $id, $stamp, $fee]);
        $pdo->prepare("INSERT INTO Requestagent (id,username,time,Description,status,type) VALUES (?,?,?,?,'waiting','None')
            ON DUPLICATE KEY UPDATE username=VALUES(username), time=VALUES(time), Description=VALUES(Description), status='waiting', type='None'")
            ->execute([$id, $username, $stamp, $description]);
        if ($fee > 0) {
            $pdo->prepare('UPDATE user SET Balance = Balance - ? WHERE id = ?')->execute([$fee, $id]);
            if (!Ledger::record($pdo, $id, 'debit', $fee, 'agent_request', 'هزینهٔ درخواست نمایندگی', null, 'Requestagent', $token)) {
                throw new RuntimeException('Agent fee ledger failed');
            }
        }
        SelectCache::clearSelectCacheRow('user', 'id', $id);
        return $token;
    }

    public static function legacyToken(string $id, string $stamp): string
    {
        return substr(hash('sha256', "legacy-agent/$id/$stamp"), 0, 20);
    }

    public static function decide(PDO $pdo, string $id, string $token, string $outcome, string $actor,
        ?int $legacyAmount = null, string $evidence = '', string $reason = ''): void
    {
        $reason = trim($reason);
        if (mb_strlen($reason) > 500) throw new DomainException('دلیل تصمیم باید حداکثر ۵۰۰ نویسه باشد.');
        if (!in_array($outcome, ['accept','reject'], true)) throw new DomainException('تصمیم نامعتبر است.');
        self::ensureSchema($pdo);
        $pdo->beginTransaction();
        try {
            self::lockUser($pdo, $id);
            $req = $pdo->prepare('SELECT status, time FROM Requestagent WHERE id = ? FOR UPDATE');
            $req->execute([$id]);
            $request = $req->fetch(PDO::FETCH_ASSOC);
            if (!$request || $request['status'] !== 'waiting') throw new DomainException('این درخواست دیگر در انتظار تصمیم نیست.');
            $proof = $pdo->prepare('SELECT token, paid_amount FROM agent_request_finance WHERE user_id = ? AND requested_at = ? FOR UPDATE');
            $proof->execute([$id, $request['time']]);
            $record = $proof->fetch(PDO::FETCH_ASSOC);
            $legacy = !$record;
            $expected = $record['token'] ?? self::legacyToken($id, (string)$request['time']);
            if (!hash_equals($expected, $token)) throw new DomainException('این دکمه مربوط به درخواست فعلی نیست. درخواست فعلی را در پنل وب بررسی کنید.');
            if ($legacy) {
                if ($outcome === 'accept') {
                    $legacyAmount = null;
                    $evidence = '';
                }
                if ($outcome === 'reject' && ($legacyAmount === null || $legacyAmount < 0 || $legacyAmount > 2147483647 || trim($evidence) === '' || mb_strlen($evidence) > 500)) {
                    throw new DomainException('برای رد این درخواست قدیمی، مبلغ اولیه و مرجع بررسی را در پنل وب ثبت کنید.');
                }
                $pdo->prepare("INSERT INTO agent_request_finance (token,user_id,requested_at,paid_amount,outcome,evidence) VALUES (?,?,?,?,'waiting',?)")
                    ->execute([$token, $id, $request['time'], $legacyAmount, $evidence ?: null]);
            }
            $amount = $legacy ? $legacyAmount : (int)$record['paid_amount'];
            if ($outcome === 'accept') {
                $pdo->prepare("UPDATE user SET agent='n', expire=NULL WHERE id=?")->execute([$id]);
            } elseif ($amount > 0) {
                $pdo->prepare('UPDATE user SET Balance=Balance+? WHERE id=?')->execute([$amount, $id]);
                if (!Ledger::record($pdo, $id, 'credit', $amount, 'refund', 'بازگشت هزینهٔ درخواست نمایندگی', null, 'Requestagent', $token)) {
                    throw new RuntimeException('Agent refund ledger failed');
                }
            }
            $pdo->prepare('UPDATE Requestagent SET status=?, type=? WHERE id=?')->execute([$outcome, $outcome === 'accept' ? 'n' : 'None', $id]);
            $pdo->prepare('UPDATE agent_request_finance SET outcome=?, decided_at=?, decided_by=?, decision_reason=? WHERE token=?')->execute([$outcome, time(), $actor, $reason === '' ? null : $reason, $token]);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        SelectCache::clearSelectCacheRow('user', 'id', $id);
    }
}
