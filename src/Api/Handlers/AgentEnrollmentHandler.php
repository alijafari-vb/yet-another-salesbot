<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers;

use DomainException;
use Faoxima\Orders\Checkout\AgentServices;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Api\Runtime\Db;
use Faoxima\Api\Runtime\MainAgentEnrollment;
use Faoxima\Api\Runtime\Response;

final class AgentEnrollmentHandler extends BaseHandler
{
    public function handle(): void
    {
        if ($this->data['actions'] === 'agent_services') {
            $this->requireMethod('POST');
            header('Cache-Control: private, no-store');
            $input = $this->data;
            unset($input['actions']);
            try {
                $db = Db::pdo();
                $botOps = ['connect', 'bot-rotate', 'bot-suspend', 'bot-restore', 'bot-disconnect'];
                if (in_array($input['operation'] ?? null, $botOps, true)) {
                    $result = ['shop' => \Faoxima\Telegram\Runtime\SellerBotConnection::dispatch(
                        $db, (string) $this->user['id'], $input)];
                } else {
                    $result = AgentServices::dispatch($db, $input, fn ($params) =>
                        Store::tx($db, fn () => AgentServices::run($db, (string) $this->user['id'], $params)));
                }
            } catch (DomainException) {
                Response::fail(409, 'سطح، اعتبار یا وضعیت سفارش را بررسی کنید.');
            }
            Response::ok($result);
            return;
        }
        $apply = $this->data['actions'] === 'agent_apply';
        $this->requireMethod($apply ? 'POST' : 'GET');
        header('Cache-Control: private, no-store');
        $keys = $apply ? ['actions', 'terms', 'fee', 'description'] : ['actions'];
        if (count($this->data) !== count($keys)) Response::badRequest();
        foreach ($keys as $key) {
            if (!is_string($this->data[$key] ?? null)) Response::badRequest();
        }
        if ($apply && (!preg_match('/^[a-f0-9]{64}$/D', $this->data['terms'])
            || !preg_match('/^[0-9]{1,10}$/D', $this->data['fee'])
            || trim($this->data['description']) === '' || mb_strlen($this->data['description']) > 500)) {
            Response::badRequest();
        }
        try {
            $result = MainAgentEnrollment::miniApp(Db::pdo(), (string) $this->user['id'], $apply, $this->data);
        } catch (DomainException) {
            Response::fail(409, 'وضعیت درخواست و هزینه را دوباره بررسی کنید.');
        }
        Response::ok($result);
    }
}
