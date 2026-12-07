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
 * Company SMS admin list: card/stack on phones, table-like rows on desktop.
 *
 * @param list<array<string,mixed>> $list
 */
function admin_company_sms_render_cards(array $list, bool $pendingOnly): void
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
        $name = (string) ($r['name'] ?? ('#' . $id));
        $statusLabel = ($status !== '' ? $status : 'desk') . ($testing ? ' · testing' : '');
        ?>
        <article
          class="sms-co-card"
          id="co-<?= $id ?>"
          data-sms-company
          data-name="<?= h(mb_strtolower($name)) ?>"
          data-status="<?= h(mb_strtolower($status)) ?>"
        >
          <div class="sms-co-card-company">
            <span class="sms-co-col-label">Company</span>
            <a href="<?= h(url('admin_company.php?id=' . $id . '#sms-credits')) ?>"><?= h($name) ?></a>
            <div class="hint sms-co-card-status"><?= h($statusLabel) ?></div>
          </div>
          <div class="sms-co-card-stats">
            <div class="sms-co-card-enabled-state">
              <span class="sms-co-col-label">Status</span>
              <span class="pill <?= $on ? 'ok' : 'offline' ?>"><?= $on ? 'Enabled' : 'Disabled' ?></span>
            </div>
            <div class="sms-co-card-credits">
              <span class="sms-co-col-label">Credits left</span>
              <strong><?= $left ?></strong>
            </div>
          </div>
          <form method="post" class="sms-co-actions sms-co-card-actions">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_company">
            <input type="hidden" name="company_id" value="<?= $id ?>">
            <label class="check sms-co-enabled">
              <input type="checkbox" name="sms_enabled" value="1" <?= $on ? 'checked' : '' ?>>
              Enabled
            </label>
            <label class="sms-co-delta">
              <span class="hint">Δ credits</span>
              <input name="sms_delta" type="number" min="-100000" max="100000" step="1" value="0" inputmode="numeric">
            </label>
            <button class="btn sm sms-co-save" type="submit"><?= icon('check', 14) ?>Save</button>
          </form>
        </article>
        <?php
    }
}

layout_admin_start('Company SMS', $user);
?>
<style>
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
[data-sms-company][hidden] { display: none !important; }

.sms-co-stack {
  display: flex;
  flex-direction: column;
  gap: 0;
  padding: 0 0 12px;
  max-width: 100%;
  min-width: 0;
}
.sms-co-head {
  display: none;
}
.sms-co-col-label {
  display: none;
  font-size: 11px;
  letter-spacing: .04em;
  text-transform: uppercase;
  color: var(--muted);
  font-weight: 600;
}
.sms-co-card {
  display: grid;
  grid-template-columns: minmax(0, 1.5fr) 7rem 7.5rem minmax(18rem, 1.8fr);
  gap: 12px 16px;
  align-items: center;
  width: 100%;
  max-width: 100%;
  min-width: 0;
  box-sizing: border-box;
  padding: 12px 22px;
  border: 0;
  border-bottom: 1px solid var(--line);
  border-radius: 0;
  background: transparent;
  overflow: visible;
}
.sms-co-card:last-child { border-bottom: 0; }
.sms-co-card-company {
  min-width: 0;
}
.sms-co-card-company a {
  display: block;
  font-weight: 700;
  font-size: 14px;
  line-height: 1.35;
  overflow-wrap: anywhere;
  word-break: break-word;
  white-space: normal;
}
.sms-co-card-status {
  margin: 2px 0 0;
  white-space: normal;
}
.sms-co-card-stats {
  display: contents;
}
.sms-co-card-enabled-state {
  min-width: 0;
}
.sms-co-card-credits {
  min-width: 0;
  line-height: 1.2;
}
.sms-co-card-credits strong {
  font-size: 16px;
  font-variant-numeric: tabular-nums;
}
.sms-co-actions,
.sms-co-card-actions {
  display: flex;
  flex-direction: row;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
  margin: 0;
  min-width: 0;
}
.sms-co-actions .sms-co-enabled,
.sms-co-card-actions .sms-co-enabled {
  display: inline-flex;
  flex-direction: row;
  align-items: center;
  gap: 6px;
  white-space: nowrap;
  margin: 0 !important;
  font-size: 13px;
}
.sms-co-actions .sms-co-delta,
.sms-co-card-actions .sms-co-delta {
  display: inline-flex;
  flex-direction: row;
  align-items: center;
  gap: 6px;
  white-space: nowrap;
  margin: 0 !important;
  font-weight: 600;
  font-size: 12px;
}
.sms-co-actions .sms-co-delta input,
.sms-co-card-actions .sms-co-delta input {
  width: 96px;
  margin: 0;
}
.sms-co-actions .btn,
.sms-co-card-actions .btn {
  flex: 0 0 auto;
  white-space: nowrap;
}

