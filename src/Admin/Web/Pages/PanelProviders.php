<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Admin\Activity\ActivityHistory;
use Faoxima\Admin\Web\Support\PanelConfirmation;
use Faoxima\Core\Database\SelectCache;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Services\Panels\ConnectionPolicy;
use Faoxima\Services\Panels\Drivers\Rebecca;
use Faoxima\Services\Panels\PanelFeatures;
use Faoxima\Services\Panels\PanelLimits;
use Faoxima\Services\Subscriptions\ServiceSearch;
use InvalidArgumentException;
use PDO;

final class PanelProviders
{
    public const FEATURES = [
        'directbuy' => 'پرداخت مستقیم', 'extravolume' => 'خرید حجم', 'timeextra' => 'خرید زمان',
        'disorder' => 'توقف سفارش جدید', 'changeservice' => 'تغییر موقعیت', 'showprice' => 'نمایش قیمت',
        'configbtn' => 'دکمهٔ پیکربندی', 'refund' => 'امکان درخواست بازگشت وجه',
        'categorygeneral' => 'دسته‌بندی محصول', 'categorytime' => 'فیلتر مدت',
    ];
    public const OPTIONS = [
        'status' => ['فروش موقعیت', ['active' => 'فعال', 'disable' => 'غیرفعال']],
        'status_extend' => ['تمدید در این موقعیت', ['on_extend' => 'فعال', 'off_extend' => 'غیرفعال']],
        'TestAccount' => ['سرویس تست', ['ONTestAccount' => 'فعال', 'OFFTestAccount' => 'غیرفعال']],
        'auto_file' => ['ارسال خودکار فایل', ['onautofile' => 'فعال', 'offautofile' => 'غیرفعال']],
    ];
    public const ROLE_FIELDS = [
        'priceextravolume' => 'قیمت حجم اضافه (تومان)', 'priceextratime' => 'قیمت روز اضافه (تومان)',
        'pricecustomvolume' => 'قیمت هر گیگ پلن دلخواه', 'pricecustomtime' => 'قیمت هر روز پلن دلخواه',
        'pricecustomip' => 'قیمت هر IP پلن دلخواه',
        'mainvolume' => 'حداقل حجم پلن دلخواه', 'maxvolume' => 'حداکثر حجم پلن دلخواه',
        'maintime' => 'حداقل مدت پلن دلخواه', 'maxtime' => 'حداکثر مدت پلن دلخواه',
    ];
    public const CREDENTIALS = [
        'api_key' => 'کلید API', 'password_panel' => 'رمز اتصال',
        'remna_api_token' => 'توکن Remnawave', 'xui_api_token' => 'توکن X-UI',
    ];
    private const CONNECTION_FIELDS = ['url_panel', 'username_panel', 'rebecca_service_id', 'remna_squad', 'inboundid'];
    private const IP_GUARD = ['onipguard' => 'فعال', 'offipguard' => 'غیرفعال'];

