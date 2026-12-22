<?php
declare(strict_types=1);

/**
 * Records module: schema, validation, sort/filter, export, permissions, records-only nav, row actions.
 * Run: php tests/records_test.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$fail = 0;
$check = static function (bool $ok, string $label) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $fail++;
    }
};

$root = dirname(__DIR__);
$src = static fn (string $f): string => (string) file_get_contents($root . '/' . $f);
$migrate = $src('includes/migrate.php');
$recLib = $src('includes/records.php');
$auth = $src('includes/auth.php');
$layout = $src('includes/layout.php');
$page = $src('records.php');
$export = $src('records_export.php');
$admin = $src('admin_company_records.php');
$dash = $src('dashboard.php');
$css = $src('assets/css/app.css');
$boot = $src('includes/bootstrap.php');
$adminUi = $src('includes/records_admin_ui.php');
$js = $src('assets/js/app.js');

/* Schema */
$check(preg_match("/folio_schema_stamp\\(\\): string\\s*\\{\\s*return '(9[89])';/", $migrate) === 1, 'schema stamp 98 or later');
$check(str_contains($migrate, 'function folio_ensure_company_records'), 'migrate has records ensure function');
$check(str_contains($migrate, 'folio_ensure_company_records($db);'), 'records ensure runs in the main list');
$check(str_contains($migrate, 'company_record_fields') && str_contains($migrate, 'company_records'), 'migrate creates both records tables');
$check(str_contains($migrate, 'records_enabled') && str_contains($migrate, 'records_only'), 'companies gets records_enabled and records_only');
$check(str_contains($migrate, "' TINYINT(1) NOT NULL DEFAULT 0'"), 'records off by default');
$check(str_contains($boot, "includes/records.php"), 'bootstrap loads records helpers');

/* Pure helpers */
require_once $root . '/includes/pdf.php';
require_once $root . '/includes/import.php';
require_once $root . '/includes/records.php';

$f = static fn (string $type, array $extra = []): array => array_merge(['label' => 'Col', 'type' => $type, 'required' => 0, 'options_list' => []], $extra);
$val = static fn (array $field, string $raw): array => records_clean_value($field, $raw);

