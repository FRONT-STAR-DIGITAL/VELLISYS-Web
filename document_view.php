<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_member();

$id = (int) ($_GET['id'] ?? 0);
$doc = load_document($id);
if (!$doc) {
    flash('Document not found.', 'err');
    redirect(function_exists('desk_home') ? desk_home() : 'dashboard.php');
}
$print = isset($_GET['print']);
if (function_exists('require_endpoint_access')) {
    require_endpoint_access('document_view.php', (string) ($doc['kind'] ?? ''));
}

if ($print) {
    // Thermal and iOS print the HTML slip. Chrome PDF is A4 and often blank on phones.
    if (send_document_print_pdf($doc)) {
        exit;
    }
    require_once ROOT_PATH . '/includes/designs.php';
    render_print_document_page($doc, false);
    exit;
}

layout_start(kind_meta($doc['kind'])['singular'] . ' ' . $doc['number'], $user, ['kind' => $doc['kind']]);
require ROOT_PATH . '/includes/sheet.php';
$ledeExtra = '';
if ($doc['kind'] === 'invoice') {
    $ledeExtra = ' · Balance ' . money(invoice_balance($doc), doc_currency($doc));
} elseif ($doc['kind'] === 'expense') {
    $ledeExtra = ' · Balance ' . money(expense_balance($doc), doc_currency($doc));
} elseif ($doc['kind'] === 'receipt') {
    $s = $doc['settlement'] ?? [];
    $ledeExtra = ' · RECEIVED ' . money($s['received'] ?? $doc['paid'], doc_currency($doc)) . ' · DUE ' . money((float) (($s['invoice_balance'] ?? 0) > 0.009 ? $s['invoice_balance'] : ($s['balance'] ?? 0)), doc_currency($doc));
} elseif ($doc['kind'] === 'return_note') {
    $cv = is_array($doc['custom_values'] ?? null) ? $doc['custom_values'] : [];
    $reason = function_exists('return_reason_label') ? return_reason_label((string) ($cv['return_reason'] ?? '')) : (string) ($cv['return_reason'] ?? '');
    $disp = function_exists('return_stock_disposition_label') ? return_stock_disposition_label((string) ($cv['stock_disposition'] ?? '')) : (string) ($cv['stock_disposition'] ?? '');
    if ($reason !== '') {
        $ledeExtra .= ' · Reason: ' . $reason;
    }
    if ($disp !== '') {
        $ledeExtra .= ' · ' . $disp;
    }
}
$pdfName = document_download_filename($doc);
?>
<div class="page-head">
  <div>
    <h1><?= icon($doc['kind']) ?><?= h($doc['number']) ?></h1>
    <p class="lede">
      <?php if ((int) ($doc['party_id'] ?? 0) > 0): ?>
        <a href="<?= h(url('client_view.php?id=' . $doc['party_id'])) ?>"><?= h($doc['party_name']) ?></a>
      <?php else: ?>
        <?= $doc['kind'] === 'expense' ? 'No payee' : 'No client' ?>
      <?php endif; ?>
      · <?= h(invoice_status_label($doc)) ?>
      <?php if (company_branches_enabled()): ?>
        · <?= h(company_branch_label(isset($doc['branch_id']) ? (int) $doc['branch_id'] : 0)) ?>
      <?php endif; ?>
      <?= h($ledeExtra) ?>
    </p>
  </div>
  <?php render_doc_actions($doc, true); ?>
</div>

<div class="sheet-wrap<?= $doc['kind'] === 'expense' ? ' expense-wrap' : '' ?>" data-pdf-name="<?= h($pdfName) ?>">
  <div class="sheet-stage">
    <?php render_sheet(branding(), $doc); ?>
  </div>
</div>

<?php
if (function_exists('render_document_efris_panel')) {
    render_document_efris_panel($doc);
}
?>

<?php layout_end(); ?>
