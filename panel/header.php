<?php

use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\PanelNavigation;

if (!method_exists(\Faoxima\Admin\Web\Support\AdBoot::class, 'fx_ad_gate')) {
    http_response_code(503);
    header('Retry-After: 3600');
    exit;
}
\Faoxima\Admin\Web\Support\AdBoot::fx_ad_gate();

// Panel version (read from the project root `version` file). Displayed in the
// sidebar footer on every page. Always shown with a leading "v".
$__panelVersionRaw = trim((string)@file_get_contents(__DIR__ . '/../version'));
if ($__panelVersionRaw === '') $__panelVersionRaw = '1.3.5';
$__panelVersion = (stripos($__panelVersionRaw, 'v') === 0) ? $__panelVersionRaw : ('v' . $__panelVersionRaw);

$__current = strtolower(basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'index.php')));
$__header_admin = \Faoxima\Admin\Web\Support\PanelAccess::current() ?? [];
$__owner = $adminnumber ?? null;
$__hdr_can_manage_subscriptions = \Faoxima\Admin\Web\Support\PanelAccess::allows($__header_admin, 'subscriptions.php', 'GET', $__owner);
$__user = htmlspecialchars((string) ($_SESSION['user'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$__title = \Faoxima\Admin\Web\Support\PanelNavigation::title($__current);
if ($__current === 'operators.php' && !\Faoxima\Admin\Web\Support\PanelAccess::allows($__header_admin, 'settings.php', 'GET', $__owner)) $__title = 'حساب من';
$__areas = \Faoxima\Admin\Web\Support\PanelNavigation::areas($__header_admin, $__owner);
$__secondaryTools = [];
if (isset($__areas['settings']) && $__hdr_can_manage_subscriptions) {
    try {
        $types = $pdo->query('SELECT DISTINCT type FROM marzban_panel LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
        if ($types === ['rebecca']) $__secondaryTools = ['inbound.php', 'seeting_x_ui.php', 'stock.php', 'manual_service.php'];
    } catch (Throwable $error) {
        // Keep the entire directory accessible when provider information is unavailable.
    }
}
$__shortcuts = \Faoxima\Admin\Web\Support\PanelNavigation::shortcuts($__header_admin, $__owner);
$__area = $__current === 'workspace.php' && is_string($_GET['area'] ?? null)
    ? $_GET['area'] : \Faoxima\Admin\Web\Support\PanelNavigation::area($__current);
if ($__current === 'workspace.php' && isset($__areas[$__area])) {
    $__title = $__areas[$__area][0];
}
if (($panelHeaderSchemaSetup ?? true) && method_exists(\Faoxima\Admin\Web\Support\Schema::class, 'faoxima_schema_ready') && isset($pdo) && $pdo instanceof PDO) {
    try { \Faoxima\Admin\Web\Support\Schema::faoxima_schema_ready($pdo); } catch (\Throwable $e) { error_log('[header] schema_ready failed: ' . $e->getMessage()); }
}

$__hdr_new_orders  = 0;
$__hdr_notif_latest = 0;
if (isset($pdo) && $pdo instanceof PDO) {
    try {
        $__hdr_since = time() - 86400;
        $__hdr_q = $pdo->prepare("SELECT COUNT(*), COALESCE(MAX(time_sell + 0),0) FROM invoice WHERE time_sell >= :since AND (status = 'active' OR status = 'end_of_time' OR status = 'end_of_volume' OR status = 'sendedwarn' OR status = 'send_on_hold') AND name_product != 'سرویس تست'");
        $__hdr_q->bindValue(':since', (int)$__hdr_since, PDO::PARAM_INT);
        $__hdr_q->execute();
        $__hdr_row = $__hdr_q->fetch(PDO::FETCH_NUM);
        $__hdr_new_orders   = (int)($__hdr_row[0] ?? 0);
        $__hdr_notif_latest = (int)($__hdr_row[1] ?? 0);
    } catch (\Throwable $e) {
        error_log('[header] counts failed: ' . $e->getMessage());
    }
}
$__hdr_open_tickets = 0;
$__hdr_ticket_latest = 0;
$__hdr_ticket_seen = 0;
if (isset($pdo) && $pdo instanceof PDO
    && \Faoxima\Admin\Web\Support\PanelAccess::allows($__header_admin, 'tickets.php', 'GET', $__owner)) {
    try {
        [$__hdr_open_tickets, $__hdr_ticket_latest] = array_map('intval', $pdo->query(
            'SELECT COUNT(*), COALESCE(MAX(id),0) FROM support_message WHERE id IN (' . \Faoxima\Admin\Web\Pages\TicketsRequestHelpers::LATEST
            . ') AND status ' . \Faoxima\Admin\Web\Pages\TicketsRequestHelpers::UNANSWERED
        )->fetch(PDO::FETCH_NUM));
        $__seenStmt = $pdo->prepare("SELECT last_ticket_seen FROM admin WHERE username = :u LIMIT 1");
        $__seenStmt->execute([':u' => $_SESSION['user'] ?? '']);
        $__hdr_ticket_seen = (int)($__seenStmt->fetchColumn() ?: 0);
    } catch (\Throwable $e) {}
}
$__hdr_tickets_unseen = ($__hdr_ticket_latest > $__hdr_ticket_seen) ? 1 : 0;
$__hdr_notif_total = $__hdr_new_orders + $__hdr_open_tickets;
?>

<script>
(function () {
    try {


        var color = localStorage.getItem('faoxima_color') || 'purple';
        var html = document.documentElement;
        var s = html.style;
        var PRESET = { red:'#ef4444', blue:'#3b82f6', purple:'#a855f7', yellow:'#facc15', orange:'#f97316', green:'#22c55e' };
        function fg(r,g,b){ var L=relLum(r,g,b); return ratioOn(0,0,0,L)>=ratioOn(255,255,255,L)?'#000000':'#ffffff'; }
        function lin(v){ v/=255; return v<=0.03928 ? v/12.92 : Math.pow((v+0.055)/1.055,2.4); }
        function relLum(r,g,b){ return 0.2126*lin(r)+0.7152*lin(g)+0.0722*lin(b); }
        function ratioOn(r,g,b,bgL){ var L=relLum(r,g,b); var hi=L>bgL?L:bgL, lo=L>bgL?bgL:L; return (hi+0.05)/(lo+0.05); }
        function surfaceLum(light){ var v=''; try { v=getComputedStyle(html).getPropertyValue('--surface-1')||''; } catch(e){ v=''; } var sm=/^#?([0-9a-f]{6})$/i.exec(String(v).trim()); if(sm){ var sn=parseInt(sm[1],16); return relLum((sn>>16)&255,(sn>>8)&255,sn&255); } return light?relLum(255,255,255):relLum(31,31,33); }
        function mixInk(r,g,b,k,light){ return light ? [Math.round(r*(1-k)),Math.round(g*(1-k)),Math.round(b*(1-k))] : [Math.round(r+(255-r)*k),Math.round(g+(255-g)*k),Math.round(b+(255-b)*k)]; }
        function hexOf(c){ function h(v){ var x=v.toString(16); return x.length<2?'0'+x:x; } return '#'+h(c[0])+h(c[1])+h(c[2]); }
        function inkFor(r,g,b,light){ var bgL=surfaceLum(light); if(ratioOn(r,g,b,bgL)>=4.5) return hexOf([r,g,b]); var lo=0,hi=1,i,mid,c; for(i=0;i<24;i++){ mid=(lo+hi)/2; c=mixInk(r,g,b,mid,light); if(ratioOn(c[0],c[1],c[2],bgL)>=4.5) hi=mid; else lo=mid; } c=mixInk(r,g,b,hi,light); var gd=0; while(ratioOn(c[0],c[1],c[2],bgL)<4.5 && gd++<255){ hi=Math.min(1,hi+0.004); c=mixInk(r,g,b,hi,light); } return hexOf(c); }

        var light = localStorage.getItem('faoxima_theme') === 'light';
        html.setAttribute('data-theme', light ? 'light' : 'dark');

        var hex;
        if (PRESET[color]) { hex = PRESET[color]; html.setAttribute('data-color', color); }
        else {
            var m=/^#?([0-9a-f]{6})$/i.exec(color);
            if (m) { hex='#'+m[1].toLowerCase(); var n=parseInt(m[1],16),r=(n>>16)&255,g=(n>>8)&255,b=n&255;
                s.setProperty('--accent',hex); s.setProperty('--accent-soft','rgba('+r+','+g+','+b+',0.15)');
                s.setProperty('--accent-mid','rgba('+r+','+g+','+b+',0.35)'); s.setProperty('--accent-glow','rgba('+r+','+g+','+b+',0.5)');
                s.setProperty('--accent-ink', inkFor(r,g,b,light));
                s.setProperty('--accent-ring', 'rgba('+r+','+g+','+b+','+(light?'0.40':'0.45')+')');
                html.setAttribute('data-color','custom'); }
            else { hex=PRESET.blue; html.setAttribute('data-color','blue'); }
        }
        var renderedAccent=/^#?([0-9a-f]{6})$/i.exec(getComputedStyle(html).getPropertyValue('--accent').trim());
        var pn=parseInt(renderedAccent ? renderedAccent[1] : hex.slice(1),16); s.setProperty('--accent-fg', fg((pn>>16)&255,(pn>>8)&255,pn&255));
    } catch (e) {  }
})();
</script>

<style>
.profile-trigger.brand-pill {
    direction: ltr;
    gap: 8px;
    padding: 0 14px 0 4px;
    background: var(--surface-2);
    border: 1px solid var(--border-soft);
    border-radius: var(--radius-md);
    box-shadow: var(--shadow-1);
    height: 38px;
}
[data-theme="dark"] .profile-trigger.brand-pill,
:root:not([data-theme="light"]) .profile-trigger.brand-pill {
    box-shadow: none;
}
.profile-trigger.brand-pill:hover,
.profile-wrap.open .profile-trigger.brand-pill {
    background: var(--surface-2);
    border-color: var(--border-mid);
}
.profile-trigger.brand-pill .logo {
    width: 30px; height: 30px;
    border-radius: var(--radius-sm);
    display: grid; place-items: center;
    overflow: hidden;
    flex-shrink: 0;
    background: #fff;
    margin: 0;
    box-shadow: var(--shadow-1);
}
[data-theme="dark"] .profile-trigger.brand-pill .logo,
:root:not([data-theme="light"]) .profile-trigger.brand-pill .logo {
    box-shadow: none;
}
.profile-trigger.brand-pill .logo img {
    width: 100%; height: 100%;
    object-fit: contain; object-position: center;
    transform: scale(1.2);
    display: block;
}
.profile-trigger.brand-pill .profile-info {
    direction: rtl;
}
.version-pill {
    direction: ltr;
    display: flex; align-items: center; gap: 8px;
    width: 100%;
    padding: 0;
    background: transparent;
    border: 1px solid transparent;
    border-radius: var(--radius-md);
    box-shadow: none;
    height: 28px;
}
[data-theme="dark"] .version-pill,
:root:not([data-theme="light"]) .version-pill { box-shadow: none; }
.version-pill .logo {
    width: 20px; height: 20px;
    border-radius: var(--radius-xs);
    display: grid; place-items: center;
    overflow: hidden;
    flex-shrink: 0;
    background: #fff;
    margin: 0;
    box-shadow: none;
}
[data-theme="dark"] .version-pill .logo,
:root:not([data-theme="light"]) .version-pill .logo { box-shadow: none; }
.version-pill .logo img {
    width: 100%; height: 100%;
    object-fit: contain; object-position: center;
    transform: scale(1.2);
    display: block;
}
.version-pill__label {
    font-size: 11px; font-weight: 600; letter-spacing: 0.02em;
    color: var(--text-muted);
}
.version-pill__num {
    font-family: 'JetBrains Mono', monospace;
    font-size: 11px; font-weight: 600;
    color: var(--text-dim);
    margin-inline-start: auto;
}
.profile-trigger.brand-pill .profile-info b {
    font-weight: 600; font-size: 13px; letter-spacing: -0.01em;
    color: var(--text-main);
}
.submenu-wrap { position: relative; }
.submenu-trigger {
    display: flex; align-items: center; gap: 10px;
    width: 100%;
    padding: 10px 12px;
    border-radius: var(--radius-md);
    color: var(--text-main);
    font-size: 13px;
    text-decoration: none;
    border: 0; background: transparent;
    cursor: pointer;
    transition: 0.15s;
    text-align: right;
    font-family: inherit;
}
.submenu-trigger:hover { background: var(--accent-soft); color: var(--accent); }
.submenu-trigger__badge {
    margin-inline-start: auto;
    min-width: 18px; height: 18px;
    padding: 0 5px;
    border-radius: 999px;
    background: var(--color-danger);
    color: #fff;
    font-size: 10.5px; font-weight: 700;
    display: inline-flex; align-items: center; justify-content: center;
    line-height: 1;
}
.submenu-trigger__chevron { transform: rotate(90deg); transition: transform 0.18s; margin-inline-start: 2px; }
.submenu-wrap.open .submenu-trigger__chevron { transform: rotate(-90deg); }
.submenu-panel {
    position: absolute;
    top: 0;
    left: calc(100% - 26px);
    min-width: 220px;
    background: var(--surface-2);
    border: 1px solid var(--border-soft);
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow-2);
    padding: 8px;
    opacity: 0; transform: translateX(8px) scale(0.97);
    pointer-events: none;
    transition: 0.18s ease;
    z-index: 1101;
}
.submenu-wrap.open .submenu-panel {
    opacity: 1; transform: translateX(0) scale(1); pointer-events: auto;
}
@media (max-width: 600px) {
    .submenu-panel { right: 0; left: 0; top: calc(100% + 6px); min-width: 0; transform: translateY(-8px) scale(0.97); }
    .submenu-wrap.open .submenu-panel { transform: translateY(0) scale(1); }
}
.hdr-actions { flex: 1 1 auto; display: flex; justify-content: flex-end; }
.hdr-actions .hdr-search { flex: 0 1 520px; max-width: 520px; margin-inline-end: auto; }
@media (max-width: 900px) {
    .hdr-actions .hdr-search { flex-basis: 360px; max-width: 360px; }
}
@media (max-width: 600px) {
    .app-header { justify-content: space-between; }
    .hdr-actions { order: 1; flex: 0 0 auto; margin-inline-start: 0; }
    .app-header__left { order: 2; }
    .hdr-actions .hdr-search { margin-inline-end: 0; }
    .profile-info { display: flex; }
    #hdrBellWrap .profile-menu { right: auto; left: 8px; }
}
.hdr-search__mobtoggle { display: none; border-radius: var(--radius-md); }
.hdr-search input {
    border-radius: var(--radius-md);
    padding: 0 14px;
    box-shadow: var(--shadow-1);
}
[data-theme="dark"] .hdr-search input,
:root:not([data-theme="light"]) .hdr-search input {
    box-shadow: none;
}
@media (max-width: 600px) {
    .app-header { padding: 0 12px; gap: 8px; }
    .app-header__left { gap: 8px; }
}
.hdr-search__quick a, .hdr-search__res {
    display: flex; align-items: center; gap: 10px;
    padding: 8px 10px; border-radius: var(--radius-sm);
    color: var(--text-main); font-size: 13px; text-decoration: none;
}
.hdr-search__quick a:hover, .hdr-search__res:hover { background: var(--accent-soft); color: var(--accent); }
.hdr-search__res .svg-icon { width: 16px; height: 16px; flex-shrink: 0; }
.hdr-search__res-body { display: flex; flex-direction: column; min-width: 0; }
.hdr-search__res-title { font-size: 13px; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.hdr-search__res-sub { font-size: 11px; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.hdr-search__group-label { padding: 8px 10px 4px; font-size: 11px; font-weight: 700; color: var(--text-dim); }
.hdr-search__empty { padding: 16px 10px; text-align: center; color: var(--text-muted); font-size: 12.5px; }
.hdr-search__dd { max-height: min(70vh, 420px); overflow-y: auto; visibility: hidden; }
.hdr-search.has-query .hdr-search__quick { display: none; }
.hdr-search:not(.has-query) .hdr-search__results { display: none; }
.hdr-search.is-open .hdr-search__dd { visibility: visible; opacity: 1; transform: translateY(0); pointer-events: auto; }
@media (max-width: 600px) {
    .hdr-search__mobtoggle { display: inline-flex; }
    .hdr-search { display: none; }
    .hdr-search.is-mobile-open {
        display: block; position: fixed;
        top: 64px; left: auto; right: 8px;
        width: 260px; max-width: calc(100vw - 16px);
        z-index: 1102;
    }
    .hdr-search.is-mobile-open .hdr-search__dd { max-height: min(60vh, 320px); }
}
.hdr-context { display: flex; align-items: center; gap: 12px; min-width: 0; }
.hdr-context__copy { display: none; }
.hdr-account-name { display: none; }
.app-header .hdr-search > .svg-icon { right: auto; left: auto; inset-inline-start: 14px; }
.app-header .hdr-search input { padding-inline-start: 42px; padding-inline-end: 14px; }
@media (min-width: 993px) {
    :root { --header-h: 68px; }
    .app-header {
        display: grid;
        grid-template-columns: minmax(190px, 1fr) minmax(240px, 560px) minmax(190px, 1fr);
        gap: 24px;
        padding-inline-start: calc(24px + var(--safe-r));
        padding-inline-end: calc(24px + var(--safe-l));
    }
    .app-header .hdr-actions { display: contents; }
    .app-header .hdr-context { justify-self: start; }
    .app-header .hdr-context__copy { display: flex; flex-direction: column; gap: 3px; min-width: 0; }
    .hdr-context__title { color: var(--text-main); font-size: 14px; font-weight: 700; line-height: 1.5; }
    .hdr-context__subtitle { color: var(--text-dim); font-size: 11px; line-height: 1.5; white-space: nowrap; }
    .app-header .hdr-search { width: 100%; max-width: none; margin: 0; min-width: 0; }
    .app-header .hdr-search input { height: 42px; background: var(--surface-2); font-size: 12.5px; }
    .app-header .hdr-search__dd { top: calc(100% + 10px); }
    .app-header .app-header__left { justify-self: end; gap: 16px; min-width: 0; }
    .app-header .btn-icon { width: 40px; height: 40px; flex-shrink: 0; background: var(--surface-2); border: 1px solid var(--border-soft); }
    .app-header .btn-icon:hover { background: var(--surface-3); border-color: var(--border-mid); }
    .app-header .profile-trigger.brand-pill { height: 42px; gap: 10px; padding: 4px 12px 4px 5px; }
    .app-header .profile-trigger.brand-pill .profile-info { gap: 2px; align-items: flex-start; min-width: 0; }
    .app-header .hdr-account-name { display: block; max-width: 112px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 10px; }
    .app-header .hdr-bell__badge { top: -5px; right: -5px; border: 2px solid var(--surface-1); }
    .app-header .hdr-context .btn-icon:focus-visible,
    .app-header .hdr-bell:focus-visible,
    .app-header .profile-trigger:focus-visible { outline: 2px solid var(--accent-ink); outline-offset: 3px; }
}
[id^="setting-"]:target { scroll-margin-block: 100px; outline: 2px solid var(--accent); outline-offset: 3px; }
</style>

<header class="app-header">
    <div class="hdr-actions">
        <div class="hdr-context">
            <button class="btn-icon" id="panel-menu-toggle" aria-controls="panel-sidebar" type="button" aria-label="باز/بسته کردن منو">
                <?php echo \Faoxima\Admin\Web\Support\Icons::icon('bars', 'svg-icon'); ?>
            </button>
            <div class="hdr-context__copy">
                <?php if (isset($__areas[$__area]) && $__current !== 'workspace.php'): ?>
                    <a class="hdr-context__title" href="workspace.php?area=<?= $__area ?>"><?= $__areas[$__area][0] ?></a>
                <?php else: ?><span class="hdr-context__title">پنل مدیریت</span><?php endif; ?>
                <span class="hdr-context__subtitle"><?= htmlspecialchars($__title, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        </div>

        <button class="btn-icon hdr-search__mobtoggle" id="hdrSearchMob" type="button" aria-label="جستجو" aria-controls="hdrSearch" aria-expanded="false">
            <?php echo \Faoxima\Admin\Web\Support\Icons::icon('search', 'svg-icon'); ?>
        </button>

        <div class="hdr-search" id="hdrSearch">
            <?php echo \Faoxima\Admin\Web\Support\Icons::icon('search', 'svg-icon'); ?>
            <input type="search" id="hdrSearchInput" placeholder="جستجو در پنل…" aria-label="جستجو" aria-keyshortcuts="Control+K Meta+K" autocomplete="off" spellcheck="false"
                data-search-csrf="<?= htmlspecialchars(\Faoxima\Admin\Web\Support\Csrf::fx_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <div class="hdr-search__dd">
                <div class="hdr-search__quick">
                    <?php foreach ($__shortcuts as [$__link, $__label, $__icon]): ?>
                        <a href="<?= $__link ?>"><?= \Faoxima\Admin\Web\Support\Icons::icon($__icon, 'svg-icon') ?><span><?= $__label ?></span></a>
                    <?php endforeach; ?>
                    <a href="workspace.php"><?= \Faoxima\Admin\Web\Support\Icons::icon('grid', 'svg-icon') ?><span>همهٔ ابزارها</span></a>
                </div>
                <div class="hdr-search__results" id="hdrSearchResults"></div>
            </div>
        </div>
    </div>

    <div class="app-header__left">
        <div class="hdr-dd-wrap" id="hdrNotifWrap">
            <button class="btn-icon hdr-bell" type="button" aria-label="اعلان‌ها" data-hdr-dd-toggle>
                <?php echo \Faoxima\Admin\Web\Support\Icons::icon('bell', 'svg-icon'); ?>
                <?php if ($__hdr_notif_total > 0): ?>
                    <span class="hdr-bell__badge" hidden><?php echo $__hdr_notif_total > 99 ? '۹۹+' : htmlspecialchars((string)$__hdr_notif_total, ENT_QUOTES, 'UTF-8'); ?></span>
                <?php endif; ?>
            </button>
            <div class="hdr-dd">
                <div class="hdr-dd__head">اعلان‌ها</div>
                <?php if ($__hdr_open_tickets > 0): ?>
                    <a href="tickets.php?status=unanswered" class="hdr-dd__item">
                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('message', 'svg-icon'); ?>
                        <span><?php echo htmlspecialchars((string)$__hdr_open_tickets, ENT_QUOTES, 'UTF-8'); ?> تیکت بی‌پاسخ</span>
                    </a>
                <?php endif; ?>
                <?php if ($__hdr_new_orders > 0): ?>
                    <a href="invoice.php" class="hdr-dd__item">
                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('receipt', 'svg-icon'); ?>
                        <span><?php echo htmlspecialchars((string)$__hdr_new_orders, ENT_QUOTES, 'UTF-8'); ?> سفارش جدید در ۲۴ ساعت اخیر</span>
                    </a>
                <?php endif; ?>
                <?php if ($__hdr_notif_total === 0): ?>
                    <div class="hdr-dd__empty">اعلان جدیدی نیست</div>
                <?php endif; ?>
            </div>
        </div>

        <div class="profile-wrap" id="hdrBellWrap" data-notif-latest="<?php echo (int)$__hdr_notif_latest; ?>" data-tickets-unseen="<?php echo (int)$__hdr_tickets_unseen; ?>">
            <button class="profile-trigger brand-pill" type="button" aria-label="حساب کاربری" style="position:relative;">
                <span class="logo" title="فاکسیما">
                    <img src="logo/faoxima.jpg" alt="faoxima" loading="lazy" width="36" height="36">
                </span>
                <span class="profile-info">
                    <b>faoxima</b>
                    <small class="hdr-account-name"><?php echo $__user; ?></small>
                </span>
                <?php echo \Faoxima\Admin\Web\Support\Icons::icon('chevron-down', 'svg-icon svg-xs'); ?>
            </button>

            <div class="profile-menu">
                <div class="profile-menu__head">
                    <b><?php echo $__user; ?></b>
                    <small><?= \Faoxima\Admin\Web\Support\PanelAccess::label($__header_admin, $__owner) ?></small>
                </div>

                <?php if ($__hdr_can_manage_subscriptions): ?>
                <a href="appearance.php" class="menu-item"><?= Icons::icon('palette') ?><span>ظاهر پنل من</span></a>
                <a href="settings.php" class="menu-item">
                    <?= \Faoxima\Admin\Web\Support\Icons::icon('gear', 'svg-icon svg-sm') ?>
                    <span>تنظیمات ربات</span>
                </a>
                <hr>
                <?php endif; ?>
                <form action="logout.php" method="post">
                    <?= \Faoxima\Admin\Web\Support\Csrf::fx_csrf_field() ?>
                    <button class="menu-danger panel-logout" type="submit">
                        <?= \Faoxima\Admin\Web\Support\Icons::icon('arrow-right-from-bracket', 'svg-icon svg-sm') ?>
                        <span>خروج از حساب</span>
                    </button>
                </form>
            </div>
        </div>
    </div>
</header>

<aside class="app-sidebar" id="panel-sidebar">
    <div class="panel-rail-brand">
        <button type="button" class="btn-icon" data-close-menu aria-label="بستن منو"><?= Icons::icon('xmark') ?></button>
        <a href="index.php" class="panel-rail-brand__link">
            <img src="logo/faoxima.jpg" width="38" height="38" alt="">
            <span><strong>فاکسیما</strong><small>پنل مدیریت</small></span>
        </a>
    </div>
    <nav class="sidebar-scroll" aria-label="منوی پنل مدیریت">
        <ul class="sidebar-menu">
            <li><a href="index.php"<?= $__current === 'index.php' ? ' class="active" aria-current="page"' : '' ?>>
                <span class="menu-symbol"><?= \Faoxima\Admin\Web\Support\Icons::icon('house') ?></span><span>نمای کلی</span>
            </a></li>
        </ul>
        <div class="panel-favorites" data-panel-favorites="<?= htmlspecialchars((string) ($__header_admin['id_admin'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" hidden>
            <p class="panel-nav-caption">دسترسی سریع</p>
            <ul class="sidebar-menu" aria-label="دسترسی سریع"></ul>
        </div>
        <div class="sidebar-tools">
            <a class="sidebar-tools__label" href="workspace.php"<?= $__current === 'workspace.php' && !isset($__areas[$__area]) ? ' aria-current="page"' : '' ?>>
                <?= Icons::icon('grid') ?> فهرست ابزارها
            </a>
            <?php foreach ($__areas as $__key => [$__label, $__icon, $__sections]): ?>
                <details class="panel-nav-group" name="panel-navigation"<?= $__key === $__area ? ' open data-current-area' : '' ?>>
                    <summary class="nav-group__btn">
                        <span class="menu-symbol"><?= Icons::icon($__icon) ?></span>
                        <span class="nav-group__label"><?= $__label ?></span>
                        <?php if ($__key === 'customers' && $__hdr_open_tickets > 0): ?>
                            <span class="menu-badge" aria-label="<?= (int) $__hdr_open_tickets ?> تیکت بی‌پاسخ"><?= (int) $__hdr_open_tickets ?></span>
                        <?php endif; ?>
                        <?= Icons::icon('chevron-down', 'svg-icon panel-nav-chevron') ?>
                    </summary>
                    <div class="panel-nav-children">
                        <?php foreach ($__sections as $__section => $__items):
                            $__urls = array_column($__items, 0);
                            $__fold = !array_diff($__urls, $__secondaryTools);
                            $__inside = in_array($__current, array_map('strtolower', $__urls), true);
                        ?>
                            <?php if ($__fold): ?><details class="panel-nav-extra"<?= $__inside ? ' open' : '' ?>><summary><?= $__section ?></summary>
                            <?php elseif (count($__sections) > 1): ?><p class="panel-nav-caption"><?= $__section ?></p><?php endif; ?>
                            <ul class="sidebar-menu" aria-label="<?= $__section ?>">
                                <?php foreach ($__items as [$__link, $__itemLabel]):
                                    $__selected = PanelNavigation::selected($__current, $__link);
                                ?>
                                    <li><a href="<?= $__link ?>"<?= $__selected ? ' class="active" aria-current="' . ($__current === strtolower($__link) ? 'page' : 'location') . '"' : '' ?>><?= $__itemLabel ?></a></li>
                                <?php endforeach; ?>
                            </ul>
                            <?php if ($__fold): ?></details><?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                </details>
            <?php endforeach; ?>
        </div>
    </nav>

    <div class="panel-rail-footer">
        <span>نسخه پنل</span>
        <bdi><?php echo htmlspecialchars($__panelVersionRaw, ENT_QUOTES, 'UTF-8'); ?></bdi>
    </div>
</aside>

<div class="sidebar-overlay"></div>

<?php if (isset($_SESSION['user']) && $_SESSION['user'] !== ''): ?>
<link rel="stylesheet" href="css/panel-directory.css?v=6">
<link rel="stylesheet" href="css/panel-shell.css?v=1">
<script src="js/panel-navigation.js?v=4" defer></script>
<link rel="stylesheet" href="css/ads.css?v=adtheme112">
<div id="fxAdModalHost" data-endpoint="ad_api.php" hidden></div>
<script src="js/ads.js?v=ad1" defer></script>
<?php endif; ?>

<script>
(function () {
    var bw = document.getElementById('hdrBellWrap');
    var notifWrap = document.getElementById('hdrNotifWrap');
    if (bw && notifWrap) {
        var orderLatest = parseInt(bw.getAttribute('data-notif-latest'), 10) || 0;
        var ticketsUnseen = bw.getAttribute('data-tickets-unseen') === '1';
        var bellBadge = notifWrap.querySelector('.hdr-bell__badge');
        var orderSeen = 0;
        try { orderSeen = parseInt(localStorage.getItem('faoxima_notif_seen'), 10) || 0; } catch (e) {}
        var orderUnseen = orderLatest > 0 && orderLatest > orderSeen;
        if (bellBadge && (ticketsUnseen || orderUnseen)) {
            bellBadge.hidden = false;
        }

        var notifTrigger = notifWrap.querySelector('[data-hdr-dd-toggle]');
        if (notifTrigger) {
            notifTrigger.addEventListener('click', function (ev) {
                ev.stopPropagation();
                notifWrap.classList.toggle('open');
                try { localStorage.setItem('faoxima_notif_seen', String(orderLatest)); } catch (e) {}
                if (ticketsUnseen) {
                    ticketsUnseen = false;
                    try { fetch('tickets.php?ajax=mark_ticket_seen', { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': document.getElementById('hdrSearchInput').dataset.searchCsrf } }); } catch (e) {}
                }
                orderSeen = orderLatest;
                orderUnseen = false;
                if (bellBadge) bellBadge.hidden = true;
            });
            document.addEventListener('click', function (ev) {
                if (!notifWrap.contains(ev.target)) notifWrap.classList.remove('open');
            });
        }
    }

    var allSubmenuWraps = document.querySelectorAll('.profile-menu .submenu-wrap');
    allSubmenuWraps.forEach(function (wrap) {
        var trigger = wrap.querySelector('[data-submenu-toggle]');
        if (!trigger) return;
        trigger.addEventListener('click', function (ev) {
            ev.stopPropagation();
            var willOpen = !wrap.classList.contains('open');
            allSubmenuWraps.forEach(function (w) { w.classList.remove('open'); });
            if (willOpen) wrap.classList.add('open');
        });
    });
    document.addEventListener('click', function (ev) {
        allSubmenuWraps.forEach(function (w) {
            if (!w.contains(ev.target)) w.classList.remove('open');
        });
    });

    var wrap = document.getElementById('hdrSearch');
    var input = document.getElementById('hdrSearchInput');
    var results = document.getElementById('hdrSearchResults');
    var mob = document.getElementById('hdrSearchMob');
    if (wrap && input && results) {
        var timer = null;

        function render(groups) {
            results.innerHTML = '';
            var any = false;
            (groups || []).forEach(function (g) {
                if (!g.items || !g.items.length) return;
                any = true;
                var lbl = document.createElement('div');
                lbl.className = 'hdr-search__group-label';
                lbl.textContent = g.label;
                results.appendChild(lbl);
                g.items.forEach(function (it) {
                    var a = document.createElement('a');
                    a.className = 'hdr-search__res';
                    a.href = it.url;
                    var ic = document.createElement('span');
                    ic.className = 'hdr-search__res-ic';
                    ic.innerHTML = g.icon || '';
                    var body = document.createElement('span');
                    body.className = 'hdr-search__res-body';
                    var t = document.createElement('span');
                    t.className = 'hdr-search__res-title';
                    t.textContent = it.title || '';
                    var s = document.createElement('span');
                    s.className = 'hdr-search__res-sub';
                    s.textContent = it.sub || '';
                    body.appendChild(t);
                    body.appendChild(s);
                    a.appendChild(ic);
                    a.appendChild(body);
                    results.appendChild(a);
                });
            });
            if (!any) {
                var e = document.createElement('div');
                e.className = 'hdr-search__empty';
                e.textContent = 'نتیجه‌ای یافت نشد';
                results.appendChild(e);
            }
        }

        function showMsg(msg) {
            results.innerHTML = '';
            var e = document.createElement('div');
            e.className = 'hdr-search__empty';
            e.textContent = msg;
            results.appendChild(e);
        }

        function doSearch(q) {
            fetch('index.php?ajax=search', {
                method: 'POST', credentials: 'same-origin',
                body: new URLSearchParams({q: q, _csrf: input.dataset.searchCsrf}),
                headers: { 'Accept': 'application/json' }
            })
                .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
                .then(function (j) {
                    if (input.value.trim() !== q) return;
                    if (!j || !j.ok) { showMsg('خطای دسترسی به جستجو'); return; }
                    render(j.groups);
                })
                .catch(function (err) {
                    if (input.value.trim() !== q) return;
                    showMsg('خطا در جستجو');
                    try { console.error('search error:', err); } catch (e) {}
                });
        }

        input.addEventListener('input', function () {
            var q = input.value.trim();
            wrap.classList.add('is-open');
            if (timer) clearTimeout(timer);
            if (q.length < 2 && !/^[0-9۰-۹٠-٩]$/.test(q)) { wrap.classList.remove('has-query'); results.innerHTML = ''; return; }
            wrap.classList.add('has-query');
            timer = setTimeout(function () { doSearch(q); }, 250);
        });
        function openSearch() {
            wrap.classList.add('is-open');
        }

        function closeSearch() {
            wrap.classList.remove('is-open', 'is-mobile-open');
            if (mob) mob.setAttribute('aria-expanded', 'false');
        }

        input.addEventListener('focus', openSearch);
        input.addEventListener('click', openSearch);
        document.addEventListener('keydown', function (ev) {
            if (ev.defaultPrevented || ev.altKey || ev.shiftKey || !(ev.ctrlKey || ev.metaKey) || ev.code !== 'KeyK') return;
            ev.preventDefault();
            if (mob && mob.offsetWidth > 0 && !wrap.classList.contains('is-mobile-open')) {
                mob.click();
                return;
            }
            input.focus({preventScroll: true});
            openSearch();
        });
        wrap.addEventListener('focusout', function (ev) {
            if (!wrap.contains(ev.relatedTarget) && ev.relatedTarget !== mob) closeSearch();
        });

        document.addEventListener('mousedown', function (ev) {
            if (!wrap.contains(ev.target) && !(mob && mob.contains(ev.target))) closeSearch();
        });
        wrap.addEventListener('keydown', function (ev) {
            if (ev.key !== 'Escape' || !wrap.classList.contains('is-open')) return;
            ev.preventDefault();
            var mobileOpen = mob && wrap.classList.contains('is-mobile-open');
            (mobileOpen ? mob : input).focus({preventScroll: true});
            closeSearch();
        });

        if (mob) {
            mob.addEventListener('click', function () {
                if (wrap.classList.contains('is-mobile-open')) {
                    closeSearch();
                    return;
                }
                wrap.classList.add('is-mobile-open');
                mob.setAttribute('aria-expanded', 'true');
                input.focus({preventScroll: true});
                openSearch();
            });
        }
    }
})();
</script>

