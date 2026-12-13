<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_member();

$company = current_company();
$cid = current_company_id();
if (!$company || $cid < 1) {
    flash('Open a company desk first.', 'err');
    redirect('dashboard.php');
}
if (!is_desk_admin()) {
    flash('Only the desk admin can load SMS credits.', 'err');
    redirect('company_sms.php');
}

// Visiting the buy page counts as acting on the announce - close and remember.
if (function_exists('company_sms_announce_dismiss')) {
    company_sms_announce_dismiss((int) ($user['id'] ?? 0));
}

$unit = company_sms_unit_price();
$minQty = company_sms_min_qty();
$minAmount = company_sms_min_amount_ugx();
$mmPhone = company_sms_mm_phone();
$merchant = function_exists('pesapal_merchant_display_name')
    ? pesapal_merchant_display_name()
    : 'FRONT STAR DIGITAL INNOVATIONS';
$credits = company_sms_credits($company);
$qty = max($minQty, (int) ($_GET['qty'] ?? post('qty') ?: $minQty));
if ($qty > 100000) {
    $qty = 100000;
}
$amount = $qty * $unit;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    // Hidden field is authoritative (survives the double-submit button lock in app.js).
    // Fall back to the submit button name for older posts.
    $action = strtolower(trim((string) (post('action') ?: '')));
    $qty = max(0, (int) post('qty'));
    if ($qty > 100000) {
        $qty = 100000;
    }
    $amount = $qty * $unit;

    if ($qty < $minQty || $amount < $minAmount) {
        flash(
            'Minimum Load SMS purchase is UGX ' . number_format($minAmount, 0, '.', ',')
            . ' (' . $minQty . ' SMS at UGX ' . $unit . ' each).',
            'err'
        );
        redirect('company_sms_buy.php?qty=' . $minQty);
    }

    if ($action === 'pay_pesapal') {
        $created = company_sms_create_order($company, $user, $qty, 'pesapal');
        if (empty($created['ok']) || empty($created['order'])) {
            flash((string) ($created['error'] ?? 'Could not start Pesapal payment.'), 'err');
            redirect('company_sms_buy.php?qty=' . max($minQty, $qty));
        }
        $pay = company_sms_start_pesapal($created['order'], $company, $user);
        if (empty($pay['ok']) || trim((string) ($pay['redirect'] ?? '')) === '') {
            $err = trim((string) ($pay['error'] ?? ''));
            if ($err === '') {
                $err = 'Pesapal did not open a payment page. Check the desk email on your login, try again, or pay with mobile money.';
            }
            flash($err, 'err');
            redirect('company_sms_buy.php?qty=' . $qty);
        }
        $redirectUrl = trim((string) $pay['redirect']);
        if (!preg_match('#^https?://#i', $redirectUrl)) {
            flash('Pesapal returned an invalid payment link. Try again or use mobile money.', 'err');
            redirect('company_sms_buy.php?qty=' . $qty);
        }
        redirect($redirectUrl);
    }

    if ($action === 'pay_phone') {
        $created = company_sms_create_order($company, $user, $qty, 'phone');
        if (empty($created['ok']) || empty($created['order'])) {
            flash((string) ($created['error'] ?? 'Could not create the mobile-money order.'), 'err');
            redirect('company_sms_buy.php?qty=' . max($minQty, $qty));
        }
        company_sms_notify_phone_pending($created['order'], $company);
        flash(
            'Pending mobile-money order for ' . $qty . ' SMS ('
            . money((float) $amount, 'UGX') . '). Pay '
            . $mmPhone . '. Vellisys was notified and will credit your desk after confirming payment.'
        );
        redirect('company_sms.php');
    }

    flash(
        'Choose Pay with Pesapal or mobile money. If the button did nothing, refresh and try again.',
        'err'
    );
    redirect('company_sms_buy.php?qty=' . $qty);
}

layout_start('Load SMS', $user);
?>
<div class="page-head">
  <div>
    <h1><?= icon('wallet') ?>Load SMS</h1>
    <p class="lede">
      Buy SMS credits for this desk at <strong>UGX <?= (int) $unit ?></strong> each.
      Minimum load is <strong>UGX <?= number_format($minAmount, 0, '.', ',') ?></strong>
      (<?= (int) $minQty ?> SMS).
      Payment to <strong><?= h($merchant) ?></strong> via Pesapal, or send mobile money to <?= h($mmPhone) ?>.
    </p>
  </div>
  <div class="actions page-actions">
    <span class="pill"><?= (int) $credits ?> SMS left</span>
    <a class="btn ghost" href="<?= h(url('company_sms.php')) ?>">Back to SMS</a>
  </div>
