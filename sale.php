<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_stock();

$error = '';
$dayError = '';
$tillDay = desk_uses_till_day();
$dayOpen = !$tillDay || stock_day_is_open();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    if ($action === 'open_day' || $action === 'close_day') {
        $dayError = $tillDay ? desk_handle_day_post() : '';
        $dayOpen = !$tillDay || stock_day_is_open();
    } else {
        stock_require_open_day();
        $ids = $_POST['s_item'] ?? [];
        $names = $_POST['s_name'] ?? [];
        $qtys = $_POST['s_qty'] ?? [];
        $prices = $_POST['s_price'] ?? [];
        $taxed = $_POST['s_taxed'] ?? [];
        $lines = [];
        foreach ((array) $ids as $i => $sid) {
            $lines[] = [
                'stock_item_id' => (int) $sid,
                'name' => (string) ($names[$i] ?? ''),
                'qty' => money_parse((string) ($qtys[$i] ?? 0)),
                'price' => money_parse((string) ($prices[$i] ?? 0)),
                'taxed' => !empty($taxed[$i]),
            ];
        }
        $paidRaw = post('paid');
        $done = stock_complete_sale([
            'customer' => post('customer'),
            'party_id' => (int) post('party_id'),
            'discount' => money_parse(post('discount')),
            'paid' => money_parse($paidRaw),
            'pay_all' => $paidRaw === '',
            'method' => post('method') ?: 'cash',
            'date' => post('sale_date'),
            'lines' => $lines,
        ]);
        if (empty($done['ok'])) {
            $error = (string) ($done['error'] ?? 'Could not save that sale.');
        } else {
            $msg = 'Sale saved as a receipt.';
            $paidNow = (float) ($done['paid'] ?? 0);
            $bal = (float) ($done['balance'] ?? 0);
            if ($paidNow > 0.009) {
                $msg .= ' Paid ' . money($paidNow) . '.';
            }
            if ($bal > 0.009) {
                $msg .= ' Balance ' . money($bal) . ' sits on Debtors.';
            }
            $printId = (int) ($done['print_id'] ?? 0);
            $_SESSION['stock_last_print'] = $printId;
            $wantPrint = (string) ($_POST['do_print'] ?? '') === '1';
            if ($wantPrint && $printId > 0) {
                flash($msg);
                redirect('document_view.php?id=' . $printId . '&print=1&from=sale&auto=1');
            }
            flash($msg);
            redirect('sale.php');
        }
    }
}

$openDay = $tillDay ? stock_current_open_day() : null;
$saleDateDefault = function_exists('desk_money_date')
    ? desk_money_date(null, true)
    : today();
$canSaleBackdate = !$tillDay && function_exists('user_can_backdate_documents') && user_can_backdate_documents();
$catalog = stock_catalog_payload();
$wholesaleOn = function_exists('company_wholesale_enabled') && company_wholesale_enabled();
$custHome = function_exists('party_write_branch_id') ? party_write_branch_id() : 0;
[$custSql, $custTypes, $custArgs] = function_exists('party_branch_where')
    ? party_branch_where('', $custHome, true)
    : ['', '', []];
$custCols = $wholesaleOn
    && function_exists('db_has_column') && db_has_column(db(), 'parties', 'price_list')
    ? 'id, name, price_list'
    : 'id, name';
