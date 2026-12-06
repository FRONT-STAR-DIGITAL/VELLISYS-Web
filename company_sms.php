<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_member();
if (!user_can_send_sms($user)) {
    flash('Your login cannot send SMS. Ask a company admin to grant Send SMS.', 'err');
    redirect('dashboard.php');
}

$company = current_company();
$cid = current_company_id();
if (!$company || $cid < 1) {
    flash('Open a company desk first.', 'err');
    redirect('dashboard.php');
}

$docId = (int) ($_GET['document'] ?? post('document_id'));
$partyId = (int) ($_GET['party'] ?? post('party_id'));
$hubMode = $docId < 1 && $partyId < 1;

/* ── Hub: balance, buy, custom compose, send log ── */
if ($hubMode) {
    $enabled = company_sms_enabled($company);
    $credits = company_sms_credits($company);
    $unit = company_sms_unit_price();
    $brand = company_sms_brand_name($company);
    $log = company_sms_log_rows($cid, 40);
    $composePhone = trim((string) post('to_phone'));
    $composeBody = trim((string) post('message'));
    $previewPrefix = $brand . ': ';
    // Textarea limit is the body only; server prefixes "Brand: " into the 160-char SMS.
    $prefixLen = function_exists('mb_strlen') ? mb_strlen($previewPrefix) : strlen($previewPrefix);
    $composeMax = max(1, (int) SMS_MAX_LEN - (int) $prefixLen);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $action = post('action');
        if ($action === 'compose') {
            if (!$enabled) {
                flash('Load SMS credits first to enable sending.', 'err');
                redirect('company_sms_buy.php');
            }
            $sent = company_sms_send_custom(
                $company,
                trim(post('to_phone')),
                trim(post('message')),
                (int) ($user['id'] ?? 0)
            );
            if (!empty($sent['ok'])) {
                $left = (int) ($sent['credits'] ?? 0);
                $disp = function_exists('phone_format_international')
                    ? phone_format_international((string) ($sent['phone'] ?? ''))
                    : (string) ($sent['phone'] ?? '');
                flash('SMS sent to ' . ($disp !== '' ? $disp : 'the number') . '. ' . $left . ' credit' . ($left === 1 ? '' : 's') . ' left.');
                redirect('company_sms.php');
            }
            flash((string) ($sent['error'] ?? 'SMS failed.'), 'err');
            $composePhone = trim(post('to_phone'));
            $composeBody = trim(post('message'));
        }
    }

    layout_start('SMS', $user);
    ?>
<div class="page-head">
  <div>
    <h1><?= icon('phone') ?>SMS</h1>
    <p class="lede">
      Remind customers from debtors, invoices, and payments, or write a short custom message.
      <strong>UGX <?= (int) $unit ?></strong> per SMS · sender id uses EgoSMS (MsgNotice when configured).
    </p>
  </div>
  <div class="actions page-actions">
    <span class="pill"><?= (int) $credits ?> SMS left</span>
    <?php if (is_desk_admin()): ?>
      <a class="btn" href="<?= h(url('company_sms_buy.php')) ?>"><?= icon('wallet') ?>Load SMS</a>
    <?php endif; ?>
  </div>
</div>

<?php if (!$enabled): ?>
  <div class="card form-wide" style="margin-bottom:16px">
    <p class="flash flash-err" style="margin:0">
      <?= icon('alert', 16) ?>
      SMS is not enabled on this desk yet. Load credits to turn it on - then send from clients, debtors, or compose below.
    </p>
    <?php if (is_desk_admin()): ?>
      <div class="actions" style="margin-top:14px">
        <a class="btn" href="<?= h(url('company_sms_buy.php')) ?>"><?= icon('wallet') ?>Load SMS now</a>
      </div>
    <?php endif; ?>
  </div>
<?php endif; ?>

