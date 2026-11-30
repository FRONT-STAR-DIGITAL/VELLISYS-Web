<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_member();

$brand = branding();
$company = current_company();
$sendAcct = $company ? company_mail_account($company) : null;
$fromEmail = (string) ($sendAcct['from_email'] ?? '');
$fromName = (string) ($sendAcct['from_name'] ?? $brand['name']);
$cid = current_company_id();

$type = strtolower(trim((string) ($_GET['type'] ?? post('type'))));
// Desk outbound email is paused - keep only WhatsApp reminders / supplier notes.
if (!in_array($type, ['reminder', 'creditor'], true)) {
    flash('Email sharing is paused on the desk. Use WhatsApp or Print instead.', 'err');
    redirect('clients.php');
}
$docId = (int) ($_GET['id'] ?? post('document_id'));
$partyId = (int) ($_GET['party'] ?? post('party_id'));

$doc = $docId ? load_document($docId) : null;
if ($docId && !$doc) {
    flash('That document is not on this desk.', 'err');
    redirect($type === 'creditor' ? 'creditors.php' : 'debtors.php');
}

if ($type === 'reminder') {
    if (!$doc || !function_exists('document_is_open_debtor') || !document_is_open_debtor($doc)) {
        flash('Pick an open invoice or part-paid sale to remind the debtor.', 'err');
        redirect('debtors.php');
    }
} elseif ($type === 'creditor') {
    if (!$doc || ($doc['kind'] ?? '') !== 'expense') {
        flash('Pick an unpaid bill to write to the supplier.', 'err');
        redirect('creditors.php');
    }
}

if ($doc && $partyId === 0) {
    $partyId = (int) ($doc['party_id'] ?? 0);
}

$party = $partyId
    ? (function_exists('party_get') ? party_get($partyId) : db_one('SELECT * FROM parties WHERE id = ? AND company_id = ?', 'ii', [$partyId, $cid]))
    : null;
[$mailPartySql, $mailPartyTypes, $mailPartyArgs] = function_exists('party_branch_where')
    ? party_branch_where()
    : ['', '', []];
$parties = db_all(
    "SELECT id, name, email, phone, phone2, kind FROM parties WHERE company_id = ? AND (status IS NULL OR status <> 'deleted')" . $mailPartySql . ' ORDER BY name',
    'i' . $mailPartyTypes,
    array_merge([$cid], $mailPartyArgs)
);

