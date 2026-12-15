<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_platform();

$error = '';
$cfg = sms_egosms_config();
$defaults = sms_default_templates();
$tplSoon = sms_template('soon');
$tplExpired = sms_template('expired');
$tplPayment = sms_template('payment');
$cronSecretSet = sms_cron_secret() !== '';
$envUser = trim((string) (getenv('EGOSMS_USERNAME') ?: '')) !== '';
$envPass = trim((string) (getenv('EGOSMS_PASSWORD') ?: '')) !== '';
$hasCreds = $cfg['username'] !== '' && $cfg['password'] !== '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    if ($action === 'save') {
        $enabled = !empty($_POST['egosms_enabled']);
        $username = trim(post('egosms_username'));
        $password = (string) ($_POST['egosms_password'] ?? '');
        $sender = trim(post('egosms_sender_id'));
        $cronSecret = trim((string) ($_POST['egosms_cron_secret'] ?? ''));
        $soon = trim(post('egosms_tpl_soon'));
        $expired = trim(post('egosms_tpl_expired'));
        $payment = trim(post('egosms_tpl_payment'));
        foreach (['soon' => $soon, 'expired' => $expired, 'payment' => $payment] as $label => $body) {
            $len = function_exists('mb_strlen') ? mb_strlen($body) : strlen($body);
            if ($body !== '' && $len > SMS_MAX_LEN) {
                $error = 'The ' . $label . ' template must be ' . SMS_MAX_LEN . ' characters or fewer (placeholders count toward the limit when filled).';
                break;
            }
        }
        if ($error === '') {
            save_platform_setting('egosms_enabled', $enabled ? '1' : '0');
            if (!$envUser) {
                save_platform_setting('egosms_username', $username);
            }
            // Keep existing password unless a new one is typed (never clear via empty field).
            if (!$envPass && $password !== '') {
                save_platform_setting('egosms_password', $password);
            }
            save_platform_setting('egosms_sender_id', $sender);
            if ($cronSecret !== '') {
                save_platform_setting('egosms_cron_secret', $cronSecret);
            }
            save_platform_setting('egosms_tpl_soon', $soon !== '' ? $soon : $defaults['soon']);
            save_platform_setting('egosms_tpl_expired', $expired !== '' ? $expired : $defaults['expired']);
            save_platform_setting('egosms_tpl_payment', $payment !== '' ? $payment : $defaults['payment']);
            flash('SMS settings saved.');
            redirect('admin_sms.php');
        }
        $cfg['enabled'] = $enabled;
        $cfg['username'] = $username !== '' ? $username : $cfg['username'];
        $cfg['sender_id'] = $sender;
        $tplSoon = $soon !== '' ? $soon : $tplSoon;
        $tplExpired = $expired !== '' ? $expired : $tplExpired;
        $tplPayment = $payment !== '' ? $payment : $tplPayment;
        $hasCreds = $cfg['username'] !== '' && $cfg['password'] !== '';
    }
    if ($action === 'test' && $error === '') {
        $to = trim(post('test_phone'));
        $msg = sms_render_template('soon', [
            'name' => 'Test desk',
            'date' => date('d M Y'),
            'amount' => '',
        ]);
        $sent = sms_egosms_send($to, $msg);
        sms_log(0, 'test', $to, $msg, !empty($sent['ok']), (string) ($sent['error'] ?? ''));
        if (!empty($sent['ok'])) {
            flash('Test SMS accepted by EgoSMS' . (isset($sent['cost']) ? (' (cost ' . $sent['cost'] . ')') : '') . '.');
        } else {
            flash($sent['error'] ?? 'Test SMS failed.', 'err');
        }
        redirect('admin_sms.php');
    }
    if ($action === 'custom' && $error === '') {
        $phone = trim(post('custom_phone'));
        $companyId = (int) post('custom_company_id');
        $body = trim(post('custom_message'));
        $sent = sms_send_custom($phone, $body, $companyId);
        if (!empty($sent['ok'])) {
            flash('Custom SMS sent.');
        } else {
            flash($sent['error'] ?? 'Custom SMS failed.', 'err');
        }
        redirect('admin_sms.php#custom');
    }
    if ($action === 'refresh_balance') {
        redirect('admin_sms.php?refresh=1');
    }
}

$passSet = $cfg['password'] !== '';
$balance = null;
$balanceErr = '';
if ($hasCreds) {
    $bal = sms_egosms_balance();
    if (!empty($bal['ok'])) {
        $balance = $bal['balance'];
    } else {
        $balanceErr = (string) ($bal['error'] ?? 'Could not load balance');
    }
} elseif (!$cfg['enabled']) {
    $balanceErr = '';
} else {
    $balanceErr = 'Add credentials to see EgoSMS credit.';
}

