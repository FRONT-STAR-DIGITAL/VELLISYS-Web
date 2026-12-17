<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_member();
records_ensure_schema();

if (!company_records_enabled()) {
    flash('Records is not turned on for this desk.', 'err');
    redirect('dashboard.php');
}

$cid = current_company_id();
$uid = (int) ($user['id'] ?? 0);
$fields = records_fields($cid, ['active', 'hidden']);
$tableFields = array_values(array_filter($fields, static fn (array $f): bool => $f['status'] === 'active'));
$branchesOn = company_branches_enabled();
$canCreate = user_can_records('create');
$canEdit = user_can_records('edit');
$canDelete = user_can_records('delete');
$canExport = user_can_records('export');

/** Keep list state (search, sort, page, filters, branch) when returning to the table. */
$keepState = static function (array $src): array {
    $keep = [];
    foreach ($src as $k => $v) {
        if (is_string($k) && is_string($v) && $v !== '' && preg_match('/^(q|sort|dir|page|from|to|branch|f_f_[0-9a-f]{8})$/', $k)) {
            $keep[$k] = mb_substr($v, 0, 120);
        }
    }
    return $keep;
};

/* Where to return in the table: the list state travels in "ret" (search, sort, page, filters). */
parse_str($_SERVER['REQUEST_METHOD'] === 'POST' ? post('ret', '', 600) : (string) ($_GET['ret'] ?? ''), $retRaw);
$ret = $keepState(is_array($retRaw) ? $retRaw : []);
$retQs = http_build_query($ret);
$listHref = static fn (): string => url('records.php' . ($ret ? '?' . http_build_query($ret) : ''));
$recHref = static fn (array $q): string => url('records.php?' . http_build_query($retQs !== '' ? $q + ['ret' => $retQs] : $q));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    $recId = (int) post('id');

    if ($action === 'delete') {
        $row = $recId > 0 ? records_get($recId, $cid) : null;
        if (!$canDelete) {
            flash('Your login cannot delete records.', 'err');
        } elseif (!$row || !records_user_can_reach($row, $user)) {
            flash('That record could not be found.', 'err');
        } else {
            $title = records_title($fields, $row['values'], $recId);
            records_delete($cid, $recId);
            record_company_activity('records', 'Record deleted: ' . $title, ['ref_type' => 'record', 'ref_id' => $recId]);
            flash('Record deleted.');
        }
        redirect('records.php' . ($ret ? '?' . http_build_query($ret) : ''));
    }
}

$mode = 'list';
$viewId = (int) ($_GET['record'] ?? $_GET['view'] ?? 0);
$editId = (int) ($_GET['edit'] ?? 0);
if ($viewId > 0) {
    $mode = 'view';
} elseif ($editId > 0 || isset($_GET['new']) || (($_POST['action'] ?? '') === 'save')) {
    $mode = 'form';
}

$formErrors = [];
$formValues = [];
$formBranch = null;
$editing = null;