$check($val($f('text'), '  hello   world ') === [true, 'hello world', ''], 'text trims and collapses spaces');
$check($val($f('text', ['required' => 1]), '   ')[0] === false, 'required text rejects blank');
$check($val($f('text'), '')[0] === true, 'optional blank is fine');
$check($val($f('text'), str_repeat('a', 256))[0] === false, 'text over 255 rejected');
$check($val($f('longtext'), "a\r\nb") === [true, "a\nb", ''], 'long text keeps line breaks');
$check($val($f('longtext'), "- Oil change\r\n- Brake pads\n-\n") === [true, "- Oil change\n- Brake pads", ''], 'long text keeps one item per line and drops empty bullets');
$check($val($f('longtext', ['label' => 'Remarks']), "Call back\nBring papers") === [true, "Call back\nBring papers", ''], 'a Remarks long text column keeps its lines');
$check($val($f('longtext', ['required' => 1]), "- \n-")[0] === false, 'required long text rejects empty bullets');
$check($val($f('longtext'), str_repeat('a', 5001))[0] === false, 'long text still has a 5000 character cap');
$check(records_is_bullet_list($f('longtext', ['label' => 'Remarks'])) && records_usual_fields()['remarks']['type'] === 'longtext', 'usual Remarks is long text and uses the bullet list');
$check(!records_is_bullet_list($f('text', ['label' => 'Remarks'])) && !records_is_bullet_list($f('number', ['label' => 'Mileage'])), 'short text Remarks and Mileage stay ordinary fields');
$works = $f('text', ['label' => 'Works Done']);
$check(records_is_works_done($works) && records_is_works_done($f('longtext', ['label' => 'works  done'])), 'Works Done matches the label, any case');
$check(!records_is_works_done($f('text', ['label' => 'Remarks'])) && !records_is_works_done($f('date', ['label' => 'Works Done'])), 'other labels and types stay ordinary fields');
$check($val($works, "- Oil change\r\n- Brake pads\n-\n") === [true, "- Oil change\n- Brake pads", ''], 'Works Done keeps one item per line');
$check($val($works, str_repeat('a', 256))[0] === true, 'Works Done can be longer than a short text field');
$check($val($works, str_repeat('a', 5001))[0] === false, 'Works Done still has a 5000 character cap');
$check($val($f('text', ['label' => 'Works Done', 'required' => 1]), "- \n-")[0] === false, 'required Works Done rejects empty bullets');
$check($val($f('text'), "  hello\nworld ") === [true, 'hello world', ''], 'other text fields still collapse line breaks');
$check($val($f('number'), '1,234.50') === [true, '1234.50', ''], 'number strips commas');
$check($val($f('number'), 'abc')[0] === false, 'number rejects letters');
$check($val($f('date'), '2026-02-30')[0] === false, 'date rejects impossible day');
$check($val($f('date'), '2026-12-17') === [true, '2026-12-17', ''], 'date accepts valid');
$check($val($f('phone'), '+256 772 123456')[0] === true, 'phone accepts +256');
$check($val($f('phone'), 'call me')[0] === false, 'phone rejects words');
$check($val($f('email'), 'a@b.co')[0] === true && $val($f('email'), 'nope')[0] === false, 'email validated');
$dd = $f('dropdown', ['options_list' => ['Red', 'Blue']]);
$check($val($dd, 'Red')[0] === true && $val($dd, 'Green')[0] === false, 'dropdown only takes listed options');
$check($val($f('yesno'), 'YES') === [true, 'yes', ''], 'yes/no normalised');
$check($val($f('yesno'), 'maybe')[0] === false, 'yes/no rejects other values');

$check(records_parse_options("A\n\nB\nA\n<b>C</b>") === ['A', 'B', 'C'], 'options parsed, deduped and stripped');

$fields = [
    ['id' => 1, 'field_key' => 'f_aaaaaaa1', 'label' => 'Name', 'type' => 'text', 'required' => 1, 'status' => 'active', 'options_list' => []],
    ['id' => 2, 'field_key' => 'f_aaaaaaa2', 'label' => 'Amount', 'type' => 'number', 'required' => 0, 'status' => 'active', 'options_list' => []],
    ['id' => 3, 'field_key' => 'f_aaaaaaa3', 'label' => 'Stage', 'type' => 'dropdown', 'required' => 0, 'status' => 'active', 'options_list' => ['New', 'Done']],
];
$res = records_validate($fields, ['rf_f_aaaaaaa1' => 'Ann', 'rf_f_aaaaaaa2' => '10', 'rf_f_aaaaaaa3' => 'New']);
$check($res['ok'] && $res['data']['f_aaaaaaa1'] === 'Ann', 'validate collects clean data');
$res = records_validate($fields, ['rf_f_aaaaaaa1' => '', 'rf_f_aaaaaaa2' => 'x', 'rf_f_aaaaaaa3' => 'Zzz']);
$check(!$res['ok'] && count($res['errors']) === 3, 'validate reports every bad field');
$res = records_validate($fields, ['rf_f_aaaaaaa1' => ['x']]);
$check(!$res['ok'], 'array input is rejected as blank');

$check(records_title($fields, ['f_aaaaaaa1' => 'Ann'], 5) === 'Ann', 'title is first filled column');
$check(records_title($fields, [], 5) === 'Record #5', 'title falls back to id');
$worksFields = [
    ['field_key' => 'f_works', 'label' => 'Works Done', 'type' => 'text'],
    ['field_key' => 'f_name', 'label' => 'Client Name', 'type' => 'text'],
];
$check(records_title($worksFields, ['f_works' => "- Oil\n- Pads", 'f_name' => 'Ann'], 9) === 'Ann', 'title skips Works Done and uses the next filled column');

