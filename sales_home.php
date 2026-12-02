<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_sales_agent();
$error = '';
$clock = sales_today_clock((int) $user['id']);
$clockedIn = sales_is_clocked_in((int) $user['id']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    if ($action === 'clock_in') {
        $done = sales_clock_in((int) $user['id'], post('location_city'), post('notes'));
        if (empty($done['ok'])) {
            $error = (string) ($done['error'] ?? 'Could not clock in.');
        } else {
            flash(empty($done['already'])
                ? (!empty($done['resumed']) ? 'Clocked back in. You can add a new lead.' : 'Clocked in. You can add a new lead.')
                : 'Already clocked in today.');
            redirect(sales_home());
        }
    } elseif ($action === 'clock_out') {
        $done = sales_clock_out((int) $user['id']);
        if (empty($done['ok'])) {
            $error = (string) ($done['error'] ?? 'Could not clock out.');
        } else {
            $mins = (int) ($done['minutes'] ?? 0);
            flash(empty($done['already'])
                ? ('Clocked out. Field time today: ' . sales_format_hours($mins / 60) . '.')
                : 'Already clocked out.');
            redirect(sales_home());
        }
    }
}

$uid = (int) $user['id'];
$daily = sales_progress($uid, 'daily');
$weekly = sales_progress($uid, 'weekly');
$monthly = sales_progress($uid, 'monthly');
$todayStats = $daily['stats'];
$due = sales_followups_due($uid, 1);
$openFollowups = sales_followups_open($uid, 40);
$recent = sales_leads_query(['agent_id' => $uid, 'limit' => 6]);
$daySeries = sales_series($uid, today(), today());
$todayMins = $clock ? sales_clock_minutes($clock) : 0;
$expiringClients = function_exists('sales_expiring_companies_for_agent')
    ? sales_expiring_companies_for_agent($uid)
    : [];
$expiringPreview = array_slice($expiringClients, 0, 8);

sales_layout_start('Home', $user);
?>
<div class="page-head">
  <div>
    <h1><?= icon('home') ?>Field home</h1>
    <p class="lede">Clock in only when you add a new lead. Everything else on sales stays open. Goals stay visible after you hit them - and show clearly when you exceed them.</p>
  </div>
  <div class="actions page-actions">
    <a class="btn ghost" href="<?= h(url('sales_companies.php?tab=expiring')) ?>"><?= icon('alert', 16) ?>Expiring<?= $expiringClients ? ' (' . count($expiringClients) . ')' : '' ?></a>
    <a class="btn ghost" href="<?= h(url('sales_companies.php')) ?>"><?= icon('building', 16) ?>Companies</a>
    <a class="btn ghost" href="<?= h(url('sales_testing.php')) ?>"><?= icon('desk', 16) ?>On Testing</a>
    <a class="btn" href="<?= h(url('sales_lead_edit.php')) ?>"><?= icon('plus', 16) ?>New lead</a>
  </div>
</div>

<?php if ($error): ?><p class="flash flash-err"><?= icon('alert', 16) ?><?= h($error) ?></p><?php endif; ?>

<?php if (!$clockedIn): ?>
<div class="card" style="margin-bottom:16px">
  <div class="card-head"><h2><?= icon('clock', 16) ?><?= $clock ? 'Clock back in' : 'Clock in' ?></h2></div>
  <form method="post" class="pad-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="clock_in">
    <?php if ($clock): ?>
      <p class="hint" style="margin-top:0">You clocked out earlier. Field time so far today: <strong><?= h(sales_format_hours($todayMins / 60)) ?></strong>.</p>
    <?php endif; ?>
    <label for="location_city">Where are you? (city / area)</label>
    <input id="location_city" name="location_city" required placeholder="e.g. Kampala, Nakawa" autocomplete="address-level2" value="<?= h((string) ($clock['location_city'] ?? '')) ?>">
    <label for="notes">Note (optional)</label>
    <input id="notes" name="notes" placeholder="Territory or route" value="<?= h((string) ($clock['notes'] ?? '')) ?>">
    <div class="actions" style="margin-top:12px"><button class="btn" type="submit"><?= icon('check') ?>Clock in for today</button></div>
  </form>
</div>
<?php else: ?>
<div class="card sales-clock-card" style="margin-bottom:16px">
  <div class="card-head">
    <h2><?= icon('clock', 16) ?>On the clock</h2>
    <form method="post" class="sales-clock-out-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="clock_out">
      <button class="btn ghost sm" type="submit"><?= icon('logout', 14) ?>Clock out</button>
    </form>
  </div>
  <div class="pad-form sales-clock-status">
    <p class="flash" style="margin:0"><?= icon('check', 16) ?>Clocked in · <?= h((string) $clock['location_city']) ?> · <?= h(sales_format_hours($todayMins / 60)) ?> in field today</p>
  </div>