if ($mode === 'form') {
    $saveId = $_SERVER['REQUEST_METHOD'] === 'POST' ? (int) post('id') : $editId;
    if ($saveId > 0) {
        $editing = records_get($saveId, $cid);
        if (!$editing || !records_user_can_reach($editing, $user)) {
            flash('That record could not be found.', 'err');
            redirect('records.php' . ($ret ? '?' . http_build_query($ret) : ''));
        }
        if (!$canEdit) {
            flash('Your login cannot edit records.', 'err');
            redirect('records.php?' . http_build_query(['record' => $saveId] + ($retQs !== '' ? ['ret' => $retQs] : [])));
        }
        $formValues = $editing['values'];
        $formBranch = (int) ($editing['branch_id'] ?? 0);
    } elseif (!$canCreate) {
        flash('Your login cannot add records.', 'err');
        redirect('records.php');
    }
    if (!$fields) {
        flash('Records has no columns yet. Ask Vellisys to set them up.', 'err');
        redirect('records.php');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'save') {
        $res = records_validate($fields, $_POST);
        foreach ($fields as $f) {
            $formValues[(string) $f['field_key']] = (string) (is_array($_POST['rf_' . $f['field_key']] ?? '') ? '' : ($_POST['rf_' . $f['field_key']] ?? ''));
        }
        if (!$res['ok']) {
            $formErrors = $res['errors'];
        } else {
            if ($editing) {
                $branch = $branchesOn && is_desk_admin($user)
                    ? resolve_document_branch_id($_POST['branch_id'] ?? null, $user)
                    : (isset($editing['branch_id']) ? (int) $editing['branch_id'] : null);
            } else {
                $branch = resolve_document_branch_id($_POST['branch_id'] ?? null, $user);
            }
            $saved = records_save($cid, $editing ? (int) $editing['id'] : null, $res['data'], $fields, $branch, $uid);
            if (!empty($saved['ok'])) {
                $savedId = (int) $saved['id'];
                $title = records_title($fields, $res['data'], $savedId);
                record_company_activity('records', ($editing ? 'Record updated: ' : 'Record added: ') . $title, [
                    'href' => 'records.php?record=' . $savedId,
                    'ref_type' => 'record',
                    'ref_id' => $savedId,
                ]);
                flash($editing ? 'Record saved.' : 'Record added.');
                redirect('records.php?' . http_build_query(['record' => $savedId] + ($retQs !== '' ? ['ret' => $retQs] : [])));
            }
            $formErrors[] = (string) ($saved['error'] ?? 'Could not save the record.');
        }
    }
}

$viewRow = null;
if ($mode === 'view') {
    $viewRow = records_get($viewId, $cid);
    if (!$viewRow || !records_user_can_reach($viewRow, $user)) {
        flash('That record could not be found.', 'err');
        redirect('records.php' . ($ret ? '?' . http_build_query($ret) : ''));
    }
}

layout_start('Records', $user);

if ($mode === 'form'):
    $isEdit = $editing !== null;
    ?>
<div class="page-head records-head">
  <div>
    <h1><?= icon('file') ?><?= $isEdit ? 'Edit record' : 'New record' ?></h1>
    <p class="lede">Fill in the details below. Fields marked * are required.</p>
  </div>
  <div class="actions page-actions">
    <a class="btn ghost" data-no-list-nav href="<?= h($isEdit ? $recHref(['record' => (int) $editing['id']]) : $listHref()) ?>"><?= icon('arrow-left', 16) ?>Cancel</a>
  </div>
</div>
    <?php if ($formErrors): ?>
<div class="flash flash-err" role="alert"><?= icon('alert', 16) ?><span><?= h(implode(' ', $formErrors)) ?></span></div>
    <?php endif; ?>
