<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

$tracking = (string) ($_GET['OrderTrackingId'] ?? $_GET['orderTrackingId'] ?? '');
$ref = (string) ($_GET['OrderMerchantReference'] ?? $_GET['orderMerchantReference'] ?? '');
$cancelled = isset($_GET['cancel']);

// Company SMS credit packs (before website / renewal orders).
$smsOrder = null;
if (function_exists('company_sms_order_by_tracking') && $tracking !== '') {
    $smsOrder = company_sms_order_by_tracking($tracking);
}
if (!$smsOrder && function_exists('company_sms_order_by_merchant') && $ref !== '') {
    $smsOrder = company_sms_order_by_merchant($ref);
}
if ($smsOrder) {
    if ($cancelled && ($smsOrder['status'] ?? '') !== 'paid') {
        $smsOrder = company_sms_apply_order_status($smsOrder, 'cancelled', 'Customer cancelled payment.');
    } else {
        $smsOrder = company_sms_refresh_from_pesapal($smsOrder);
    }
    $smsStatus = (string) ($smsOrder['status'] ?? ($cancelled ? 'cancelled' : 'pending'));
    if ($smsStatus === 'paid') {
        $qty = (int) ($smsOrder['qty'] ?? 0);
        $left = 0;
        try {
            $co = db_one('SELECT sms_credits FROM companies WHERE id = ?', 'i', [(int) ($smsOrder['company_id'] ?? 0)]);
            $left = (int) ($co['sms_credits'] ?? 0);
        } catch (Throwable $e) {
            $left = 0;
        }
        flash(
            'SMS payment received. '
            . ($qty > 0 ? ($qty . ' credit' . ($qty === 1 ? '' : 's') . ' added. ') : '')
            . $left . ' SMS left on your desk.',
            'ok'
        );
        if (current_user()) {
            redirect('company_sms.php');
        }
        redirect('login.php?next=company_sms.php');
    }
    if (in_array($smsStatus, ['cancelled', 'failed'], true)) {
        flash(
            $smsStatus === 'cancelled'
                ? 'SMS payment was cancelled. You can try again from Load SMS.'
                : 'SMS payment did not go through. Try again or use mobile money '
                    . (function_exists('company_sms_mm_phone') ? company_sms_mm_phone() : '0779971024') . '.',
            'err'
        );
        if (current_user()) {
            redirect('company_sms_buy.php');
        }
        redirect('login.php?next=company_sms_buy.php');
    }
    flash(
        'SMS payment is still processing. Open SMS and tap Check payment if credits are not there yet — we also credit when you return here after Pesapal confirms.',
        'ok'
    );
    if (current_user()) {
        redirect('company_sms.php');
    }
    redirect('login.php?next=company_sms.php');
}

$order = null;
if ($tracking !== '') {
    $order = order_by_tracking($tracking);
}
if (!$order && $ref !== '') {
    $order = order_by_merchant($ref);
}

if ($order) {
    if ($cancelled && ($order['status'] ?? '') !== 'paid') {
        $order = apply_order_payment_status($order, 'cancelled', 'Customer cancelled payment.');
    } else {
        $order = refresh_order_from_pesapal($order);
    }
    if (($order['status'] ?? '') === 'paid') {
        $order = provision_paid_order($order);
    }
}

$isRenewal = $order && function_exists('order_is_renewal') && order_is_renewal($order);
$status = (string) ($order['status'] ?? ($cancelled ? 'cancelled' : 'pending'));

// Desk renewals return to the signed-in dashboard once Pesapal confirms.
if ($isRenewal) {
    if ($status === 'paid') {
        $days = (int) ($order['renew_days'] ?? 0);
        $period = $days > 0
            ? (function_exists('company_renewal_period_label')
                ? company_renewal_period_label($days)
                : ($days . ' days'))
            : '';
        flash(
            'Payment received. Your desk is renewed'
            . ($period !== '' ? (' for ' . $period) : '')
            . '. Thank you.',
            'ok'
        );
        if (current_user()) {
            redirect('dashboard.php');
        }
        redirect('login.php?next=dashboard.php');
    }
    if (in_array($status, ['cancelled', 'failed'], true)) {
        flash(
            $status === 'cancelled'
                ? 'Payment was cancelled. You can try again from Settings → Finances → Add time, or the subscribe window.'
                : 'Payment did not go through. Try again or call ' . (function_exists('company_subscribe_admin_phone') ? company_subscribe_admin_phone() : '+256779971024') . '.',
            'err'
        );
        if (current_user()) {
            redirect('dashboard.php');
        }
        redirect('login.php');
    }
    // Still pending: return-page already refreshed; desk can recheck from gate / Settings.
    flash('Renewal payment is still processing. Open your desk and tap Check payment if access is not extended yet.', 'ok');
    if (current_user()) {
        redirect('dashboard.php');
    }
    redirect('login.php?next=dashboard.php');
}