</div>

<div class="card" style="margin-bottom:16px">
  <div class="card-head">
    <h2><?= icon('flag', 16) ?>Today’s goals</h2>
    <a class="btn ghost sm" href="<?= h(url('sales_performance.php?period=daily')) ?>">All periods</a>
  </div>
  <div class="pad-form">
    <?php
    $reachOver = sales_goal_over_by((int) $daily['reach'], (int) $daily['reach_goal']);
    $salesOver = sales_goal_over_by((int) $daily['sales'], (int) $daily['sales_goal']);
    if ($reachOver > 0 || $salesOver > 0):
        ?>
      <div class="sales-goal-banner">
        <?= icon('flag', 16) ?>
        <span>You exceeded today’s target<?= ($reachOver > 0 && $salesOver > 0) ? 's' : '' ?>.</span>
        <?php if ($reachOver > 0): ?>
          <span class="sales-goal-over">Reach +<?= $reachOver ?> (<?= (int) $daily['reach'] ?>/<?= (int) $daily['reach_goal'] ?>)</span>
        <?php endif; ?>
        <?php if ($salesOver > 0): ?>
          <span class="sales-goal-over">Interested +<?= $salesOver ?> (<?= (int) $daily['sales'] ?>/<?= (int) $daily['sales_goal'] ?>)</span>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    <?php sales_render_goal_bars($daily, ['force_reach' => true, 'force_sales' => true]); ?>
  </div>
</div>

<div class="stats">
  <div class="card stat">
    <?= icon('clients', 20) ?>
    <span>Reached today</span>
    <strong><?= (int) $todayStats['reach'] ?><?= (int) $daily['reach_goal'] > 0 ? '/' . (int) $daily['reach_goal'] : '' ?></strong>
    <?php sales_render_goal_chip((int) $daily['reach'], (int) $daily['reach_goal'], 'reach'); ?>
  </div>
  <div class="card stat">
    <?= icon('heart', 20) ?>
    <span>Interested today</span>
    <strong><?= (int) $todayStats['interested'] ?><?= (int) $daily['sales_goal'] > 0 ? '/' . (int) $daily['sales_goal'] : '' ?></strong>
    <?php sales_render_goal_chip((int) $daily['sales'], (int) $daily['sales_goal'], 'interested'); ?>
  </div>
  <div class="card stat">
    <?= icon('flag', 20) ?>
    <span>Sales today</span>
    <strong><?= (int) $todayStats['sales'] ?></strong>
    <em class="muted">Onboarded clients</em>
  </div>
  <div class="card stat">
    <?= icon('building', 20) ?>
    <span>On test today</span>
    <strong><?= (int) ($todayStats['on_test'] ?? 0) ?></strong>
    <em class="muted"><?= (int) ($todayStats['testing_active'] ?? 0) ?> active now</em>
  </div>
  <a class="card stat" href="<?= h(url('sales_leads.php?bucket=pending')) ?>" style="text-decoration:none;color:inherit">
    <?= icon('calendar', 20) ?>
    <span>Open follow-ups</span>
    <strong><?= count($openFollowups) ?></strong>
    <em class="muted"><?= count($due) ?> due today / tomorrow</em>
  </a>
  <div class="card stat">
    <?= icon('reports', 20) ?>
    <span>Week interested</span>
    <strong><?= (int) $weekly['sales'] ?>/<?= (int) $weekly['sales_goal'] ?></strong>
    <?php sales_render_goal_chip((int) $weekly['sales'], (int) $weekly['sales_goal']); ?>
  </div>
</div>

<div class="chart-grid equal" style="margin-bottom:16px">
  <div class="card chart-box">
    <div class="card-head"><h2>Today’s mix</h2></div>
    <div class="pad-form" style="height:220px"><canvas id="home-pie"></canvas></div>
  </div>
  <div class="card chart-box">
    <div class="card-head"><h2>Today by status</h2></div>
    <div class="pad-form" style="height:220px"><canvas id="home-bar"></canvas></div>
  </div>
</div>

<div class="card" style="margin-bottom:16px">
  <div class="card-head"><h2><?= icon('flag', 16) ?>Also tracking</h2></div>
  <div class="pad-form desk-grid stock-split">
    <div>
      <p class="lede" style="margin:0 0 8px">This week</p>
      <?php sales_render_goal_bars($weekly, ['compact' => true, 'force_sales' => true]); ?>
    </div>
    <div>
      <p class="lede" style="margin:0 0 8px">This month</p>
      <?php sales_render_goal_bars($monthly, ['compact' => true, 'force_sales' => true]); ?>
    </div>
  </div>
</div>
<?php endif; ?>