<form class="card form-wide records-form" method="post" action="<?= h(url('records.php')) ?>" autocomplete="off">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save">
  <input type="hidden" name="ret" value="<?= h($retQs) ?>">
  <input type="hidden" name="id" value="<?= $isEdit ? (int) $editing['id'] : 0 ?>">
  <div class="card-head"><h2><?= icon('file', 16) ?>Details</h2></div>
  <div class="records-grid">
    <?php foreach ($fields as $f):
        $key = (string) $f['field_key'];
        $name = 'rf_' . $key;
        $val = (string) ($formValues[$key] ?? '');
        $type = (string) $f['type'];
        $req = !empty($f['required']);
        $wide = $type === 'longtext';
        ?>
      <div class="records-field<?= $wide ? ' records-field-wide' : '' ?>">
        <label for="<?= h($name) ?>"><?= h((string) $f['label']) ?><?= $req ? ' *' : '' ?></label>
        <?php if ($type === 'longtext'): ?>
          <textarea id="<?= h($name) ?>" name="<?= h($name) ?>" rows="4" maxlength="5000" <?= $req ? 'required' : '' ?>><?= h($val) ?></textarea>
        <?php elseif ($type === 'dropdown'): ?>
          <select id="<?= h($name) ?>" name="<?= h($name) ?>" <?= $req ? 'required' : '' ?>>
            <option value="">Choose...</option>
            <?php foreach ((array) $f['options_list'] as $opt): ?>
              <option value="<?= h((string) $opt) ?>" <?= $val === (string) $opt ? 'selected' : '' ?>><?= h((string) $opt) ?></option>
            <?php endforeach; ?>
          </select>
        <?php elseif ($type === 'yesno'): ?>
          <select id="<?= h($name) ?>" name="<?= h($name) ?>" <?= $req ? 'required' : '' ?>>
            <option value="">Choose...</option>
            <option value="yes" <?= $val === 'yes' ? 'selected' : '' ?>>Yes</option>
            <option value="no" <?= $val === 'no' ? 'selected' : '' ?>>No</option>
          </select>
        <?php else:
            $inputType = ['date' => 'date', 'phone' => 'tel', 'email' => 'email'][$type] ?? 'text';
            $mode2 = $type === 'number' ? ' inputmode="decimal"' : '';
            ?>
          <input id="<?= h($name) ?>" name="<?= h($name) ?>" type="<?= h($inputType) ?>"<?= $mode2 ?> value="<?= h($val) ?>" maxlength="<?= $type === 'email' ? 190 : 255 ?>" <?= $req ? 'required' : '' ?>>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
    <?php if ($branchesOn && is_desk_admin($user)): ?>
      <div class="records-field">
        <label for="record_branch">Branch</label>
        <select id="record_branch" name="branch_id"><?php render_branch_options($formBranch ?? desk_write_branch_id()); ?></select>
      </div>
    <?php endif; ?>
  </div>
  <div class="form-actions" style="padding:0 22px 22px">
    <button class="btn" type="submit"><?= icon('check', 16) ?>Save record</button>
    <a class="btn ghost" data-no-list-nav href="<?= h($isEdit ? $recHref(['record' => (int) $editing['id']]) : $listHref()) ?>">Cancel</a>
  </div>
</form>
    <?php
    layout_end();
    return;
endif;

if ($mode === 'view'):
    $vid = (int) $viewRow['id'];
    $vTitle = records_title($fields, $viewRow['values'], $vid);
    $creator = (int) ($viewRow['created_by'] ?? 0) > 0
        ? db_one('SELECT name FROM users WHERE id = ?', 'i', [(int) $viewRow['created_by']])
        : null;
    $updater = (int) ($viewRow['updated_by'] ?? 0) > 0
        ? db_one('SELECT name FROM users WHERE id = ?', 'i', [(int) $viewRow['updated_by']])
        : null;
    ?>
<div class="page-head records-head">
  <div>
    <h1><?= icon('file') ?><?= h($vTitle) ?></h1>
    <p class="lede">Record #<?= $vid ?></p>
  </div>
  <div class="actions page-actions">
    <a class="btn ghost" data-no-list-nav href="<?= h($listHref()) ?>"><?= icon('arrow-left', 16) ?>All records</a>
    <?php if ($canEdit): ?>
      <a class="btn" data-no-list-nav href="<?= h($recHref(['edit' => $vid])) ?>"><?= icon('pencil', 16) ?>Edit</a>
    <?php endif; ?>
    <?php if ($canDelete): ?>
      <form method="post" class="sms-inline-form" action="<?= h(url('records.php')) ?>" onsubmit="return confirm('Delete this record? This cannot be undone.');">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="ret" value="<?= h($retQs) ?>">
        <input type="hidden" name="id" value="<?= $vid ?>">
        <button class="btn danger" type="submit"><?= icon('trash', 16) ?>Delete</button>
      </form>
    <?php endif; ?>
  </div>
