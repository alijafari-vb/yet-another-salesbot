<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use DomainException;
use PDO;

/** Versioned settings for the 3.2 rules and localPolicy workspaces. */
final class StorePolicy
{
    public const ROWS = [
        'wallet'=>['کیف پول مشتری','مانده و گردش'],
        'deposit'=>['شارژ توسط مشتری','ساخت درخواست جدید'],
        'spend'=>['پرداخت از کیف','خرید و تمدید'],
        'card'=>['کارت‌به‌کارت (تأیید دستی)','واریز و ارسال رسید'],
        'online'=>['کارت‌به‌کارت (تأیید فوری)','تطبیق خودکار واریز'],
        'crypto'=>['رمزارز','USDT و TRX'],
        'web'=>['فروش در فروشگاه مشترک','حفظ سوابق هنگام توقف'],
        'channel'=>['الزام عضویت','یک کانال تلگرام'],
        'phone'=>['الزام تأیید شماره','تلگرام · شمارهٔ مالک'],
        'trial'=>['تست رایگان','هزینه با فروشنده'],
        'bulk'=>['خرید چندتایی','محدود به موجودی واقعی'],
        'transfer'=>['انتقال مالکیت','با پذیرش گیرنده'],
        'extra'=>['افزایش حجم و زمان','مشروط به پشتیبانی پنل'],
        'reserve'=>['رزرو تمدید','برای دورهٔ بعد'],
        'pause'=>['توقف و ادامه','مطابق نوع اشتراک'],
        'rotate'=>['تعویض لینک','ابطال لینک قبلی'],
        'changes'=>['اصلاح کیف مشتری','نقش مالی مجاز'],
    ];
    public const LOCAL = ['deposit','card','trial','bulk','transfer','extra','reserve','pause','rotate'];
    private const LABELS = ['inherit'=>'ارث‌بری','on'=>'فعال','off'=>'خاموش'];