/* Pending payments: keep horizontal pan. */
#pending .table-scroll {
  overflow-x: auto;
  -webkit-overflow-scrolling: touch;
  overscroll-behavior-x: contain;
  max-width: 100%;
  min-width: 0;
  width: 100%;
}
#pending table.grid {
  width: max-content;
  min-width: 100%;
  max-width: none;
}
#pending table.grid th,
#pending table.grid td { white-space: nowrap; }
#pending table.grid td.row-actions {
  overflow: visible;
  max-width: none;
  text-overflow: unset;
}

/* Desktop: table-like header over the card rows. */
@media (min-width: 721px) {
  .sms-co-head {
    display: grid;
    grid-template-columns: minmax(0, 1.5fr) 7rem 7.5rem minmax(18rem, 1.8fr);
    gap: 12px 16px;
    align-items: end;
    padding: 8px 22px;
    border-bottom: 1px solid var(--line);
    background: #f5f7fc;
    font-size: 11px;
    letter-spacing: .04em;
    text-transform: uppercase;
    color: var(--muted);
    font-weight: 600;
  }
  #companies .sms-co-stack {
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
  }
}

/* Phones: real stacked cards — nothing clipped horizontally. */
@media (max-width: 720px) {
  .sms-co-search {
    padding: 0 12px 12px;
  }
  .sms-co-search input[type="search"] {
    flex: 1 1 100%;
    max-width: none;
    min-width: 0;
    width: 100%;
    font-size: 16px;
    min-height: 44px;
  }
  #companies > .card-head,
  #companies .sms-co-empty {
    padding-left: 12px;
    padding-right: 12px;
  }
  .sms-co-stack {
    gap: 12px;
    padding: 0 12px 12px;
  }
  .sms-co-head { display: none !important; }
  .sms-co-col-label {
    display: block;
    margin: 0 0 4px;
  }
  .sms-co-card {
    display: flex;
    flex-direction: column;
    align-items: stretch;
    gap: 12px;
    padding: 14px;
    border: 1px solid var(--line);
    border-radius: 12px;
    background: #fff;
    text-align: left;
  }
  .sms-co-card-stats {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    gap: 12px;
    align-items: start;
    width: 100%;
  }
  .sms-co-card-company a { font-size: 15px; }
  .sms-co-card-credits strong { display: block; font-size: 22px; }
  .sms-co-card-enabled-state,
  .sms-co-card-credits {
    text-align: left;
  }
  .sms-co-card-actions {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    gap: 10px;
    width: 100%;
  }
  .sms-co-card-actions .sms-co-enabled { grid-column: 1; }
  .sms-co-card-actions .sms-co-delta {
    grid-column: 2;
    justify-self: stretch;
    min-width: 0;
  }
  .sms-co-card-actions .sms-co-delta input {
    width: 100%;
    max-width: 140px;
    min-width: 0;
    font-size: 16px;
  }
  .sms-co-card-actions .sms-co-save {
    grid-column: 1 / -1;
    width: 100%;
    justify-content: center;
    min-height: 44px;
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
  <div class="sms-co-stack" data-sms-co-list="onboarded">
    <div class="sms-co-head" aria-hidden="true">
      <span>Company</span>
      <span>Status</span>
      <span>Credits left</span>
      <span>Actions</span>
    </div>
    <?php admin_company_sms_render_cards($onboardedRows, $pendingOnly); ?>
  </div>
  <p class="hint sms-co-empty" data-sms-co-empty="onboarded" hidden style="padding:0 22px 12px;margin:0">No onboarded companies match.</p>

  <div class="card-head"><h2 style="font-size:15px"><?= icon('clock', 16) ?>Testing</h2></div>
  <div class="sms-co-stack" data-sms-co-list="testing">
    <div class="sms-co-head" aria-hidden="true">
      <span>Company</span>
      <span>Status</span>
      <span>Credits left</span>
      <span>Actions</span>
    </div>
    <?php admin_company_sms_render_cards($testingRows, $pendingOnly); ?>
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
    document.querySelectorAll('[data-sms-company]').forEach(function (row) {
      if (!q) {
        row.hidden = false;
        return;
      }
      var name = row.getAttribute('data-name') || '';
      var status = row.getAttribute('data-status') || '';
      row.hidden = !(name.indexOf(q) !== -1 || status.indexOf(q) !== -1);
    });
    ['onboarded', 'testing'].forEach(function (key) {
      var list = document.querySelector('[data-sms-co-list="' + key + '"]');
      var empty = document.querySelector('[data-sms-co-empty="' + key + '"]');
      if (!list || !empty) return;
      var visible = list.querySelectorAll('[data-sms-company]:not([hidden])').length;
      empty.hidden = visible > 0;
    });
  }
  input.addEventListener('input', apply);
  apply();
})();
</script>
<?php layout_end(); ?>
