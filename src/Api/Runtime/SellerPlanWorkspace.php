<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

use DomainException;
use Faoxima\Orders\Checkout\SellerPlans;
use InvalidArgumentException;
use PDO;

/** Maps only the owner's retail fields to the authoritative versioned plan catalog. */
final class SellerPlanWorkspace
{
    public const PRODUCTS = 'owner/products';
    public const EDITOR = 'owner/editor';
    private const OPERATIONS = [
        'n23'=>['savePlan','save','ذخیرهٔ پلن'],
        'n26'=>['clone','clone','تکثیر به‌صورت متوقف'],
        'n27'=>['stopPlan','toggle','توقف عرضه'],
        'n29'=>['reorder','up','بالاتر'],
        'n30'=>['reorder','down','پایین‌تر'],
        'archive'=>['archive','archive','بایگانی پلن'],
    ];

    public static function handle(PDO $db, string $name, array $channel, string $actor, array $data): array
    {
        $route = $data['route'] ?? null;
        $context = $data['context'] ?? null;
        $phase = $data['phase'] ?? null;
        if ($route === self::PRODUCTS && $phase === 'read' && $context === [] && count($data) === 3) {
            return self::products(SellerPlans::handle($db,$name,$channel,$actor,['planAction'=>'list'],true));
        }
        if ($route !== self::EDITOR || !is_array($context) || count($context) !== 1 ||
            !is_string($id = $context['id'] ?? null)) throw new InvalidArgumentException();
        if ($phase === 'read' && count($data) === 3) {
            return self::editor(SellerPlans::handle($db,$name,$channel,$actor,['planAction'=>'list'],true), $id);
        }
        $ref = $data['reference'] ?? null;
        if (!is_string($ref) || !preg_match('/\A[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}\z/', $ref)) {
            throw new InvalidArgumentException();
        }
        // Separate purpose and scope for a short-lived review. No raw credentials in tokens.
        $scope = json_encode(['yasb-plan-review-v1',$name,$channel['sellerId'],$actor,$id,$ref], JSON_THROW_ON_ERROR);
        $key = hash_hmac('sha256',$scope,$channel['botToken'],true);
        if ($phase === 'commit' && count($data) === 5 && is_string($data['token'] ?? null)) {
            $parts = explode('.', $data['token']);
            if (count($parts) !== 2 || !hash_equals(hash_hmac('sha256',$parts[0],$key), $parts[1])) throw new DomainException();
            [$until,$change] = json_decode(base64_decode($parts[0],true),true,5,JSON_THROW_ON_ERROR);
            if ($until <= time()) throw new DomainException();
            // The domain locks the catalog and compares the reviewed version before every write.
            $next = SellerPlans::handle($db,$name,$channel,$actor,$change,true);
            return ['route'=>self::EDITOR,'message'=>'تغییر پلن ثبت شد.','version'=>$next['version']];
        }
        if ($phase !== 'review' || count($data) !== 8 || !is_string($slot = $data['slot'] ?? null)
            || !isset(self::OPERATIONS[$slot]) || !is_array($values = $data['values'] ?? null)) throw new InvalidArgumentException();
        [$intent,$op,$label] = self::OPERATIONS[$slot];
        if (($data['intent'] ?? null) !== $intent) throw new InvalidArgumentException();
        $state = SellerPlans::handle($db,$name,$channel,$actor,['planAction'=>'list'],true);
        $model = self::editor($state,$id);
        if (($data['id'] ?? null) !== $state['version'] || !isset($model['actions'][$slot])) throw new DomainException();
        $change = ['planAction'=>$op,'version'=>$state['version'],'id'=>$id];
        $info = $model['plan'];
        $item = $info['item'];
        $summary = [['label'=>'عملیات','value'=>$op === 'toggle' && !$item['enabled'] ? 'ازسرگیری عرضه' : $label]];
        if ($op === 'save') {
            if (count($values) !== 3) throw new InvalidArgumentException();
            foreach (['vol'=>'gb','days'=>'days','sale'=>'price'] as $field=>$target) {
                $v = $values[$field] ?? null;
                if (!is_int($v) || $v < 1 || $v > 99999999999) throw new InvalidArgumentException();
                $change[$target] = $v;
            }
            $match = null;
            foreach ($state['rates'] as $rate) {
                if ($rate['gb'] === $change['gb'] && $rate['days'] === $change['days']) $match = $rate;
            }
            if (!$match || $change['price'] < max($match['cost'],$match['renew'] ?? 0)) throw new DomainException();
            if ($item) $summary[] = ['label'=>'پلن فعلی','value'=>self::title($item).' · '.self::money($item['price'])];
            $item = $match + ['price'=>$change['price'],'renewPrice'=>$change['price']];
        } elseif ($values !== []) throw new InvalidArgumentException();
        $summary[] = ['label'=>'پلن','value'=>self::title($item)];
        $summary[] = ['label'=>'فروش','value'=>self::money($item['price'])];
        if (isset($item['cost'])) $summary[] = ['label'=>'هزینهٔ امروز','value'=>self::money($item['cost'])];
        if (isset($item['renew'])) $summary[] = ['label'=>'تمدید · فروش / هزینه','value'=>
            self::money($item['renewPrice']).' / '.self::money($item['renew'])];
        $body = base64_encode(json_encode([time()+300,$change],JSON_THROW_ON_ERROR));
        return ['route'=>self::EDITOR,'token'=>$body.'.'.hash_hmac('sha256',$body,$key),'summary'=>$summary];
    }

