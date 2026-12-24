<?php
declare(strict_types=1);

function render_top_clock(): void
{
    $now = desk_now();
    $tz = function_exists('desk_timezone_id') ? desk_timezone_id() : 'Africa/Kampala';
    $title = str_replace('_', ' ', $tz);
    if ($tz === 'Africa/Kampala' || (function_exists('platform_timezone_id') && $tz === platform_timezone_id())) {
        $title = 'East Africa Time (EAT) · ' . $title;
    }
    ?>
    <div class="top-clock" data-clock data-timezone="<?= h($tz) ?>" title="<?= h($title) ?>">
      <?= icon('calendar', 18) ?>
      <span data-clock-date><?= h($now->format('D j M Y')) ?></span>
      <?php if (($_SESSION['role'] ?? '') === 'platform'): ?>
        <span class="top-clock-tz" aria-label="East Africa Time">EAT</span>
      <?php endif; ?>
    </div>
    <?php
}

function render_top_term(?array $company): void
{
    if (!$company) {
        return;
    }
    $state = company_expiry_state($company);
    $class = match ($state) {
        'expired' => 'top-term-expired',
        'soon' => 'top-term-soon',
        'ok' => 'top-term-ok',
        default => 'top-term-none',
    };
    $iconName = in_array($state, ['expired', 'soon'], true) ? 'alert' : 'calendar';
    ?>
    <div class="top-term <?= $class ?>">
      <?= icon($iconName, 15) ?>
      <span class="top-term-left"><?= h(company_remaining_phrase($company)) ?></span>
      <span class="top-clock-dot" aria-hidden="true">·</span>
      <span class="top-term-exp"><?= h(company_expiry_date_label($company)) ?></span>
    </div>
    <?php
}