$pkg = $order ? pricing_package((string) $order['plan']) : null;
$retry = $order
    ? url(checkout_plan_url((string) $order['plan'], (string) $order['public_id']))
    : url('index.php#pricing');
$merchant = function_exists('pesapal_merchant_display_name')
    ? pesapal_merchant_display_name()
    : 'FRONT STAR DIGITAL INNOVATIONS';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Payment · <?= h(product_name()) ?></title>
  <?php product_icons(); ?>
  <?php folio_landing_head(); ?>
  <script>if (window.top !== window.self) { window.top.location.replace(window.location.href); }</script>
</head>
<body class="lp">
  <?php public_header('checkout'); ?>
  <main class="lp-checkout lp-checkout-done">
    <ol class="lp-check-steps" aria-label="Checkout">
      <li class="is-done"><b>1</b><span>Company</span></li>
      <li class="<?= $status === 'paid' ? 'is-done' : 'is-current' ?>"><b>2</b><span>Pay</span></li>
    </ol>
    <div class="lp-checkout-copy">
      <?php if ($status === 'paid'): ?>
        <p class="lp-kicker">Paid</p>
        <h1>We have your payment</h1>
        <p>Thank you. <strong><?= h((string) ($order['company'] ?? '')) ?></strong> paid for <?= h($pkg['name'] ?? 'a desk') ?>. Choose the email and password you will use. We also emailed this link to <?= h((string) ($order['email'] ?? '')) ?> from <?= h(product_email()) ?>.</p>
        <p class="muted">Pesapal payment received by <?= h($merchant) ?>.</p>
      <?php elseif ($status === 'cancelled'): ?>
        <p class="lp-kicker">Cancelled</p>
        <h1>Payment was cancelled</h1>
        <p>We kept the company details. You can pay again, <a href="<?= h(url('create_account.php')) ?>">register for a free trial</a>, or <a href="<?= h(url('demo.php')) ?>">book a demo</a>.</p>
      <?php elseif ($status === 'failed'): ?>
        <p class="lp-kicker">Not paid</p>
        <h1>Payment did not go through</h1>
        <p>We still have your form. You can try again on this page, or write to <?= h(product_email()) ?>.</p>
      <?php else: ?>
        <p class="lp-kicker">Waiting</p>
        <h1>Payment is still processing</h1>
        <p>If money left the account, sit tight. We email you when the payment confirms. Refresh this page in a minute.</p>
        <?php if ($isRenewal && current_user()): ?>
          <p><a href="<?= h(url('dashboard.php')) ?>">Return to your desk</a> - access unlocks as soon as Pesapal confirms.</p>
        <?php endif; ?>
      <?php endif; ?>
      <div class="lp-cta">
        <?php if ($status === 'paid' && $order && trim((string) ($order['onboard_token'] ?? '')) !== ''): ?>
          <a class="lp-btn lp-btn-solid" href="<?= h(url('register.php?t=' . rawurlencode((string) $order['onboard_token']))) ?>">Set up your desk</a>
        <?php endif; ?>
        <?php if ($order && in_array($status, ['failed', 'cancelled', 'pending', 'draft'], true)): ?>
          <?php if ($isRenewal && current_user()): ?>
            <a class="lp-btn lp-btn-solid" href="<?= h(url('dashboard.php')) ?>">Back to desk</a>
          <?php else: ?>
            <a class="lp-btn lp-btn-solid" href="<?= h($retry) ?>">Return to checkout</a>
            <a class="lp-btn lp-btn-ghost" href="<?= h(url('create_account.php')) ?>">Create Account</a>
          <?php endif; ?>
        <?php endif; ?>
        <a class="lp-btn lp-btn-ghost" href="<?= h($status === 'paid' ? url('login.php') : url()) ?>"><?= $status === 'paid' ? 'Sign in' : 'Back to Vellisys' ?></a>
      </div>
    </div>
  </main>
  <?php public_float_widgets(); ?>
  <script src="<?= h(asset('js/landing.js')) ?>" defer></script>
</body>
</html>