$companies = [];
try {
    $companies = db_all('SELECT id, name FROM companies ORDER BY name ASC LIMIT 800');
} catch (Throwable $e) {
    $companies = [];
}

$recent = [];
try {
    $recent = db_all(
        'SELECT l.*, c.name AS company_name
         FROM sms_log l
         LEFT JOIN companies c ON c.id = l.company_id AND l.company_id > 0
         ORDER BY l.id DESC LIMIT 80'
    );
} catch (Throwable $e) {
    try {
        $recent = db_all('SELECT * FROM sms_log ORDER BY id DESC LIMIT 80');
    } catch (Throwable $e2) {
        $recent = [];
    }
}

layout_admin_start('SMS', $user);
?>
<div class="page-head">
  <div>
    <h1><?= icon('phone') ?>SMS</h1>
    <p class="lede">
      EgoSMS (Pahappa) for desk expiry and payment texts. Templates stay within <?= (int) SMS_MAX_LEN ?> characters.
      Balance uses the Comms <code>Balance</code> API (local wallet). Prefer Dokploy env for the API password.
    </p>
  </div>
  <div class="actions page-actions">
    <a class="btn" href="<?= h(url('admin_sms_stats.php')) ?>"><?= icon('reports', 16) ?>SMS analytics</a>
    <?php if ($hasCreds): ?>
    <form method="post" style="display:inline">
      <?= csrf_field() ?>
      <button class="btn ghost" name="action" value="refresh_balance"><?= icon('clock', 16) ?>Refresh balance</button>
    </form>
    <?php endif; ?>
  </div>
</div>

<?php if ($error !== ''): ?>
  <p class="flash flash-err"><?= h($error) ?></p>
<?php endif; ?>

<div class="stats">
  <div class="card stat"><?= icon('check', 20) ?><span>Sending</span><strong><?= $cfg['enabled'] && sms_egosms_ready() ? 'On' : 'Off' ?></strong></div>
  <div class="card stat"><?= icon('bank', 20) ?><span>EgoSMS credit</span><strong><?php
    if (!$hasCreds) {
        echo '-';
    } elseif ($balance !== null) {
        echo h(is_numeric($balance) ? rtrim(rtrim(number_format((float) $balance, 2, '.', ','), '0'), '.') : (string) $balance);
    } else {
        echo '-';
    }
  ?></strong><?php if ($balanceErr !== ''): ?><span class="muted" style="display:block;font-size:12px;margin-top:4px"><?= h($balanceErr) ?></span><?php endif; ?></div>
  <div class="card stat"><?= icon('user', 20) ?><span>API user</span><strong><?= h($cfg['username'] !== '' ? $cfg['username'] : '-') ?></strong></div>
  <div class="card stat"><?= icon('lock', 20) ?><span>Password</span><strong><?= $passSet ? ($envPass ? 'Env' : 'Saved') : 'Missing' ?></strong></div>
</div>

<div class="card form-wide" style="margin-bottom:24px" id="custom">
  <div class="card-head"><h2><?= icon('send', 16) ?>Send a custom message</h2></div>
  <form method="post" class="form-wide" style="padding-top:0">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="custom">
    <div class="form-grid">
      <div>
        <label for="custom_company_id">Company (optional)</label>
        <select id="custom_company_id" name="custom_company_id">
          <option value="">Phone only…</option>
          <?php foreach ($companies as $c): ?>
            <option value="<?= (int) $c['id'] ?>"><?= h((string) $c['name']) ?></option>
          <?php endforeach; ?>
        </select>
        <p class="hint">If phone is blank, we use branding → admin → lead phone for that desk.</p>
      </div>
      <div>
        <label for="custom_phone">Phone</label>
        <input id="custom_phone" name="custom_phone" placeholder="07… or 2567…">
      </div>
    </div>
    <div>
      <label for="custom_message">Message (max <?= (int) SMS_MAX_LEN ?>)</label>
      <textarea id="custom_message" name="custom_message" rows="3" maxlength="<?= (int) SMS_MAX_LEN ?>" required placeholder="Type the SMS…"></textarea>
    </div>
    <div class="form-actions">
      <button class="btn" type="submit" <?= sms_egosms_ready() ? '' : 'disabled' ?>><?= icon('send', 16) ?>Send SMS</button>
    </div>
  </form>
</div>