function render_nav_boot_script(): void
{
    ?>
<style id="vellisys-tabbar-pin">
/* Host is the only fixed layer - keeps the bar on the screen bottom even when
   ancestors use transform/overflow (common on admin + sheet preview pages). */
@media (max-width: 1024px) {
  html, body.desk-body, body.admin-body, body.sales-body {
    overflow-x: visible !important;
  }
  #app-tabbar-host,
  body > #app-tabbar-host {
    display: block !important;
    position: fixed !important;
    left: 0 !important;
    right: 0 !important;
    /* top/bottom are owned by pinAppTabbar (visualViewport) so the bar
       cannot drift mid-screen on iOS after chrome show/hide. */
    bottom: 0;
    top: auto;
    width: 100% !important;
    max-width: 100vw !important;
    margin: 0 !important;
    padding: 0 !important;
    z-index: 99999 !important;
    transform: none !important;
    -webkit-transform: none !important;
    translate: none !important;
    filter: none !important;
    pointer-events: none !important;
    background: transparent !important;
  }
  /* Soft keyboard overlays the bar; restore when the keyboard closes. */
  html.keyboard-open #app-tabbar-host,
  body.keyboard-open #app-tabbar-host {
    visibility: hidden !important;
    pointer-events: none !important;
  }
  #app-tabbar-host > nav.app-tabbar[data-app-tabbar],
  body > nav.app-tabbar[data-app-tabbar] {
    display: grid !important;
    position: relative !important;
    left: auto !important;
    right: auto !important;
    bottom: auto !important;
    top: auto !important;
    width: 100% !important;
    max-width: 100vw !important;
    margin: 0 !important;
    z-index: 1 !important;
    transform: none !important;
    -webkit-transform: none !important;
    pointer-events: auto !important;
  }
}
@media (min-width: 1025px) {
  #app-tabbar-host,
  nav.app-tabbar[data-app-tabbar] { display: none !important; }
}
</style>
<script>
(function () {
  function navScrim() { return document.querySelector('[data-nav-scrim]'); }
  function setNav(open) {
    open = !!open;
    document.body.classList.toggle('nav-open', open);
    document.documentElement.classList.toggle('nav-open', open);
    document.querySelectorAll('[data-nav-toggle]').forEach(function (btn) {
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    var scrim = navScrim();
    if (scrim) scrim.hidden = !open;
  }
  window.vellisysSetNav = setNav;
  function ensureHost() {
    var host = document.getElementById('app-tabbar-host');
    if (host) return host;
    if (!document.body) return null;
    host = document.createElement('div');
    host.id = 'app-tabbar-host';
    host.setAttribute('data-app-tabbar-host', '');
    document.body.appendChild(host);
    return host;
  }
  function pinBar() {
    var bar = document.querySelector('nav.app-tabbar');
    if (!bar || !document.body) return;
    var host = ensureHost();
    if (!host) return;
    if (window.matchMedia && window.matchMedia('(min-width: 1025px)').matches) {
      host.style.display = 'none';
      return;
    }
    if (bar.parentElement !== host) host.appendChild(bar);
    if (host.parentElement !== document.body) document.body.appendChild(host);
    if (typeof pinAppTabbar === 'function') {
      pinAppTabbar();
      return;
    }
    host.style.setProperty('display', 'block', 'important');
    host.style.setProperty('position', 'fixed', 'important');
    host.style.setProperty('left', '0px', 'important');
    host.style.setProperty('right', '0px', 'important');
    host.style.setProperty('bottom', '0px', 'important');
    host.style.setProperty('top', 'auto', 'important');
    host.style.setProperty('width', '100%', 'important');
    host.style.setProperty('z-index', '99999', 'important');
    host.style.setProperty('transform', 'none', 'important');
    host.style.setProperty('translate', 'none', 'important');
    host.style.setProperty('pointer-events', 'none', 'important');
    bar.style.setProperty('display', 'grid', 'important');
    bar.style.setProperty('position', 'relative', 'important');
    bar.style.setProperty('pointer-events', 'auto', 'important');
  }
  document.addEventListener('DOMContentLoaded', pinBar);
  window.addEventListener('load', pinBar);
  window.addEventListener('resize', pinBar);
  document.addEventListener('click', function (e) {
    var el = e.target;
    if (el && el.nodeType === 3) el = el.parentElement;
    if (!el || !el.closest) return;
    if (el.closest('[data-nav-toggle]')) {
      e.preventDefault();
      e.stopPropagation();
      setNav(!document.body.classList.contains('nav-open'));
      return;
    }
    if (el.closest('[data-nav-scrim]')) {
      setNav(false);
      return;
    }
    if (el.closest('[data-nav] a') && window.matchMedia('(max-width: 820px)').matches) {
      setNav(false);
    }
  }, true);
})();
</script>
    <?php
}

function render_page_loader(): void
{
    ?>
<style>
.page-loader{position:fixed;inset:0;z-index:400;display:flex;align-items:center;justify-content:center;background:transparent;pointer-events:none}
.page-loader-mark{width:92px;height:92px;border-radius:18px;background:transparent;position:relative;box-shadow:none}
.page-loader-dot{position:absolute;left:50%;top:50%;width:12px;height:12px;margin:-6px 0 0 -6px;border-radius:50%;background:var(--brand);transform:rotate(calc(var(--i)*60deg)) translateY(-22px);animation:page-loader-pulse .9s ease-in-out infinite;animation-delay:calc(var(--i)*.12s)}
@keyframes page-loader-pulse{0%,80%,100%{opacity:.22}40%{opacity:1}}
</style>
<div class="page-loader" id="page-loader" role="status" aria-live="polite" aria-label="Loading">
  <div class="page-loader-mark" aria-hidden="true">
    <span class="page-loader-dot" style="--i:0"></span>
    <span class="page-loader-dot" style="--i:1"></span>
    <span class="page-loader-dot" style="--i:2"></span>
    <span class="page-loader-dot" style="--i:3"></span>
    <span class="page-loader-dot" style="--i:4"></span>
    <span class="page-loader-dot" style="--i:5"></span>
  </div>
</div>
<script>
(function () {
  var el = document.getElementById('page-loader');
  if (!el) return;
  window.setTimeout(function () {
    el.classList.add('is-done');
    window.setTimeout(function () {
      if (el && el.parentNode) el.parentNode.removeChild(el);
    }, 220);
  }, 400);
})();
</script>
    <?php
}

function nav_item_allowed(array $item): bool
{
    $href = (string) ($item[0] ?? '');
    if ($href === '') {
        return false;
    }
    $file = (string) strtok($href, '?');
    $kind = '';
    if (str_contains($href, 'kind=')) {
        $kind = (string) substr((string) strstr($href, 'kind='), 5);
        $kind = (string) strtok($kind, '&');
    }
    return !function_exists('user_can_open') || user_can_open($file, $kind);
}

/** Drop empty groups after permission filtering. Each group: ['label' => string, 'items' => list]. */
function filter_nav_groups(array $groups): array
{
    $out = [];
    foreach ($groups as $group) {
        $items = [];
        foreach ($group['items'] ?? [] as $item) {
            if (is_array($item) && nav_item_allowed($item)) {
                $items[] = $item;
            }
        }
        if ($items !== []) {
            $out[] = [
                'label' => (string) ($group['label'] ?? ''),
                'items' => $items,
            ];
        }
    }
    return $out;
}

function layout_start(string $title, array $user, array $opts = []): void
{
    if (function_exists('handle_expired_account_actions')) {
        handle_expired_account_actions();
    }
    if (function_exists('handle_desk_welcome_dismiss')) {
        handle_desk_welcome_dismiss();
    }
    if (function_exists('handle_sms_announce_dismiss')) {
        handle_sms_announce_dismiss();
    }
    $brand = branding();
    $flash = flash();
    $kind = $opts['kind'] ?? ($_GET['kind'] ?? '');
    $here = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if ($here !== '' && function_exists('user_can_open') && !user_can_open($here, (string) $kind)) {
        flash('Your login cannot open that page.', 'err');
        redirect(function_exists('desk_home') ? desk_home() : 'dashboard.php');
    }
    // Grouped desk nav: work → books → accounts → ops → insights → support → account.
    $recordsOn = function_exists('company_records_enabled') && company_records_enabled();
    $recordsOnly = $recordsOn && company_records_only();
    $work = $recordsOnly ? [['records.php', 'Records', 'file']] : [['dashboard.php', 'Desk', 'desk']];
    if ($recordsOn && !$recordsOnly) {
        $work[] = ['records.php', 'Records', 'file'];
    }
    if (!$recordsOnly && function_exists('company_stock_enabled') && company_stock_enabled()) {
        $work[] = ['sale.php', 'Sale till', 'cart'];
        if (!function_exists('stock_can_buy') || stock_can_buy()) {
            $work[] = ['purchases.php', 'Purchases', 'expense'];
        }
    }
    $books = $recordsOnly ? [] : desk_kind_nav_items();
    if (!$recordsOnly && function_exists('company_stock_enabled') && company_stock_enabled()) {
        $books[] = ['stock.php', 'Stock', 'package'];
    }
    $ops = [];
    if (company_branches_enabled()) {
        $ops[] = ['branches.php', 'Branches', 'pin'];
    }
    if (company_planner_enabled() && is_desk_admin()) {
        $ops[] = ['planner.php', 'Planner', 'calendar'];
    }
    $ops[] = ['company_sms.php', 'SMS', 'phone'];
    $insights = [];
    if (company_pnl_enabled() && is_desk_admin()) {
        $insights[] = ['pnl.php', 'P&L', 'reports'];
    }
    $insights = array_merge($insights, [
        ['reports.php', 'Reports', 'reports'],
        ['activities.php', 'Activities', 'clock'],
    ]);
    $navGroups = filter_nav_groups([
        ['label' => 'Work', 'items' => $work],
        ['label' => 'Books', 'items' => $books],
        ['label' => 'Accounts', 'items' => $recordsOnly ? [] : array_values(array_filter([
            ['clients.php', 'Clients', 'building'],
            (!function_exists('company_has_module') || company_has_module('credit'))
                ? ['debtors.php', 'Debtors', 'clients']
                : null,
            (!function_exists('company_has_module') || company_has_module('credit'))
                ? ['creditors.php', 'Creditors', 'bank']
                : null,
        ]))],
        ['label' => 'Ops', 'items' => $ops],
        ['label' => 'Insights', 'items' => $insights],
        ['label' => 'Support', 'items' => [
            ['tutorials.php', 'Tutorials', 'book'],
            ['help.php', 'Need Help?', 'phone'],
            ['feedback.php', 'Feedback', 'help'],
        ]],
        ['label' => 'Account', 'items' => [
            ['settings.php', 'Settings', 'settings'],
        ]],
    ]);
    if (function_exists('record_site_visit')) {
        record_site_visit();
    }
    if (function_exists('touch_user_seen') && !empty($user['id'])) {
        touch_user_seen((int) $user['id']);
    }
    if (function_exists('folio_housekeep_daily')) {
        folio_housekeep_daily();
    }
    $notes = function_exists('desk_notifications_enabled') && desk_notifications_enabled()
        ? desk_notifications(40)
        : [];
    $noteCount = count($notes);
    $showBell = function_exists('desk_notifications_enabled') && desk_notifications_enabled();
    $plannerOn = function_exists('company_planner_enabled') && company_planner_enabled() && is_desk_admin();
    $stockOn = function_exists('company_stock_enabled') && company_stock_enabled();
    // Web Push sync runs from ping.php (not here). Apache mod_php cannot
    // finish the request early, so remote FCM/Mozilla calls were blocking TTFB.
    ?>
<!DOCTYPE html>
<html lang="en"<?= function_exists('folio_html_root_attrs') ? folio_html_root_attrs() : '' ?>>
<head>
  <meta charset="utf-8">
  <?php
    // overlays-content: soft keyboard covers the bottom tab bar instead of
    // shoving it up mid-screen / on top of the keys.
    $viewportContent = 'width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=overlays-content';
    if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'document_view.php') {
        $viewportContent .= ', maximum-scale=5';
    }
    ?>
  <meta name="viewport" content="<?= h($viewportContent) ?>">
  <title><?= h($title) ?> · <?= h(product_name()) ?></title>
  <?php if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'document_view.php'): ?>
  <meta name="format-detection" content="telephone=no,email=no,address=no,date=no">
  <?php endif; ?>
  <?php product_icons(); ?>
  <?php folio_css_links(); ?>
  <?php folio_font_links(); ?>
  <style>:root { <?= brand_css_vars() ?> }</style>
  <?php render_nav_boot_script(); ?>
