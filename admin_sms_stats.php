<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_platform();

$today = function_exists('today') ? today() : date('Y-m-d');
$from = trim((string) ($_GET['from'] ?? date('Y-m-d', strtotime('-13 days'))));
$to = trim((string) ($_GET['to'] ?? $today));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
    $from = date('Y-m-d', strtotime('-13 days'));
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
    $to = $today;
}
$companyId = (int) ($_GET['company_id'] ?? 0);

$companies = [];
try {
    $companies = db_all('SELECT id, name FROM companies ORDER BY name ASC LIMIT 800');
} catch (Throwable $e) {
    $companies = [];
}

$stats = function_exists('sms_admin_daily_stats')
    ? sms_admin_daily_stats($from, $to, $companyId)
    : ['days' => [], 'sent' => 0, 'failed' => 0, 'total' => 0];
$maxDay = 1;
foreach ($stats['days'] as $day) {
    $maxDay = max($maxDay, (int) $day['sent'] + (int) $day['failed']);
}

layout_admin_start('SMS analytics', $user);
?>
<div class="page-head">
  <div>
    <h1><?= icon('reports') ?>SMS analytics</h1>
    <p class="lede">
      Daily sent and failed counts from platform SMS and desk company SMS.
      Pick a date range<?= $companyId > 0 ? ' for one company' : '' ?>.
    </p>
  </div>
  <div class="actions page-actions">
    <a class="btn ghost" href="<?= h(url('admin_sms.php')) ?>"><?= icon('phone', 16) ?>Back to SMS</a>
  </div>
</div>

<form class="card form-wide" method="get" action="<?= h(url('admin_sms_stats.php')) ?>" style="margin-bottom:16px">
  <div class="form-grid" style="padding:16px 22px 8px">
    <div>
      <label for="from">From</label>
      <input id="from" type="date" name="from" value="<?= h($from) ?>" required>
    </div>
    <div>
      <label for="to">To</label>
      <input id="to" type="date" name="to" value="<?= h($to) ?>" required>
    </div>
    <div>
      <label for="company_id">Company (optional)</label>
      <select id="company_id" name="company_id">
        <option value="0">All companies</option>
        <?php foreach ($companies as $c): ?>
          <option value="<?= (int) $c['id'] ?>" <?= $companyId === (int) $c['id'] ? 'selected' : '' ?>><?= h((string) $c['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
  </div>
  <div class="form-actions" style="padding:0 22px 18px">
    <button class="btn" type="submit"><?= icon('search', 16) ?>Apply</button>
  </div>
</form>

<div class="stats">
  <div class="card stat"><?= icon('send', 20) ?><span>Sent</span><strong><?= (int) $stats['sent'] ?></strong></div>
  <div class="card stat"><?= icon('alert', 20) ?><span>Failed</span><strong><?= (int) $stats['failed'] ?></strong></div>
  <div class="card stat"><?= icon('phone', 20) ?><span>Total</span><strong><?= (int) $stats['total'] ?></strong></div>
</div>

<div class="card" style="margin-bottom:16px">
  <div class="card-head"><h2><?= icon('reports', 16) ?>Daily chart</h2></div>
  <?php if (!$stats['days']): ?>
    <p class="empty" style="padding:0 22px 22px">No SMS in this range.</p>
  <?php else: ?>
    <div class="sms-stats-chart" aria-label="Daily sent and failed SMS">
      <?php foreach ($stats['days'] as $day):
          $sent = (int) $day['sent'];
          $failed = (int) $day['failed'];
          $dayTotal = max(1, $sent + $failed);
          $sentPct = round(($sent / $maxDay) * 100, 1);
          $failedPct = round(($failed / $maxDay) * 100, 1);
          $label = $day['date'];
          try {
              $label = (new DateTimeImmutable($day['date']))->format('j M');
          } catch (Throwable $e) {
          }
          ?>
        <div class="sms-stats-bar-row">
          <span><?= h($label) ?></span>
          <div class="sms-stats-bar-track" title="<?= (int) $sent ?> sent · <?= (int) $failed ?> failed">
            <span class="sms-stats-bar-sent" style="width:<?= h((string) $sentPct) ?>%"></span>
            <span class="sms-stats-bar-failed" style="width:<?= h((string) $failedPct) ?>%"></span>
          </div>
          <span class="muted"><?= (int) $dayTotal ?></span>
        </div>
      <?php endforeach; ?>
      <p class="hint" style="margin:4px 0 0">Blue = sent · Red = failed</p>
    </div>
  <?php endif; ?>
</div>

<div class="card" id="daily">
  <div class="card-head"><h2><?= icon('calendar', 16) ?>Daily table</h2></div>
  <?php if (!$stats['days']): ?>
    <p class="empty" style="padding:0 22px 22px">Nothing to list for these dates.</p>
  <?php else: ?>
    <div class="table-scroll">
      <table class="grid">
        <thead>
          <tr>
            <th>Date</th>
            <th class="right">Sent</th>
            <th class="right">Failed</th>
            <th class="right">Total</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($stats['days'] as $day): ?>
            <tr>
              <td><?= h((string) $day['date']) ?></td>
              <td class="right"><?= (int) $day['sent'] ?></td>
              <td class="right"><?= (int) $day['failed'] ?></td>
              <td class="right"><?= (int) $day['sent'] + (int) $day['failed'] ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
        <tfoot>
          <tr>
            <th>Total</th>
            <th class="right"><?= (int) $stats['sent'] ?></th>
            <th class="right"><?= (int) $stats['failed'] ?></th>
            <th class="right"><?= (int) $stats['total'] ?></th>
          </tr>
        </tfoot>
      </table>
    </div>
  <?php endif; ?>
</div>
<?php layout_end(); ?>