<div class="card form-wide" style="margin-bottom:16px">
  <div class="card-head"><h2><?= icon('send', 16) ?>Custom compose</h2></div>
  <form method="post" style="padding:0 22px 22px">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="compose">
    <p class="hint" style="margin:0 0 12px">
      Blank message to any number (≤<?= (int) $composeMax ?> characters of your text).
      Receivers see your business name <strong><?= h($brand) ?></strong> at the start (counts toward the <?= (int) SMS_MAX_LEN ?>-character SMS).
    </p>
    <label for="to_phone">To number</label>
    <input id="to_phone" name="to_phone" type="tel" inputmode="tel" autocomplete="tel"
           value="<?= h($composePhone) ?>" placeholder="07…" <?= $enabled && $credits > 0 ? 'required' : 'disabled' ?>>
    <label for="message" style="margin-top:12px">Message</label>
    <textarea id="message" name="message" rows="4" maxlength="<?= (int) $composeMax ?>"
              placeholder="Write the SMS…" <?= $enabled && $credits > 0 ? 'required' : 'disabled' ?>><?= h($composeBody) ?></textarea>
    <p class="hint" id="sms-compose-hint">
      Starts as “<?= h($previewPrefix) ?>…” ·
      <span id="sms-compose-count">0</span> / <?= (int) SMS_MAX_LEN ?> total · 1 credit if sent
    </p>
    <?php if ($enabled && $credits < 1): ?>
      <p class="flash flash-err" style="margin:12px 0 0"><?= icon('alert', 16) ?>No credits left. Load SMS to keep sending.</p>
    <?php endif; ?>
    <div class="actions" style="margin-top:16px">
      <button class="btn" type="submit" <?= (!$enabled || $credits < 1) ? 'disabled' : '' ?>><?= icon('send') ?>Send SMS</button>
      <?php if (is_desk_admin()): ?>
        <a class="btn ghost" href="<?= h(url('company_sms_buy.php')) ?>"><?= icon('wallet', 16) ?>Load SMS</a>
      <?php endif; ?>
    </div>
  </form>
</div>

<div class="card form-wide">
  <div class="card-head"><h2><?= icon('clock', 16) ?>Sent log</h2></div>
  <?php if (!$log): ?>
    <p class="hint" style="padding:0 22px 22px;margin:0">No desk SMS sent yet. Remind from a client or open invoice, or compose above.</p>
  <?php else: ?>
    <div class="table-scroll" style="padding:0 0 8px">
      <table class="grid">
        <thead>
          <tr>
            <th>When</th>
            <th>Kind</th>
            <th>To</th>
            <th>Status</th>
            <th>Message</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($log as $row):
              $when = trim((string) ($row['created_at'] ?? ''));
              $phoneDisp = (string) ($row['phone'] ?? '');
              if ($phoneDisp !== '' && function_exists('phone_format_international')) {
                  $phoneDisp = phone_format_international($phoneDisp);
              }
              $kind = (string) ($row['kind'] ?? '');
              $kindLabel = $kind === 'custom' ? 'Custom' : (company_sms_template_labels()[$kind] ?? $kind);
              ?>
            <tr>
              <td><?= h($when !== '' ? $when : '-') ?></td>
              <td><?= h($kindLabel) ?></td>
              <td><?= h($phoneDisp !== '' ? $phoneDisp : '-') ?></td>
              <td><?= h((string) ($row['status'] ?? '')) ?></td>
              <td><?= h((string) ($row['body'] ?? '')) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>
<script>
(function () {
  var msg = document.getElementById('message');
  var count = document.getElementById('sms-compose-count');
  var prefix = <?= json_encode($previewPrefix, JSON_UNESCAPED_UNICODE) ?>;
  var max = <?= (int) SMS_MAX_LEN ?>;
  function tick() {
    if (!msg || !count) return;
    var raw = (msg.value || '').trim();
    var body = raw;
    if (raw && prefix && raw.toLowerCase().indexOf(String(prefix).replace(/:\s*$/, '').toLowerCase()) !== 0) {
      body = prefix + raw;
    }
    count.textContent = String(body.length);
    count.style.color = body.length > max ? '#b42318' : '';
  }
  if (msg) {
    msg.addEventListener('input', tick);
    tick();
  }
})();
</script>
    <?php
    layout_end();
    exit;
}