</head>
<body class="desk-body<?= $here === 'settings.php' ? ' settings-page' : '' ?><?= (function_exists('sales_demo_active') && sales_demo_active()) ? ' sales-demo-desk' : '' ?>">
<?php render_page_loader(); ?>
<div class="app">
  <div class="nav-scrim" data-nav-scrim hidden></div>
  <button type="button" class="bell-scrim" data-bell-scrim hidden aria-label="Close notifications"></button>
  <aside class="nav" data-nav>
    <a class="brand" href="<?= h(url(function_exists('desk_home') ? desk_home() : 'dashboard.php')) ?>" title="<?= h($brand['name']) ?>">
      <?php $navLogo = logo_url($brand); ?>
      <?php if ($navLogo !== ''): ?>
        <img class="brand-logo" src="<?= h($navLogo) ?>" alt="<?= h($brand['name']) ?>">
      <?php else: ?>
        <span class="brand-logo brand-logo-initials" aria-hidden="true"><?= h(brand_initials($brand)) ?></span>
      <?php endif; ?>
    </a>
    <nav>
      <?php foreach ($navGroups as $group): ?>
        <div class="nav-group">
          <?php if (($group['label'] ?? '') !== ''): ?>
            <p class="nav-group-label"><?= h((string) $group['label']) ?></p>
          <?php endif; ?>
          <?php foreach ($group['items'] as [$href, $label, $iconName]):
              $file = strtok($href, '?');
              $active = $file === $here && (strpos($href, 'kind=') === false || str_contains($href, 'kind=' . $kind));
              if (in_array($here, ['document_view.php', 'document_new.php', 'document_email.php', 'document_action.php'], true)) {
                  $active = $file === 'documents.php' && str_contains($href, 'kind=' . $kind);
                  if ($here === 'document_action.php' && isset($_GET['pay'])) {
                      $active = $file === 'creditors.php' || ($file === 'documents.php' && str_contains($href, 'kind=expense'));
                  }
                  if ($here === 'document_action.php' && isset($_GET['receive'])) {
                      $active = $file === 'debtors.php' || ($file === 'documents.php' && str_contains($href, 'kind=invoice'));
                  }
              }
              if (in_array($here, ['client_view.php', 'client_edit.php'], true)) {
                  $active = $file === 'clients.php';
              }
              if (str_starts_with($here, 'planner')) {
                  $active = $file === 'planner.php' || str_starts_with((string) $file, 'planner');
                  if ($file === 'planner.php') {
                      $active = in_array($here, ['planner.php', 'planner_notes.php', 'planner_goals.php', 'planner_budget.php', 'planner_calendar.php'], true);
                  } else {
                      $active = $file === $here;
                  }
              }
              if (str_starts_with($here, 'pnl')) {
                  $active = $file === 'pnl.php' || str_starts_with((string) $file, 'pnl');
              }
              if (in_array($here, ['stock.php', 'sale.php', 'purchases.php'], true)) {
                  $active = $file === $here;
              }
              if ($here === 'branding.php') {
                  $active = $file === 'settings.php';
              }
              if ($here === 'branches.php') {
                  $active = $file === 'branches.php';
              }
              if (in_array($here, ['company_sms.php', 'company_sms_buy.php'], true)) {
                  $active = $file === 'company_sms.php';
              }
              ?>
            <a class="<?= $active ? 'is-on' : '' ?>" href="<?= h(url($href)) ?>" title="<?= h($label) ?>"><?= icon($iconName, 18) ?><span><?= h($label) ?></span></a>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>
    </nav>
    <div class="nav-user">
      <span class="nav-user-name"><?= icon('user', 16) ?><span><?= h($user['name']) ?></span></span>
      <span class="nav-user-mail"><?= h($user['email']) ?></span>
      <?php if (!empty($user['job_title'])): ?>
        <span class="nav-user-mail"><?= h((string) $user['job_title']) ?></span>
      <?php endif; ?>
      <?php if (company_branches_enabled()): ?>
        <span class="nav-user-mail"><?= h(company_branch_label(isset($user['branch_id']) ? (int) $user['branch_id'] : 0)) ?></span>
      <?php endif; ?>
      <?php if (is_acting_admin()): ?>
        <a href="<?= h(url('admin_desk.php?leave=1')) ?>" title="Leave desk"><?= icon('logout', 15) ?><span>Leave desk</span></a>
      <?php endif; ?>
      <?php if (function_exists('sales_demo_active') && sales_demo_active()):
          $leaveTesting = !empty($_SESSION['sales_demo_return']['from_testing']);
          $leaveHref = $leaveTesting ? 'sales_desk.php?leave=1' : 'sales_demo.php?leave=1';
          $leaveLabel = $leaveTesting ? 'Leave desk' : 'Leave demo';
          ?>
        <a href="<?= h(url($leaveHref)) ?>" title="<?= h($leaveLabel) ?>"><?= icon('logout', 15) ?><span><?= h($leaveLabel) ?></span></a>
      <?php endif; ?>
      <a href="<?= h(url('logout.php')) ?>" title="Sign out"><?= icon('logout', 15) ?><span>Sign out</span></a>
    </div>
  </aside>
  <div class="main">
    <?php if (is_acting_admin()): ?>
      <div class="acting-bar">
        <span>Working the desk for <strong><?= h($brand['name']) ?></strong></span>
        <a href="<?= h(url('admin_desk.php?leave=1')) ?>">Leave desk</a>
      </div>
    <?php endif; ?>
    <?php if (function_exists('sales_demo_active') && sales_demo_active()):
        $leaveTesting = !empty($_SESSION['sales_demo_return']['from_testing']);
        $leaveHref = $leaveTesting ? 'sales_desk.php?leave=1' : 'sales_demo.php?leave=1';
        ?>
      <div class="acting-bar">
        <span><?= $leaveTesting ? 'Client testing desk · walkthrough' : 'Sales demo desk · show this to clients' ?></span>
        <a href="<?= h(url($leaveHref)) ?>"><?= $leaveTesting ? 'Leave desk' : 'Leave demo' ?></a>
      </div>
    <?php endif; ?>
    <header class="top">
      <button class="nav-toggle" type="button" data-nav-toggle aria-label="Menu" aria-expanded="false"><?= icon('menu', 20) ?></button>
      <div class="top-meta">
        <?php render_top_clock(); ?>
      </div>
      <div class="top-actions">
        <?php render_top_search(); ?>
        <?php if (!function_exists('user_can_open') || user_can_open('settings.php')): ?>
        <a class="header-settings<?= in_array($here, ['settings.php', 'branding.php'], true) ? ' is-on' : '' ?>" href="<?= h(url('settings.php')) ?>" title="Settings" aria-label="Settings"><?= icon('settings', 20) ?></a>
        <?php endif; ?>
        <?php if ($showBell): ?>
          <details class="top-bell">
            <summary class="header-settings<?= $noteCount ? ' has-badge' : '' ?>" title="Notifications" aria-label="Notifications">
              <?= icon('bell', 20) ?>
              <?php if ($noteCount): ?><span class="top-bell-count"><?= (int) $noteCount ?></span><?php endif; ?>
            </summary>
            <div class="top-bell-panel">
              <strong>Coming up</strong>
              <?php if (!$notes): ?>
                <p class="muted">No deadlines, essentials or low stock right now.</p>
              <?php else: ?>
                <ul>
                  <?php foreach ($notes as $n): ?>
                    <li class="top-bell-item">
                      <div class="top-bell-main">
                        <a href="<?= h($n['href']) ?>">
                          <span class="top-bell-title"><?= h($n['title']) ?></span>
                          <span class="top-bell-meta"><?= h($n['meta']) ?></span>
                        </a>
                        <form class="top-bell-dismiss" method="post" action="<?= h(url('notify_action.php')) ?>">
                          <?= csrf_field() ?>
                          <input type="hidden" name="action" value="dismiss">
                          <input type="hidden" name="key" value="<?= h((string) ($n['key'] ?? '')) ?>">
                          <button type="submit" class="top-bell-x" title="Dismiss" aria-label="Dismiss"><?= icon('x', 14) ?></button>
                        </form>
                      </div>
                      <?php if (!empty($n['actions'])): ?>
                        <div class="top-bell-actions">
                          <?php foreach ($n['actions'] as $act): ?>
                            <?php if (!empty($act['href'])): ?>
                              <a class="<?= h($act['class'] ?? 'btn ghost sm') ?>" href="<?= h($act['href']) ?>"><?= h($act['label']) ?></a>
                            <?php else: ?>
                              <form method="post" action="<?= h(url('notify_action.php')) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="<?= h((string) ($act['action'] ?? '')) ?>">
                                <input type="hidden" name="key" value="<?= h((string) ($n['key'] ?? '')) ?>">
                                <?php if (!empty($n['event_id'])): ?>
                                  <input type="hidden" name="event_id" value="<?= (int) $n['event_id'] ?>">
                                <?php endif; ?>
                                <button class="<?= h($act['class'] ?? 'btn sm') ?>" type="submit"><?= h($act['label']) ?></button>
                              </form>
                            <?php endif; ?>
                          <?php endforeach; ?>
                        </div>
                      <?php endif; ?>
                    </li>
                  <?php endforeach; ?>
                </ul>
              <?php endif; ?>
              <?php if ($plannerOn && $stockOn): ?>
                <div class="top-bell-feet">
                  <a class="top-bell-foot" href="<?= h(url('planner.php')) ?>">Open Planner</a>
                  <a class="top-bell-foot" href="<?= h(url('stock.php?tab=items')) ?>">Open Stock</a>
                </div>
              <?php elseif ($plannerOn): ?>
                <a class="top-bell-foot" href="<?= h(url('planner.php')) ?>">Open Planner</a>
              <?php elseif ($stockOn): ?>
                <a class="top-bell-foot" href="<?= h(url('stock.php?tab=items')) ?>">Open Stock</a>
              <?php endif; ?>
            </div>
          </details>
        <?php endif; ?>
        <button class="btn ghost" type="button" data-quick><?= icon('plus', 16) ?><span class="quick-label">Quick add</span></button>
      </div>
    </header>
    <?php if ($flash): ?>
      <div class="flash flash-<?= h($flash['type']) ?>"><?= $flash['type'] === 'ok' ? icon('check', 16) : icon('alert', 16) ?><?= h($flash['text']) ?></div>
    <?php endif; ?>
    <?php
      // Open/close day only gates Sale - never block invoices, receipts or other documents.
    ?>
    <div class="content">