<?php if ($expiringPreview): ?>
<div class="card" style="margin-bottom:16px">
  <div class="card-head">
    <h2><?= icon('alert', 16) ?>Clients renewing soon</h2>
    <a class="btn ghost sm" href="<?= h(url('sales_companies.php?tab=expiring')) ?>">All <?= count($expiringClients) ?></a>
  </div>
  <p class="hint" style="margin:0 12px 8px">Within 31 days or already expired - remind them before access drops.</p>
  <div class="work-list">
    <?php foreach ($expiringPreview as $c):
        $contact = trim((string) ($c['contact_name'] ?? ''));
        $phone = trim((string) ($c['contact_phone'] ?? ''));
        $clientName = trim((string) ($c['name'] ?: ($c['business_name'] ?? 'Client')));
        $state = company_expiry_state($c);
        $expired = $state === 'expired';
        $leadId = (int) ($c['lead_id'] ?? 0);
        $tel = $phone !== '' && function_exists('phone_tel_href') ? phone_tel_href($phone) : '';
        $waMsg = 'Hi' . ($contact !== '' ? ' ' . $contact : '')
            . ', following up on your Vellisys desk for ' . $clientName
            . '. Access ' . (company_expires_on($c) ? ('ends ' . format_date((string) $c['expires_at'])) : 'is due for renewal')
            . '. Happy to help you renew.';
        $wa = $phone !== '' && function_exists('phone_whatsapp_href')
            ? phone_whatsapp_href($phone, $waMsg)
            : '';
        ?>
      <div class="work-row sales-follow-row<?= $expired ? ' is-overdue' : '' ?>">
        <div class="sales-follow-main">
          <a href="<?= h(url($leadId > 0 ? ('sales_lead_edit.php?id=' . $leadId) : 'sales_companies.php?tab=expiring')) ?>">
            <strong>
              <?= h($clientName !== '' ? $clientName : 'Client') ?>
              <span class="pill <?= $expired ? 'bad' : 'warn' ?>"><?= $expired ? 'Expired' : 'Renewing' ?></span>
            </strong>
            <span>
              <?= h(company_remaining_phrase($c)) ?>
              <?php if (company_expires_on($c)): ?>
                · <?= h(format_date((string) $c['expires_at'])) ?>
              <?php endif; ?>
              <?php if ($contact !== '' || $phone !== ''): ?>
                · <?= h(trim($contact . ($contact && $phone ? ' · ' : '') . $phone)) ?>
              <?php endif; ?>
              <?= !empty($c['lead_city']) ? ' · ' . h((string) $c['lead_city']) : '' ?>
            </span>
          </a>
          <div class="actions wrap-actions" style="margin-top:8px">
            <?php if ($tel !== ''): ?>
              <a class="btn sm" href="<?= h($tel) ?>"><?= icon('phone', 14) ?>Call</a>
            <?php endif; ?>
            <?php if ($wa !== ''): ?>
              <a class="btn ghost sm" href="<?= h($wa) ?>" target="_blank" rel="noopener"><?= icon('whatsapp', 14) ?>WhatsApp</a>
            <?php endif; ?>
            <?php if ($leadId > 0): ?>
              <a class="btn ghost sm" href="<?= h(url('sales_lead_edit.php?id=' . $leadId)) ?>"><?= icon('pencil', 14) ?>Lead</a>
            <?php endif; ?>
          </div>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>