/* Manual remind (party / document) - unchanged behaviour */
if (!$company || !company_sms_enabled($company)) {
    flash('SMS is not enabled for this desk. Load SMS credits first.', 'err');
    redirect(is_desk_admin() ? 'company_sms_buy.php' : 'company_sms.php');
}

$kind = strtolower(trim((string) ($_GET['kind'] ?? post('kind') ?: 'balance')));
$labels = company_sms_template_labels();
if (!isset($labels[$kind])) {
    $kind = 'balance';
}

$doc = $docId > 0 ? load_document($docId) : null;
if ($docId > 0 && !$doc) {
    flash('That document is not on this desk.', 'err');
    redirect('debtors.php');
}
if ($doc && $partyId < 1) {
    $partyId = (int) ($doc['party_id'] ?? 0);
}

$party = $partyId > 0
    ? (function_exists('party_get') ? party_get($partyId) : db_one('SELECT * FROM parties WHERE id = ? AND company_id = ?', 'ii', [$partyId, $cid]))
    : null;
if (!$party) {
    flash('Pick a client with a phone number to send an SMS.', 'err');
    redirect('clients.php');
}

$phone = company_sms_party_phone($party);
$phoneMissing = $phone === '';
$amountLabel = '';
if ($doc) {
    $due = function_exists('document_due_amount')
        ? document_due_amount($doc)
        : (float) ($doc['balance'] ?? 0);
    if ($due > 0.009) {
        $amountLabel = money($due, doc_currency($doc));
    }
}
if ($amountLabel === '') {
    try {
        $inv = db_all(
            "SELECT d.* FROM documents d
             WHERE d.company_id = ? AND d.party_id = ? AND d.kind = 'invoice' AND d.status <> 'void'",
            'ii',
            [$cid, $partyId]
        );
        $owed = 0.0;
        $cur = default_currency();
        foreach ($inv as $row) {
            $owed += function_exists('document_due_amount') ? document_due_amount($row) : (float) ($row['balance'] ?? 0);
            $cur = doc_currency($row);
        }
        if (function_exists('latest_receipt_due_among')) {
            $rcpts = db_all(
                "SELECT d.* FROM documents d
                 WHERE d.company_id = ? AND d.party_id = ? AND d.kind = 'receipt' AND d.status <> 'void'
                 ORDER BY d.date DESC, d.id DESC LIMIT 20",
                'ii',
                [$cid, $partyId]
            );
            $owed += latest_receipt_due_among($rcpts);
        }
        if ($owed > 0.009) {
            $amountLabel = money($owed, $cur);
        }
    } catch (Throwable $e) {
        $amountLabel = '';
    }
}

$brand = branding();
$preview = company_sms_render($kind, [
    'brand' => (string) ($brand['name'] ?? $company['name'] ?? 'Desk'),
    'name' => (string) ($party['name'] ?? 'client'),
    'amount' => $amountLabel,
]);
$credits = company_sms_credits($company);
$phoneDisplay = $phone !== '' && function_exists('phone_format_international')
    ? phone_format_international($phone)
    : $phone;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $fresh = db_one('SELECT * FROM companies WHERE id = ?', 'i', [$cid]) ?: $company;
    $sent = company_sms_send_manual(
        $fresh,
        $party,
        $kind,
        $amountLabel,
        $docId,
        (int) ($user['id'] ?? 0)
    );
    if (!empty($sent['ok'])) {
        $left = (int) ($sent['credits'] ?? 0);
        flash('SMS sent to ' . ($phoneDisplay !== '' ? $phoneDisplay : 'the client') . '. ' . $left . ' credit' . ($left === 1 ? '' : 's') . ' left.');
        if ($docId > 0) {
            redirect('document_view.php?id=' . $docId);
        }
        redirect('client_view.php?id=' . $partyId);
    }
    flash((string) ($sent['error'] ?? 'SMS failed.'), 'err');
    redirect(company_sms_href($partyId, $docId > 0 ? $docId : null, $kind));
}

