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
$testingRows = [];
$onboardedRows = [];
foreach ($rows as $r) {
    if ((int) ($r['sms_enabled'] ?? 0) === 1) {
        $enabledCount++;
    }
    $creditSum += max(0, (int) ($r['sms_credits'] ?? 0));
    $isTesting = !empty($r['testing_mode'])
        || (function_exists('company_is_testing') && company_is_testing($r));
    if ($isTesting) {
        $testingRows[] = $r;
    } else {
        $onboardedRows[] = $r;
    }
}

/**
 * @param list<array<string,mixed>> $list
 */
function admin_company_sms_render_rows(array $list, bool $pendingOnly): void
{
    foreach ($list as $r) {
        $id = (int) ($r['id'] ?? 0);
        $on = (int) ($r['sms_enabled'] ?? 0) === 1;
        $left = (int) ($r['sms_credits'] ?? 0);
        if ($pendingOnly && !$on && $left < 1) {
            continue;
        }
        $status = (string) ($r['status'] ?? '');
        $testing = !empty($r['testing_mode']);
        ?>
        <tr id="co-<?= $id ?>" data-sms-company data-name="<?= h(mb_strtolower((string) ($r['name'] ?? ''))) ?>" data-status="<?= h(mb_strtolower($status)) ?>">
          <td>
            <a href="<?= h(url('admin_company.php?id=' . $id . '#sms-credits')) ?>"><?= h((string) ($r['name'] ?? ('#' . $id))) ?></a>
            <div class="hint" style="margin:0">
              <?= h($status !== '' ? $status : 'desk') ?><?= $testing ? ' · testing' : '' ?>
            </div>
          </td>
          <td><?= $on ? 'Yes' : 'No' ?></td>
          <td><strong><?= $left ?></strong></td>
          <td class="row-actions">
            <form method="post" class="sms-co-actions" style="margin:0">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="save_company">
              <input type="hidden" name="company_id" value="<?= $id ?>">
              <label class="check sms-co-enabled" style="margin:0">
                <input type="checkbox" name="sms_enabled" value="1" <?= $on ? 'checked' : '' ?>>
                Enabled
              </label>
              <label class="sms-co-delta" style="margin:0">
                <span class="hint">Δ credits</span>
                <input name="sms_delta" type="number" min="-100000" max="100000" step="1" value="0" inputmode="numeric">
              </label>
              <button class="btn sm sms-co-save" type="submit"><?= icon('check', 14) ?>Save</button>
            </form>
          </td>
        </tr>
        <?php
    }
}

