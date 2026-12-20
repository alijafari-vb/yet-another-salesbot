<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Support\PanelNavigation;
use Faoxima\Admin\Web\Support\SettingSearch;

require dirname(__DIR__, 2) . '/src/bootstrap.php';

$admin = ['rule' => 'administrator', 'id_admin' => '101', 'username' => 'owner'];
$seen = [];
$count = 0;
foreach (SettingSearch::items($admin, '101') as [$url, $title, , $aliases]) {
    if (isset($seen[$url]) || !preg_match('/[a-z]/i', $aliases) || !preg_match('/\p{Arabic}/u', $aliases)) {
        throw new RuntimeException("Invalid entry $url");
    }
    $seen[$url] = true;
    foreach ([$title, ...explode(' | ', $aliases)] as $query) {
        $matches = PanelNavigation::search($admin, '101', $query);
        if (!in_array($url, array_column($matches, 'url'), true)) {
            throw new RuntimeException("Missing $url for $query");
        }
        ++$count;
    }
}
foreach (['support', 'seller'] as $role) {
    $actor = ['id_admin' => '102', 'username' => 'staff', 'rule' => $role];
    if (iterator_to_array(SettingSearch::items($actor, '101'))) throw new RuntimeException($role);
}
if (count($seen) < 161) throw new RuntimeException('Unexpectedly small catalog');
echo count($seen) . " settings, $count queries passed.\n";
foreach (['حذف', 'پاك‌سازي', 'إنقضا', 'پاک سازی'] as $term) {
    if (PanelNavigation::search($admin, '101', $term)[0]['url'] !== 'settings.php?section=schedule#cleanup-settings') {
        throw new RuntimeException("Unexpected first result for $term");
    }
}
