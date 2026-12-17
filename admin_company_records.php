<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_platform();
records_ensure_schema();

$id = (int) ($_GET['id'] ?? post('id'));
$company = $id ? db_one('SELECT * FROM companies WHERE id = ?', 'i', [$id]) : null;
if (!$company) {
    flash('Company not found.', 'err');
    redirect('admin_companies.php');
}
$back = 'admin_company_records.php?id=' . $id;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (post('action') === 'save_columns') {
        $res = records_columns_apply($id, $_POST);
        flash(!empty($res['ok']) ? 'Columns saved.' : (string) ($res['error'] ?? 'Could not save the columns.'), !empty($res['ok']) ? 'ok' : 'err');
        redirect($back);
    }
}

$company = db_one('SELECT * FROM companies WHERE id = ?', 'i', [$id]) ?: $company;
$enabled = company_records_enabled($company);
$only = company_records_only($company);
$count = (int) ((db_one('SELECT COUNT(*) AS n FROM company_records WHERE company_id = ?', 'i', [$id])['n'] ?? 0));

layout_admin_start('Records - ' . $company['name'], $user);
?>
<div class="page-head">
  <div>
    <h1><?= icon('file') ?>Records</h1>
    <p class="lede"><?= h((string) $company['name']) ?> - <?= $enabled ? 'On' : 'Off' ?><?= $enabled && $only ? ' (records only)' : '' ?> - <?= $count ?> record<?= $count === 1 ? '' : 's' ?> saved</p>
  </div>
  <div class="actions">
    <a class="btn ghost" href="<?= h(url('admin_company.php?id=' . $id)) ?>"><?= icon('arrow-left', 16) ?>Back to company</a>
  </div>
</div>

<?php if (!$enabled): ?>
<p class="flash flash-err" style="margin:0 0 16px"><?= icon('alert', 16) ?>Records is off for this company. Turn it on under Modules on the <a href="<?= h(url('admin_company.php?id=' . $id)) ?>">company page</a>. You can still set the columns up now.</p>
<?php endif; ?>

<form class="card pad-form records-columns-form" method="post" action="<?= h(url('admin_company_records.php')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="id" value="<?= $id ?>">
  <input type="hidden" name="action" value="save_columns">
  <?php render_records_columns_editor($id); ?>
  <div class="actions sticky-save" style="margin-top:12px">
    <button class="btn" type="submit"><?= icon('check', 16) ?>Save columns</button>
    <a class="btn ghost" href="<?= h(url('admin_company.php?id=' . $id)) ?>">Back to company</a>
  </div>
</form>
<?php layout_end(); ?>
