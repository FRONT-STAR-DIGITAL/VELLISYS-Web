<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_sales_agent();

$uid = (int) $user['id'];
$companies = sales_onboarded_companies_for_agent($uid);
$expiring = function_exists('sales_expiring_companies_for_agent')
    ? sales_expiring_companies_for_agent($uid)
    : [];
$withBalance = 0;
foreach ($companies as $c) {
    if (company_fee_balance($c) > 0.009) {
        $withBalance++;
    }
}

$paidLabel = money(0);
$balanceLabel = money(0);
$feeLabel = money(0);
if (function_exists('platform_companies_fee_totals')) {
    $totals = platform_companies_fee_totals($companies);
    $sumCcy = (string) ($totals['currency'] ?? 'USD');
    $paidLabel = money((float) $totals['paid'], $sumCcy);
    $balanceLabel = money((float) $totals['balance'], $sumCcy);
    $feeLabel = money((float) $totals['amount'], $sumCcy);
}

$tab = strtolower(trim((string) ($_GET['tab'] ?? '')));
if (!in_array($tab, ['expiring', 'all'], true)) {
    $tab = $expiring !== [] ? 'expiring' : 'all';
}
$list = $tab === 'expiring' ? $expiring : $companies;

sales_layout_start('Companies', $user);
?>
<div class="page-head">
  <div>
    <h1><?= icon('building') ?>Companies</h1>
    <p class="lede">Your clients - companies assigned to you as sales. Chase renewals before access ends; see fee, amount paid and contact details.</p>
  </div>
  <div class="actions page-actions">
    <a class="btn ghost" href="<?= h(url('sales_testing.php')) ?>"><?= icon('desk', 14) ?>On Testing</a>
    <a class="btn" href="<?= h(url('sales_leads.php?status=onboarded')) ?>"><?= icon('flag', 14) ?>Onboarded leads</a>
  </div>
</div>

<?php if ($companies): ?>
<div class="stats" style="margin-bottom:16px">
  <div class="card stat"><?= icon('flag', 20) ?><span>Your clients</span><strong><?= count($companies) ?></strong></div>
  <div class="card stat"><?= icon('bank', 20) ?><span>Amount paid</span><strong><?= h($paidLabel) ?></strong></div>
  <div class="card stat"><?= icon('reports', 20) ?><span>Balance left</span><strong><?= h($balanceLabel) ?></strong><?php if ($withBalance): ?><em class="muted"><?= (int) $withBalance ?> with balance</em><?php endif; ?></div>
  <a class="card stat" href="<?= h(url('sales_companies.php?tab=expiring')) ?>" style="text-decoration:none;color:inherit">
    <?= icon('alert', 20) ?>
    <span>Renewing / expired</span>
    <strong><?= count($expiring) ?></strong>
    <em class="muted">Within 31 days or past due</em>
  </a>
</div>
<?php endif; ?>

<nav class="filter-chips companies-tabs" aria-label="Client lists">
  <a class="chip<?= $tab === 'expiring' ? ' is-on' : '' ?>" href="<?= h(url('sales_companies.php?tab=expiring')) ?>">
    Expiring soon<span class="companies-tab-count"><?= count($expiring) ?></span>
  </a>
  <a class="chip<?= $tab === 'all' ? ' is-on' : '' ?>" href="<?= h(url('sales_companies.php?tab=all')) ?>">
    All clients<span class="companies-tab-count"><?= count($companies) ?></span>
  </a>
</nav>