<?php
}

function layout_admin_start(string $title, array $user): void
{
    $GLOBALS['folio_layout_admin'] = true;
    if (function_exists('touch_user_seen')) {
        touch_user_seen((int) $user['id']);
    }
    if (function_exists('folio_housekeep_daily')) {
        folio_housekeep_daily();
    }
    $flash = flash();
    $here = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $signupNew = new_signup_count();
    $questionNew = new_question_count();
    $feedbackNew = function_exists('desk_feedback_new_count') ? desk_feedback_new_count() : 0;
    if (function_exists('record_site_visit')) {
        record_site_visit();
    }
    // Grouped platform nav: overview → inbox → companies → sales → money → site → platform.
    $navGroups = [
        ['label' => 'Overview', 'items' => [
            ['admin_dashboard.php', 'Dashboard', 'reports'],
            ['admin_reports.php?range=today', 'Reports', 'file'],
        ]],
        ['label' => 'Inbox', 'items' => [
            ['admin_signups.php', 'Sign-ups', 'letter'],
            ['admin_questions.php', 'Questions', 'help'],
            ['admin_feedback.php', 'Feedback', 'letter'],
        ]],
        ['label' => 'Companies', 'items' => [
            ['admin_companies.php', 'Companies', 'building'],
            ['admin_restore.php', 'Restore', 'file'],
            ['admin_locations.php?range=today', 'Locations', 'pin'],
        ]],
        ['label' => 'Sales', 'items' => [
            ['admin_sales.php?range=today', 'Sales', 'cart'],
            ['admin_sales.php?tab=messages', 'Messages', 'mail'],
            ['sales_demo.php', 'Demo', 'building'],
            ['admin_passwords.php', 'Passwords', 'lock'],
        ]],
        ['label' => 'Money', 'items' => [
            ['admin_finances.php?range=today', 'Finances', 'bank'],
            ['admin_company_sms.php', 'Company SMS', 'phone'],
        ]],
        ['label' => 'Site', 'items' => [
            ['admin_landing.php', 'Landing', 'image'],
            ['admin_mail.php', 'Email', 'send'],
            ['admin_sms.php', 'SMS', 'phone'],
        ]],
        ['label' => 'Platform', 'items' => [
            ['admin_system.php?range=today', 'System', 'clock'],
            ['admin_settings.php', 'Settings', 'settings'],
            ['admin_admins.php', 'Admins', 'user'],
        ]],
    ];
    $notes = platform_notifications(40);
    $noteCount = count($notes);
    $salesMsgUnread = function_exists('sales_admin_unread_count') ? sales_admin_unread_count((int) $user['id']) : 0;
    // Web Push sync runs from ping.php - keep admin HTML off remote push latency.
    ?>
<!DOCTYPE html>
<html lang="en"<?= function_exists('folio_html_root_attrs') ? folio_html_root_attrs() : '' ?>>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=overlays-content">
  <title><?= h($title) ?> · <?= h(product_name()) ?> admin</title>
  <?php product_icons(); ?>
  <?php folio_css_links(); ?>
  <?php folio_font_links(); ?>
  <style>:root { <?= product_css_vars() ?> }</style>
  <?php render_nav_boot_script(); ?>
</head>
<body class="desk-body admin-body<?= $here === 'admin_settings.php' ? ' settings-page' : '' ?>">
<?php render_page_loader(); ?>
<div class="app">
  <div class="nav-scrim" data-nav-scrim hidden></div>
  <button type="button" class="bell-scrim" data-bell-scrim hidden aria-label="Close notifications"></button>
  <aside class="nav" data-nav>
    <a class="brand" href="<?= h(url('admin_dashboard.php')) ?>">
      <img class="brand-logo" src="<?= h(product_mark_url()) ?>" alt="<?= h(product_name()) ?>">
      <strong>Platform admin</strong>
    </a>
    <nav>
      <?php foreach ($navGroups as $group): ?>
        <div class="nav-group">
          <?php if (($group['label'] ?? '') !== ''): ?>
            <p class="nav-group-label"><?= h((string) $group['label']) ?></p>
          <?php endif; ?>
          <?php foreach ($group['items'] as [$href, $label, $iconName]):
              $file = strtok($href, '?');
              $active = $file === $here
                  || (in_array($here, ['admin_company.php', 'admin_company_new.php'], true) && $file === 'admin_companies.php')
                  || ($here === 'admin_restore.php' && $file === 'admin_restore.php')
                  || ($here === 'admin_question.php' && $file === 'admin_questions.php')
                  || ($here === 'admin_feedback.php' && $file === 'admin_feedback.php')
                  || (str_starts_with($here, 'admin_sales') && $file === 'admin_sales.php' && !str_contains($href, 'tab=messages') && (string) ($_GET['tab'] ?? '') !== 'messages')
                  || ($file === 'admin_sales.php' && str_contains($href, 'tab=messages') && $here === 'admin_sales.php' && (string) ($_GET['tab'] ?? '') === 'messages')
                  || ($here === 'sales_demo.php' && $file === 'sales_demo.php')
                  || ($here === 'admin_passwords.php' && $file === 'admin_passwords.php');
              $count = 0;
              if ($file === 'admin_signups.php') {
                  $count = $signupNew;
              } elseif ($file === 'admin_questions.php') {
                  $count = $questionNew;
              } elseif ($file === 'admin_feedback.php') {
                  $count = $feedbackNew;
              } elseif ($file === 'admin_sales.php' && str_contains($href, 'tab=messages')) {
                  $count = $salesMsgUnread;
                  $active = $here === 'admin_sales.php' && (string) ($_GET['tab'] ?? '') === 'messages';
              }
              ?>
            <a class="<?= $active ? 'is-on' : '' ?>" href="<?= h(url($href)) ?>" title="<?= h($label) ?>"<?= $count ? ' data-badge="' . (int) $count . '"' : '' ?>><?= icon($iconName, 18) ?><span><?= h($label) ?></span></a>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>
    </nav>
    <div class="nav-user">
      <span class="nav-user-name"><?= icon('user', 16) ?><span><?= h($user['name']) ?></span></span>
      <span class="nav-user-mail"><?= h($user['email']) ?></span>
      <a href="<?= h(url('logout.php')) ?>" title="Sign out"><?= icon('logout', 15) ?><span>Sign out</span></a>
    </div>
  </aside>
  <div class="main">
    <header class="top">
      <button class="nav-toggle" type="button" data-nav-toggle aria-label="Menu" aria-expanded="false"><?= icon('menu', 20) ?></button>
      <div class="top-meta">
        <?php render_top_clock(); ?>
      </div>
      <div class="top-actions">
        <?php render_top_search(); ?>
        <a class="header-settings<?= $here === 'admin_settings.php' ? ' is-on' : '' ?>" href="<?= h(url('admin_settings.php')) ?>" title="Settings" aria-label="Settings"><?= icon('settings', 20) ?></a>
        <details class="top-bell">
          <summary class="header-settings<?= $noteCount ? ' has-badge' : '' ?>" title="Notifications" aria-label="Notifications">
            <?= icon('bell', 20) ?>
            <?php if ($noteCount): ?><span class="top-bell-count"><?= (int) $noteCount ?></span><?php endif; ?>
          </summary>
          <div class="top-bell-panel">
            <strong>Platform</strong>
            <?php if (!$notes): ?>
              <p class="muted">No open sign-ups, questions or renewals right now.</p>
            <?php else: ?>
              <ul>
                <?php foreach ($notes as $n): ?>
                  <li class="top-bell-item">
                    <div class="top-bell-main">
                      <a href="<?= h($n['href']) ?>">
                        <span class="top-bell-title"><?= h($n['title']) ?></span>
                        <span class="top-bell-meta"><?= h($n['meta']) ?></span>
                      </a>
                      <form class="top-bell-dismiss" method="post" action="<?= h(url('notify_action.php')) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="dismiss">
                        <input type="hidden" name="key" value="<?= h((string) ($n['key'] ?? '')) ?>">
                        <button type="submit" class="top-bell-x" title="Dismiss" aria-label="Dismiss"><?= icon('x', 14) ?></button>
                      </form>
                    </div>
                    <?php if (!empty($n['actions'])): ?>
                      <div class="top-bell-actions">
                        <?php foreach ($n['actions'] as $act): ?>
                          <?php if (!empty($act['href'])): ?>
                            <a class="<?= h($act['class'] ?? 'btn ghost sm') ?>" href="<?= h($act['href']) ?>"><?= h($act['label']) ?></a>
                          <?php elseif (!empty($act['action'])): ?>
                            <form method="post" action="<?= h(url('notify_action.php')) ?>">
                              <?= csrf_field() ?>
                              <input type="hidden" name="action" value="<?= h((string) $act['action']) ?>">
                              <input type="hidden" name="key" value="<?= h((string) ($n['key'] ?? '')) ?>">
                              <?php if (!empty($act['alert_id'])): ?>
                                <input type="hidden" name="alert_id" value="<?= (int) $act['alert_id'] ?>">
                              <?php endif; ?>
                              <button class="<?= h($act['class'] ?? 'btn sm') ?>" type="submit"><?= h((string) ($act['label'] ?? 'Go')) ?></button>
                            </form>
                          <?php endif; ?>
                        <?php endforeach; ?>
                      </div>
                    <?php endif; ?>
                  </li>
                <?php endforeach; ?>
              </ul>
            <?php endif; ?>
            <a class="top-bell-foot" href="<?= h(url('admin_signups.php')) ?>">Open sign-ups</a>
          </div>
        </details>
        <a class="btn" href="<?= h(url('admin_company_new.php')) ?>"><?= icon('plus', 16) ?>New company</a>
      </div>
    </header>
    <?php if ($flash): ?>
      <div class="flash flash-<?= h($flash['type']) ?>"><?= $flash['type'] === 'ok' ? icon('check', 16) : icon('alert', 16) ?><?= h($flash['text']) ?></div>
    <?php endif; ?>
    <?php $envWarn = function_exists('folio_is_live_host') && folio_is_live_host() ? folio_security_env_warnings() : []; ?>
    <?php if ($envWarn): ?>
      <?php folio_log_missing_env_once($envWarn); ?>
      <div class="flash flash-err"><?= icon('alert', 16) ?>Security setup: these host settings are not set yet - <?= h(implode(', ', $envWarn)) ?>. Add them in Dokploy (Environment) and redeploy. The app keeps working in the meantime.</div>
    <?php endif; ?>
    <div class="content">
<?php
}

