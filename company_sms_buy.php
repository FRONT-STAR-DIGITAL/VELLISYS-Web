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
$minAmount = company_sms_min_amount_ugx();
$maxAmount = company_sms_max_amount_ugx();
$presets = company_sms_amount_presets();
$mmPhone = company_sms_mm_phone();
$merchant = function_exists('pesapal_merchant_display_name')
    ? pesapal_merchant_display_name()
    : 'FRONT STAR DIGITAL INNOVATIONS';
$credits = company_sms_credits($company);

$rawAmount = $_GET['amount'] ?? post('amount') ?? $minAmount;
$amount = (int) preg_replace('/[^\d]/', '', (string) $rawAmount);
if ($amount < 1) {
    $amount = $minAmount;
}
if ($amount > $maxAmount) {
    $amount = $maxAmount;
}
$qty = company_sms_credits_for_amount($amount);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    // Hidden field is authoritative (survives the double-submit button lock in app.js).
    $action = strtolower(trim((string) (post('action') ?: '')));
    $amount = (int) preg_replace('/[^\d]/', '', (string) post('amount'));
    if ($amount > $maxAmount) {
        $amount = $maxAmount;
    }
    // Server recomputes credits - never trust a client qty field.
    $qty = company_sms_credits_for_amount($amount);

    if ($amount < $minAmount) {
        flash(
            'Minimum UGX ' . number_format($minAmount, 0, '.', ',')
            . ' (gives ' . company_sms_credits_for_amount($minAmount) . ' SMS at UGX ' . $unit . ' each).',
            'err'
        );
        redirect('company_sms_buy.php?amount=' . $minAmount);
    }

    if ($action === 'pay_pesapal') {
        $created = company_sms_create_order($company, $user, $amount, 'pesapal');
        if (empty($created['ok']) || empty($created['order'])) {
            flash((string) ($created['error'] ?? 'Could not start Pesapal payment.'), 'err');
            redirect('company_sms_buy.php?amount=' . max($minAmount, $amount));
        }
        $pay = company_sms_start_pesapal($created['order'], $company, $user);
        if (empty($pay['ok']) || trim((string) ($pay['redirect'] ?? '')) === '') {
            $err = trim((string) ($pay['error'] ?? ''));
            if ($err === '') {
                $err = 'Pesapal did not open a payment page. Check the desk email on your login, try again, or pay with mobile money.';
            }
            flash($err, 'err');
            redirect('company_sms_buy.php?amount=' . $amount);
        }
        $redirectUrl = trim((string) $pay['redirect']);
        if (!preg_match('#^https?://#i', $redirectUrl)) {
            flash('Pesapal returned an invalid payment link. Try again or use mobile money.', 'err');
            redirect('company_sms_buy.php?amount=' . $amount);
        }
        redirect($redirectUrl);
    }

    if ($action === 'pay_phone') {
        $created = company_sms_create_order($company, $user, $amount, 'phone');
        if (empty($created['ok']) || empty($created['order'])) {
            flash((string) ($created['error'] ?? 'Could not create the mobile-money order.'), 'err');
            redirect('company_sms_buy.php?amount=' . max($minAmount, $amount));
        }
        company_sms_notify_phone_pending($created['order'], $company);
        flash(
            'Pending mobile-money order for UGX ' . number_format($amount, 0, '.', ',')
            . ' → ' . $qty . ' SMS. Pay '
            . $mmPhone . '. Vellisys was notified and will credit your desk after confirming payment.'
        );
        redirect('company_sms.php');
    }

    flash(
        'Choose Pay with Pesapal or mobile money. If the button did nothing, refresh and try again.',
        'err'
    );
    redirect('company_sms_buy.php?amount=' . $amount);
}