<div class="card">
  <?php if ($tab === 'expiring'): ?>
    <div class="company-table-head" style="margin-bottom:8px">
      <div>
        <h2 style="margin:0;font-size:1rem"><?= icon('alert', 14) ?>Expiring soon</h2>
        <p class="table-head-meta" style="margin:4px 0 0">Under 31 days left or already expired - call or WhatsApp to renew.</p>
      </div>
    </div>
  <?php endif; ?>
  <?php if (!$companies): ?>
    <p class="empty">No clients yet. When admin assigns a company to you - or a lead of yours is onboarded - it shows here with fee, amount paid, activated time and expiry.</p>
  <?php elseif ($tab === 'expiring' && !$expiring): ?>
    <p class="empty">None of your clients renew within a month right now. <a href="<?= h(url('sales_companies.php?tab=all')) ?>">See all clients</a>.</p>
  <?php else: ?>
    <div class="table-scroll">
      <table class="grid">
        <thead>
          <tr>
            <th>Client</th>
            <th>Contact</th>
            <th>Activated</th>
            <th>Expires</th>
            <th>Time left</th>
            <th class="right">Fee</th>
            <th class="right">Amount paid</th>
            <th class="right">Balance left</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($list as $c):
              $leadId = (int) ($c['lead_id'] ?? 0);
              $contact = trim((string) ($c['contact_name'] ?? ''));
              $phone = trim((string) ($c['contact_phone'] ?? ''));
              $paid = company_fee_paid($c);
              $balance = company_fee_balance($c);
              $feeCcy = company_fee_currency($c);
              $state = company_expiry_state($c);
              $expClass = $state === 'expired' ? 'expiry-expired' : ($state === 'soon' ? 'expiry-soon' : '');
              $clientName = (string) ($c['name'] ?: ($c['business_name'] ?? 'Client'));
              $tel = $phone !== '' && function_exists('phone_tel_href') ? phone_tel_href($phone) : '';
              $waMsg = 'Hi' . ($contact !== '' ? ' ' . $contact : '')
                  . ', following up on your Vellisys desk for ' . $clientName
                  . '. Access ' . (company_expires_on($c) ? ('ends ' . format_date((string) $c['expires_at'])) : 'is due for renewal')
                  . '. Happy to help you renew.';
              $wa = $phone !== '' && function_exists('phone_whatsapp_href')
                  ? phone_whatsapp_href($phone, $waMsg)
                  : '';
              ?>
            <tr>
              <td>
                <strong><?= h($clientName) ?></strong>
                <?php if (!empty($c['lead_city'])): ?>
                  <div class="muted"><?= h((string) $c['lead_city']) ?></div>
                <?php endif; ?>
                <?php if ($state === 'expired'): ?>
                  <div><span class="pill bad">Expired</span></div>
                <?php elseif ($state === 'soon'): ?>
                  <div><span class="pill warn">Renewing</span></div>
                <?php endif; ?>
              </td>
              <td>
                <?php if ($contact !== '' || $phone !== ''): ?>
                  <?= h(trim($contact . ($contact && $phone ? ' · ' : '') . $phone)) ?>
                <?php else: ?>
                  <span class="muted">-</span>
                <?php endif; ?>
              </td>
              <td><?= h(company_activated_term_label($c)) ?></td>
              <td class="<?= h($expClass) ?>"><?= company_expires_on($c) ? h(format_date((string) $c['expires_at'])) : '-' ?></td>
              <td class="<?= h($expClass) ?>"><?= h(company_remaining_phrase($c)) ?></td>
              <td class="right mono"><?= h(money(company_fee_amount($c), $feeCcy)) ?></td>
              <td class="right mono"><?= h(money($paid, $feeCcy)) ?></td>
              <td class="right mono<?= $balance > 0.009 ? ' neg' : ' pos' ?>">
                <?= h(money($balance, $feeCcy)) ?>
              </td>
              <td class="row-actions">
                <div class="actions wrap-actions">
                  <?php if ($tel !== ''): ?>
                    <a class="btn ghost sm" href="<?= h($tel) ?>"><?= icon('phone', 14) ?>Call</a>
                  <?php endif; ?>
                  <?php if ($wa !== ''): ?>
                    <a class="btn ghost sm" href="<?= h($wa) ?>" target="_blank" rel="noopener"><?= icon('whatsapp', 14) ?>WhatsApp</a>
                  <?php endif; ?>
                  <?php if ($leadId > 0): ?>
                    <a class="btn ghost sm" href="<?= h(url('sales_lead_edit.php?id=' . $leadId)) ?>">Lead</a>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p class="hint"><?= $tab === 'expiring'
        ? 'Sorted by expiry date. “Soon” matches the rest of Vellisys: 31 days or less remaining.'
        : 'Activated time is the share of the quoted term covered by amount paid (shown as months and days). Balances update when admin records a payment.' ?></p>
  <?php endif; ?>
</div>
<?php sales_layout_end(); ?>