    public static function list(PDO $pdo): array
    {
        return $pdo->query('SELECT id, code_panel, name_panel, status, type FROM marzban_panel ORDER BY position, id')->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function find(PDO $pdo, int $id, bool $lock = false): ?array
    {
        $statement = $pdo->prepare('SELECT * FROM marzban_panel WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute([$id]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function revision(array $panel, string $key): string
    {
        $fields = array_merge(array_keys(self::OPTIONS), array_keys(self::ROLE_FIELDS), self::CONNECTION_FIELDS, array_keys(self::CREDENTIALS),
            ['id', 'type', 'name_panel', 'code_panel', 'shop_features', 'limit_panel', 'ip_limit_guard', 'national_net_status']);
        return PanelSettings::revision(array_intersect_key($panel, array_flip($fields)), $key);
    }

    public static function update(PDO $pdo, int $id, array $post, string $key, array $admin): void
    {
        $panel = self::find($pdo, $id);
        if ($panel === null) {
            throw new InvalidArgumentException('موقعیت انتخاب‌شده یافت نشد.');
        }
        if (!is_string($post['revision'] ?? null) || !hash_equals(self::revision($panel, $key), $post['revision'])) {
            throw new InvalidArgumentException('اطلاعات موقعیت تغییر کرده است. صفحه را تازه‌سازی کنید.');
        }
        $change = self::changes($panel, $post);
        if ($panel['type'] === 'rebecca' && (isset($change['url_panel']) || isset($change['api_key']))) {
            $candidate = $change + $panel;
            if (empty(Rebecca::rebeccaTestConnection($candidate['url_panel'], $candidate['api_key'], true)['status'])) {
                throw new InvalidArgumentException('اتصال با اطلاعات تازه تأیید نشد.');
            }
        }
        $lock = PanelLimits::panel_limit_lock_acquire((string) $panel['name_panel']);
        if ($lock === null) {
            throw new InvalidArgumentException('کار دیگری روی این موقعیت در جریان است. دوباره تلاش کنید.');
        }
        try {
            Store::tx($pdo, static function () use ($pdo, $id, $post, $key, $admin, $change): void {
                PanelConfirmation::requireCurrent($pdo, $admin);
                $current = self::find($pdo, $id, true);
                if ($current === null || !is_string($post['revision'] ?? null)
                    || !hash_equals(self::revision($current, $key), $post['revision'])) {
                    throw new InvalidArgumentException('اطلاعات موقعیت تغییر کرده است. صفحه را تازه‌سازی کنید.');
                }
                if ($change === []) {
                    return;
                }
                $columns = array_map(static fn (string $name): string => "`$name` = ?", array_keys($change));
                $pdo->prepare('UPDATE marzban_panel SET ' . implode(', ', $columns) . ' WHERE id = ?')->execute([...array_values($change), $id]);
                $audit = [];
                foreach ($change as $field => $value) {
                    $audit[$field] = isset(self::CREDENTIALS[$field]) || in_array($field, ['url_panel', 'username_panel'], true)
                        ? ['label' => self::CREDENTIALS[$field] ?? ($field === 'url_panel' ? 'نشانی اتصال' : 'نام کاربری اتصال'), 'updated' => true]
                        : ['label' => self::OPTIONS[$field][0] ?? self::ROLE_FIELDS[$field] ?? match ($field) {
                            'shop_features' => 'قابلیت‌ها و سیاست اتصال موقعیت',
                            'ip_limit_guard' => 'پایش محدودیت IP',
                            default => $field,
                        }, 'before' => $current[$field], 'after' => $value];
                }
                ActivityHistory::recordAdminSettings($pdo, (string) $admin['id_admin'], 'provider:' . $current['code_panel'], $audit);
            });
        } finally {
            PanelLimits::panel_limit_lock_release($lock);
        }
        self::clearCache();
    }

    private static function changes(array $current, array $post): array
    {
        $change = [];
        foreach (self::OPTIONS as $field => [$label, $options]) {
            $value = $post[$field] ?? null;
            if ($value === null || $value === '' || $value === ($current[$field] ?? null)) {
                continue;
            }
            if (!is_string($value) || !isset($options[$value]) || !array_key_exists($field, $current)) {
                throw new InvalidArgumentException('مقدار «' . $label . '» معتبر نیست.');
            }
            $change[$field] = $value;
        }

        $capacity = $post['limit_panel'] ?? null;
        if (is_string($capacity) && trim($capacity) !== '' && $capacity !== $current['limit_panel']) {
            $capacity = strtolower(ServiceSearch::asciiDigits(trim($capacity)));
            if ($capacity !== 'unlimited' && !preg_match('/\A[0-9]{1,9}\z/', $capacity)) {
                throw new InvalidArgumentException('ظرفیت باید عدد صحیح یا unlimited باشد.');
            }
            $change['limit_panel'] = $capacity;
        }

        $before = self::features($current);
        $after = $before;
        if (isset($post['features'])) {
            if (!is_array($post['features']) || array_diff_key($post['features'], self::FEATURES) !== []) {
                throw new InvalidArgumentException('قابلیت انتخاب‌شده معتبر نیست.');
            }
            foreach ($post['features'] as $name => $value) {
                if ($value === '') {
                    unset($after[$name]);
                } elseif ($value === '0' || $value === '1') {
                    if ((string) ($before[$name] ?? '') !== $value) {
                        $after[$name] = $value;
                    }
                } else {
                    throw new InvalidArgumentException('وضعیت قابلیت معتبر نیست.');
                }
            }
        }
        if (isset($post['connection_policy'])) {
            $policy = $post['connection_policy'];
            if (!is_array($policy) || !ConnectionPolicy::supported($current) || !array_key_exists('shop_features', $current)
                || array_diff(array_keys($policy), ['guard', 'mode', 'cooldown', 'custom_limit']) !== []) {
                throw new InvalidArgumentException('تنظیمات اتصال برای این موقعیت معتبر نیست.');
            }
            $notice = ConnectionPolicy::notification($current);
            if (isset($policy['guard'])) {
                $guard = $policy['guard'];
                if (!is_string($guard) || !isset(self::IP_GUARD[$guard]) || !array_key_exists('ip_limit_guard', $current)) {
                    throw new InvalidArgumentException('وضعیت پایش محدودیت IP معتبر نیست.');
                }
                if ($guard !== ($current['ip_limit_guard'] ?? 'offipguard')) {
                    $change['ip_limit_guard'] = $guard;
                }
            }
            $mode = $policy['mode'] ?? $notice['mode'];
            if (!is_string($mode) || !isset(ConnectionPolicy::NOTICE_MODES[$mode])) {
                throw new InvalidArgumentException('شیوهٔ اعلان تغییر اتصال معتبر نیست.');
            }
            if ($mode !== $notice['mode'] || isset($change['ip_limit_guard'])) {
                $after['ip_notice_mode'] = $mode;
                $after['ip_notice_revision'] = bin2hex(random_bytes(8));
            }
            if (isset($policy['cooldown'])) {
                $cooldown = self::connectionNumber($policy['cooldown'], ConnectionPolicy::MAX_COOLDOWN, 'فاصلهٔ اعلان‌ها');
                if ($cooldown !== $notice['cooldown']) {
                    $after['ip_notice_cooldown'] = $cooldown;
                }
            }
            if (isset($policy['custom_limit'])) {
                if (!ConnectionPolicy::supportsCustomLimit($current)) {
                    throw new InvalidArgumentException('این موقعیت از محدودیت IP سرویس دلخواه پشتیبانی نمی‌کند.');
                }
                $limit = self::connectionNumber($policy['custom_limit'], ConnectionPolicy::MAX_CUSTOM_LIMIT, 'سقف IP سرویس دلخواه');
                if ($limit !== ConnectionPolicy::customIpLimit($current)) {
                    $after['custom_ip_limit'] = $limit;
                }
            }
        }
        if ($before !== $after) {
            $change['shop_features'] = json_encode($after, JSON_THROW_ON_ERROR);
        }

        $pricing = $post['pricing'] ?? [];
        if (!is_array($pricing) || array_diff_key($pricing, self::ROLE_FIELDS) !== []) {
            throw new InvalidArgumentException('فرم قیمت‌گذاری معتبر نیست.');
        }
        foreach ($pricing as $field => $roles) {
            if (!is_array($roles) || array_keys($roles) !== array_keys(PanelSettings::ROLES) || !array_key_exists($field, $current)) {
                throw new InvalidArgumentException('قیمت‌های گروه‌های کاربری ناقص‌اند.');
            }
            $old = PanelSettings::roleAmounts($current[$field]);
            $new = [];
            foreach ($roles as $role => $raw) {
                $value = is_string($raw) ? ServiceSearch::asciiDigits(trim($raw)) : '';
                if (!preg_match('/\A[0-9]{1,9}\z/', $value)) {
                    throw new InvalidArgumentException('مقدار «' . self::ROLE_FIELDS[$field] . '» باید عدد صحیح باشد.');
                }
                $new[$role] = (int) $value;
            }
            if ($old !== $new) {
                $change[$field] = json_encode($new, JSON_THROW_ON_ERROR);
            }
        }
        foreach ([['mainvolume', 'maxvolume'], ['maintime', 'maxtime']] as [$min, $max]) {
            if (isset($change[$min]) || isset($change[$max])) {
                $minimum = PanelSettings::roleAmounts($change[$min] ?? $current[$min]);
                $maximum = PanelSettings::roleAmounts($change[$max] ?? $current[$max]);
                foreach ($minimum as $role => $value) {
                    if ($value > $maximum[$role]) {
                        throw new InvalidArgumentException('حداقل حجم یا مدت از حداکثر آن بیشتر است.');
                    }
                }
            }
        }
        if (array_key_exists('rebecca_service_id', $current) && $current['type'] === 'rebecca') {
            $service = $post['rebecca_service_id'] ?? null;
            if (is_string($service) && $service !== (string) $current['rebecca_service_id']) {
                $service = ServiceSearch::asciiDigits(trim($service));
                if ($service !== '' && $service !== 'auto' && ServiceSearch::numericId($service) === null) {
                    throw new InvalidArgumentException('شناسهٔ سرویس پیش‌فرض ربکا معتبر نیست.');
                }
                $change['rebecca_service_id'] = $service;
            }
        }
        foreach (array_intersect_key(self::CREDENTIALS, $current) as $field => $label) {
            $value = $post[$field] ?? '';
            if ($value === '') {
                continue;
            }
            if (!is_string($value) || trim($value) === '' || strlen($value) > ($field === 'password_panel' ? 200 : 500)
                || preg_match('/[[:cntrl:]]/', $value)) {
                throw new InvalidArgumentException('مقدار «' . $label . '» معتبر نیست.');
            }
            $change[$field] = $value;
        }
        $username = $post['username_panel'] ?? '';
        if ($username !== '' && array_key_exists('username_panel', $current)) {
            if (!is_string($username) || trim($username) === '' || strlen($username) > 200 || preg_match('/[[:cntrl:]]/', $username)) {
                throw new InvalidArgumentException('نام کاربری اتصال معتبر نیست.');
            }
            if ($username !== $current['username_panel']) {
                $change['username_panel'] = $username;
            }
        }
        $url = $post['url_panel'] ?? '';
        if ($url !== '') {
            if (!is_string($url)) {
                throw new InvalidArgumentException('نشانی اتصال معتبر نیست.');
            }
            $url = self::url($url);
            $previous = rtrim((string) ($current['url_panel'] ?? ''), '/');
            if ($url !== $previous) {
                foreach (self::CREDENTIALS as $field => $label) {
                    if (!empty($current[$field]) && !isset($change[$field])) {
                        throw new InvalidArgumentException('برای تغییر نشانی، «' . $label . '» را دوباره وارد کنید.');
                    }
                }
                $change['url_panel'] = $url;
            }
        }
        return $change;
    }

    public static function features(array $panel): array
    {
        $decoded = json_decode((string) ($panel['shop_features'] ?? ''), true);
        return is_array($decoded) ? $decoded : [];
    }

    private static function connectionNumber(mixed $raw, int $max, string $label): int
    {
        $value = is_string($raw) ? ServiceSearch::asciiDigits(trim($raw)) : '';
        if (!preg_match('/\A[0-9]{1,4}\z/', $value) || (int) $value > $max) {
            throw new InvalidArgumentException("«{$label}» باید عددی از ۰ تا $max باشد.");
        }
        return (int) $value;
    }

    public static function registerRebecca(PDO $pdo, array $input, array $admin): int
    {
        $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
        $url = is_string($input['url'] ?? null) ? rtrim(trim($input['url']), '/') : '';
        $key = is_string($input['api_key'] ?? null) ? trim($input['api_key']) : '';
        if ($name === '' || mb_strlen($name) > 80 || preg_match('/[<>\x00-\x1f]/u', $name)) {
            throw new InvalidArgumentException('یک نام موقعیت معتبر وارد کنید.');
        }
        $url = self::url($url);
        if ($key === '' || strlen($key) > 500 || preg_match('/[[:cntrl:]]/', $key)) {
            throw new InvalidArgumentException('کلید API معتبر نیست.');
        }
        if (empty(Rebecca::rebeccaTestConnection($url, $key, true)['status'])) {
            throw new InvalidArgumentException('اتصال به ربکا تأیید نشد. نشانی و کلید API را بررسی کنید.');
        }
        $id = Store::tx($pdo, static function () use ($pdo, $name, $url, $key, $admin): int {
            PanelConfirmation::requireCurrent($pdo, $admin);
            $pdo->query('SELECT id FROM marzban_panel ORDER BY id FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN);
            $duplicate = $pdo->prepare('SELECT 1 FROM marzban_panel WHERE name_panel = ? LIMIT 1');
            $duplicate->execute([$name]);
            if ($duplicate->fetchColumn() !== false) {
                throw new InvalidArgumentException('نام موقعیت قبلاً ثبت شده است.');
            }
            $code = bin2hex(random_bytes(6));
            $zero = '{"f":"0","n":"0","n2":"0"}';
            $min = '{"f":"1","n":"1","n2":"1"}';
            $max = '{"f":"1000","n":"1000","n2":"1000"}';
            $pdo->prepare("INSERT INTO marzban_panel (code_panel,name_panel,type,status,url_panel,api_key,linksubx,
                on_hold_test,TestAccount,limit_panel, MethodUsername, Methodextend, status_extend, sublink, config, agent, inboundstatus,
                time_usertest, val_usertest, priceextravolume, priceextratime, pricecustomvolume, pricecustomtime,
                mainvolume,maxvolume,maintime,maxtime,customvolume,shop_features,
                namecustom,changeloc,inboundid,conecton,subvip,rebecca_service_id)
                VALUES (?,?, 'rebecca', 'disable', ?,?,?,'1','OFFTestAccount','unlimited',
                    'آیدی عددی + حروف و عدد رندوم','ریست حجم و زمان','on_extend','onsublink','offconfig','all','offinbounddisable',
                    '1','100',?,?,?,?,?,?,?,?,?,?,'none','offchangeloc','1','offconecton','offsubvip','auto')")
                ->execute([$code, $name, $url, $key, $url, $zero, $zero, $zero, $zero, $min, $max, $min, $max, $zero,
                    PanelFeatures::panel_features_new_panel_defaults_json()]);
            $id = (int) $pdo->lastInsertId();
            ActivityHistory::recordAdminSettings($pdo, (string) $admin['id_admin'], 'provider:' . $code, [
                'name_panel' => ['label' => 'موقعیت ربکا', 'before' => null, 'after' => $name],
            ]);
            return $id;
        });
        self::clearCache();
        return $id;
    }

    private static function url(string $url): string
    {
        $url = rtrim(trim($url), '/');
        $uri = parse_url($url);
        if (!is_array($uri) || ($uri['scheme'] ?? '') !== 'https' || empty($uri['host']) || strlen($url) > 500
            || array_intersect(['user','pass','query','fragment'], array_keys($uri)) !== [] || !filter_var($url, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException('نشانی پایهٔ HTTPS موقعیت معتبر نیست.');
        }
        return $url;
    }

    private static function clearCache(): void
    {
        try {
            SelectCache::clearSelectCache('marzban_panel');
            SelectCache::faoxima_bust_bot_selectcache('marzban_panel');
        } catch (\Throwable $exception) {
            error_log('[panel provider cache] ' . $exception::class);
        }
    }
}