$toPrefill = post('to');
$phonePrefill = post('phone');
$subjectPrefill = post('subject');
$messagePrefill = post('message');
$channel = 'whatsapp';
$allowWhatsapp = true;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if ($toPrefill === '' && $doc) {
        $toPrefill = (string) ($doc['party_email'] ?? '');
    }
    if ($toPrefill === '' && $party) {
        $toPrefill = (string) ($party['email'] ?? '');
    }
    if ($phonePrefill === '') {
        $phonePrefill = (string) ($doc['party_phone'] ?? ($party['phone'] ?? ''));
        if ($phonePrefill === '' && $party) {
            $phonePrefill = (string) ($party['phone2'] ?? '');
        }
        if ($phonePrefill === '' && $doc) {
            $phonePrefill = (string) ($doc['party_phone2'] ?? '');
        }
    }
    // Always show / send with country code so WhatsApp does not treat 07… as a username.
    if ($phonePrefill !== '' && function_exists('phone_format_international')) {
        $phonePrefill = phone_format_international($phonePrefill);
    }
    $who = (string) ($doc['party_name'] ?? ($party['name'] ?? ''));
    if ($who === '') {
        $who = 'the team';
    }
    $signOff = $user['name'] . "\n" . $brand['name'];

    if ($type === 'reminder' && $doc) {
        $due = !empty($doc['due_date']) ? ' due on ' . format_date($doc['due_date']) : '';
        $balanceAmt = function_exists('document_due_amount')
            ? document_due_amount($doc)
            : (float) ($doc['balance'] ?? 0);
        $balance = money($balanceAmt, doc_currency($doc));
        $kindWord = ($doc['kind'] ?? '') === 'receipt' ? 'sale' : 'invoice';
        $subjectPrefill = $subjectPrefill !== '' ? $subjectPrefill : ('Reminder: ' . $kindWord . ' ' . $doc['number'] . ' from ' . $brand['name']);
        $messagePrefill = $messagePrefill !== '' ? $messagePrefill : (
            "Dear {$who},\n\n"
            . 'This is a reminder that ' . $kindWord . ' ' . $doc['number'] . ' still has a balance of ' . $balance . $due . ".\n\n"
            . "Please settle the amount so we can keep your account current.\n\n"
            . document_share_url($doc) . "\n\n"
            . "Kind regards,\n" . $signOff
        );
    } elseif ($type === 'creditor' && $doc) {
        $balance = money((float) ($doc['balance'] ?? 0), doc_currency($doc));
        $subjectPrefill = $subjectPrefill !== '' ? $subjectPrefill : ('Regarding bill ' . $doc['number'] . ' from ' . $brand['name']);
        $messagePrefill = $messagePrefill !== '' ? $messagePrefill : (
            "Dear {$who},\n\n"
            . 'I am writing about bill ' . $doc['number'] . ' dated ' . format_date((string) $doc['date']) . '. The balance still owing is ' . $balance . ".\n\n"
            . document_share_url($doc) . "\n\n"
            . "Kind regards,\n" . $signOff
        );
    } else {
        $subjectPrefill = $subjectPrefill !== '' ? $subjectPrefill : ('A note from ' . $brand['name']);
        $messagePrefill = $messagePrefill !== '' ? $messagePrefill : (
            "Dear {$who},\n\n\n\nKind regards,\n" . $signOff
        );
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $channel = 'whatsapp';
    $to = strtolower(post('to'));
    $phone = trim((string) post('phone'));
    $subject = post('subject') ?: ('A note from ' . $brand['name']);
    $message = posted_rich('message');
    $partyId = (int) post('party_id');
    if ($partyId) {
        $picked = db_one('SELECT email, phone, phone2 FROM parties WHERE id = ? AND company_id = ?', 'ii', [$partyId, $cid]);
        if ($to === '' && $picked) {
            $to = strtolower(trim((string) ($picked['email'] ?? '')));
        }
        if ($phone === '' && $picked) {
            $phone = trim((string) ($picked['phone'] ?? ''));
            if ($phone === '') {
                $phone = trim((string) ($picked['phone2'] ?? ''));
            }
        }
    }
    if ($phone === '' && $doc) {
        $phone = trim((string) ($doc['party_phone'] ?? ''));
        if ($phone === '') {
            $phone = trim((string) ($doc['party_phone2'] ?? ''));
        }
    }
    if (mb_strlen(html_to_plain($message)) < 8) {
        flash('Write a little more in the message.', 'err');
        redirect('desk_mail.php' . desk_mail_query($type, $docId, $partyId) . '&channel=whatsapp');
    }

    $plain = html_to_plain($message);
    $digits = function_exists('phone_whatsapp_digits') ? phone_whatsapp_digits($phone) : preg_replace('/\D+/', '', $phone);
    if ($digits === '' || strlen($digits) < 10) {
        flash('Enter a WhatsApp number with country code (e.g. +256 7XX XXX XXX). Local 07… numbers are converted automatically.', 'err');
        redirect('desk_mail.php' . desk_mail_query($type, $docId, $partyId) . '&channel=whatsapp');
    }
    $href = function_exists('phone_whatsapp_href') ? phone_whatsapp_href($phone, $plain) : ('https://wa.me/' . $digits . '?text=' . rawurlencode($plain));
    if ($href === '') {
        flash('Add the customer’s WhatsApp number (on the client, or in the phone field) to send this reminder.', 'err');
        redirect('desk_mail.php' . desk_mail_query($type, $docId, $partyId) . '&channel=whatsapp');
    }
    header('Location: ' . $href);
    exit;
}

$pageTitle = match ($type) {
    'reminder' => 'Remind debtor',
    'creditor' => 'Message supplier',
    default => 'WhatsApp',
};
$dialCode = function_exists('phone_default_dial_code') ? phone_default_dial_code() : '256';
$lede = match ($type) {
    'reminder' => 'Open WhatsApp with a payment reminder. Numbers need a country code (e.g. +' . $dialCode . '…).',
    'creditor' => 'Open WhatsApp with a note to the supplier. Numbers need a country code (e.g. +' . $dialCode . '…).',
    default => 'Open WhatsApp with this message ready to send.',
};
$docDue = 0.0;
if ($doc) {
    $docDue = function_exists('document_due_amount')
        ? document_due_amount($doc)
        : (float) ($doc['balance'] ?? 0);
}

layout_start($pageTitle, $user);
?>
<div class="page-head">
  <div>
    <h1><?= icon('whatsapp') ?><?= h($pageTitle) ?></h1>
    <p class="lede"><?= h($lede) ?></p>
  </div>
  <?php if ($type === 'reminder' && $doc): ?>
    <a class="btn ghost" href="<?= h(url('document_new.php?kind=letter&party=' . (int) $doc['party_id'] . '&template=demand&related=' . (int) $doc['id'])) ?>"><?= icon('letter', 16) ?>Demand letter</a>
  <?php endif; ?>
</div>