/* Sort, filter, query normalisation */
$q = records_normalize_query($fields, ['q' => ' x ', 'sort' => 'f_aaaaaaa2', 'f_f_aaaaaaa3' => 'Done', 'from' => '2026-01-01', 'to' => 'bad', 'page' => '-4']);
$check($q['q'] === 'x' && $q['sort'] === 'f_aaaaaaa2' && $q['dir'] === 'asc', 'query: search and column sort');
$check($q['filters'] === ['f_aaaaaaa3' => 'Done'] && $q['from'] === '2026-01-01' && $q['to'] === '' && $q['page'] === 1, 'query: filter, dates, page clamp');
$check(records_normalize_query($fields, ['sort' => 'evil; DROP'])['sort'] === 'created', 'query: unknown sort falls back');
$check(records_normalize_query($fields, [])['dir'] === 'desc', 'query: newest first by default');

$rows = [
    ['id' => 1, 'created_at' => '2026-01-01 10:00:00', 'values' => ['f_aaaaaaa1' => 'b', 'f_aaaaaaa2' => '100', 'f_aaaaaaa3' => 'New']],
    ['id' => 2, 'created_at' => '2026-01-02 10:00:00', 'values' => ['f_aaaaaaa1' => 'a', 'f_aaaaaaa2' => '9', 'f_aaaaaaa3' => 'Done']],
    ['id' => 3, 'created_at' => '2026-01-03 10:00:00', 'values' => ['f_aaaaaaa1' => 'c', 'f_aaaaaaa2' => '', 'f_aaaaaaa3' => 'Done']],
];
$sorted = records_apply_filters_sort($fields, $rows, records_normalize_query($fields, ['sort' => 'f_aaaaaaa2', 'dir' => 'asc']));
$check(array_column($sorted, 'id') === [2, 1, 3], 'numbers sort numerically, blanks last');
$sorted = records_apply_filters_sort($fields, $rows, records_normalize_query($fields, ['sort' => 'f_aaaaaaa1', 'dir' => 'desc']));
$check(array_column($sorted, 'id') === [3, 1, 2], 'text sorts descending');
$filtered = records_apply_filters_sort($fields, $rows, records_normalize_query($fields, ['f_f_aaaaaaa3' => 'Done']));
$check(array_column($filtered, 'id') === [3, 2], 'dropdown filter and newest-first default');

/* Export */
[$headers, $matrix] = records_export_matrix($fields, $rows, false);
$check($headers === ['Name', 'Amount', 'Stage', 'Added'] && count($matrix) === 3, 'export matrix headers and rows');
$check($matrix[0][1] === '100', 'export keeps raw numbers');
$check(records_sheet_safe('=1+1') === "'=1+1" && records_sheet_safe('-5') === '-5' && records_sheet_safe('ok') === 'ok', 'formula injection guarded');
$pdf = records_pdf_bytes(['name' => 'Acme'], 'Records', '3 records', $headers, $matrix);
$check(str_starts_with($pdf, '%PDF') && str_contains($pdf, '%%EOF'), 'PDF bytes are a PDF');
$check(str_contains($pdf, '595.28 841.89'), 'few columns use portrait');
$wideHeaders = array_map(static fn (int $i): string => 'C' . $i, range(1, 8));
$widePdf = records_pdf_bytes(['name' => 'Acme'], 'Records', 'x', $wideHeaders, [array_fill(0, 8, 'v')]);
$check(str_contains($widePdf, '841.89 595.28'), 'many columns use landscape');
$check(str_contains($pdf, 'Acme'), 'PDF carries the company name');
if (class_exists('ZipArchive')) {
    $x = records_xlsx_bytes($headers, $matrix);
    $check(str_starts_with($x, 'PK'), 'xlsx bytes are a zip');
} else {
    echo "skip xlsx bytes (no ZipArchive here)\n";
}
$check(str_contains($export, 'ZipArchive') && str_contains($export, 'csv_download') && str_contains($export, "'pdf'"), 'export route: xlsx with csv fallback, and pdf');
$check(str_contains($export, "user_can_records('export')") && str_contains($export, 'records_query'), 'export route is permission gated and uses the filtered query');

