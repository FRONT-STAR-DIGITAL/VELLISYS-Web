<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_member();
records_ensure_schema();

if (!company_records_enabled() || !user_can_records('export')) {
    flash('Your login cannot download records.', 'err');
    redirect('records.php');
}

$cid = current_company_id();
$fields = array_values(array_filter(
    records_fields($cid, ['active', 'hidden']),
    static fn (array $f): bool => $f['status'] === 'active'
));
if (!$fields) {
    flash('Records has no columns to download yet.', 'err');
    redirect('records.php');
}

$period = period_range();
$query = records_normalize_query($fields, array_merge($_GET, ['from' => $period['from'], 'to' => $period['to']]));
$res = records_query($cid, $fields, $query);
$scope = desk_view_branch();
$withBranch = !empty($scope['enabled']) && !empty($scope['all']);
[$headers, $rows] = records_export_matrix($fields, $res['rows'], $withBranch);

$brand = branding();
$stamp = date('Y-m-d');
$base = 'records-' . $stamp;
$type = (string) ($_GET['type'] ?? 'xlsx');

record_company_activity('records', 'Records downloaded (' . ($type === 'pdf' ? 'PDF' : 'Excel') . ', ' . count($rows) . ' rows)', ['ref_type' => 'record']);

if ($type === 'pdf') {
    $filtered = $query['q'] !== '' || $query['filters'] || $query['from'] !== '' || $query['to'] !== '';
    $sub = count($rows) . ' record' . (count($rows) === 1 ? '' : 's') . ($filtered ? ' (filtered)' : '') . ' - ' . date('j M Y');
    $bytes = records_pdf_bytes($brand, 'Records', $sub, $headers, $rows);
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $base . '.pdf"');
    header('Content-Length: ' . strlen($bytes));
    header('Pragma: no-cache');
    echo $bytes;
    exit;
}

if (class_exists('ZipArchive')) {
    $bytes = records_xlsx_bytes($headers, $rows);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $base . '.xlsx"');
    header('Content-Length: ' . strlen($bytes));
    header('Pragma: no-cache');
    echo $bytes;
    exit;
}

csv_download($base . '.csv', $headers, array_map(
    static fn (array $r): array => array_map(static fn ($c): string => records_sheet_safe((string) $c), $r),
    $rows
));
