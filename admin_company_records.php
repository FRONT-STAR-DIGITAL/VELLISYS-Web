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
    $action = post('action');
    if ($action === 'flags') {
        $enabled = post('records_enabled') === '1';
        $only = post('records_only') === '1';
        records_company_flags_save($id, $enabled, $only);
        flash($enabled ? ($only ? 'Records is on in records-only mode.' : 'Records is on.') : 'Records is off.');
        redirect($back);
    }
    if ($action === 'add_field') {
        $res = records_field_add($id, post('label', '', 80), post('type', '', 20), post('options', '', 4000), post('required') === '1');
        flash(!empty($res['ok']) ? 'Column added.' : (string) ($res['error'] ?? 'Could not add the column.'), !empty($res['ok']) ? 'ok' : 'err');
        redirect($back);
    }
    if ($action === 'save_fields') {
        $posted = [];
        foreach ((array) ($_POST['f'] ?? []) as $fid => $row) {
            if (is_array($row)) {
                $posted[(int) $fid] = [
                    'label' => (string) ($row['label'] ?? ''),
                    'options' => isset($row['options']) ? (string) $row['options'] : null,
                    'required' => !empty($row['required']),
                    'sort_order' => (int) ($row['sort_order'] ?? 0),
                    'status' => (string) ($row['status'] ?? 'active'),
                ];
            }
        }
        foreach ($posted as $k => $row) {
            if ($row['options'] === null) {
                unset($posted[$k]['options']);
            }
        }
        $res = records_fields_save($id, $posted);
        flash(!empty($res['ok']) ? 'Columns saved.' : (string) ($res['error'] ?? 'Could not save the columns.'), !empty($res['ok']) ? 'ok' : 'err');
        redirect($back);
    }
}

$company = db_one('SELECT * FROM companies WHERE id = ?', 'i', [$id]) ?: $company;
$enabled = company_records_enabled($company);
$only = company_records_only($company);
$fields = records_fields($id, ['active', 'hidden', 'archived']);
$count = (int) ((db_one('SELECT COUNT(*) AS n FROM company_records WHERE company_id = ?', 'i', [$id])['n'] ?? 0));
$types = records_field_types();
$statuses = records_field_statuses();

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

<div class="card pad-form" style="margin-bottom:16px">
  <h2 style="margin-top:0">Turn on</h2>
  <p class="hint">Records is plain record keeping with columns you define. It is off until you turn it on here. Staff get access through their own feature ticks on the company page.</p>
  <form method="post" class="form-grid">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= $id ?>">
    <input type="hidden" name="action" value="flags">
    <div class="full">
      <label class="check"><input type="checkbox" name="records_enabled" value="1" <?= $enabled ? 'checked' : '' ?>> Enable Records for this company</label>
    </div>
    <div class="full">
      <label class="check"><input type="checkbox" name="records_only" value="1" <?= $only ? 'checked' : '' ?>> Records only: the desk shows just Records, settings, profile and billing</label>
      <p class="hint" style="margin:4px 0 0">Sales, stock and the other desk pages are hidden. Subscription, SMS credits and renewal keep working.</p>
    </div>
    <div class="full actions"><button class="btn" type="submit"><?= icon('check', 16) ?>Save</button></div>
  </form>
</div>

<div class="card pad-form" style="margin-bottom:16px">
  <h2 style="margin-top:0">Add a column</h2>
  <form method="post" class="form-grid">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= $id ?>">
    <input type="hidden" name="action" value="add_field">
    <div>
      <label for="nf_label">Column name</label>
      <input id="nf_label" name="label" maxlength="80" required>
    </div>
    <div>
      <label for="nf_type">Type</label>
      <select id="nf_type" name="type">
        <?php foreach ($types as $tk => $tl): ?><option value="<?= h($tk) ?>"><?= h($tl) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="full">
      <label for="nf_options">Dropdown options (one per line)</label>
      <textarea id="nf_options" name="options" rows="3" placeholder="Only for the Dropdown type"></textarea>
    </div>
    <div class="full">
      <label class="check"><input type="checkbox" name="required" value="1"> Required</label>
    </div>
    <div class="full actions"><button class="btn" type="submit"><?= icon('plus', 16) ?>Add column</button></div>
  </form>
  <p class="hint">Up to <?= (int) RECORDS_MAX_ACTIVE_FIELDS ?> columns can be in use. A column type cannot change after it is created.</p>
</div>

<div class="card pad-form">
  <h2 style="margin-top:0">Columns</h2>
  <?php if (!$fields): ?>
    <p class="empty" style="margin:0">No columns yet.</p>
  <?php else: ?>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= $id ?>">
    <input type="hidden" name="action" value="save_fields">
    <div class="table-scroll">
      <table class="grid">
        <thead><tr><th>Name</th><th>Type</th><th>Options (one per line)</th><th>Required</th><th>Order</th><th>Status</th></tr></thead>
        <tbody>
          <?php foreach ($fields as $f): $fid = (int) $f['id']; ?>
          <tr>
            <td><input name="f[<?= $fid ?>][label]" value="<?= h((string) $f['label']) ?>" maxlength="80" aria-label="Column name"></td>
            <td><?= h($types[(string) $f['type']] ?? (string) $f['type']) ?></td>
            <td>
              <?php if ($f['type'] === 'dropdown'): ?>
                <textarea name="f[<?= $fid ?>][options]" rows="3" aria-label="Options"><?= h(implode("\n", (array) $f['options_list'])) ?></textarea>
              <?php else: ?>-<?php endif; ?>
            </td>
            <td><input type="checkbox" name="f[<?= $fid ?>][required]" value="1" <?= !empty($f['required']) ? 'checked' : '' ?> aria-label="Required"></td>
            <td><input type="number" name="f[<?= $fid ?>][sort_order]" value="<?= (int) $f['sort_order'] ?>" style="width:5rem" aria-label="Order"></td>
            <td>
              <select name="f[<?= $fid ?>][status]" aria-label="Status">
                <?php foreach ($statuses as $sk => $sl): ?><option value="<?= h($sk) ?>" <?= $f['status'] === $sk ? 'selected' : '' ?>><?= h($sl) ?></option><?php endforeach; ?>
              </select>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p class="hint">Hidden columns leave the table but stay on the form. Archived columns leave both; their saved data is kept and comes back if you set the column to shown again.</p>
    <div class="actions"><button class="btn" type="submit"><?= icon('check', 16) ?>Save columns</button></div>
  </form>
  <?php endif; ?>
</div>
<?php layout_end(); ?>