/* Permissions */
foreach (['view', 'create', 'edit', 'delete', 'export'] as $a) {
    $check(str_contains($auth, "'records_{$a}' =>"), "feature catalog has records_{$a}");
}
$check(preg_match("/'records_view', 'records_create', 'records_edit'\\];/", $auth) === 1, 'sales staff default to view/create/edit');
$check(str_contains($auth, "['sms', 'records_delete', 'records_export']"), 'delete and export are opt-in for staff');
$check(str_contains($recLib, "user_can_feature('records_' . \$action"), 'staff access is per-feature');
$check(!records_only_allows('sale.php') && !records_only_allows('stock.php') && !records_only_allows('clients.php'), 'records-only blocks sales/stock/clients');
foreach (['records.php', 'dashboard.php', 'settings.php', 'account.php', 'company_sms.php', 'company_sms_buy.php', 'branding.php', 'search.php', 'search_api.php'] as $s) {
    $check(records_only_allows($s), "records-only allows $s");
}
$check(!str_contains($recLib, 'company_expires_on') && !str_contains($recLib, 'subscription'), 'records code leaves subscription logic alone');
$check(
    preg_match('/function user_can_open[\s\S]*company_records_only\(\) && !records_only_allows\(\$script\)/', $auth) === 1,
    'user_can_open applies the records-only whitelist'
);
$check(str_contains($auth, "'records.php', 'records_export.php'") && str_contains($auth, "user_can_records('view')"), 'records pages gated by view permission');
$check(str_contains($layout, "['records.php', 'Records', 'file']") && str_contains($layout, 'app-tabbar-records'), 'nav, tabbar wired for Records');
$check(str_contains($layout, '$recordsOnly ? []') && str_contains($layout, "records.php?new=1"), 'records-only trims nav and quick create');
$check(str_contains($dash, 'company_records_only()') && str_contains($dash, "redirect('records.php')"), 'dashboard goes to Records in records-only mode');