<?php if ($openFollowups): ?>
<div class="card" style="margin-bottom:16px">
  <div class="card-head">
    <h2><?= icon('bell', 16) ?>Open follow-ups</h2>
    <a class="btn ghost sm" href="<?= h(url('sales_leads.php?bucket=pending')) ?>">All open</a>
  </div>
  <div class="work-list">
    <?php foreach ($openFollowups as $lead):
        $phone = trim((string) ($lead['contact_phone'] ?? ''));
        $contact = trim((string) ($lead['contact_name'] ?? ''));
        $dueOn = (string) ($lead['follow_up_date'] ?? '');
        $overdue = $dueOn !== '' && $dueOn < today();
        $interest = (int) ($lead['interest_rating'] ?? 0);
        $tel = $phone !== '' ? phone_tel_href($phone) : '';
        $wa = $phone !== '' ? phone_whatsapp_href($phone, 'Hi, following up about ' . trim((string) ($lead['business_name'] ?? 'your business'))) : '';
        ?>
      <div class="work-row sales-follow-row<?= $overdue ? ' is-overdue' : '' ?><?= $interest >= 4 ? ' is-hot' : '' ?>">
        <div class="sales-follow-main">
          <a href="<?= h(url('sales_lead_edit.php?id=' . (int) $lead['id'])) ?>">
            <strong><?= h(trim((string) $lead['business_name']) ?: 'Business') ?> <span class="<?= h(sales_interest_pill_class($interest)) ?>"><?= h(sales_interest_label($interest)) ?></span></strong>
            <span>
              Due <?= h(sales_format_follow_up($lead)) ?><?= $overdue ? ' · overdue' : '' ?>
              <?php if ($contact !== '' || $phone !== ''): ?>
                · <?= h(trim($contact . ($contact && $phone ? ' · ' : '') . $phone)) ?>
              <?php endif; ?>
              <?= !empty($lead['city']) ? ' · ' . h((string) $lead['city']) : '' ?>
            </span>
          </a>
          <div class="actions wrap-actions" style="margin-top:8px">
            <a class="btn sm" href="<?= h(url('sales_lead_edit.php?id=' . (int) $lead['id'])) ?>"><?= icon('pencil', 14) ?>Open / edit status</a>
            <?php if ($tel !== ''): ?>
              <a class="btn ghost sm" href="<?= h($tel) ?>"><?= icon('phone', 14) ?>Call</a>
            <?php endif; ?>
            <?php if ($wa !== ''): ?>
              <a class="btn ghost sm" href="<?= h($wa) ?>" target="_blank" rel="noopener"><?= icon('whatsapp', 14) ?>WhatsApp</a>
            <?php endif; ?>
          </div>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>

<div class="card">
  <div class="card-head">
    <h2><?= icon('clients', 16) ?>Recent leads</h2>
    <a class="btn ghost sm" href="<?= h(url('sales_leads.php')) ?>">All</a>
  </div>
  <?php if (!$recent): ?>
    <p class="empty">No visits logged yet.<?= $clockedIn ? ' Add your first lead.' : ' Clock in when you are ready to add a lead.' ?></p>
  <?php else: ?>
    <div class="table-scroll">
      <table class="grid">
        <thead><tr><th>Business</th><th>Status</th><th>City</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($recent as $lead): ?>
            <tr>
              <td><?= h(trim((string) $lead['business_name']) ?: '-') ?></td>
              <td><span class="<?= h(sales_status_pill_class((string) $lead['status'])) ?>"><?= h(sales_status_label((string) $lead['status'])) ?></span></td>
              <td><?= h((string) $lead['city']) ?></td>
              <td class="row-actions"><a class="btn ghost sm" href="<?= h(url('sales_lead_edit.php?id=' . (int) $lead['id'])) ?>">Open</a></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>
<?php
$extra = '';
if ($clockedIn) {
    $payload = json_encode([
        'pieLabels' => ['Interested', 'Follow up', 'Rejected', 'Sales', 'On test'],
        'pieValues' => [(int) $todayStats['interested'], (int) $todayStats['follow_up'], (int) $todayStats['rejected'], (int) $todayStats['sales'], (int) ($todayStats['on_test'] ?? 0)],
        'barLabels' => ['Interested', 'Follow up', 'Rejected', 'Sales', 'On test'],
        'barValues' => [(int) $todayStats['interested'], (int) $todayStats['follow_up'], (int) $todayStats['rejected'], (int) $todayStats['sales'], (int) ($todayStats['on_test'] ?? 0)],
        'color' => brand_color(),
    ], JSON_UNESCAPED_UNICODE);
    $extra = '<script src="' . h(asset('js/chart.umd.min.js')) . '" defer></script><script defer>
(function(){
  function go(){
    if(!window.Chart||typeof window.vellisysChartTooltip!=="function"){ setTimeout(go,40); return; }
    var d=' . $payload . ';
    var tip=window.vellisysChartTooltip();
    var piePlug=window.vellisysPiePercentPlugins();
    var pie=document.getElementById("home-pie");
    if(pie){ new Chart(pie,{type:"doughnut",data:{labels:d.pieLabels,datasets:[{data:d.pieValues,backgroundColor:[d.color,"#c4a35a","#b42318","#0f766e","#7c3aed"],borderWidth:0}]},options:{cutout:"58%",plugins:{legend:{position:"bottom"},tooltip:tip},maintainAspectRatio:false},plugins:piePlug}); }
    var bar=document.getElementById("home-bar");
    if(bar){ new Chart(bar,{type:"bar",data:{labels:d.barLabels,datasets:[{data:d.barValues,backgroundColor:[d.color,"#c4a35a","#b42318","#0f766e","#7c3aed"],borderRadius:6}]},options:{plugins:{legend:{display:false},tooltip:tip},scales:{y:{beginAtZero:true,ticks:{precision:0}}},maintainAspectRatio:false}}); }
  }
  if(document.readyState==="loading") document.addEventListener("DOMContentLoaded",go); else go();
})();
</script>';
}
sales_layout_end($extra);