layout_start('Load SMS', $user);
?>
<div class="page-head">
  <div>
    <h1><?= icon('wallet') ?>Load SMS</h1>
    <p class="lede">
      Enter how much you want to pay. Credits are <strong>UGX <?= (int) $unit ?></strong> each
      (rounded up). Minimum <strong>UGX <?= number_format($minAmount, 0, '.', ',') ?></strong>.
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
  <div class="card-head"><h2><?= icon('phone', 16) ?>Amount</h2></div>
  <div class="sms-buy-amount">
    <label for="amount">Amount (UGX)</label>
    <input id="amount" name="amount" type="number" inputmode="numeric"
           min="<?= (int) $minAmount ?>" max="<?= (int) $maxAmount ?>" step="1"
           value="<?= (int) $amount ?>" required
           data-unit="<?= (int) $unit ?>" data-min="<?= (int) $minAmount ?>">
    <p class="hint sms-buy-min">Minimum UGX <?= number_format($minAmount, 0, '.', ',') ?></p>
    <div class="sms-buy-presets" role="group" aria-label="Quick amounts">
      <?php foreach ($presets as $preset): ?>
        <button type="button" class="chip sms-buy-preset<?= $amount === (int) $preset ? ' is-on' : '' ?>"
                data-amount="<?= (int) $preset ?>">
          UGX <?= number_format((int) $preset, 0, '.', ',') ?>
        </button>
      <?php endforeach; ?>
    </div>
    <p class="hint" style="margin-top:12px">
      You get <strong id="sms-credits"><?= (int) $qty ?></strong> SMS
      · charged <strong id="sms-amount">UGX <?= number_format($amount, 0, '.', ',') ?></strong>
      · UGX <?= (int) $unit ?> each (ceil)
    </p>
  </div>
  <div class="form-grid" style="padding:8px 22px 22px">
    <div class="card" style="margin:0;padding:16px;box-shadow:none">
      <h3 style="margin:0 0 8px;font-size:15px"><?= icon('wallet', 16) ?>Pesapal</h3>
      <p class="hint" style="margin:0 0 12px">
        Pay the amount above online. Credits are added automatically when Pesapal confirms payment to <?= h($merchant) ?>.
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
<style>
.sms-buy-amount { padding: 0 22px 8px; }
.sms-buy-amount input[type="number"] { width: 100%; max-width: 100%; box-sizing: border-box; min-height: 44px; }
.sms-buy-min { margin: 8px 0 0; font-weight: 600; }
.sms-buy-presets { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px; }
.sms-buy-presets .chip {
  border: 1px solid var(--line, #cfd5e3);
  background: #fff;
  cursor: pointer;
  font: inherit;
  padding: 8px 12px;
  border-radius: 8px;
}
.sms-buy-presets .chip.is-on {
  border-color: var(--brand, #0b3d6e);
  background: #eef4fb;
  font-weight: 700;
}
</style>
<script>
(function () {
  var form = document.getElementById('sms-buy');
  var amountEl = document.getElementById('amount');
  var action = document.getElementById('sms-buy-action');
  var unit = <?= (int) $unit ?>;
  var minAmt = <?= (int) $minAmount ?>;

  function fmt(n) {
    return 'UGX ' + Math.max(0, n).toLocaleString('en-UG');
  }
  function creditsFor(amt) {
    if (unit < 1 || amt < 1) return 0;
    return Math.ceil(amt / unit);
  }
  function sync() {
    var amt = parseInt(String(amountEl && amountEl.value || '0').replace(/[^\d]/g, ''), 10) || 0;
    var q = creditsFor(amt);
    var label = fmt(amt);
    var c = document.getElementById('sms-credits');
    var a = document.getElementById('sms-amount');
    var m = document.getElementById('sms-mm-amt');
    if (c) c.textContent = String(q);
    if (a) a.textContent = label;
    if (m) m.textContent = label;
    document.querySelectorAll('.sms-buy-preset').forEach(function (btn) {
      var v = parseInt(btn.getAttribute('data-amount') || '0', 10) || 0;
      btn.classList.toggle('is-on', v === amt);
    });
  }
  if (amountEl) {
    amountEl.addEventListener('input', sync);
    amountEl.addEventListener('change', sync);
  }
  document.querySelectorAll('.sms-buy-preset').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var v = parseInt(btn.getAttribute('data-amount') || '0', 10) || minAmt;
      if (amountEl) {
        amountEl.value = String(v);
        sync();
        amountEl.focus();
      }
    });
  });
  sync();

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