/* Page: CRUD safety and row actions */
$check(substr_count($page, 'csrf_check();') === 1 && str_contains($page, 'csrf_field()'), 'records page checks CSRF on posts');
$check(str_contains($page, "records_get(\$recId, \$cid)") && str_contains($page, 'records_user_can_reach'), 'record access is company and branch scoped');
$check(str_contains($page, "record_company_activity('records'"), 'create, edit and delete are logged');
$check(str_contains($page, "icon('eye', 18)") && str_contains($page, "icon('pencil', 18)") && str_contains($page, "icon('trash', 18)"), 'row has open, edit and delete icons');
$check(substr_count($page, 'aria-label="Open record') === 1 && substr_count($page, 'aria-label="Edit record') === 1 && substr_count($page, 'aria-label="Delete record') === 1, 'row icons have accessible labels');
$check(str_contains($page, 'title="Open"') && str_contains($page, 'title="Edit"') && str_contains($page, 'title="Delete"'), 'row icons have tooltips');
$check(str_contains($page, 'onsubmit="return confirm(') && str_contains($page, 'value="delete"'), 'delete asks to confirm and posts');
$check(
    preg_match('/if \(\$canEdit\): \?>\s*<a[^>]*\[\'edit\' => \$rid\]/', $page) === 1 && preg_match('/if \(\$canDelete\): \?>\s*<form[^>]*>[\s\S]{0,300}value="delete"/', $page) === 1,
    'edit and delete icons are permission gated'
);
$check(str_contains($page, "user_can_records('export')") && str_contains($page, 'Create new'), 'Create new and exports on the page');
$check(!str_contains($page, '|raw') && substr_count($page, 'h($rTitle)') >= 3, 'row labels are escaped');
$check(str_contains($page, 'records_is_bullet_list($f)') && str_contains($page, 'data-records-bullets') && str_contains($page, 'records-works-done'), 'create and edit use a tall bullet box for long text and Works Done');
$check(str_contains($page, 'Press Enter for the next item.'), 'bullet boxes tell people Enter starts the next item');
$check(str_contains($page, 'records-works-view') && str_contains($page, 'nl2br(h($shown), false)'), 'saved bullet lists keep their lines on the record view');
$check(str_contains($js, 'recordsWorksDoneBullets') && str_contains($js, "insert = '\\n' + BULLET"), 'Enter in a bullet box starts a new bullet line');
$check(str_contains($css, '.records-field textarea.records-works-done') && str_contains($css, 'min-height: 180px'), 'bullet box is tall on the form');
$check(preg_match('/\.records-grid \{\s*display: grid;\s*grid-template-columns: repeat\(2, minmax\(0, 1fr\)\);/', $css) === 1, 'desktop Records form uses two columns');
$check(!str_contains($css, 'repeat(auto-fit, minmax(240px, 1fr))'), 'Records form does not auto-fit extra desktop columns');
$check(str_contains($css, '.records-grid { grid-template-columns: 1fr; }'), 'mobile Records form stays one column');
$check(!str_contains($page, 'records-field-wide') && str_contains($page, 'class="records-field"'), 'create and edit keep long-text fields in the two-column grid');
$check(!str_contains($page, 'records-longtext') && !str_contains($css, 'records-longtext'), 'Notes-style long text box is gone');
$notesPage = $src('planner_notes.php');
$check(str_contains($notesPage, 'id="body"') && str_contains($notesPage, 'rows="10"') && !str_contains($notesPage, 'data-records-bullets'), 'Planner Notes stays a plain tall box');
$check(str_contains($src('client_edit.php'), 'id="party_notes"') && str_contains($src('client_edit.php'), 'rows="4"'), 'client Notes stays a plain textarea');
$check(substr_count($js, 'data-records-bullets') >= 1 && str_contains($js, "querySelectorAll('textarea[data-records-bullets]')"), 'bullet Enter handling stays on marked boxes only');

/* Mobile tap targets and compact layout */
$check(preg_match('/\.records-table td\.records-row-actions \.actions > \.btn\.icon-only,[^}]*width: 36px/', $css) === 1, 'desktop icon buttons are 36px');
$check(preg_match('/@media \(max-width: 720px\) \{\s*\.records-table td\.records-row-actions \.actions > \.btn\.icon-only,[^}]*width: 44px/', $css) === 1, 'mobile icon buttons are 44px');
$check(!str_contains($css, 'records-actions-head') && !preg_match('/\.records-table[^{]*\{[^}]*position: sticky/', $css), 'actions are a normal last column, not a sticky overlay');
$check(!preg_match('/\.records-head > div:first-child \{[^}]*flex: 1 1/', $css), 'title block has no flex-basis (it became a tall gap in the stacked mobile header)');

/* List follows the Receipts page pattern */
$helpers = $src('includes/helpers.php');
$check(str_contains($page, "render_filters('records.php'") && str_contains($helpers, "is_callable(\$opts['extra']"), 'list reuses the shared period filter (chips, From/To with calendar icons, Apply)');
$check(str_contains($page, "render_desk_branch_chips('records.php'"), 'list reuses the shared branch chips');
$check(str_contains($page, 'class="docs-extra"') && str_contains($page, 'class="card stat"') && str_contains($page, 'Added today'), 'list has the same summary stat cards');
$check(str_contains($page, '<table class="grid records-table"') && str_contains($page, 'class="table-scroll"') && !str_contains($page, 'records-scroll'), 'list uses the shared table and scroll wrapper');
$check(str_contains($page, 'data-list-row="<?= $rid ?>"') && str_contains($page, 'id="list-row-<?= $rid ?>"'), 'rows carry list restore ids');
$check(str_contains($page, 'Export Excel') && str_contains($page, 'Export PDF') && str_contains($page, 'Create new') && str_contains($page, "icon('file') ?>Records"), 'header has icon, title and Export Excel / Export PDF / Create new');
$check(!str_contains($page, 'records-filters') && !str_contains($page, 'Added from'), 'old custom filter card is gone');
$check(str_contains($page, "'range' =>") && str_contains($page, "period_range()"), 'list state carries the period preset');
$check(str_contains($src('records_export.php'), 'period_range()'), 'download honours the period chips');
$check(str_contains($recLib, 'function records_counts('), 'stat counts helper exists');
$check(str_contains($css, '.filters .filter-dates.filter-extra') && str_contains($css, '.filters.has-extra .filter-apply { order: 6; }'), 'extra filter row has its own layout');