    public static function schema(): string
    {
        // Companion records preserve the existing card history and work on upgrades without ALTER.
        return "CREATE TABLE IF NOT EXISTS checkout_policy_document (
            proof BINARY(32) PRIMARY KEY, settings MEDIUMTEXT NOT NULL,
            expires_at BIGINT UNSIGNED NULL, KEY pending (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    }

    private static function document(PDO $db, ?string $proof, bool $pending = false): array
    {
        if ($proof === null) return [];
        $condition = $pending ? 'expires_at>UNIX_TIMESTAMP() FOR UPDATE' : 'expires_at IS NULL LOCK IN SHARE MODE';
        $query = $db->prepare("SELECT settings FROM checkout_policy_document WHERE proof=? AND $condition");
        $query->execute([$proof]);
        $raw = $query->fetchColumn();
        if ($raw === false) {
            if ($pending) throw new DomainException();
            return []; // Revisions issued by the previous card-only release.
        }
        return json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    }

    public static function stage(PDO $db, string $proof, array $settings): void
    {
        $db->prepare('INSERT INTO checkout_policy_document VALUES (?,?,UNIX_TIMESTAMP()+300)')
            ->execute([$proof,json_encode($settings, JSON_THROW_ON_ERROR)]);
    }

    public static function publish(PDO $db, string $proof): void
    {
        self::document($db,$proof,true);
        $save = $db->prepare('UPDATE checkout_policy_document SET expires_at=NULL WHERE proof=? AND expires_at>UNIX_TIMESTAMP()');
        $save->execute([$proof]);
        if (!$save->rowCount()) throw new DomainException();
    }

    public static function central(PDO $db, array $row): array
    {
        $base = array_fill_keys(array_keys(self::ROWS),'on');
        $main = ['phone'=>'off','channel'=>'off'] + $base;
        $rules = self::document($db,$row['proof'] ?? null);
        return $rules + ['main'=>$main,'default'=>['online'=>'off','crypto'=>'off','card'=>$row['card_mode']] + $main];
    }

    public static function local(PDO $db, array $row): array
    {
        return self::document($db,$row['proof'] ?? null) + ['card'=>$row['card_mode']] + array_fill_keys(self::LOCAL,'inherit');
    }

    public static function ceiling(array $rules, string $scope): array
    {
        if ($scope === 'main') return $rules['main'];
        $overrides = array_filter($rules[$scope] ?? [], static fn ($value) => $value !== 'inherit');
        return $overrides + $rules['default'];
    }

    public static function flags(array $ceiling, array $local = []): array
    {
        foreach ($ceiling as $key=>$value) {
            $ceiling[$key] = $value === 'on' && ($local[$key] ?? null) !== 'off';
        }
        return $ceiling;
    }

    /** Caller passes the authenticated channel's tenant and classification, never a request scope. */
    public static function effective(PDO $db, int $shop, bool $reseller): array
    {
        $local = $reseller ? self::local($db,SellerLocalPolicy::latest($db,$shop)) : [];
        $rules = self::central($db,ResellerCardPolicy::current($db));
        return self::flags(self::ceiling($rules,$reseller ? 'shop:'.$shop : 'main'),$local);
    }

    public static function walletOnly(PDO $db, string $invoice): bool
    {
        $read = $db->prepare('SELECT 1 FROM checkout_wallet_only WHERE invoice_id=UNHEX(?)');
        $read->execute([$invoice]);
        return (bool)$read->fetchColumn();
    }

    public static function modes(string $scope): array
    {
        if ($scope === 'local') return ['inherit','off'];
        return str_starts_with($scope,'shop:') ? ['inherit','on','off'] : ['on','off'];
    }

    public static function valid(array $values, string $scope): bool
    {
        if (!$values) return false;
        foreach ($values as $field=>$mode) {
            if (!is_string($field) || !str_starts_with($field,'set3_')) return false;
            $key = substr($field,5);
            if (!isset(self::ROWS[$key]) || ($scope === 'local' && !in_array($key,self::LOCAL,true))
                || !in_array($mode,self::modes($scope),true)) return false;
        }
        return true;
    }

    public static function change(array $old, array $values, string $scope, array $ceiling = []): array
    {
        if (!self::valid($values,$scope)) throw new DomainException();
        $delta = [];
        foreach (self::ROWS as $key=>[$title]) {
            $next = $values['set3_'.$key] ?? null;
            if ($next === null) continue;
            if ($scope === 'local' && $ceiling[$key] !== 'on') throw new DomainException();
            if ($next === $old[$key]) continue;
            $old[$key] = $next;
            $delta[] = ['label'=>$title,'value'=>self::LABELS[$next]];
        }
        if (!$delta) throw new DomainException();
        return [$old,$delta];
    }

    public static function model(string $scope, string $brand, string $revision, array $settings, array $rules,
        array $local, bool $bank, array $shops = [], bool $telegram = false, string $shopScope = ''): array
    {
        $owner = $scope === 'local';
        $target = $owner ? $shopScope : $scope;
        $ceiling = self::ceiling($rules,$target);
        $effective = self::flags($ceiling,$local);
        $inherited = self::flags($owner ? $ceiling : $rules['default']);
        $source = ($rules[$target]['deposit'] ?? 'inherit') === 'inherit' || $target === 'default'
            ? 'پیش‌فرض مرکز' : 'استثنای '.$brand;
        $policy = compact('scope','shops','effective','brand','bank','inherited','source');
        $policy['localOff'] = array_keys($local,'off',true);
        $states = $inputs = [];
        $hidden = $owner ? [57,91,94] : [7,19,112,114,148,151,152];
        if ($owner && !$telegram) $hidden[] = 98;
        foreach ($hidden as $slot) $states['n'.$slot] = ['hidden'=>true];
        $values = $owner ? ['t1'=>'تنظیمات مرکز، سقف اختیار این فروشگاه است.','t2'=>'اختیارهای '.$brand,
            't21'=>'وضعیت مؤثر '.$brand,'t31'=>'کارت و پشتیبانی'] : ['t40'=>'وضعیت مؤثر '.$brand];
        $options = array_map(static fn ($id)=>['id'=>$id,'label'=>self::LABELS[$id]],self::modes($scope));
        $index = $owner ? 3 : 6;
        foreach ($owner ? self::LOCAL : array_keys(self::ROWS) as $key) {
            $value = $settings[$key];
            [$values['t'.$index],$values['t'.($index+1)]] = self::ROWS[$key];
            $index += 2;
            $inputs['set3_'.$key] = ['value'=>$value,'options'=>$options,'disabled'=>$owner && !$inherited[$key]];
        }
        $card = $bank && $effective['card'];
        $deposit = $effective['wallet'] && $effective['deposit'] && ($card || $effective['online'] || $effective['crypto']);
        ++$index; // Skip the effective-status heading.
        $status = [$deposit,$effective['wallet'] && $effective['spend'],$effective['online'],$effective['crypto'],$card];
        foreach ($status as $i=>$active) {
            $values['t'.($index+$i)] = $active ? 'فعال' : ($i ? 'بسته' : 'غیرفعال');
            if (!$active) $states['n'.(($owner ? 68 : 125)+4*$i)] = ['tone'=>'gold'];
        }
        foreach (['channel','phone'] as $i=>$key) {
            $values['t'.($index+5+$i)] = $effective[$key] ? 'الزامی' : 'اختیاری';
        }
        $actions = [($owner ? 'n59' : 'n116')=>['kind'=>'review','id'=>$revision]];
        if ($owner && $telegram) $actions['n99'] = ['kind'=>'open','route'=>'owner/bank'];
        return ['route'=>$owner ? SellerLocalPolicy::ROUTE : ResellerCardPolicy::ROUTE,'layout'=>'v32']
            + compact('policy','states','actions','values','inputs');
    }
}