function render_desk_calculator(): void
{
    ?>
<div class="desk-calc" data-desk-calc>
  <div class="desk-calc-pad" data-calc-pad hidden>
    <div class="desk-calc-head">
      <strong>Calculator</strong>
      <button type="button" class="desk-calc-close" data-calc-toggle aria-label="Close calculator"><?= icon('x', 18) ?></button>
    </div>
    <div class="desk-calc-tools">
      <button type="button" class="desk-calc-tool" data-calc="history"><?= icon('clock', 16) ?> History</button>
      <button type="button" class="desk-calc-tool" data-calc="copy"><?= icon('copy', 16) ?> Copy</button>
    </div>
    <ol class="desk-calc-history" data-calc-history hidden></ol>
    <div class="desk-calc-screen" data-calc-screen>0</div>
    <div class="desk-calc-keys">
      <button type="button" class="desk-calc-key op" data-calc="clear">C</button>
      <button type="button" class="desk-calc-key op" data-calc="back" aria-label="Backspace"><?= icon('backspace', 16) ?></button>
      <button type="button" class="desk-calc-key op" data-calc="op" data-op="/">÷</button>
      <button type="button" class="desk-calc-key op" data-calc="op" data-op="*">×</button>
      <button type="button" class="desk-calc-key num" data-calc="digit" data-digit="7">7</button>
      <button type="button" class="desk-calc-key num" data-calc="digit" data-digit="8">8</button>
      <button type="button" class="desk-calc-key num" data-calc="digit" data-digit="9">9</button>
      <button type="button" class="desk-calc-key op" data-calc="op" data-op="-">-</button>
      <button type="button" class="desk-calc-key num" data-calc="digit" data-digit="4">4</button>
      <button type="button" class="desk-calc-key num" data-calc="digit" data-digit="5">5</button>
      <button type="button" class="desk-calc-key num" data-calc="digit" data-digit="6">6</button>
      <button type="button" class="desk-calc-key op" data-calc="op" data-op="+">+</button>
      <button type="button" class="desk-calc-key num" data-calc="digit" data-digit="1">1</button>
      <button type="button" class="desk-calc-key num" data-calc="digit" data-digit="2">2</button>
      <button type="button" class="desk-calc-key num" data-calc="digit" data-digit="3">3</button>
      <button type="button" class="desk-calc-key eq" data-calc="eq">=</button>
      <button type="button" class="desk-calc-key num zero" data-calc="digit" data-digit="0">0</button>
      <button type="button" class="desk-calc-key num" data-calc="dot">.</button>
    </div>
  </div>
  <button type="button" class="desk-calc-fab" data-calc-toggle aria-label="Open calculator"><?= icon('calculator', 22) ?></button>
</div>
    <?php
}