layout_admin_start('Company SMS', $user);
?>
<style>
/* Actions must escape the default grid td max-width:11rem clip (see .row-actions). */
.sms-co-actions {
  display: flex;
  flex-direction: row;
  flex-wrap: nowrap;
  align-items: center;
  gap: 10px;
  min-width: max-content;
}
.sms-co-actions .sms-co-enabled {
  display: inline-flex;
  flex-direction: row;
  align-items: center;
  gap: 6px;
  white-space: nowrap;
  margin: 0 !important;
  font-size: 13px;
}
.sms-co-actions .sms-co-delta {
  display: inline-flex;
  flex-direction: row;
  align-items: center;
  gap: 6px;
  white-space: nowrap;
  margin: 0 !important;
  font-weight: 600;
  font-size: 12px;
}
.sms-co-actions .sms-co-delta input {
  width: 96px;
  margin: 0;
}
.sms-co-actions .btn { flex: 0 0 auto; white-space: nowrap; }
.sms-co-search {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  align-items: center;
  padding: 0 22px 12px;
}
.sms-co-search input[type="search"] {
  flex: 1 1 220px;
  min-width: 160px;
  max-width: 420px;
  margin: 0;
}
.sms-co-empty[hidden] { display: none !important; }
tr[data-sms-company][hidden] { display: none !important; }
/* Real iOS-friendly horizontal pan for company SMS admin tables. */
#companies .table-scroll,
#pending .table-scroll {
  overflow-x: auto;
  -webkit-overflow-scrolling: touch;
  overscroll-behavior-x: contain;
  max-width: 100%;
  min-width: 0;
  width: 100%;
}
#companies table.grid,
#pending table.grid {
  width: max-content;
  min-width: 100%;
  max-width: none;
}
#companies table.grid th,
#companies table.grid td,
#pending table.grid th,
#pending table.grid td {
  white-space: nowrap;
}
#companies table.grid td.row-actions,
#pending table.grid td.row-actions {
  overflow: visible;
  max-width: none;
  text-overflow: unset;
}
@media (max-width: 720px) {
  /* Keep Enabled + Δ on one line; stack Save so it is always tappable without swipe. */
  #companies .sms-co-actions {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    gap: 8px 10px;
    align-items: center;
    min-width: 220px;
  }
  #companies .sms-co-actions .sms-co-enabled { grid-column: 1; }
  #companies .sms-co-actions .sms-co-delta { grid-column: 2; justify-self: start; }
  #companies .sms-co-actions .sms-co-save {
    grid-column: 1 / -1;
    width: 100%;
    justify-content: center;
    min-height: 40px;
  }
  #companies .sms-co-actions .sms-co-delta input {
    width: 88px;
    font-size: 16px; /* avoid iOS zoom on focus */
  }
  #companies table.grid,
  #pending table.grid {
    min-width: 640px;
  }
}
</style>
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
                  <?= h((string) ($o['company_name'] ?? '-')) ?>
                <?php endif; ?>
              </td>
              <td><?= (int) ($o['qty'] ?? 0) ?></td>
              <td><?= h(money((float) ($o['amount_ugx'] ?? 0), 'UGX')) ?></td>
              <td><code><?= h((string) ($o['merchant_ref'] ?? '')) ?></code></td>
              <td class="row-actions">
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
  <div class="card-head"><h2><?= icon('building', 16) ?>Companies</h2></div>
  <div class="sms-co-search">
    <label for="sms-co-q" class="hint" style="margin:0">Search</label>
    <input id="sms-co-q" type="search" placeholder="Filter by company name or status" autocomplete="off" data-sms-co-search>
  </div>

  <div class="card-head" style="padding-top:0"><h2 style="font-size:15px"><?= icon('check', 16) ?>Onboarded / live</h2></div>
  <div class="table-scroll" style="padding:0 0 12px">
    <table class="grid" data-sms-co-table="onboarded">
      <thead>
        <tr>
          <th>Company</th>
          <th>Enabled</th>
          <th>Credits left</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php admin_company_sms_render_rows($onboardedRows, $pendingOnly); ?>
      </tbody>
    </table>
  </div>
  <p class="hint sms-co-empty" data-sms-co-empty="onboarded" hidden style="padding:0 22px 12px;margin:0">No onboarded companies match.</p>

  <div class="card-head"><h2 style="font-size:15px"><?= icon('clock', 16) ?>Testing</h2></div>
  <div class="table-scroll" style="padding:0 0 12px">
    <table class="grid" data-sms-co-table="testing">
      <thead>
        <tr>
          <th>Company</th>
          <th>Enabled</th>
          <th>Credits left</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php admin_company_sms_render_rows($testingRows, $pendingOnly); ?>
      </tbody>
    </table>
  </div>
  <p class="hint sms-co-empty" data-sms-co-empty="testing" hidden style="padding:0 22px 12px;margin:0">No testing companies match.</p>

  <p class="hint" style="padding:0 22px 22px;margin:0">
    Positive Δ tops up; negative adjusts down (floor 0). Pesapal success credits automatically -
    only confirm phone payments after you see the deposit on <?= h($mmPhone) ?>.
  </p>
</section>
<script>
(function () {
  var input = document.querySelector('[data-sms-co-search]');
  if (!input) return;
  function apply() {
    var q = String(input.value || '').trim().toLowerCase();
    document.querySelectorAll('tr[data-sms-company]').forEach(function (row) {
      if (!q) {
        row.hidden = false;
        return;
      }
      var name = row.getAttribute('data-name') || '';
      var status = row.getAttribute('data-status') || '';
      row.hidden = !(name.indexOf(q) !== -1 || status.indexOf(q) !== -1);
    });
    ['onboarded', 'testing'].forEach(function (key) {
      var table = document.querySelector('[data-sms-co-table="' + key + '"]');
      var empty = document.querySelector('[data-sms-co-empty="' + key + '"]');
      if (!table || !empty) return;
      var visible = table.querySelectorAll('tbody tr[data-sms-company]:not([hidden])').length;
      empty.hidden = visible > 0;
    });
  }
  input.addEventListener('input', apply);
  apply();
})();
</script>
<?php layout_end(); ?>