/* Admin builder */
$check(str_contains($admin, 'require_platform()') && str_contains($admin, 'csrf_check()'), 'admin builder is super admin only with CSRF');
$check(str_contains($admin, 'records_columns_apply') && str_contains($admin, 'render_records_columns_editor'), 'builder saves through the column editor');
$check(!str_contains($admin, 'records_company_flags_save'), 'toggle is no longer on the builder page');
$companyPage = $src('admin_company.php');
$check(str_contains($companyPage, 'render_company_records_module($company)') && str_contains($companyPage, 'records_company_flags_save'), 'Records toggle lives in the Modules section and saves with the company form');
$check(strpos($companyPage, 'render_company_modules_fields($company)') < strpos($companyPage, 'render_company_records_module($company)'), 'Records controls sit right after the other module toggles');
$check(!preg_match('/<div class="actions">\s*<a class="btn ghost" href="<\?= h\(url\(\'admin_company_records\.php/', $companyPage), 'no Records button in the page header');

/* Column safety */
$check(str_contains($recLib, 'RECORDS_MAX_ACTIVE_FIELDS') && str_contains($recLib, "'archived'"), 'column limit and archive exist');

/* Column editor: same rows as the custom-fields editor */
$check(str_contains($boot, 'records_admin_ui.php'), 'bootstrap loads the editor markup');
foreach (['to-order-row', 'data-to-order-row', 'data-to-move="-1"', 'data-to-move="1"', 'to-order-list', 'data-to-order="records"', 'to-order-add', 'client-fields-box'] as $needle) {
    $check(str_contains($adminUi, $needle), "editor reuses custom-fields markup: $needle");
}
$check(str_contains($adminUi, 'Add usual field...') && str_contains($adminUi, 'Add custom column') && str_contains($adminUi, 'data-rec-add-usual'), 'Add usual field dropdown and Add custom column');
$check(str_contains($adminUi, 'aria-label="<?= $isNew ? \'Remove column\' : \'Archive column\' ?>"') && str_contains($adminUi, '[required]') && str_contains($adminUi, '[vis]'), 'X is labelled; required and table visibility per row');
$check(str_contains($adminUi, 'disabled data-rec-type'), 'saved columns show their type but cannot change it');
$check(str_contains($js, 'recordsColumnEditor') && str_contains($js, 'window.confirm(') && str_contains($js, "setArchived(row, true)"), 'X asks to confirm and archives saved columns');
$check(!str_contains($js, "removeTo.closest('[data-rec"), 'editor X is not the delete handler');
$check(!str_contains($adminUi . $admin, 'DELETE FROM'), 'editor never deletes columns');
$check(str_contains($css, '.rec-col-row') && str_contains($css, '@media (max-width: 640px)') && str_contains($css, '.rec-col-extra'), 'editor CSS for desktop and mobile');

$usual = records_usual_fields();
foreach (['Name', 'Phone / Tel', 'Email', 'Date', 'Remarks', 'Address', 'Amount', 'Status'] as $lab) {
    $check(in_array($lab, array_column($usual, 'label'), true), "usual field: $lab");
}
foreach ($usual as $u) {
    $check(isset(records_field_types()[$u['type']]), 'usual field type is a real column type: ' . $u['label']);
}
$check(count($usual['status']['options']) >= 2, 'usual Status dropdown has options');