function render_app_tabbar(): void
{
    $here = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $kind = (string) ($_GET['kind'] ?? '');
    $reportsHref = function_exists('user_can_open') && user_can_open('reports.php') ? 'reports.php' : 'debtors.php';
    if (function_exists('company_records_only') && company_records_only()) {
        $canNew = function_exists('user_can_records') && user_can_records('create');
        ?>
<nav class="app-tabbar app-tabbar-records" aria-label="App" data-app-tabbar>
  <a class="app-tab<?= $here === 'records.php' ? ' is-on' : '' ?>" href="<?= h(url('records.php')) ?>">
    <?= icon('file', 22) ?><span>Records</span>
  </a>
  <?php if ($canNew): ?>
  <a class="app-tab app-tab-create" href="<?= h(url('records.php?new=1')) ?>" aria-label="New record">
    <span class="app-tab-plus"><?= icon('plus', 26) ?></span>
    <span>New</span>
  </a>
  <?php endif; ?>
  <a class="app-tab<?= in_array($here, ['settings.php', 'branding.php'], true) ? ' is-on' : '' ?>" href="<?= h(url('settings.php')) ?>">
    <?= icon('settings', 22) ?><span>Settings</span>
  </a>
</nav>
        <?php
        return;
    }
    $homeHref = function_exists('desk_home') ? desk_home() : 'dashboard.php';
    $homeFile = (string) strtok($homeHref, '?');
    $tillHome = $homeFile === 'sale.php';
    $homeOn = $tillHome ? ($here === 'sale.php') : ($here === 'dashboard.php');
    $clientsOn = in_array($here, ['clients.php', 'client_view.php', 'client_edit.php'], true);
    $repOn = in_array($here, ['reports.php', 'pnl.php', 'pnl_entries.php', 'pnl_savings.php', 'pnl_banking.php', 'debtors.php'], true);
    $canClients = !function_exists('user_can_open') || user_can_open('clients.php');
    $canReports = function_exists('user_can_open') && user_can_open('reports.php');
    $canDebtors = function_exists('user_can_open') && user_can_open('debtors.php');
    if (!$canReports && $canDebtors) {
        $reportsHref = 'debtors.php';
    } elseif ($canReports) {
        $reportsHref = 'reports.php';
    } else {
        $reportsHref = '';
    }
    ?>
<nav class="app-tabbar" aria-label="App" data-app-tabbar>
  <a class="app-tab<?= $homeOn ? ' is-on' : '' ?>" href="<?= h(url($homeHref)) ?>">
    <?= icon($tillHome ? 'cart' : 'home', 22) ?><span><?= $tillHome ? 'Sale till' : 'Dashboard' ?></span>
  </a>
  <?php if ($canClients): ?>
  <a class="app-tab<?= $clientsOn ? ' is-on' : '' ?>" href="<?= h(url('clients.php')) ?>">
    <?= icon('building', 22) ?><span>Clients</span>
  </a>
  <?php endif; ?>
  <button type="button" class="app-tab app-tab-create" data-quick aria-label="Create">
    <span class="app-tab-plus"><?= icon('plus', 26) ?></span>
    <span>Create</span>
  </button>
  <?php if ($reportsHref !== ''): ?>
  <a class="app-tab<?= $repOn ? ' is-on' : '' ?>" href="<?= h(url($reportsHref)) ?>">
    <?= icon('reports', 22) ?><span>Reports</span>
  </a>
  <?php endif; ?>
  <button type="button" class="app-tab" data-calc-toggle aria-label="Calculator">
    <?= icon('calculator', 22) ?><span>Calculator</span>
  </button>
</nav>
    <?php
}

