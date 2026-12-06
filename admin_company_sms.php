<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_platform();

$error = '';
$unit = company_sms_unit_price();
$mmPhone = company_sms_mm_phone();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    if ($action === 'save_company') {
        $companyId = (int) post('company_id');
        $enabled = !empty($_POST['sms_enabled']);
        $delta = (int) post('sms_delta');
        $done = company_sms_admin_save($companyId, $enabled, $delta);
        if (empty($done['ok'])) {
            $error = (string) ($done['error'] ?? 'Could not save SMS credits.');
        } else {
            $msg = 'SMS ' . (!empty($done['enabled']) ? 'enabled' : 'disabled')
                . ' · ' . (int) ($done['credits'] ?? 0) . ' credits remaining';
            if ($delta !== 0) {
                $msg .= ' (adjusted ' . ($delta > 0 ? '+' : '') . $delta . ')';
            }
            flash($msg . '.');
            redirect('admin_company_sms.php#co-' . $companyId);
        }
    }
    if ($action === 'confirm_phone') {
        $orderId = (int) post('order_id');
        $note = trim(post('note'));
        $done = company_sms_confirm_phone_order($orderId, (int) ($user['id'] ?? 0), $note);
        if (empty($done['ok'])) {
            $error = (string) ($done['error'] ?? 'Could not confirm that payment.');
        } else {
            $qty = (int) ($done['order']['qty'] ?? 0);
            flash(
                'Mobile-money SMS payment confirmed. '
                . ($qty > 0 ? ($qty . ' credits added. ') : '')
                . (int) ($done['credits'] ?? 0) . ' remaining on that desk.'
            );
            redirect('admin_company_sms.php?pending=1');
        }
    }
}

$pendingOnly = isset($_GET['pending']);
$pending = company_sms_pending_phone_orders(80);
$rows = company_sms_admin_company_rows(800);
$enabledCount = 0;
$creditSum = 0;
foreach ($rows as $r) {
    if ((int) ($r['sms_enabled'] ?? 0) === 1) {
        $enabledCount++;
    }
    $creditSum += max(0, (int) ($r['sms_credits'] ?? 0));
}

layout_start('Company SMS', $user);
?>
<div class="page-head">
  <div>
    <h1><?= icon('phone') ?>Company SMS</h1>
    <p class="lede">
      Manage desk SMS packs (<?= (int) $unit ?> UGX each). Confirm mobile-money payments to <?= h($mmPhone) ?>,
      top up / adjust credits, and see who is enabled. Platform EgoSMS settings stay on
      <a href="<?= h(url('admin_sms.php')) ?>">SMS</a>.
    </p>
  </div>
  <div class="actions page-actions">
    <span class="pill"><?= (int) $enabledCount ?> enabled</span>
    <span class="pill"><?= (int) $creditSum ?> credits out</span>
    <span class="pill"><?= count($pending) ?> pending MM</span>
  </div>
</div>

<?php if ($error !== ''): ?>
  <p class="flash flash-err"><?= icon('alert', 16) ?><?= h($error) ?></p>
<?php endif; ?>

<section class="card form-wide" id="pending" style="margin-bottom:16px">
  <div class="card-head"><h2><?= icon('wallet', 16) ?>Pending phone payments</h2></div>
  <?php if (!$pending): ?>
    <p class="hint" style="padding:0 22px 22px;margin:0">No pending mobile-money SMS orders. Desks that choose <?= h($mmPhone) ?> appear here for confirm → credit.</p>
  <?php else: ?>
    <div class="table-scroll" style="padding:0 0 12px">
      <table class="grid">
        <thead>
          <tr>
            <th>When</th>
            <th>Company</th>
            <th>Qty</th>
            <th>Amount</th>
            <th>Ref</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($pending as $o):
              $oid = (int) ($o['id'] ?? 0);
              $coId = (int) ($o['company_id'] ?? 0);
              ?>
            <tr id="order-<?= $oid ?>">
              <td><?= h((string) ($o['created_at'] ?? '')) ?></td>
              <td>
                <?php if ($coId > 0): ?>
                  <a href="<?= h(url('admin_company.php?id=' . $coId . '#sms-credits')) ?>"><?= h((string) ($o['company_name'] ?? ('#' . $coId))) ?></a>
                <?php else: ?>
                  <?= h((string) ($o['company_name'] ?? '—')) ?>
                <?php endif; ?>
              </td>
              <td><?= (int) ($o['qty'] ?? 0) ?></td>
              <td><?= h(money((float) ($o['amount_ugx'] ?? 0), 'UGX')) ?></td>
              <td><code><?= h((string) ($o['merchant_ref'] ?? '')) ?></code></td>
              <td>
                <form method="post" class="actions" style="margin:0;gap:6px;flex-wrap:wrap">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="confirm_phone">
                  <input type="hidden" name="order_id" value="<?= $oid ?>">
                  <input name="note" type="text" placeholder="Note (optional)" style="min-width:120px;max-width:180px">
                  <button class="btn sm" type="submit"><?= icon('check', 14) ?>Confirm paid</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<section class="card form-wide" id="companies">
  <div class="card-head"><h2><?= icon('building', 16) ?>All companies</h2></div>
  <div class="table-scroll" style="padding:0 0 12px">
    <table class="grid">
      <thead>
        <tr>
          <th>Company</th>
          <th>Enabled</th>
          <th>Credits left</th>
          <th>Top-up / adjust</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r):
            $id = (int) ($r['id'] ?? 0);
            $on = (int) ($r['sms_enabled'] ?? 0) === 1;
            $left = (int) ($r['sms_credits'] ?? 0);
            if ($pendingOnly && !$on && $left < 1) {
                continue;
            }
            ?>
          <tr id="co-<?= $id ?>">
            <td>
              <a href="<?= h(url('admin_company.php?id=' . $id . '#sms-credits')) ?>"><?= h((string) ($r['name'] ?? ('#' . $id))) ?></a>
              <div class="hint" style="margin:0"><?= h((string) ($r['status'] ?? '')) ?></div>
            </td>
            <td><?= $on ? 'Yes' : 'No' ?></td>
            <td><strong><?= $left ?></strong></td>
            <td colspan="2">
              <form method="post" class="actions" style="margin:0;gap:8px;flex-wrap:wrap;align-items:end">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_company">
                <input type="hidden" name="company_id" value="<?= $id ?>">
                <label class="check" style="margin:0">
                  <input type="checkbox" name="sms_enabled" value="1" <?= $on ? 'checked' : '' ?>>
                  Enabled
                </label>
                <label style="margin:0">
                  <span class="hint">Δ credits</span>
                  <input name="sms_delta" type="number" min="-100000" max="100000" step="1" value="0" style="width:110px">
                </label>
                <button class="btn sm" type="submit"><?= icon('check', 14) ?>Save</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="hint" style="padding:0 22px 22px;margin:0">
    Positive Δ tops up; negative adjusts down (floor 0). Pesapal success credits automatically —
    only confirm phone payments after you see the deposit on <?= h($mmPhone) ?>.
  </p>
</section>
<?php layout_end(); ?>
