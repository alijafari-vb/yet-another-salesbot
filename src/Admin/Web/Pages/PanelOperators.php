<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Admin\Activity\ActivityHistory;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Services\Subscriptions\ServiceSearch;
use InvalidArgumentException;
use PDO;

final class PanelOperators
{
    public const ROLES = ['administrator' => 'مدیر کل', 'support' => 'پشتیبانی', 'Seller' => 'فروشنده'];

    public static function list(PDO $pdo, string $actor, bool $isOwner): array
    {
        $query = $pdo->prepare("SELECT id_admin, username, rule, iplogin, (COALESCE(password_hash,'') <> '') AS web_enabled
            FROM admin" . ($isOwner ? '' : ' WHERE id_admin = ?') . ' ORDER BY id_admin');
        $query->execute($isOwner ? [] : [$actor]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function update(PDO $pdo, array $input, array $admin, string $owner): bool
    {
        $actor = (string) $admin['id_admin'];
        $id = ServiceSearch::numericId($input['id'] ?? null);
        $action = $input['action'] ?? '';
        if ($id === null || !in_array($action, ['save', 'disable'], true)
            || ($id !== $actor && $actor !== $owner) || ($action === 'disable' && ($id === $owner || $id === $actor))) {
            throw new InvalidArgumentException('این اقدام برای حساب انتخاب‌شده مجاز نیست.');
        }

        return Store::tx($pdo, static function () use ($pdo, $id, $actor, $owner, $action, $input, $admin): bool {
            $rows = $pdo->query('SELECT id_admin, username, rule, iplogin, password_hash FROM admin ORDER BY id_admin FOR UPDATE')
                ->fetchAll(PDO::FETCH_ASSOC);
            $byId = array_column($rows, null, 'id_admin');
            $current = $byId[$actor] ?? null;
            if ($current === null || $current['password_hash'] !== $admin['password_hash'] || $current['rule'] !== $admin['rule']
                || $current['username'] !== $admin['username'] || !Csrf::fx_admin_ip_allowed($current['iplogin'])) {
                throw new InvalidArgumentException('دسترسی حساب تغییر کرده است. دوباره وارد پنل شوید.');
            }
            $old = $byId[$id] ?? null;
            if ($action === 'disable') {
                if ($old === null) {
                    throw new InvalidArgumentException('حساب مدیریتی پیدا نشد.');
                }
                $pdo->prepare("UPDATE admin SET password_hash = NULL, password = '' WHERE id_admin = ?")->execute([$id]);
                ActivityHistory::recordAdminSettings($pdo, $actor, 'operators:' . $id, ['access' => [
                    'label' => 'ورود وب حساب مدیریتی', 'before' => 'فعال', 'after' => 'مسدود',
                ]]);
                return false;
            }

            $username = is_string($input['username'] ?? null) ? trim($input['username']) : '';
            $password = $input['new_password'] ?? '';
            if (!preg_match('/\A[A-Za-z0-9._-]{3,48}\z/', $username)) {
                if ($old === null || $username !== $old['username']) {
                    throw new InvalidArgumentException('نام ورود باید ۳ تا ۴۸ نویسهٔ انگلیسی، عدد، نقطه یا خط تیره باشد.');
                }
            }
            if (!is_string($password) || ($password !== '' && (strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")))) {
                throw new InvalidArgumentException('رمز جدید باید ۱۲ تا ۷۲ بایت باشد.');
            }
            $duplicate = $pdo->prepare('SELECT 1 FROM admin WHERE username = ? AND id_admin <> ? LIMIT 1');
            $duplicate->execute([$username, $id]);
            if ($duplicate->fetchColumn() !== false) {
                throw new InvalidArgumentException('این نام ورود قبلاً ثبت شده است.');
            }
            $role = $old['rule'] ?? null;
            $ip = $old['iplogin'] ?? null;
            if ($id !== $actor) {
                $requestedRole = $input['role'] ?? '';
                if (!is_string($requestedRole) || !isset(self::ROLES[$requestedRole])) {
                    throw new InvalidArgumentException('نقش حساب معتبر نیست.');
                }
                $role = $requestedRole;
                $ip = self::ipList($input['ip'] ?? '');
            }
            if ($old === null) {
                $known = $pdo->prepare('SELECT 1 FROM user WHERE id = ? LIMIT 1');
                $known->execute([$id]);
                if ($known->fetchColumn() === false || $password === '') {
                    throw new InvalidArgumentException('برای حساب جدید، کاربر باید قبلاً در ربات ثبت‌نام کرده باشد و رمز وب تعیین شود.');
                }
                $pdo->prepare("INSERT INTO admin (id_admin, username, rule, iplogin, password, password_hash)
                    VALUES (?, ?, ?, ?, '', ?)")->execute([$id, $username, $role, $ip, password_hash($password, PASSWORD_DEFAULT)]);
            } else {
                $hash = $password === '' ? $old['password_hash'] : password_hash($password, PASSWORD_DEFAULT);
                $pdo->prepare("UPDATE admin SET username = ?, rule = ?, iplogin = ?, password = '', password_hash = ? WHERE id_admin = ?")
                    ->execute([$username, $role, $ip, $hash, $id]);
            }
            if (($old['rule'] ?? null) !== $role) {
                \Faoxima\Orders\Checkout\ResellerCardPolicy::invalidate($pdo, (string)$id);
            }
            $audit = [];
            foreach (['username' => [$username,'نام ورود'], 'rule' => [$role,'نقش'], 'iplogin' => [$ip,'محدودیت IP']] as $key => [$value, $label]) {
                if ($value !== ($old[$key] ?? null)) {
                    $audit[$key] = ['label' => $label, 'before' => $old[$key] ?? null, 'after' => $value];
                }
            }
            if ($password !== '') {
                $audit['password'] = ['label' => 'رمز عبور پنل', 'updated' => true];
            }
            if ($audit !== []) {
                ActivityHistory::recordAdminSettings($pdo, $actor, 'operators:' . $id, $audit);
            }
            return $id === $actor && ($password !== '' || $username !== $old['username']);
        });
    }

    private static function ipList(mixed $raw): ?string
    {
        if (!is_string($raw) || strlen($raw) > 850) {
            throw new InvalidArgumentException('فهرست IP معتبر نیست.');
        }
        $items = array_values(array_filter(preg_split('/[\s,،]+/u', trim($raw)) ?: [], 'strlen'));
        if ($items === [] || $items === ['*']) {
            return null;
        }
        $result = [];
        foreach ($items as $item) {
            $binary = filter_var($item, FILTER_VALIDATE_IP) ? inet_pton($item) : false;
            if ($binary === false) {
                throw new InvalidArgumentException('هر مورد باید یک نشانی IPv4 یا IPv6 معتبر باشد.');
            }
            $result[] = inet_ntop($binary);
        }
        return json_encode(array_values(array_unique($result)), JSON_THROW_ON_ERROR);
    }
}
