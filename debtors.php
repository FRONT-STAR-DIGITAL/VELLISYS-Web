<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_member();
$cid = current_company_id();

$addError = '';
$showAdd = isset($_GET['add']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (post('action') === 'cancel_sms_schedule') {
        $cancelDoc = (int) post('document_id');
        if ($cancelDoc > 0 && function_exists('company_sms_schedule_cancel')) {
            company_sms_schedule_cancel($cid, $cancelDoc);
            flash('Auto reminder cancelled.');
        }
        redirect('debtors.php');
    }
    if (post('action') === 'add_ledger') {
        $showAdd = true;
        try {
            $id = create_quick_ledger_entry('debtor');
            $doc = load_document($id);
            flash('Debtor saved' . ($doc ? ' as ' . $doc['number'] : '') . '.');
            redirect('debtors.php');
        } catch (Throwable $e) {
            $addError = $e->getMessage();
        }
    }
}

if (function_exists('company_sms_schedule_lazy_run')) {
    company_sms_schedule_lazy_run($cid);
}

$rows = list_open_debtors();
$total = array_sum(array_map(static fn ($d) => convert_money(document_due_amount($d), doc_currency($d), default_currency()), $rows));
$overdue = array_sum(array_map(static function ($d) {
    if (($d['kind'] ?? '') !== 'invoice' || empty($d['due_date']) || $d['due_date'] >= today()) {
        return 0;
    }
    return convert_money(document_due_amount($d), doc_currency($d), default_currency());
}, $rows));
$byClient = [];
foreach ($rows as $doc) {
    $pid = (int) $doc['party_id'];
    $due = convert_money(document_due_amount($doc), doc_currency($doc), default_currency());
    if (!isset($byClient[$pid])) {
        $byClient[$pid] = ['id' => $pid, 'name' => $doc['party_name'], 'invoices' => 0, 'balance' => 0.0, 'pay_id' => (int) $doc['id']];
    }
    $byClient[$pid]['invoices']++;
    $byClient[$pid]['balance'] += $due;
    if ($due > (float) ($byClient[$pid]['pay_balance'] ?? 0)) {
        $byClient[$pid]['pay_id'] = (int) $doc['id'];
        $byClient[$pid]['pay_balance'] = $due;
    }
}
uasort($byClient, static fn ($a, $b) => $b['balance'] <=> $a['balance']);
$parties = ledger_parties_for_picker();

$schedules = [];
if (function_exists('company_sms_schedules_for_documents') && $rows) {
    $schedules = company_sms_schedules_for_documents(
        $cid,
        array_map(static fn ($d) => (int) ($d['id'] ?? 0), $rows)
    );
}
$pauseNotice = function_exists('company_sms_schedule_paused_notice')
    ? company_sms_schedule_paused_notice($cid)
    : '';
$smsOn = function_exists('company_sms_enabled') && company_sms_enabled()
    && (!function_exists('user_can_send_sms') || user_can_send_sms());

layout_start('Debtors', $user);
?>
<div class="page-head">
  <div>
    <h1><?= icon('clients') ?>Debtors</h1>
    <p class="lede">Clients who still owe you - open invoices and quick receipts that were only part paid. Mixed currencies convert at your <?= h(default_currency()) ?> / USD rate. Take a receipt, send a WhatsApp reminder, or print the document.<?= function_exists('desk_branch_lede') ? h(desk_branch_lede('debtors')) : '' ?></p>
  </div>
  <div class="actions">
    <a class="btn" href="<?= h(url('debtors.php?add=1#ledger-add')) ?>"><?= icon('plus', 16) ?>Add new</a>
    <a class="btn ghost" href="<?= h(url('document_new.php?kind=invoice')) ?>"><?= icon('invoice') ?>New invoice</a>
    <a class="btn ghost" href="<?= h(export_query('debtors')) ?>"><?= icon('download', 16) ?>Export CSV</a>
  </div>
</div>
<?php if ($pauseNotice !== ''): ?>
  <p class="flash flash-err" style="margin:0 0 12px"><?= icon('alert', 16) ?><?= h($pauseNotice) ?>
    <?php if (is_desk_admin()): ?> <a href="<?= h(url('company_sms_buy.php')) ?>">Load SMS</a><?php endif; ?>
  </p>
<?php endif; ?>
<?php if (function_exists('render_desk_branch_chips')) { render_desk_branch_chips('debtors.php'); } ?>

<?php render_ledger_add_form('debtor', $parties, $showAdd || $addError !== '', $addError); ?>

<?php render_filters('debtors.php', function_exists('desk_branch_keep') ? desk_branch_keep() : []); ?>

