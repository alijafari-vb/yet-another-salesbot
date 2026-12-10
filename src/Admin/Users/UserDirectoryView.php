<?php

declare(strict_types=1);

namespace Faoxima\Admin\Users;

use Faoxima\Admin\Web\Support\Pagination;

/** Navigation for the filters already resolved by UsersRequest. */
final class UserDirectoryView
{
    private const ACCOUNT_VIEWS = [
        '' => 'همهٔ حساب‌ها',
        'active' => 'فعال',
        'block' => 'مسدود',
        'balance' => 'موجودی مثبت',
        'agent_debt' => 'بدهی نمایندگان',
    ];

    public static function navigation(string $role, string $filter, string $search): array
    {
        $options = [
            'role' => ['' => 'همهٔ سطح‌ها'] + UserDirectory::ROLES,
            'ufilter' => self::ACCOUNT_VIEWS,
        ];
        $current = ['q' => $search, 'ufilter' => $filter, 'role' => $role];
        $links = [];
        foreach ($options as $key => $choices) {
            foreach ($choices as $value => $label) {
                $links[$key][] = [
                    'label' => $label, 'url' => self::url($current, [$key => $value]),
                    'current' => $current[$key] === $value,
                ];
            }
        }

        $labels = [
            'role' => ['سطح کاربری', $options['role'][$role] ?? ''],
            'ufilter' => ['نمای حساب', self::ACCOUNT_VIEWS[$filter] ?? ''],
            'q' => ['جست‌وجو', $search],
        ];
        $active = [];
        foreach ($labels as $key => [$name, $value]) {
            if ($current[$key] !== '') {
                $active[] = ['name' => $name, 'value' => $value, 'remove' => self::url($current, [$key => null])];
            }
        }

        return ['roles' => $links['role'], 'views' => $links['ufilter'], 'active' => $active, 'reset' => 'users.php'];
    }

    private static function url(array $current, array $overrides): string
    {
        $query = Pagination::fx_qs(array_filter($current, static fn (string $value): bool => $value !== ''), $overrides);
        return 'users.php' . ($query === '' ? '' : '?' . $query);
    }
}
