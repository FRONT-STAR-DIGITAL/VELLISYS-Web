<?php
declare(strict_types=1);
/**
 * Public renewal invoice / Pay with Pesapal landing (from expiry email link).
 */
require __DIR__ . '/includes/bootstrap.php';

$publicId = trim((string) ($_GET['o'] ?? $_POST['o'] ?? ''));
$order = function_exists('order_by_public') ? order_by_public($publicId) : null;
if (!$order || !function_exists('order_is_renewal') || !order_is_renewal($order)) {
    http_response_code(404);
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Renewal not found · <?= h(product_name()) ?></title>
  <?php product_icons(); ?>
  <?php folio_landing_head(); ?>
</head>
<body class="lp">
  <?php public_header('checkout'); ?>
  <main class="lp-checkout">
    <div class="lp-checkout-copy">
      <h1>Renewal link not found</h1>
      <p>Ask Vellisys for a new invoice, or sign in to your desk and open Settings → Finances → Add time.</p>
      <div class="lp-cta">
        <a class="lp-btn lp-btn-solid" href="<?= h(url('login.php')) ?>">Sign in</a>
        <a class="lp-btn lp-btn-ghost" href="<?= h(url()) ?>">Vellisys home</a>
      </div>
    </div>
  </main>
</body>
</html>
    <?php
    exit;
}

$status = (string) ($order['status'] ?? 'draft');
$days = (int) ($order['renew_days'] ?? 0);
$amount = (float) ($order['amount'] ?? 0);
$currency = (string) ($order['currency'] ?? 'UGX');
$companyName = trim((string) ($order['company'] ?? 'Your desk'));
$merchant = function_exists('pesapal_merchant_display_name')
    ? pesapal_merchant_display_name()
    : 'FRONT STAR DIGITAL INNOVATIONS';
$error = '';

if ($status === 'pending' && trim((string) ($order['pesapal_tracking'] ?? '')) !== ''
    && function_exists('refresh_order_from_pesapal')) {
    $order = refresh_order_from_pesapal($order);
    $status = (string) ($order['status'] ?? $status);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        $error = 'Please try again.';
    } elseif ($status === 'paid') {
        $error = 'This renewal is already paid.';
    } else {
        $pay = company_resume_renewal_payment($order);
        if (!empty($pay['ok']) && trim((string) ($pay['redirect'] ?? '')) !== '') {
            redirect((string) $pay['redirect']);
        }
        $error = (string) ($pay['error'] ?? 'Pesapal did not open. Try again or call support.');
        if (!empty($pay['order'])) {
            $order = $pay['order'];
            $status = (string) ($order['status'] ?? $status);
        }
    }
}

$amountLabel = function_exists('money') ? money($amount, $currency) : ($currency . ' ' . number_format($amount, 0));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Renew · <?= h($companyName) ?> · <?= h(product_name()) ?></title>
  <?php product_icons(); ?>
  <?php folio_landing_head(); ?>
</head>
<body class="lp">
  <?php public_header('checkout'); ?>
  <main class="lp-checkout">
    <div class="lp-checkout-copy">
      <?php if ($status === 'paid'): ?>
        <p class="lp-kicker">Paid</p>
        <h1>Renewal received</h1>
        <p><strong><?= h($companyName) ?></strong> is renewed for <?= h(function_exists('company_renewal_period_label') ? company_renewal_period_label($days) : ($days . ' days')) ?>. Sign in to open the desk.</p>
        <div class="lp-cta">
          <a class="lp-btn lp-btn-solid" href="<?= h(url('login.php')) ?>">Sign in</a>
        </div>
      <?php else: ?>
        <p class="lp-kicker">Renewal invoice</p>
        <h1>Pay to renew <?= h($companyName) ?></h1>
        <p>
          <strong><?= h(function_exists('company_renewal_period_label') ? company_renewal_period_label($days) : ($days . ' days')) ?></strong>
          · <?= h($amountLabel) ?><br>
          Payment to <strong><?= h($merchant) ?></strong> via Pesapal.
          Time is added as calendar months from today or your current expiry (whichever is later).
        </p>
        <?php if ($error !== ''): ?>
          <p class="flash flash-err" style="margin:16px 0"><?= h($error) ?></p>
        <?php endif; ?>
        <form method="post" class="lp-cta" style="display:block">
          <?= csrf_field() ?>
          <input type="hidden" name="o" value="<?= h($publicId) ?>">
          <button class="lp-btn lp-btn-solid" type="submit"><?= icon('wallet', 16) ?>Pay with Pesapal</button>
          <a class="lp-btn lp-btn-ghost" href="<?= h(url('login.php')) ?>">Sign in to desk</a>
        </form>
      <?php endif; ?>
    </div>
  </main>
  <?php public_float_widgets(); ?>
</body>
</html>