<form class="card form-wide desk-mail-form is-whatsapp" method="post" data-desk-mail data-dial-code="<?= h($dialCode) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="type" value="<?= h($type) ?>">
  <input type="hidden" name="document_id" value="<?= $doc ? (int) $doc['id'] : 0 ?>">
  <input type="hidden" name="channel" value="whatsapp">
  <p class="hint desk-mail-wa-banner"><?= icon('whatsapp', 16) ?> Opens WhatsApp with this number and message ready - you tap Send there. Numbers must include a country code.</p>
  <?php if ($doc): ?>
    <p class="hint desk-mail-doc-meta"><?= h(kind_meta($doc['kind'])['singular']) ?> <?= h($doc['number']) ?> · <?= h($doc['party_name']) ?><?php if ($docDue > 0.009): ?> · Balance <?= h(money($docDue, doc_currency($doc))) ?><?php endif; ?></p>
  <?php endif; ?>
  <div class="form-grid">
    <div>
      <label for="party_id">Client or supplier</label>
      <select id="party_id" name="party_id" data-party-pick>
        <option value="">Choose a name…</option>
        <?php foreach ($parties as $p):
            $pPhone = trim((string) (($p['phone'] ?? '') !== '' ? $p['phone'] : ($p['phone2'] ?? '')));
            $pPhoneIntl = $pPhone !== '' && function_exists('phone_format_international')
                ? phone_format_international($pPhone)
                : $pPhone;
            ?>
          <option
            value="<?= (int) $p['id'] ?>"
            <?= $partyId === (int) $p['id'] ? 'selected' : '' ?>
            data-phone="<?= h($pPhoneIntl) ?>"
          ><?= h($p['name']) ?><?= $pPhoneIntl !== '' ? ' · ' . h($pPhoneIntl) : '' ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label for="phone">WhatsApp number</label>
      <input id="phone" name="phone" class="desk-mail-phone" value="<?= h($phonePrefill) ?>" placeholder="+<?= h($dialCode) ?> 7XX XXX XXX" inputmode="tel" autocomplete="tel" data-mail-phone>
      <p class="hint" style="margin:6px 0 0">Include country code (<?= h('+' . $dialCode) ?> for this desk). A local 07… number is converted automatically before WhatsApp opens.</p>
    </div>
  </div>
  <label for="message">Message</label>
  <?php render_rich_editor('message', 'message', $messagePrefill, ['rows' => 12, 'required' => true, 'placeholder' => 'Write the message.']); ?>
  <p class="hint">WhatsApp opens in a new chat with this text. Vellisys does not send the message for you - tap Send in WhatsApp.</p>
  <div class="actions desk-mail-actions" style="margin-top:12px">
    <button class="btn desk-mail-wa-btn" type="submit"><?= icon('whatsapp') ?>Open in WhatsApp</button>
    <?php if ($doc): ?>
      <a class="btn ghost" href="<?= h(url('document_view.php?id=' . (int) $doc['id'])) ?>">Cancel</a>
    <?php endif; ?>
  </div>
</form>
<script>
(function () {
  var form = document.querySelector('[data-desk-mail]');
  if (!form) return;
  var dial = String(form.getAttribute('data-dial-code') || '256').replace(/\D+/g, '') || '256';

  function digitsOnly(v) {
    return String(v || '').replace(/\D+/g, '');
  }
  function toIntlPhone(raw) {
    var d = digitsOnly(raw);
    if (!d) return '';
    if (d.indexOf('00') === 0) d = d.slice(2);
    var known = ['256','254','255','250','257','211','243','251','234','233','27','971','44','1'];
    for (var i = 0; i < known.length; i++) {
      if (d.indexOf(known[i]) === 0 && d.length >= known[i].length + 7) {
        return '+' + d;
      }
    }
    if (d.charAt(0) === '0' && d.length >= 9 && d.length <= 11) {
      return '+' + dial + d.replace(/^0+/, '');
    }
    if (d.length >= 8 && d.length <= 10) {
      return '+' + dial + d.replace(/^0+/, '');
    }
    return '+' + d;
  }
  function normalizePhoneField() {
    var ph = form.querySelector('[data-mail-phone]');
    if (!ph || !ph.value.trim()) return;
    ph.value = toIntlPhone(ph.value);
  }
  var pick = form.querySelector('[data-party-pick]');
  if (pick) {
    pick.addEventListener('change', function () {
      var opt = pick.options[pick.selectedIndex];
      if (!opt) return;
      var phone = opt.getAttribute('data-phone') || '';
      var ph = form.querySelector('[data-mail-phone]');
      if (ph && phone) ph.value = toIntlPhone(phone);
    });
  }
  var phoneInput = form.querySelector('[data-mail-phone]');
  if (phoneInput) {
    phoneInput.addEventListener('blur', normalizePhoneField);
  }
  form.addEventListener('submit', normalizePhoneField);
  normalizePhoneField();
})();
</script>
<?php
layout_end();