<div class="card form-wide" style="margin-bottom:24px">
  <div class="card-head"><h2><?= icon('settings', 16) ?>EgoSMS</h2></div>
  <form method="post" class="form-wide" style="padding-top:0" autocomplete="off">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <label class="check" style="display:flex;gap:10px;align-items:center;margin-bottom:16px">
      <input type="checkbox" name="egosms_enabled" value="1" <?= $cfg['enabled'] ? 'checked' : '' ?>>
      <span>Enable automatic SMS (expiry cron + payment received) and custom / test sends</span>
    </label>
    <div class="form-grid">
      <div>
        <label for="egosms_username">API username<?= $envUser ? ' (env override)' : '' ?></label>
        <input id="egosms_username" name="egosms_username" value="<?= h($cfg['username']) ?>" <?= $envUser ? 'readonly' : '' ?> placeholder="from Pahappa → Settings → API" autocomplete="off">
      </div>
      <div>
        <label for="egosms_password">API password<?= $envPass ? ' (env set - leave blank)' : ($passSet ? ' (saved - leave blank to keep)' : '') ?></label>
        <input id="egosms_password" type="password" name="egosms_password" value="" placeholder="<?= $passSet || $envPass ? '••••••••' : 'API password' ?>" autocomplete="new-password" <?= $envPass ? 'disabled' : '' ?>>
      </div>
      <div>
        <label for="egosms_sender_id">Sender ID (optional)</label>
        <input id="egosms_sender_id" name="egosms_sender_id" value="<?= h($cfg['sender_id']) ?>" placeholder="Approved Pahappa ID only - leave blank if not required" maxlength="11" autocomplete="off">
      </div>
      <div>
        <label for="egosms_cron_secret">Cron secret<?= $cronSecretSet ? ' (set - leave blank to keep)' : '' ?></label>
        <input id="egosms_cron_secret" name="egosms_cron_secret" value="" placeholder="<?= $cronSecretSet ? '••••••••' : 'Random string for cron_sms.php?key=' ?>" autocomplete="off">
        <p class="hint">Or set <code>FOLIO_CRON_SMS_SECRET</code> in Dokploy. Hit <code>/cron_sms.php?key=…</code> once a day.</p>
      </div>
    </div>

    <h3 style="margin:20px 0 8px">Templates (max <?= (int) SMS_MAX_LEN ?> chars)</h3>
    <p class="hint">Placeholders: <code>{name}</code> <code>{date}</code> <code>{amount}</code> (payment only).</p>
    <div>
      <label for="egosms_tpl_soon">Account soon expiring (2 days)</label>
      <textarea id="egosms_tpl_soon" name="egosms_tpl_soon" rows="2" maxlength="<?= (int) SMS_MAX_LEN ?>"><?= h($tplSoon) ?></textarea>
    </div>
    <div>
      <label for="egosms_tpl_expired">Account expired</label>
      <textarea id="egosms_tpl_expired" name="egosms_tpl_expired" rows="2" maxlength="<?= (int) SMS_MAX_LEN ?>"><?= h($tplExpired) ?></textarea>
    </div>
    <div>
      <label for="egosms_tpl_payment">Payment received</label>
      <textarea id="egosms_tpl_payment" name="egosms_tpl_payment" rows="2" maxlength="<?= (int) SMS_MAX_LEN ?>"><?= h($tplPayment) ?></textarea>
    </div>
    <div class="form-actions">
      <button class="btn" type="submit"><?= icon('check', 16) ?>Save</button>
    </div>
  </form>
</div>

<div class="card form-wide" style="margin-bottom:24px">
  <div class="card-head"><h2><?= icon('phone', 16) ?>Send soon-template test</h2></div>
  <form method="post" class="form-wide" style="padding-top:0">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="test">
    <div class="form-grid">
      <div>
        <label for="test_phone">Phone</label>
        <input id="test_phone" name="test_phone" placeholder="07… or 2567…" required>
      </div>
    </div>
    <div class="form-actions">
      <button class="btn ghost" type="submit" <?= sms_egosms_ready() ? '' : 'disabled' ?>><?= icon('send', 16) ?>Send test</button>
    </div>
  </form>
</div>