function render_admin_tabbar(): void
{
    $here = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $dashOn = $here === 'admin_dashboard.php';
    $companiesOn = in_array($here, ['admin_companies.php', 'admin_company.php', 'admin_company_new.php'], true);
    $salesOn = str_starts_with($here, 'admin_sales') || $here === 'sales_demo.php' || $here === 'admin_passwords.php';
    $reportsOn = $here === 'admin_reports.php';
    $systemOn = in_array($here, ['admin_system.php', 'admin_settings.php', 'admin_admins.php'], true);
    ?>
<nav class="app-tabbar admin-tabbar" aria-label="Admin" data-app-tabbar>
  <a class="app-tab<?= $dashOn ? ' is-on' : '' ?>" href="<?= h(url('admin_dashboard.php')) ?>">
    <?= icon('home', 22) ?><span>Dashboard</span>
  </a>
  <a class="app-tab<?= $companiesOn ? ' is-on' : '' ?>" href="<?= h(url('admin_companies.php')) ?>">
    <?= icon('building', 22) ?><span>Companies</span>
  </a>
  <a class="app-tab<?= $salesOn ? ' is-on' : '' ?>" href="<?= h(url('admin_sales.php?range=today')) ?>">
    <?= icon('cart', 22) ?><span>Sales</span>
  </a>
  <a class="app-tab<?= $reportsOn ? ' is-on' : '' ?>" href="<?= h(url('admin_reports.php?range=today')) ?>">
    <?= icon('file', 22) ?><span>Reports</span>
  </a>
  <a class="app-tab<?= $systemOn ? ' is-on' : '' ?>" href="<?= h(url('admin_system.php?range=today')) ?>">
    <?= icon('clock', 22) ?><span>System</span>
  </a>
</nav>
    <?php
}

function render_top_search(): void
{
    $here = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $q = function_exists('search_query') ? search_query() : trim((string) ($_GET['q'] ?? ''));
    $placeholder = function_exists('search_placeholder') ? search_placeholder() : 'Search…';
    $on = $here === 'search.php';
    ?>
    <div class="top-search<?= $on && $q !== '' ? ' is-open' : '' ?>" data-top-search>
      <button class="header-settings top-search-toggle" type="button" data-search-toggle aria-label="Search" title="Search"><?= icon('search', 20) ?></button>
      <form class="top-search-form" action="<?= h(url('search.php')) ?>" method="get" role="search" data-search-form>
        <span class="top-search-icon" aria-hidden="true"><?= icon('search', 16) ?></span>
        <input class="top-search-input" type="search" name="q" value="<?= h($q) ?>" placeholder="<?= h($placeholder) ?>" autocomplete="off" data-search-input aria-label="Search">
        <button class="top-search-close" type="button" data-search-close aria-label="Close search"><?= icon('x', 16) ?></button>
        <div class="top-search-live" data-search-live hidden></div>
      </form>
    </div>
    <?php
}