</div>
<div class="card records-view">
  <dl class="records-dl">
    <?php foreach ($fields as $f):
        $raw = (string) ($viewRow['values'][(string) $f['field_key']] ?? '');
        $shown = records_display_value($f, $raw);
        ?>
      <div class="records-dl-row">
        <dt><?= h((string) $f['label']) ?></dt>
        <dd><?= $shown !== '' ? nl2br(h($shown), false) : '-' ?></dd>
      </div>
    <?php endforeach; ?>
    <?php if ($branchesOn): ?>
      <div class="records-dl-row"><dt>Branch</dt><dd><?= h(company_branch_label((int) ($viewRow['branch_id'] ?? 0))) ?></dd></div>
    <?php endif; ?>
    <div class="records-dl-row"><dt>Added</dt><dd><?= h(format_when((string) $viewRow['created_at'])) ?><?= $creator ? ' by ' . h((string) $creator['name']) : '' ?></dd></div>
    <?php if ((string) $viewRow['updated_at'] !== (string) $viewRow['created_at']): ?>
      <div class="records-dl-row"><dt>Last changed</dt><dd><?= h(format_when((string) $viewRow['updated_at'])) ?><?= $updater ? ' by ' . h((string) $updater['name']) : '' ?></dd></div>
    <?php endif; ?>
  </dl>
</div>
    <?php
    layout_end();
    return;
endif;

/* List */
$query = records_normalize_query($fields, $_GET);
$res = $fields ? records_query($cid, $fields, $query) : ['rows' => [], 'capped' => false];
$total = count($res['rows']);
$pages = max(1, (int) ceil($total / RECORDS_PER_PAGE));
$page = min($query['page'], $pages);
$pageRows = array_slice($res['rows'], ($page - 1) * RECORDS_PER_PAGE, RECORDS_PER_PAGE);
$scope = desk_view_branch();
$showBranchCol = $branchesOn && !empty($scope['all']);

$stateParams = static function (array $over = []) use ($query): array {
    $p = [
        'q' => $query['q'],
        'sort' => $query['sort'] === 'created' && $query['dir'] === 'desc' ? '' : $query['sort'],
        'dir' => $query['sort'] === 'created' && $query['dir'] === 'desc' ? '' : $query['dir'],
        'from' => $query['from'],
        'to' => $query['to'],
    ];
    foreach ($query['filters'] as $k => $v) {
        $p['f_' . $k] = $v;
    }
    if (function_exists('desk_view_branch')) {
        $s = desk_view_branch();
        if (!empty($s['enabled']) && !empty($s['admin'])) {
            $p['branch'] = !empty($s['all']) ? '' : (string) $s['id'];
        }
    }
    return array_merge($p, $over);
};
$sortLink = static function (string $key) use ($query, $stateParams): string {
    $dir = $query['sort'] === $key && $query['dir'] === 'asc' ? 'desc' : 'asc';
    return records_href($stateParams(['sort' => $key, 'dir' => $dir, 'page' => '']));
};
$backState = http_build_query(array_filter($stateParams(['page' => $page > 1 ? (string) $page : '']), static fn ($v): bool => $v !== '' && $v !== null));
$exportQuery = array_filter($stateParams(), static fn ($v): bool => $v !== '' && $v !== null);
$hasFilters = $query['q'] !== '' || $query['filters'] || $query['from'] !== '' || $query['to'] !== '';
?>
<div class="page-head records-head">
  <div>
    <h1><?= icon('file') ?>Records</h1>
    <p class="lede">Plain record keeping. Search, sort and filter, then download what you see.</p>
  </div>
  <div class="actions page-actions">
    <?php if ($canExport && $fields): ?>
      <a class="btn ghost" href="<?= h(url('records_export.php?' . http_build_query($exportQuery + ['type' => 'xlsx']))) ?>"><?= icon('download', 16) ?>Excel</a>
      <a class="btn ghost" href="<?= h(url('records_export.php?' . http_build_query($exportQuery + ['type' => 'pdf']))) ?>"><?= icon('pdf', 16) ?>PDF</a>
    <?php endif; ?>
    <?php if ($canCreate && $fields): ?>
      <a class="btn" data-no-list-nav href="<?= h(url('records.php?' . http_build_query(['new' => 1] + ($backState !== '' ? ['ret' => $backState] : [])))) ?>"><?= icon('plus', 16) ?>Create new</a>
    <?php endif; ?>
  </div>
</div>

<?php if (!$fields): ?>
  <div class="card pad-form"><p class="empty" style="margin:0">Records has no columns yet. Ask Vellisys to set up the columns for this desk.</p></div>