$customers = db_all(
    "SELECT {$custCols} FROM parties WHERE company_id = ? AND kind IN ('customer','both') AND (status IS NULL OR status = 'active')" . $custSql . ' ORDER BY name LIMIT 250',
    'i' . $custTypes,
    array_merge([current_company_id()], $custArgs)
);
$customerBook = [];
foreach ($customers as $c) {
    $entry = [
        'id' => (int) $c['id'],
        'name' => (string) $c['name'],
    ];
    if ($wholesaleOn) {
        $entry['price_list'] = function_exists('party_price_list')
            ? party_price_list($c)
            : 'retail';
    }
    $customerBook[] = $entry;
}
$taxName = company_tax_name();
$period = period_range();
$saleFrom = $period['from'] !== '' ? $period['from'] : null;
$saleTo = $period['to'] !== '' ? $period['to'] : null;
$salesPage = stock_search_docs('sales', stock_q(), stock_page_key('p'), 20, $saleFrom, null, $saleTo);
$filterKeep = function_exists('desk_branch_keep') ? desk_branch_keep() : [];
$searchKeep = array_merge($filterKeep, [
    'range' => (string) ($period['preset'] ?? ''),
    'from' => (string) ($period['from'] ?? ''),
    'to' => (string) ($period['to'] ?? ''),
]);
foreach ($searchKeep as $k => $v) {
    if ($v === null || $v === '') {
        unset($searchKeep[$k]);
    }
}

layout_start('Sale', $user);
?>
<div class="page-head">
  <div>
    <h1><?= icon('cart') ?>Sale</h1>
    <?php if (function_exists('desk_view_branch')):
        $saleScope = desk_view_branch();
        if (!empty($saleScope['enabled'])): ?>
      <p class="lede"><?= !empty($saleScope['all']) && !empty($saleScope['admin'])
          ? 'Overall is on the dashboard for the admin. This till sells from ' . h(company_branch_label(stock_write_branch_id())) . ' products only.'
          : ('Till for ' . h((string) $saleScope['label']) . '. Head office and other branches keep their own products.') ?></p>
    <?php endif; endif; ?>
  </div>
</div>
<?php render_stock_subnav('sale'); ?>

<?php render_sale_day_panel($dayError); ?>

<?php if ($error): ?><p class="flash flash-err" style="margin:0 0 16px"><?= icon('alert', 16) ?><?= h($error) ?></p><?php endif; ?>
<?php if ($tillDay && !$dayOpen): ?>
  <p class="flash flash-err">Open the day above before recording till sales.</p>
<?php endif; ?>