<?php if ($byClient): ?>
<div class="card" style="margin-bottom:16px">
  <div class="card-head"><h2><?= icon('clients', 16) ?>By client</h2></div>
  <div class="table-scroll">
  <table class="grid">
    <thead>
      <tr>
        <th>Client</th>
        <th class="right">Open items</th>
        <th class="right">Balance</th>
        <th>Actions</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($byClient as $c): ?>
        <tr>
          <td><a href="<?= h(url('client_view.php?id=' . $c['id'])) ?>"><?= h($c['name']) ?></a></td>
          <td class="right mono"><?= (int) $c['invoices'] ?></td>
          <td class="right mono"><?= h(ugx($c['balance'])) ?></td>
          <td class="row-actions">
            <a class="btn sm" href="<?= h(url('document_action.php?receive=' . (int) $c['pay_id'])) ?>"><?= icon('receipt', 15) ?> Make payment</a>
            <?php
              $remindDoc = null;
              foreach ($rows as $openDoc) {
                  if ((int) ($openDoc['party_id'] ?? 0) !== (int) $c['id']) {
                      continue;
                  }
                  if (function_exists('document_remind_href') && document_remind_href($openDoc) !== '') {
                      $remindDoc = $openDoc;
                      break;
                  }
              }
              if ($remindDoc) {
                  if ($smsOn && function_exists('render_company_sms_button')) {
                      render_company_sms_button($remindDoc, null, true);
                  } else {
                      render_remind_button($remindDoc, true);
                  }
                  $clientSched = $schedules[(int) ($remindDoc['id'] ?? 0)] ?? null;
                  if ($clientSched && function_exists('company_sms_schedule_label')) {
                      echo '<span class="pill">' . h(company_sms_schedule_label($clientSched)) . '</span>';
                      ?>
                      <form method="post" style="display:inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="cancel_sms_schedule">
                        <input type="hidden" name="document_id" value="<?= (int) $remindDoc['id'] ?>">
                        <button class="btn ghost sm" type="submit">Cancel</button>
                      </form>
                      <?php
                  }
              }
            ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
<?php endif; ?>

<div class="stats">
  <div class="card stat"><?= icon('invoice', 20) ?><span>Open items</span><strong><?= count($rows) ?></strong></div>
  <div class="card stat"><?= icon('bank', 20) ?><span>Amount owed</span><strong><?= h(ugx($total)) ?></strong></div>
  <div class="card stat"><?= icon('alert', 20) ?><span>Overdue</span><strong><?= h(ugx($overdue)) ?></strong></div>
  <div class="card stat"><?= icon('send', 20) ?><span>Action</span><strong><?= $smsOn ? 'Receipt or SMS' : 'Receipt or WhatsApp' ?></strong></div>
</div>

<div class="card">
  <?php if (!$rows): ?>
    <p class="empty">No outstanding invoices or part-paid receipts in this period.</p>
  <?php else: ?>
    <div class="table-scroll">
    <table class="grid">
      <thead>
        <tr>
          <th>Number</th>
          <th>Client</th>
          <th>Date</th>
          <th>Due</th>
          <th class="right">Amount</th>
          <th class="right">Balance</th>
          <th>Status</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $doc):
            $sched = $schedules[(int) ($doc['id'] ?? 0)] ?? null;
            ?>
          <tr>
            <td class="mono"><a href="<?= h(url('document_view.php?id=' . $doc['id'])) ?>"><?= h($doc['number']) ?></a></td>
            <td><a href="<?= h(url('client_view.php?id=' . $doc['party_id'])) ?>"><?= h($doc['party_name']) ?></a></td>
            <td class="date-cell"><?= h(format_date($doc['date'])) ?></td>
            <td><?= h(format_date($doc['due_date'])) ?></td>
            <td class="right mono"><?= h(money($doc['totals']['total'], doc_currency($doc))) ?></td>
            <td class="right mono"><?= h(money(document_due_amount($doc), doc_currency($doc))) ?></td>
            <td>
              <span class="pill<?= in_array(invoice_status_label($doc), ['Overdue', 'Partially cleared'], true) ? ' warn' : '' ?>"><?= h(invoice_status_label($doc)) ?></span>
              <?php if ($sched && function_exists('company_sms_schedule_label')): ?>
                <span class="pill"><?= h(company_sms_schedule_label($sched)) ?></span>
              <?php endif; ?>
            </td>
            <td class="row-actions">
              <?php if (($doc['kind'] ?? '') !== 'receipt') { render_make_payment_button($doc, true); } ?>
              <?php render_remind_button($doc, true); ?>
              <?php if ($sched): ?>
                <form method="post" style="display:inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="cancel_sms_schedule">
                  <input type="hidden" name="document_id" value="<?= (int) $doc['id'] ?>">
                  <button class="btn ghost sm" type="submit">Cancel</button>
                </form>
              <?php endif; ?>
              <?php render_doc_actions($doc, false, false); ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr>
          <td colspan="4">Totals</td>
          <td class="right mono"><?= h(ugx(documents_sum($rows))) ?></td>
          <td class="right mono"><?= h(ugx($total)) ?></td>
          <td colspan="2"></td>
        </tr>
      </tfoot>
    </table>
    </div>
  <?php endif; ?>
</div>
<?php layout_end(); ?>