function layout_end(string $extra = ''): void
{
    $admin = !empty($GLOBALS['folio_layout_admin']) || str_starts_with(basename($_SERVER['SCRIPT_NAME'] ?? ''), 'admin_');
    ?>
    </div>
  </div>
</div>

<?php if (!$admin):
    $quickRecordsOn = function_exists('company_records_enabled') && company_records_enabled();
    $quickRecordsOnly = $quickRecordsOn && company_records_only();
    $createItems = $quickRecordsOnly ? [] : desk_kind_nav_items();
    $createLead = [];
    $createMore = [];
    foreach ($createItems as $item) {
        $qKind = (string) ($item[3] ?? '');
        if (in_array($qKind, ['invoice', 'quotation'], true)) {
            $createLead[] = $item;
        } else {
            $createMore[] = $item;
        }
    }
    ?>
<div class="quick-scrim" hidden data-quick-scrim></div>
<div class="quick" hidden data-quick-panel>
  <div class="quick-head">
    <div>
      <strong>Create</strong>
      <span>Pick a document or a client</span>
    </div>
    <button type="button" class="quick-close" data-quick-close aria-label="Close"><?= icon('x', 18) ?></button>
  </div>
  <?php if ($createLead): ?>
  <div class="quick-featured">
    <?php foreach ($createLead as [$href, $label, $iconName, $qKind]): ?>
      <a class="quick-card<?= $qKind === 'invoice' ? ' is-primary' : '' ?>" href="<?= h(url('document_new.php?kind=' . $qKind)) ?>">
        <?= icon($iconName, 20) ?>
        <span><?= h(kind_meta($qKind)['singular']) ?></span>
      </a>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
  <?php if ($createMore): ?>
  <p>More documents</p>
  <?php foreach ($createMore as [$href, $label, $iconName, $qKind]): ?>
    <a href="<?= h(url('document_new.php?kind=' . $qKind)) ?>"><?= icon($iconName) ?><?= h($qKind === 'expense' ? 'Expense' : kind_meta($qKind)['singular']) ?></a>
  <?php endforeach; ?>
  <?php endif; ?>
  <?php
  $stockOn = !$quickRecordsOnly && function_exists('company_stock_enabled') && company_stock_enabled();
  $showSale = $stockOn && user_can_open('sale.php');
  $showPurch = $stockOn && user_can_open('purchases.php');
  $showStock = $stockOn && user_can_open('stock.php');
  if ($showSale || $showPurch || $showStock):
  ?>
  <p>Stock</p>
  <?php if ($showSale): ?><a href="<?= h(url('sale.php')) ?>"><?= icon('cart') ?>Sale till</a><?php endif; ?>
  <?php if ($showPurch): ?><a href="<?= h(url('purchases.php')) ?>"><?= icon('expense') ?>Purchases</a><?php endif; ?>
  <?php if ($showStock): ?><a href="<?= h(url('stock.php')) ?>"><?= icon('package') ?>Stock</a><?php endif; ?>
  <?php endif; ?>
  <?php
    $showQuickClient = !$quickRecordsOnly && (!function_exists('user_can_open') || user_can_open('clients.php'));
    $showQuickRecord = $quickRecordsOn && user_can_records('create');
    if ($showQuickClient || $showQuickRecord):
  ?>
  <p>Workspace</p>
  <?php if ($showQuickClient): ?><a href="<?= h(url('client_edit.php')) ?>"><?= icon('clients') ?>Client</a><?php endif; ?>
  <?php if ($showQuickRecord): ?><a href="<?= h(url('records.php?new=1')) ?>"><?= icon('file') ?>Record</a><?php endif; ?>
  <?php endif; ?>
</div>
<?php render_desk_calculator(); ?>
<?php render_app_tabbar(); ?>
<?php else: ?>
<?php render_admin_tabbar(); ?>
<?php endif; ?>
<script src="<?= h(asset('js/app.js')) ?>" defer></script>
<script src="<?= h(asset('js/pwa.js')) ?>" defer></script>
<script src="<?= h(asset('js/push.js')) ?>" defer></script>
<?php if (function_exists('current_user') && current_user()): ?>
<script>
(function () {
  var ping = <?= json_encode(url('ping.php')) ?>;
  function beat(ms, path) {
    var q = ping;
    if (ms) {
      q += '?ms=' + encodeURIComponent(ms);
      if (path) q += '&path=' + encodeURIComponent(path);
    }
    try { fetch(q, { credentials: 'same-origin', cache: 'no-store' }); } catch (e) {}
  }
  function first() {
    var ms = 0;
    var path = location.pathname || '';
    try {
      var nav = performance.getEntriesByType && performance.getEntriesByType('navigation')[0];
      if (nav && nav.duration) {
        // Full navigation (TTFB + download + parse + load) - not footer-script delta.
        ms = Math.round(nav.duration);
      } else if (performance.timing) {
        var t = performance.timing;
        if (t.navigationStart && t.loadEventEnd) {
          ms = Math.round(t.loadEventEnd - t.navigationStart);
        }
      }
    } catch (e) {}
    if (ms > 0) beat(ms, path);
  }
  if (document.readyState === 'complete') first();
  else window.addEventListener('load', first);
  setInterval(function () { beat(0); }, 45000);
})();
</script>
<?php endif; ?>
<?php
$here = basename($_SERVER['SCRIPT_NAME'] ?? '');
$sheetJs = in_array($here, ['document_view.php', 'document_new.php', 'document_action.php', 'share.php', 'document_download.php', 'document_pdf.php', 'document_sheet.php', 'documents.php'], true);
$pdfJs = $sheetJs || in_array($here, ['dashboard.php', 'debtors.php', 'creditors.php', 'client_view.php', 'reports.php', 'stock.php', 'sale.php', 'purchases.php', 'planner.php', 'document_email.php', 'document_new.php'], true);
if ($sheetJs): ?>
<script src="<?= h(asset('js/sheet-fit.js')) ?>"></script>
<?php endif; ?>
<?php if ($pdfJs): ?>
<script src="<?= h(asset('js/pdf-download.js')) ?>" defer data-html2pdf="<?= h(asset('js/vendor/html2pdf.bundle.min.js')) ?>"></script>
<?php endif; ?>
<?php if (!$admin && function_exists('render_expired_account_pop')) {
    render_expired_account_pop(current_user() ?: []);
} ?>
<?php if (!$admin && function_exists('render_desk_welcome_pop')) {
    render_desk_welcome_pop(current_user() ?: []);
} ?>
<?php if (!$admin && function_exists('render_sms_announce_pop')) {
    render_sms_announce_pop(current_user() ?: []);
} ?>
<?= $extra ?>
</body>
</html>
<?php
}