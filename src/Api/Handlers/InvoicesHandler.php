<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers;

use Faoxima\Services\Subscriptions\ServiceSearch;
use PDOException;

final class InvoicesHandler extends \Faoxima\Api\Handlers\BaseHandler
{
    public function handle(): void
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($method !== 'POST') {
            $this->requireMethod('GET');
        }
        $db = \Faoxima\Api\Runtime\Db::pdo();
        $limit = \Faoxima\Api\Runtime\Input::intRange($this->data, 'limit', 1, 10, 10);
        $page = \Faoxima\Api\Runtime\Input::intRange($this->data, 'page', 1, 100000, 1);
        $search = \Faoxima\Api\Runtime\Input::nullableString($this->data, 'q');
        $all = ($this->data['scope'] ?? '') === 'all';
        $canSearchAll = (bool) \Faoxima\Api\Runtime\Db::fetchScalar(
            "SELECT 1 FROM admin WHERE id_admin = :id AND rule = 'administrator' LIMIT 1",
            [':id' => $this->user['id']]
        );
        if ($all && !$canSearchAll) {
            \Faoxima\Api\Runtime\Response::forbidden();
        }
        if (($all && $search === null) || ($search !== null && $method !== 'POST' && \Faoxima\Services\Subscriptions\ServiceSearch::isPrivate($search))) {
            \Faoxima\Api\Runtime\Response::badRequest('عبارت جستجو را از فرم اشتراک‌ها بفرستید.');
        }
        $where = $all ? \Faoxima\Services\Subscriptions\ServiceSearch::ADMIN_STATUS : 'id_user = :user_id AND ' . \Faoxima\Services\Subscriptions\ServiceSearch::VISIBLE_STATUS;
        $filter = \Faoxima\Api\Runtime\Input::nullableString($this->data, 'status_filter');
        $cachedState = !$all && $filter !== null ? ServiceSearch::cachedListStateSql() : null;
        $params = $all ? [] : [':user_id' => $this->user['id']];
        if ($search !== null) {
            [$condition, $searchParams] = \Faoxima\Services\Subscriptions\ServiceSearch::condition($db, $search, $where, $params);
            $where .= ' AND ' . $condition;
            $params += $searchParams;
        }
        if ($cachedState !== null) {
            $predicate = match ($filter) {
                'active' => "($cachedState) = 'active'",
                'attention' => "($cachedState) <> 'active'",
                'on_hold' => "($cachedState) = 'send_on_hold'",
                'expired' => "($cachedState) = 'end_of_time'",
                'limited' => "($cachedState) = 'end_of_volume'",
                'disabled' => "($cachedState) IN ('disabled', 'disablebyadmin')",
                'all' => null,
                default => \Faoxima\Api\Runtime\Response::badRequest('فیلتر وضعیت اشتراک معتبر نیست.'),
            };
            if ($predicate !== null) {
                $where .= " AND ($predicate)";
            }
        }
        $totalItems = (int) \Faoxima\Api\Runtime\Db::fetchScalar("SELECT COUNT(*) FROM invoice WHERE $where", $params);
        if ($all && $totalItems === 0 && $search !== null) {
            $matches = \Faoxima\Services\Subscriptions\ServiceSearch::adminRebeccaMatches($db, $search);
            $totalItems = count($matches);
            $totalPages = (int) ceil($totalItems / $limit);
            $page = min($page, max(1, $totalPages));
            $rows = array_map(static fn(array $match): array => [
                'username' => $match['account']['username'],
                'Service_location' => $match['panel'],
                'Status' => $match['account']['status'] ?? '',
                'panel_user_id' => \Faoxima\Services\Subscriptions\ServiceSearch::numericId($match['account']['id'] ?? null),
                'panel_only' => true,
            ], array_slice($matches, ($page - 1) * $limit, $limit));
            \Faoxima\Api\Runtime\Response::ok([
                'items' => $rows, 'total' => $totalItems, 'total_pages' => $totalPages,
                'page' => $page, 'limit' => $limit, 'can_search_all' => true,
            ]);
        }
        $totalPages = (int) ceil($totalItems / $limit);
        $page = min($page, max(1, $totalPages));
        $sort = \Faoxima\Api\Runtime\Input::nullableString($this->data, 'sort');
        $sort = in_array($sort, \Faoxima\Services\Subscriptions\ServiceSearch::TABLE_SORTS, true) && !$all ? $sort : 'recent';
        $ascending = ($this->data['direction'] ?? null) === 'asc';
        $columns = $all ? 'id_invoice, username, Service_location, Status'
            : ($cachedState === null ? '*' : "*, ($cachedState) AS cached_list_state");
        $rows = ServiceSearch::invoicePage($db, $where, $params, $limit, ($page - 1) * $limit, $sort, $ascending,
            columns: $columns, liveUsage: !$all && $cachedState === null && $totalItems <= 50,
            enrichPage: $all || $cachedState === null);
        if ($all) {
            \Faoxima\Api\Runtime\Response::ok([
                'items' => $rows, 'total' => $totalItems, 'total_pages' => $totalPages,
                'page' => $page, 'limit' => $limit, 'can_search_all' => true,
            ]);
        }

        $queuedOrders = [];
        if ($rows !== []) {
            $ids = array_column($rows, 'id_invoice');
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            try {
                $queuedRows = \Faoxima\Api\Runtime\Db::fetchAll(
                    "SELECT DISTINCT id_invoice FROM queued_renewal WHERE status IN (" . \Faoxima\Services\Renewal\ReservationStore::unresolvedSql() . ") AND id_invoice IN ($placeholders)",
                    $ids
                );
                $queuedOrders = array_fill_keys(array_column($queuedRows, 'id_invoice'), true);
            } catch (PDOException $error) {
                if (!in_array($error->getCode(), ['42S02', '42S22'], true)) {
                    throw $error;
                }
                // Reservation badges are optional when the schema has not been initialized.
            }
        }

        $items = [];
        $now = time();
        foreach ($rows as $row) {
            $usage = ServiceSearch::usage($row, $now);
            $items[] = [
                'id_invoice' => $row['id_invoice'],
                'username' => $row['username'],
                'display_username' => \Faoxima\Services\Panels\Drivers\Guard::guardDisplayUsername((string) $row['username'], (string) $row['Service_location']),
                'Service_location' => $row['Service_location'],
                'name_product' => $row['name_product'],
                'plan_label' => \Faoxima\Services\Subscriptions\PlanLabel::display($row),
                'Status' => $row['Status'],
                'source' => isset($row['panel_usage']) ? 'panel' : 'cache',
                'observed_at' => $row['panel_observed_at'] ?? null,
                'status' => ServiceSearch::listStatus($row, $now),
                'panel_user_id' => $row['panel_user_id'] ?? ServiceSearch::cachedPanelUserId($row),
                'has_queued_renewal' => isset($queuedOrders[(string) $row['id_invoice']]),
            ] + $usage;
        }

        \Faoxima\Api\Runtime\Response::ok([
            'items'       => $items,
            'total'       => $totalItems,
            'total_pages' => $totalPages,
            'page'        => $page,
            'limit'       => $limit,
            'can_search_all' => $canSearchAll,
            'cached_usage' => $cachedState !== null || $totalItems > 50,
        ]);
    }
}