<div class="card" id="sent">
  <div class="card-head">
    <h2><?= icon('letter', 16) ?>Sent messages</h2>
    <span class="muted"><?= count($recent) ?> recent (auto + custom + test)</span>
  </div>
  <?php if (!$recent): ?>
    <p class="empty" style="padding:0 22px 22px">No SMS logged yet. Cron, payments, tests, and custom sends appear here.</p>
  <?php else: ?>
  <div class="table-scroll">
    <table class="grid">
      <thead>
        <tr>
          <th>When</th>
          <th>Kind</th>
          <th>To</th>
          <th>Company</th>
          <th>Status</th>
          <th>Message</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($recent as $row):
            $kind = (string) ($row['kind'] ?? '');
            $when = (string) ($row['created_at'] ?? '');
            $whenLabel = $when !== '' && function_exists('format_when') ? format_when($when) : substr($when, 0, 16);
            $coName = trim((string) ($row['company_name'] ?? ''));
            if ($coName === '' && (int) ($row['company_id'] ?? 0) > 0) {
                $coName = '#' . (int) $row['company_id'];
            }
            $status = (string) ($row['status'] ?? '');
            $err = trim((string) ($row['error'] ?? ''));
            $body = (string) ($row['body'] ?? '');
            $phone = (string) ($row['phone'] ?? '');
            ?>
          <tr>
            <td><?= h($whenLabel) ?></td>
            <td><?= h(sms_kind_label($kind)) ?></td>
            <td><?= h($phone) ?></td>
            <td><?= $coName !== '' ? h($coName) : '-' ?></td>
            <td>
              <span class="pill<?= $status === 'failed' ? ' bad' : ($status === 'sent' ? '' : ' warn') ?>"><?= h($status !== '' ? $status : '-') ?></span>
            </td>
            <td class="sms-history-msg" title="<?= h($body) ?>"><?= h($body) ?></td>
            <td class="row-actions">
              <button
                class="btn ghost sm"
                type="button"
                data-admin-sms-view
                data-when="<?= h($whenLabel) ?>"
                data-kind="<?= h(sms_kind_label($kind)) ?>"
                data-to="<?= h($phone) ?>"
                data-company="<?= h($coName !== '' ? $coName : '-') ?>"
                data-status="<?= h($status !== '' ? $status : '-') ?>"
                data-credits="-"
                data-body="<?= h($body) ?>"
                data-error="<?= h($err) ?>"
              ><?= icon('eye', 14) ?>View</button>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>

<div class="sms-log-modal" id="admin-sms-modal" hidden>
  <div class="sms-log-modal-card" role="dialog" aria-modal="true" aria-labelledby="admin-sms-modal-title">
    <h3 id="admin-sms-modal-title">SMS details</h3>
    <p class="sms-log-modal-meta" id="admin-sms-modal-meta"></p>
    <pre class="sms-log-modal-body" id="admin-sms-modal-body"></pre>
    <p class="hint" id="admin-sms-modal-provider" style="margin:12px 0 0"></p>
    <div class="sms-log-modal-actions">
      <button class="btn" type="button" data-admin-sms-close>Close</button>
    </div>
  </div>
</div>
<script>
(function () {
  var modal = document.getElementById('admin-sms-modal');
  var meta = document.getElementById('admin-sms-modal-meta');
  var body = document.getElementById('admin-sms-modal-body');
  var provider = document.getElementById('admin-sms-modal-provider');
  function close() {
    if (!modal) return;
    modal.hidden = true;
    document.body.classList.remove('sms-log-modal-open');
  }
  document.addEventListener('click', function (e) {
    var t = e.target;
    if (!t || !t.closest) return;
    var open = t.closest('[data-admin-sms-view]');
    if (open) {
      e.preventDefault();
      var bits = [];
      if (open.getAttribute('data-when')) bits.push(open.getAttribute('data-when'));
      if (open.getAttribute('data-kind')) bits.push(open.getAttribute('data-kind'));
      if (open.getAttribute('data-company')) bits.push('Company ' + open.getAttribute('data-company'));
      if (open.getAttribute('data-to')) bits.push('To ' + open.getAttribute('data-to'));
      if (open.getAttribute('data-status')) bits.push(open.getAttribute('data-status'));
      bits.push('Credits ' + (open.getAttribute('data-credits') || '-'));
      if (meta) meta.textContent = bits.join(' · ');
      if (body) body.textContent = open.getAttribute('data-body') || '';
      var err = open.getAttribute('data-error') || '';
      if (provider) {
        provider.textContent = err
          ? ('Provider response: ' + err)
          : 'No provider response was stored. API passwords are never shown here.';
      }
      if (modal) {
        modal.hidden = false;
        document.body.classList.add('sms-log-modal-open');
      }
      return;
    }
    if (t.closest('[data-admin-sms-close]') || t === modal) {
      e.preventDefault();
      close();
    }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') close();
  });
})();
</script>
<?php layout_end(); ?>