</div>

<form class="card form-wide" method="post" id="sms-buy" data-sms-buy="1">
  <?= csrf_field() ?>
  <input type="hidden" name="action" id="sms-buy-action" value="">
  <div class="card-head"><h2><?= icon('phone', 16) ?>Quantity</h2></div>
  <div style="padding:0 22px 8px">
    <label for="qty">How many SMS?</label>
    <input id="qty" name="qty" type="number" min="<?= (int) $minQty ?>" max="100000" step="1" value="<?= (int) $qty ?>" required
           oninput="var u=<?= (int) $unit ?>;var q=parseInt(this.value||'0',10)||0;var el=document.getElementById('sms-amount');if(el)el.textContent='UGX '+((q*u).toLocaleString('en-UG'));">
    <p class="hint" style="margin-top:10px">
      Amount: <strong id="sms-amount">UGX <?= number_format($amount, 0, '.', ',') ?></strong>
      · <?= (int) $unit ?> UGX × quantity
      · minimum UGX <?= number_format($minAmount, 0, '.', ',') ?> (<?= (int) $minQty ?> SMS)
    </p>
  </div>
  <div class="form-grid" style="padding:8px 22px 22px">
    <div class="card" style="margin:0;padding:16px;box-shadow:none">
      <h3 style="margin:0 0 8px;font-size:15px"><?= icon('wallet', 16) ?>Pesapal</h3>
      <p class="hint" style="margin:0 0 12px">
        Pay online. Credits are added automatically when Pesapal confirms payment to <?= h($merchant) ?>.
      </p>
      <button class="btn" type="submit" data-sms-action="pay_pesapal"><?= icon('wallet') ?>Pay with Pesapal</button>
    </div>
    <div class="card" style="margin:0;padding:16px;box-shadow:none">
      <h3 style="margin:0 0 8px;font-size:15px"><?= icon('phone', 16) ?>Mobile money</h3>
      <p class="hint" style="margin:0 0 12px">
        Send <strong id="sms-mm-amt">UGX <?= number_format($amount, 0, '.', ',') ?></strong> to
        <a href="tel:+256<?= h(ltrim(preg_replace('/\D+/', '', $mmPhone) ?? '', '0')) ?>"><strong><?= h($mmPhone) ?></strong></a>.
        We create a pending order and notify Super Admin - they confirm and top up. No automatic deposit detection.
      </p>
      <button class="btn ghost" type="submit" data-sms-action="pay_phone"><?= icon('send') ?>I will pay <?= h($mmPhone) ?></button>
    </div>
  </div>
</form>
<script>
(function () {
  var form = document.getElementById('sms-buy');
  var qty = document.getElementById('qty');
  var action = document.getElementById('sms-buy-action');
  if (qty) {
    qty.addEventListener('input', function () {
      var u = <?= (int) $unit ?>;
      var q = parseInt(qty.value || '0', 10) || 0;
      var label = 'UGX ' + (q * u).toLocaleString('en-UG');
      var a = document.getElementById('sms-amount');
      var m = document.getElementById('sms-mm-amt');
      if (a) a.textContent = label;
      if (m) m.textContent = label;
    });
  }
  if (!form || !action) return;
  function setAction(value) {
    action.value = value || '';
  }
  form.addEventListener('click', function (e) {
    var btn = e.target && e.target.closest ? e.target.closest('[data-sms-action]') : null;
    if (btn) setAction(btn.getAttribute('data-sms-action') || '');
  }, true);
  form.addEventListener('submit', function (e) {
    if (!action.value) {
      var btn = e.submitter && e.submitter.getAttribute
        ? e.submitter
        : form.querySelector('[data-sms-action]');
      if (btn) setAction(btn.getAttribute('data-sms-action') || 'pay_pesapal');
      else setAction('pay_pesapal');
    }
    if (!action.value) {
      e.preventDefault();
      window.alert('Choose Pay with Pesapal or mobile money.');
      return;
    }
    var busy = form.querySelector('[data-sms-action="' + action.value + '"]');
    if (busy) {
      var icon = busy.querySelector('svg');
      busy.textContent = '';
      if (icon) busy.appendChild(icon);
      busy.appendChild(document.createTextNode(
        action.value === 'pay_pesapal' ? ' Opening Pesapal…' : ' Saving…'
      ));
    }
  });
})();
</script>
<?php layout_end(); ?>