    private static function digits(string $text): string
    {
        return strtr($text,['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹']);
    }

    private static function money(int $value): string
    {
        return self::digits(number_format($value,0,'.','٬')).' تومان';
    }

    private static function title(array $item): string
    {
        return isset($item['gb']) ? self::digits($item['gb'].' گیگابایت · '.$item['days'].' روزه') : 'مسیر ناموجود';
    }

    private static function products(array $state): array
    {
        $rows = [];
        foreach ($state['items'] as $item) {
            $status = $item['active'] ? 'فعال' : ($item['enabled'] ? 'عرضه ناممکن' : 'متوقف');
            $rows[] = ['values'=>['t1'=>self::title($item),
                't2'=>$status.(isset($item['cost']) ? ' · هزینه '.self::money($item['cost']) : ''),
                't3'=>self::money($item['price'])],
                'actions'=>['n9'=>['kind'=>'open','route'=>self::EDITOR,'id'=>$item['id']]]];
        }
        $create = count($rows)<50 && $state['rates'] ? ['kind'=>'open','route'=>self::EDITOR,'id'=>''] : null;
        return ['route'=>self::PRODUCTS,'layout'=>'v32','repeat'=>['n9'=>$rows,'n15'=>[],'n21'=>[],'n27'=>[]],
            'actions'=>['n5'=>$create],'message'=>$rows ? '' : ($create ? 'هنوز پلنی تعریف نشده است.' : 'نرخ قابل عرضه‌ای وجود ندارد.')];
    }

    private static function editor(array $state, string $id): array
    {
        $index = array_search($id,array_column($state['items'],'id'),true);
        $adding = $id === '';
        $count = count($state['items']);
        if ($adding ? ($count >= 50 || !$state['rates']) : $index === false) throw new DomainException();
        $item = $adding ? null : $state['items'][$index];
        $actions = [];
        foreach (self::OPERATIONS as $slot=>[$intent,$op]) {
            if (($adding && $op !== 'save') || ($op === 'clone' && $count >= 50)
                || ($op === 'up' && !$index) || ($op === 'down' && $index === $count-1)) continue;
            $actions[$slot] = ['kind'=>'review','id'=>$state['version']];
        }
        $inputs = [];
        foreach (['vol'=>'gb','days'=>'days','sale'=>'price'] as $field=>$source) {
            $inputs[$field] = ['integer'=>true,'min'=>1,'max'=>99999999999,'value'=>$item[$source] ?? '','maxLength'=>16];
        }
        return ['route'=>self::EDITOR,'layout'=>'v32','actions'=>$actions,'inputs'=>$inputs,
            'states'=>['n24'=>['hidden'=>$adding]],'plan'=>['rates'=>$state['rates'],'item'=>$item]];
    }
}
