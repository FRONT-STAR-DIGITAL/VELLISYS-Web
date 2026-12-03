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
    }
    if ($action === 'test' && $error === '') {
        $to = trim(post('test_phone'));
        $msg = sms_render_template('soon', [
            'name' => 'Test desk',
            'date' => date('d M Y'),
            'amount' => '',
        ]);
        $sent = sms_egosms_send($to, $msg);
        if (!empty($sent['ok'])) {
            flash('Test SMS accepted by EgoSMS' . (isset($sent['cost']) ? (' (cost ' . $sent['cost'] . ')') : '') . '.');
        } else {
            flash($sent['error'] ?? 'Test SMS failed.', 'err');
        }
        redirect('admin_sms.php');
    }
}

$passSet = $cfg['password'] !== '';
$recent = [];
try {
    $recent = db_all('SELECT * FROM sms_log ORDER BY id DESC LIMIT 40');
} catch (Throwable $e) {
    $recent = [];
}

layout_admin_start('SMS', $user);
?>
<div class="page-head">
  <div>
    <h1><?= icon('phone') ?>SMS</h1>
    <p class="lede">
      EgoSMS (Pahappa) for desk expiry and payment texts. Templates stay within <?= (int) SMS_MAX_LEN ?> characters.
      Sender IDs are already set at Pahappa — paste yours only if the API needs it. Prefer Dokploy env
      <code>EGOSMS_USERNAME</code> / <code>EGOSMS_PASSWORD</code> for the live password; rotate if it was shared in chat.
    </p>
  </div>
</div>

<?php if ($error !== ''): ?>
  <p class="flash flash-err"><?= h($error) ?></p>
<?php endif; ?>

<div class="stats">
  <div class="card stat"><?= icon('check', 20) ?><span>Sending</span><strong><?= $cfg['enabled'] && sms_egosms_ready() ? 'On' : 'Off' ?></strong></div>
  <div class="card stat"><?= icon('user', 20) ?><span>API user</span><strong><?= h($cfg['username'] !== '' ? $cfg['username'] : '—') ?></strong></div>
  <div class="card stat"><?= icon('lock', 20) ?><span>Password</span><strong><?= $passSet ? ($envPass ? 'Env' : 'Saved') : 'Missing' ?></strong></div>
  <div class="card stat"><?= icon('clock', 20) ?><span>Cron secret</span><strong><?= $cronSecretSet ? 'Set' : 'Missing' ?></strong></div>
</div>

<div class="card form-wide" style="margin-bottom:24px">
  <div class="card-head"><h2><?= icon('settings', 16) ?>EgoSMS</h2></div>
  <form method="post" class="form-wide" style="padding-top:0" autocomplete="off">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <label class="check" style="display:flex;gap:10px;align-items:center;margin-bottom:16px">
      <input type="checkbox" name="egosms_enabled" value="1" <?= $cfg['enabled'] ? 'checked' : '' ?>>
      <span>Enable automatic SMS (expiry cron + payment received)</span>
    </label>
    <div class="form-grid">
      <div>
        <label for="egosms_username">API username<?= $envUser ? ' (env override)' : '' ?></label>
        <input id="egosms_username" name="egosms_username" value="<?= h($cfg['username']) ?>" <?= $envUser ? 'readonly' : '' ?> placeholder="from Pahappa → Settings → API" autocomplete="off">
      </div>
      <div>
        <label for="egosms_password">API password<?= $envPass ? ' (env set — leave blank)' : ($passSet ? ' (saved — leave blank to keep)' : '') ?></label>
        <input id="egosms_password" type="password" name="egosms_password" value="" placeholder="<?= $passSet || $envPass ? '••••••••' : 'API password' ?>" autocomplete="new-password" <?= $envPass ? 'disabled' : '' ?>>
      </div>
      <div>
        <label for="egosms_sender_id">Sender ID (optional)</label>
        <input id="egosms_sender_id" name="egosms_sender_id" value="<?= h($cfg['sender_id']) ?>" placeholder="Approved Pahappa ID only — leave blank if not required" maxlength="11" autocomplete="off">
      </div>
      <div>
        <label for="egosms_cron_secret">Cron secret<?= $cronSecretSet ? ' (set — leave blank to keep)' : '' ?></label>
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
  <div class="card-head"><h2><?= icon('phone', 16) ?>Send test</h2></div>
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
      <button class="btn ghost" type="submit" <?= sms_egosms_ready() ? '' : 'disabled' ?>><?= icon('send', 16) ?>Send soon-template test</button>
    </div>
  </form>
</div>

<?php if ($recent): ?>
<div class="card">
  <div class="card-head"><h2><?= icon('letter', 16) ?>Recent SMS</h2></div>
  <div class="table-wrap">
    <table class="data">
      <thead>
        <tr>
          <th>When</th>
          <th>Kind</th>
          <th>Phone</th>
          <th>Status</th>
          <th>Message</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($recent as $row): ?>
          <tr>
            <td><?= h(substr((string) ($row['created_at'] ?? ''), 0, 16)) ?></td>
            <td><?= h((string) ($row['kind'] ?? '')) ?></td>
            <td><?= h((string) ($row['phone'] ?? '')) ?></td>
            <td><?= h((string) ($row['status'] ?? '')) ?><?php if (!empty($row['error'])): ?> <span class="muted"><?= h((string) $row['error']) ?></span><?php endif; ?></td>
            <td><?= h((string) ($row['body'] ?? '')) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>
<?php layout_end(); ?>
