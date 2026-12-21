<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Runtime;

use DomainException;
use Faoxima\Orders\Checkout\SellerPlans;
use PDO;

final class PlanConversation
{
    public static function action(array $update, array $channel): ?array
    {
        $message = $update['message'] ?? [];
        if (($message['text'] ?? '') === '/plans') return ['list', 0, ''];
        $callback = $update['callback_query']['data'] ?? '';
        if (is_string($callback) && preg_match('/\Aplans:(list|edit|add|up|down|toggle|archive|confirm|clone):([0-9]{1,2})(?::([a-f0-9]{16}))?\z/', $callback, $m)) {
            return [$m[1], (int) $m[2], $m[3] ?? ''];
        }
        if (is_string($callback) && preg_match('/\Aplans:(add|edit)OK:([0-9]{1,2}):([a-f0-9]{16}):([0-9]{1,11}):([0-9]{1,4}):([0-9]{1,11})\z/', $callback, $m)) {
            return [$m[1] . 'Save', (int) $m[2], $m[3], "$m[4] $m[5] $m[6]", true];
        }
        $reply = $message['reply_to_message'] ?? [];
        if (($reply['from']['id'] ?? null) === (int) explode(':', $channel['botToken'])[0]
            && is_string($reply['text'] ?? null) && is_string($message['text'] ?? null)
            && preg_match('/\nplan-(add|edit)-([0-9]{1,2})-([a-f0-9]{16})\z/', $reply['text'], $m)) {
            return [$m[1] . 'Save', (int) $m[2], $m[3], $message['text']];
        }
        return null;
    }

    public static function reply(PDO $db, string $name, array $channel, int $actor, array $action): array
    {
        [$op, $i, $version] = $action;
        $call = static fn ($data) => SellerPlans::handle($db, $name, $channel, (string) $actor, $data);
        $button = static fn ($text, $data) => ['text' => $text, 'callback_data' => 'plans:' . $data];
        try {
            $state = $call(['planAction' => 'list']);
            $item = $state['items'][$i] ?? null;
            if ($op !== 'list') {
                if ($state['version'] !== $version || (!$item && !str_starts_with($op, 'add'))) throw new DomainException();
                if ($op === 'add' || $op === 'edit') {
                    $text = "حجم به گیگ، روز و قیمت فروش به تومان را با فاصله پاسخ دهید.\nهزینهٔ خرید و تمدید به تومان";
                    foreach (array_slice($state['rates'], 0, 35) as $rate) {
                        $text .= "\n{$rate['gb']} گیگ · {$rate['days']} روز · {$rate['cost']} / " . ($rate['renew'] ?? 'ندارد');
                    }
                    return [$text . "\nplan-$op-$i-$version", ['force_reply' => true, 'input_field_placeholder' => '10 30 90000']];
                }
                if ($op === 'archive') {
                    return ['پلن از فروش و تمدید خارج شود؟ سفارش‌های قبلی حفظ می‌شوند.',
                        ['inline_keyboard' => [[$button('بایگانی', "confirm:$i:$version"), $button('بازگشت', "list:$i")]]]];
                }
                $data = ['id' => $item['id'] ?? '', 'version' => $version];
                if (isset($action[3])) {
                    $input = strtr(trim($action[3]), array_combine(mb_str_split('۰۱۲۳۴۵۶۷۸۹'), str_split('0123456789')));
                    if (!preg_match('/\A([0-9]+)\s+([0-9]+)\s+([0-9]+)\z/', $input, $m)) throw new DomainException();
                    if ($op === 'addSave') $data['id'] = '';
                    $data += ['gb' => (int) $m[1], 'days' => (int) $m[2], 'price' => (int) $m[3]];
                    if (empty($action[4])) {
                        foreach ($state['rates'] as $rate) {
                            if ($rate['gb'] !== $data['gb'] || $rate['days'] !== $data['days']) continue;
                            $price = $data['price'];
                            if ($price < 1 || $price > 99999999999) throw new DomainException();
                            $text = "{$rate['gb']} گیگ · {$rate['days']} روز · فروش $price تومان";
                            foreach (['cost' => 'خرید', 'renew' => 'تمدید'] as $key => $label) {
                                if (!isset($rate[$key])) continue;
                                $delta = $price - $rate[$key];
                                $text .= "\nهزینهٔ $label {$rate[$key]} · " . ($delta < 0 ? 'زیان ' : 'سود ') . abs($delta);
                            }
                            $kind = $data['id'] === '' ? 'add' : 'edit';
                            $row = [$button('بازگشت', "list:$i")];
                            if ($price >= max($rate['cost'], $rate['renew'] ?? 0)) {
                                $row[] = $button('ذخیره پلن', "{$kind}OK:$i:$version:{$rate['gb']}:{$rate['days']}:$price");
                            } else $text .= "\nقیمت کمتر از هزینه است. قیمت تازه را در پاسخ به پیام قبلی بفرستید.";
                            return [$text, ['inline_keyboard' => [$row]]];
                        }
                        throw new DomainException();
                    }
                    $op = 'save';
                }
                $state = $call($data + ['planAction' => $op === 'confirm' ? 'archive' : $op]);
                if ($op === 'clone' || !$data['id']) $i = count($state['items']) - 1;
                if ($op === 'up') --$i;
                if ($op === 'down') ++$i;
            }
            $count = count($state['items']);
            $i = max(0, min($count - 1, $i));
            $suffix = ":$i:" . $state['version'];
            $rows = [];
            $text = 'مدیریت پلن‌ها';
            if ($count) {
                $item = $state['items'][$i];
                $text .= ' · ' . ($i + 1) . " از $count\n" . ($item['active'] ? 'فعال' : 'متوقف');
                $text .= isset($item['cost']) ? " · {$item['gb']} گیگ · {$item['days']} روز\nفروش {$item['price']} · هزینه {$item['cost']} · سود "
                    . ($item['price'] - $item['cost']) . ' تومان' : ' · مسیر مجاز در دسترس نیست';
                if (isset($item['renew'])) $text .= "\nتمدید {$item['renewPrice']} · هزینه {$item['renew']} · سود " . ($item['renewPrice'] - $item['renew']);
                $rows[] = [$button('ویرایش', "edit$suffix"), $button('کپی غیرفعال', "clone$suffix"),
                    $button($item['enabled'] ? 'توقف' : 'فعال‌سازی', "toggle$suffix")];
                $move = [$button('بایگانی', "archive$suffix")];
                if ($i) $move[] = $button('بالاتر', "up$suffix");
                if ($i + 1 < $count) $move[] = $button('پایین‌تر', "down$suffix");
                $rows[] = $move;
                if ($count > 1) $rows[] = [$button('قبلی', 'list:' . (($i + $count - 1) % $count)),
                    $button('بعدی', 'list:' . (($i + 1) % $count))];
            }
            $rows[] = [$button('پلن جدید', "add$suffix")];
            return [$text, ['inline_keyboard' => $rows]];
        } catch (DomainException) {
            return ['پلن ذخیره نشد. فهرست، حجم، روز و حداقل قیمت را دوباره بررسی کنید.',
                ['inline_keyboard' => [[$button('فهرست تازه', 'list:0')]]]];
        }
    }
}
