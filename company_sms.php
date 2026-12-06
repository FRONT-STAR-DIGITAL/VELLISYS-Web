<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_member();

$company = current_company();
$cid = current_company_id();
if (!$company || !company_sms_enabled($company)) {
    flash('SMS is not enabled for this desk. Ask Vellisys to turn it on and top up credits.', 'err');
    redirect('clients.php');
}

$docId = (int) ($_GET['document'] ?? post('document_id'));
$partyId = (int) ($_GET['party'] ?? post('party_id'));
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
    // Fall back to client outstanding from open invoices + latest receipt due.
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
    // Refresh company row so credits are current.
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
      Uses your desk SMS credits — not a separate number field.
    </p>
  </div>
  <div class="actions page-actions">
    <span class="pill"><?= (int) $credits ?> SMS left</span>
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
    <p class="hint"><?= function_exists('mb_strlen') ? mb_strlen($preview) : strlen($preview) ?> / <?= (int) SMS_MAX_LEN ?> characters · 1 credit if sent</p>
    <?php if ($credits < 1): ?>
      <p class="flash flash-err" style="margin:12px 0 0">
        <?= icon('alert', 16) ?>No SMS credits left. Ask Vellisys to top up before sending (EgoSMS pool balance does not unlock desk sends).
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