$post = [
    'col_order' => ['12', 'n1', '7', 'bad', 'n2', '12'],
    'col' => [
        '12' => ['label' => ' Name ', 'required' => '1', 'vis' => 'active', 'archived' => '0'],
        'n1' => ['label' => 'Notes', 'type' => 'longtext', 'vis' => 'hidden', 'archived' => '0'],
        '7' => ['label' => 'Old', 'archived' => '1', 'vis' => 'active'],
        'n2' => ['label' => 'Pick', 'type' => 'dropdown', 'options' => "A\nB", 'archived' => '0'],
    ],
];
$p = records_columns_parse_post($post);
$check($p['order'] === ['12', 'n1', '7', 'n2'], 'editor order follows the page, bad and repeated rows dropped');
$check($p['rows']['12']['id'] === 12 && $p['rows']['12']['label'] === 'Name' && $p['rows']['12']['required'] === true, 'saved column row parsed');
$check($p['rows']['n1']['id'] === 0 && $p['rows']['n1']['status'] === 'hidden' && $p['rows']['n1']['type'] === 'longtext', 'new hidden column parsed');
$check($p['rows']['7']['status'] === 'archived', 'X (archived flag) becomes archived, not deleted');
$cur = [
    ['id' => 12, 'type' => 'text', 'status' => 'active'],
    ['id' => 7, 'type' => 'text', 'status' => 'active'],
];
$check(records_columns_check($p, $cur) === '', 'valid editor post passes');
$bad = $p; $bad['rows']['n2']['options'] = 'Only one';
$check(str_contains(records_columns_check($bad, $cur), 'two options'), 'new dropdown needs two options');
$bad = $p; $bad['rows']['n1']['label'] = '';
$check(str_contains(records_columns_check($bad, $cur), 'Name every new column'), 'new column needs a name');
$bad = $p; $bad['rows']['n1']['type'] = 'weird';
$check(str_contains(records_columns_check($bad, $cur), 'Pick a type'), 'new column needs a real type');
$bad = $p; $bad['rows']['99'] = ['id' => 99, 'label' => 'x', 'type' => 'text', 'options' => '', 'required' => false, 'status' => 'active']; $bad['order'][] = '99';
$check(str_contains(records_columns_check($bad, $cur), 'no longer exists'), 'unknown saved column is rejected');
$many = ['order' => [], 'rows' => []];
for ($i = 1; $i <= RECORDS_MAX_ACTIVE_FIELDS; $i++) {
    $many['order'][] = 'n' . $i;
    $many['rows']['n' . $i] = ['id' => 0, 'label' => 'C' . $i, 'type' => 'text', 'options' => '', 'required' => false, 'status' => 'active'];
}
$check(records_columns_check($many, []) === '', 'exactly the column limit is allowed');
$many['order'][] = 'n99';
$many['rows']['n99'] = ['id' => 0, 'label' => 'One more', 'type' => 'text', 'options' => '', 'required' => false, 'status' => 'active'];
$check(str_contains(records_columns_check($many, []), 'Archive some first'), 'column limit enforced');
$many['rows']['n99']['status'] = 'archived';
$check(records_columns_check($many, []) === '', 'archived new rows do not count');
$check(str_contains($recLib, "array_key_exists('required', \$p)"), 'unposted columns keep their required flag');
$check(!str_contains($recLib, 'DELETE FROM company_record_fields'), 'columns are never deleted (old data is kept)');
$check(str_contains($recLib, 'array_merge($existing[\'values\'], $data)'), 'editing keeps values of hidden/archived columns');

/* No long dashes in new files */
foreach (['includes/records.php', 'records.php', 'records_export.php', 'admin_company_records.php', 'tests/records_test.php'] as $file) {
    $check(preg_match('/\x{2013}|\x{2014}/u', $src($file)) !== 1, "$file has no long dashes");
}

echo $fail === 0 ? "\nAll records checks passed.\n" : "\n$fail check(s) FAILED.\n";
exit($fail === 0 ? 0 : 1);