<form method="post" class="card pos-sale" data-pos-till data-pos-prefix="s" data-pos-mode="sale" data-pos-currency="<?= h(default_currency()) ?>"<?= $wholesaleOn ? ' data-pos-wholesale="1"' : '' ?> data-pos-price-list="retail">
  <?= csrf_field() ?>
  <input type="hidden" name="do_print" value="0" data-pos-do-print>
  <input type="hidden" name="party_id" value="" data-pos-party-id>
  <div class="pad-form">
    <div class="form-grid">
      <div>
        <label for="customer">Customer</label>
        <input id="customer" name="customer" list="customer-list" value="Walk-in" autocomplete="off" <?= $dayOpen ? '' : 'disabled' ?> data-pos-customer>
        <datalist id="customer-list">
          <?php foreach ($customers as $c): ?>
            <option value="<?= h($c['name']) ?>"></option>
          <?php endforeach; ?>
        </datalist>
      </div>
      <div>
        <label for="method">Payment method</label>
        <?php render_stock_payment_select('method', !$dayOpen, 'cash'); ?>
      </div>
      <?php if ($tillDay && $openDay): ?>
        <div>
          <label for="sale_date">Sale date</label>
          <input id="sale_date" name="sale_date" type="date" value="<?= h($saleDateDefault) ?>" readonly>
          <p class="hint"><?= $saleDateDefault !== today()
              ? 'Cash lands on this open till day, not today.'
              : 'Matches the open till day.' ?></p>
        </div>
      <?php elseif ($canSaleBackdate): ?>
        <div>
          <label for="sale_date">Sale date</label>
          <input id="sale_date" name="sale_date" type="date" value="<?= h($saleDateDefault) ?>" min="<?= h(date('Y-m-d', strtotime('-365 days'))) ?>" max="<?= h(today()) ?>" <?= $dayOpen ? '' : 'disabled' ?>>
          <p class="hint">Backdate so this sale counts on the day money was taken.</p>
        </div>
      <?php else: ?>
        <input type="hidden" name="sale_date" value="<?= h($saleDateDefault) ?>">
      <?php endif; ?>
    </div>
    <div class="pos-find">
      <label for="pos-q">Find product</label>
      <input id="pos-q" class="pos-q" autocomplete="off" placeholder="Type name or code" <?= $dayOpen ? '' : 'disabled' ?> data-pos-q>
      <div class="pos-suggest" hidden data-pos-suggest></div>
    </div>
    <div class="table-scroll">
      <table class="grid lines" id="pos-lines">
        <thead>
          <tr>
            <th>Item</th>
            <th>Qty</th>
            <th class="right">Unit price</th>
            <th class="right">Total</th>
            <th class="center"><?= h($taxName) ?></th>
            <th></th>
          </tr>
        </thead>
        <tbody data-pos-body>
          <tr data-pos-empty>
            <td colspan="6" class="empty">Type a product above. It drops onto this list.</td>
          </tr>
        </tbody>
      </table>
    </div>
    <div class="pos-totals">
      <div>
        <label for="discount">Discount</label>
        <input id="discount" name="discount" inputmode="decimal" value="0" data-pos-discount data-money-commas autocomplete="off" <?= $dayOpen ? '' : 'disabled' ?>>
      </div>
      <div>
        <label for="paid">Paid now</label>
        <input id="paid" name="paid" inputmode="decimal" value="" placeholder="Leave blank to pay all" data-pos-paid data-money-commas autocomplete="off" <?= $dayOpen ? '' : 'disabled' ?>>
        <p class="hint">Unpaid balance sits on Debtors on this sale receipt (not as an invoice).</p>
      </div>
      <div class="pos-sum">
        <span>Subtotal <strong data-pos-sub><?= h(money_behind(0)) ?></strong></span>
        <span><?= h($taxName) ?> <strong data-pos-tax><?= h(money_behind(0)) ?></strong></span>
        <span>Total <strong data-pos-grand><?= h(money_behind(0)) ?></strong></span>
        <span>Due <strong data-pos-due><?= h(money_behind(0)) ?></strong></span>
      </div>
    </div>
    <div class="actions sticky-save">
      <button class="btn pos-save" type="submit" name="do_print" value="1" data-pos-print="1" <?= $dayOpen ? '' : 'disabled' ?>><?= icon('printer') ?>Save and print</button>
      <button class="btn" type="submit" data-pos-print="0" <?= $dayOpen ? '' : 'disabled' ?>><?= icon('check') ?>Save sale</button>
    </div>
  </div>
</form>
<span hidden data-pos-x><?= icon('x', 14) ?></span>
<script type="application/json" id="pos-catalog"><?= json_encode($catalog, JSON_UNESCAPED_UNICODE) ?></script>
<script type="application/json" id="pos-tax"><?= json_encode(['rate' => company_tax_rate(), 'name' => $taxName, 'default' => company_tax_default()]) ?></script>
<script type="application/json" id="pos-customers"><?= json_encode($customerBook, JSON_UNESCAPED_UNICODE) ?></script>

<div class="card" style="margin-top:16px">
  <div class="card-head">
    <h2><?= icon('receipt', 16) ?>Sales Made</h2>
    <?php if (function_exists('user_can_kind') && user_can_kind('receipt')): ?>
    <a class="btn ghost sm" href="<?= h(url('documents.php?kind=receipt')) ?>">All receipts</a>
    <?php endif; ?>
  </div>
  <div class="pad-form">
    <?php render_filters('sale.php', $filterKeep, ['live' => true]); ?>
    <?php stock_search_bar('sale.php', $searchKeep, 'Search number or customer'); ?>
  </div>
  <?php render_stock_docs_table(
      $salesPage,
      'sale.php',
      'p',
      $saleFrom ? 'No sales in this period.' : 'No sales yet.'
  ); ?>
</div>
<?php
layout_end('<script src="' . h(asset('js/stock-pos.js')) . '"></script>');