<?php else:
    if (!empty($scope['enabled']) && !empty($scope['admin'])): ?>
<div class="filter-chips" style="margin:0 0 12px">
  <a class="chip<?= !empty($scope['all']) ? ' is-on' : '' ?>" href="<?= h(records_href(['branch' => 'all'])) ?>">Every branch</a>
  <?php foreach (company_all_branches() as $b): ?>
    <a class="chip<?= empty($scope['all']) && (int) $scope['id'] === (int) $b['id'] ? ' is-on' : '' ?>" href="<?= h(records_href(['branch' => (string) (int) $b['id']])) ?>"><?= h((string) $b['name']) ?></a>
  <?php endforeach; ?>
</div>
    <?php endif;
    ?>
<form class="card records-filters" method="get" action="<?= h(url('records.php')) ?>">
  <?php if (!empty($scope['enabled']) && !empty($scope['admin'])): ?>
    <input type="hidden" name="branch" value="<?= !empty($scope['all']) ? 'all' : (int) $scope['id'] ?>">
  <?php endif; ?>
  <?php if ($query['sort'] !== 'created'): ?>
    <input type="hidden" name="sort" value="<?= h($query['sort']) ?>"><input type="hidden" name="dir" value="<?= h($query['dir']) ?>">
  <?php endif; ?>
  <div class="records-filter-grid">
    <div class="records-filter-search">
      <label for="rq">Search</label>
      <input id="rq" type="search" name="q" value="<?= h($query['q']) ?>" placeholder="Search all columns" maxlength="120">
    </div>
    <?php foreach ($fields as $f):
        if (!in_array((string) $f['type'], ['dropdown', 'yesno'], true)) {
            continue;
        }
        $fk = 'f_' . $f['field_key'];
        $opts = $f['type'] === 'yesno' ? ['yes' => 'Yes', 'no' => 'No'] : array_combine((array) $f['options_list'], (array) $f['options_list']);
        $cur = (string) ($query['filters'][(string) $f['field_key']] ?? '');
        ?>
      <div>
        <label for="<?= h($fk) ?>"><?= h((string) $f['label']) ?></label>
        <select id="<?= h($fk) ?>" name="<?= h($fk) ?>">
          <option value="">All</option>
          <?php foreach ($opts as $ov => $ol): ?>
            <option value="<?= h((string) $ov) ?>" <?= $cur === (string) $ov ? 'selected' : '' ?>><?= h((string) $ol) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    <?php endforeach; ?>
    <div>
      <label for="rfrom">Added from</label>
      <input id="rfrom" type="date" name="from" value="<?= h($query['from']) ?>">
    </div>
    <div>
      <label for="rto">Added to</label>
      <input id="rto" type="date" name="to" value="<?= h($query['to']) ?>">
    </div>
  </div>
  <div class="records-filter-actions">
    <button class="btn" type="submit"><?= icon('search', 16) ?>Apply</button>
    <?php if ($hasFilters): ?><a class="btn ghost" href="<?= h(records_href(array_filter(['branch' => !empty($scope['enabled']) && !empty($scope['admin']) ? (!empty($scope['all']) ? 'all' : (string) $scope['id']) : '']))) ?>">Clear</a><?php endif; ?>
    <span class="muted records-count"><?= (int) $total ?> record<?= $total === 1 ? '' : 's' ?></span>
  </div>
</form>

<?php if ($res['capped']): ?>
  <p class="hint" style="margin:0 0 10px">Showing the newest <?= (int) RECORDS_SCAN_LIMIT ?> records. Use search or dates to narrow down.</p>
<?php endif; ?>