layout_start('Send SMS', $user);
?>
<div class="page-head">
  <div>
    <h1><?= icon('phone') ?>Send SMS</h1>
    <p class="lede">
      Short reminder (≤<?= (int) SMS_MAX_LEN ?> characters) to this client’s phone on file.
      Uses your desk SMS credits - not a separate number field.
    </p>
  </div>
  <div class="actions page-actions">
    <span class="pill"><?= (int) $credits ?> SMS left</span>
    <a class="btn ghost" href="<?= h(url('company_sms.php')) ?>">SMS hub</a>
    <?php if ($docId > 0): ?>
      <a class="btn ghost" href="<?= h(url('document_view.php?id=' . $docId)) ?>">Back</a>
    <?php else: ?>
      <a class="btn ghost" href="<?= h(url('client_view.php?id=' . $partyId)) ?>">Back</a>
    <?php endif; ?>
  </div>
</div>

<?php if ($phoneMissing): ?>
  <div class="card form-wide">
    <p class="flash flash-err" style="margin:0">
      <?= icon('alert', 16) ?>
      <?= h($party['name']) ?> has no phone on file. Edit the client and add a phone number, then send again.
    </p>
    <div class="actions" style="margin-top:14px">
      <a class="btn" href="<?= h(url('client_edit.php?id=' . $partyId)) ?>"><?= icon('pencil') ?>Edit client phone</a>
      <a class="btn ghost" href="<?= h(url('client_view.php?id=' . $partyId)) ?>">Cancel</a>
    </div>
  </div>
<?php else: ?>
<form class="card form-wide" method="post">
  <?= csrf_field() ?>
  <input type="hidden" name="party_id" value="<?= $partyId ?>">
  <input type="hidden" name="document_id" value="<?= $docId ?>">
  <div class="card-head"><h2><?= icon('clients', 16) ?><?= h($party['name']) ?></h2></div>
  <div style="padding:0 22px 8px">
    <p class="hint" style="margin:0 0 12px">
      Sends to <strong><?= h($phoneDisplay) ?></strong> from the client record.
      <?php if ($doc): ?>
        · <?= h(kind_meta($doc['kind'])['singular']) ?> <?= h($doc['number']) ?>
        <?php if ($amountLabel !== ''): ?> · <?= h($amountLabel) ?><?php endif; ?>
      <?php elseif ($amountLabel !== ''): ?>
        · Outstanding <?= h($amountLabel) ?>
      <?php endif; ?>
    </p>
    <label for="kind">Template</label>
    <select id="kind" name="kind" required onchange="location.href=this.options[this.selectedIndex].dataset.href">
      <?php foreach ($labels as $key => $label):
          $href = company_sms_href($partyId, $docId > 0 ? $docId : null, $key);
          ?>
        <option value="<?= h($key) ?>" data-href="<?= h($href) ?>" <?= $kind === $key ? 'selected' : '' ?>><?= h($label) ?></option>
      <?php endforeach; ?>
    </select>
    <label for="preview" style="margin-top:12px">Message preview</label>
    <textarea id="preview" rows="4" readonly><?= h($preview) ?></textarea>
    <p class="hint"><?= function_exists('mb_strlen') ? mb_strlen($preview) : strlen($preview) ?> / <?= (int) SMS_MAX_LEN ?> characters · 1 credit if sent · includes business name</p>
    <?php if ($credits < 1): ?>
      <p class="flash flash-err" style="margin:12px 0 0">
        <?= icon('alert', 16) ?>No SMS credits left.
        <a href="<?= h(url('company_sms_buy.php')) ?>">Load SMS</a>
        before sending (EgoSMS pool balance does not unlock desk sends).
      </p>
    <?php endif; ?>
    <div class="actions" style="margin-top:16px">
      <button class="btn" type="submit" <?= $credits < 1 ? 'disabled' : '' ?>><?= icon('send') ?>Send SMS</button>
      <?php if ($docId > 0): ?>
        <a class="btn ghost" href="<?= h(url('desk_mail.php?type=reminder&id=' . $docId)) ?>"><?= icon('whatsapp', 16) ?>WhatsApp instead</a>
      <?php endif; ?>
    </div>
  </div>
</form>
<?php endif; ?>
<?php layout_end(); ?>