<div class="card records-card">
  <?php if (!$pageRows): ?>
    <p class="empty" style="padding:22px">
      <?= $hasFilters ? 'No records match those filters.' : 'No records yet.' ?>
      <?php if ($canCreate && !$hasFilters): ?> Use Create new to add the first one.<?php endif; ?>
    </p>
  <?php else: ?>
  <div class="table-scroll records-scroll">
    <table class="grid records-table">
      <thead>
        <tr>
          <?php foreach ($tableFields as $f):
              $fk = (string) $f['field_key'];
              $on = $query['sort'] === $fk;
              ?>
            <th aria-sort="<?= $on ? ($query['dir'] === 'asc' ? 'ascending' : 'descending') : 'none' ?>">
              <a class="records-sort<?= $on ? ' is-on' : '' ?>" href="<?= h($sortLink($fk)) ?>"><?= h((string) $f['label']) ?><?= $on ? ($query['dir'] === 'asc' ? ' &#9650;' : ' &#9660;') : '' ?></a>
            </th>
          <?php endforeach; ?>
          <?php if ($showBranchCol): ?><th>Branch</th><?php endif; ?>
          <th aria-sort="<?= $query['sort'] === 'created' ? ($query['dir'] === 'asc' ? 'ascending' : 'descending') : 'none' ?>">
            <a class="records-sort<?= $query['sort'] === 'created' ? ' is-on' : '' ?>" href="<?= h($sortLink('created')) ?>">Added<?= $query['sort'] === 'created' ? ($query['dir'] === 'asc' ? ' &#9650;' : ' &#9660;') : '' ?></a>
          </th>
          <th class="records-actions-head">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($pageRows as $r):
            $rid = (int) $r['id'];
            $rTitle = records_title($fields, $r['values'], $rid);
            ?>
          <tr>
            <?php foreach ($tableFields as $f):
                $shown = records_display_value($f, (string) ($r['values'][(string) $f['field_key']] ?? ''));
                ?>
              <td class="records-cell<?= $f['type'] === 'number' ? ' right' : '' ?>" title="<?= h($shown) ?>"><?= $shown !== '' ? h($shown) : '-' ?></td>
            <?php endforeach; ?>
            <?php if ($showBranchCol): ?><td class="records-cell"><?= h(company_branch_label((int) ($r['branch_id'] ?? 0))) ?></td><?php endif; ?>
            <td class="date-cell"><?= h(format_date(substr((string) $r['created_at'], 0, 10))) ?></td>
            <td class="row-actions records-row-actions">
              <div class="actions">
                <a class="btn sm icon-only" data-no-list-nav href="<?= h(url('records.php?' . http_build_query(['record' => $rid] + ($backState !== '' ? ['ret' => $backState] : [])))) ?>" title="Open" aria-label="Open record: <?= h($rTitle) ?>"><?= icon('eye', 18) ?></a>
                <?php if ($canEdit): ?>
                  <a class="btn ghost sm icon-only" data-no-list-nav href="<?= h(url('records.php?' . http_build_query(['edit' => $rid] + ($backState !== '' ? ['ret' => $backState] : [])))) ?>" title="Edit" aria-label="Edit record: <?= h($rTitle) ?>"><?= icon('pencil', 18) ?></a>
                <?php endif; ?>
                <?php if ($canDelete): ?>
                  <form method="post" action="<?= h(url('records.php')) ?>" onsubmit="return confirm('Delete this record? This cannot be undone.');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= $rid ?>">
                    <input type="hidden" name="ret" value="<?= h($backState) ?>">
                    <button class="btn danger sm icon-only" type="submit" title="Delete" aria-label="Delete record: <?= h($rTitle) ?>"><?= icon('trash', 18) ?></button>
                  </form>
                <?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($pages > 1): ?>
  <nav class="records-pager" aria-label="Pages">
    <?php if ($page > 1): ?><a class="btn ghost sm" href="<?= h(records_href($stateParams(['page' => (string) ($page - 1)]))) ?>"><?= icon('arrow-left', 14) ?>Previous</a><?php endif; ?>
    <span class="muted">Page <?= (int) $page ?> of <?= (int) $pages ?></span>
    <?php if ($page < $pages): ?><a class="btn ghost sm" href="<?= h(records_href($stateParams(['page' => (string) ($page + 1)]))) ?>">Next<?= icon('arrow-right', 14) ?></a><?php endif; ?>
  </nav>
  <?php endif; ?>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php layout_end(); ?>
