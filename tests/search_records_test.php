<?php
declare(strict_types=1);

/**
 * Desk top-bar search also returns Records when Records is on and the user can view.
 * Run: php tests/search_records_test.php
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
$search = $src('includes/search.php');
$page = $src('search.php');
$api = $src('search_api.php');
$js = $src('assets/js/app.js');
$rec = $src('includes/records.php');
$auth = $src('includes/auth.php');

$check(str_contains($search, 'function search_desk_records('), 'desk search has a records helper');
$check(str_contains($search, "user_can_records('view')"), 'record hits require records_view');
$check(str_contains($search, 'records_query($cid, $fields, $query)'), 'record hits reuse the Records query');
$check(str_contains($search, 'current_company_id()') && str_contains($search, '$cid !== $current'), 'record hits stay on the signed-in company');
$check(str_contains($search, "url('records.php?record=' . \$id)"), 'a record hit opens records.php?record=ID');
$check(str_contains($search, "'no_list_nav' => true"), 'record hits mark list-nav skip');
$check(str_contains($search, 'company_records_only()'), 'records-only desks skip documents, clients and products');
$check(str_contains($search, "'records'"), 'desk and live results include a records group');
$check(str_contains($rec, "'search.php', 'search_api.php'"), 'records-only mode can open search');
$check(str_contains($rec, 'const RECORDS_SCAN_LIMIT = 5000;'), 'Records scan limit stays 5000');
$check(str_contains($rec, 'LIMIT \' . (RECORDS_SCAN_LIMIT + 1)'), 'Records query still scans the newest 5000');
$check(str_contains($page, "['Records', 'file']"), 'full search page lists a Records group');
$check(str_contains($page, 'data-no-list-nav'), 'full search page keeps record links off list-nav rewrite');
$check(str_contains($api, 'search_flat_hits'), 'live search still uses the shared hit list');
$check(str_contains($js, 'hit.no_list_nav') && str_contains($js, 'data-no-list-nav'), 'top-bar live hits keep record open links intact');
$check(str_contains($auth, "['search.php', 'search_api.php']"), 'search pages stay open to desk logins');
$check(preg_match('/\x{2013}|\x{2014}/u', $search . $page) !== 1, 'search copy has no long dashes');

function current_user(): ?array
{
    return null;
}

$GLOBALS['search_test_cid'] = 7;
$GLOBALS['search_test_can_view'] = true;
$GLOBALS['search_test_rows'] = [];

function current_company_id(): int
{
    return (int) $GLOBALS['search_test_cid'];
}

function user_can_records(string $action, ?array $user = null, ?array $company = null): bool
{
    return $action === 'view' && !empty($GLOBALS['search_test_can_view']);
}

function records_ensure_schema(): void
{
}

function records_fields(int $companyId, array $statuses = ['active', 'hidden']): array
{
    return [['field_key' => 'name', 'label' => 'Name', 'type' => 'text', 'status' => 'active']];
}

function records_normalize_query(array $fields, array $src): array
{
    return ['q' => (string) ($src['q'] ?? ''), 'filters' => [], 'from' => '', 'to' => '', 'sort' => 'created', 'dir' => 'desc', 'page' => 1];
}

function records_query(int $companyId, array $fields, array $query): array
{
    $q = mb_strtolower((string) ($query['q'] ?? ''));
    $rows = [];
    foreach ($GLOBALS['search_test_rows'] as $row) {
        $hay = mb_strtolower((string) ($row['search_text'] ?? ''));
        if ($q === '' || str_contains($hay, $q)) {
            $rows[] = $row;
        }
    }
    return ['rows' => $rows, 'capped' => false];
}

function records_user_can_reach(array $row, ?array $user = null): bool
{
    return empty($row['blocked']);
}

function records_title(array $fields, array $data, int $id = 0): string
{
    $name = trim((string) ($data['name'] ?? ''));
    return $name !== '' ? $name : ('Record #' . $id);
}

function format_date(?string $iso): string
{
    return $iso ? substr($iso, 0, 10) : '';
}

function url(string $path = ''): string
{
    return '/' . ltrim($path, '/');
}

require_once $root . '/includes/search.php';

$mixed = search_flat_hits([
    'exact' => null,
    'documents' => [
        ['type' => 'document', 'id' => 1, 'title' => 'INV-1'],
        ['type' => 'document', 'id' => 2, 'title' => 'INV-2'],
        ['type' => 'document', 'id' => 3, 'title' => 'INV-3'],
        ['type' => 'document', 'id' => 4, 'title' => 'INV-4'],
        ['type' => 'document', 'id' => 5, 'title' => 'INV-5'],
        ['type' => 'document', 'id' => 6, 'title' => 'INV-6'],
    ],
    'clients' => [
        ['type' => 'client', 'id' => 11, 'title' => 'Client A'],
        ['type' => 'client', 'id' => 12, 'title' => 'Client B'],
        ['type' => 'client', 'id' => 13, 'title' => 'Client C'],
        ['type' => 'client', 'id' => 14, 'title' => 'Client D'],
        ['type' => 'client', 'id' => 15, 'title' => 'Client E'],
        ['type' => 'client', 'id' => 16, 'title' => 'Client F'],
    ],
    'products' => [
        ['type' => 'product', 'id' => 21, 'title' => 'Oil'],
    ],
    'records' => [
        ['type' => 'record', 'id' => 31, 'title' => 'Job 31', 'href' => '/records.php?record=31', 'no_list_nav' => true],
        ['type' => 'record', 'id' => 32, 'title' => 'Job 32', 'href' => '/records.php?record=32', 'no_list_nav' => true],
    ],
], 12);

$types = array_column($mixed, 'type');
$check(in_array('record', $types, true), 'live hits include records even when documents and clients fill the list');
$check(in_array('document', $types, true) && in_array('client', $types, true), 'live hits still include documents and clients');
$check(count($mixed) === 12, 'live hits stay capped at 12');
$check(($mixed[0]['type'] ?? '') === 'document', 'live hits still lead with a document when one matches');

$onlyRecords = search_flat_hits([
    'documents' => [],
    'clients' => [],
    'products' => [],
    'records' => [
        ['type' => 'record', 'id' => 9, 'title' => 'Only record', 'href' => '/records.php?record=9'],
    ],
], 12);
$check(count($onlyRecords) === 1 && ($onlyRecords[0]['id'] ?? 0) === 9, 'records-only live hits can be just records');

$exact = search_flat_hits([
    'exact' => ['type' => 'document', 'id' => 1, 'title' => 'INV-1', 'valid' => true],
    'documents' => [
        ['type' => 'document', 'id' => 1, 'title' => 'INV-1'],
        ['type' => 'document', 'id' => 2, 'title' => 'INV-2'],
    ],
    'records' => [
        ['type' => 'record', 'id' => 4, 'title' => 'INV-1 note'],
    ],
], 12);
$check(($exact[0]['badge'] ?? '') === 'Valid', 'exact document match still shows Valid');
$check(count(array_filter($exact, static fn ($h) => ($h['type'] ?? '') === 'document' && (int) ($h['id'] ?? 0) === 1)) === 1, 'exact document is not listed twice');
$check(in_array('record', array_column($exact, 'type'), true), 'records still appear beside an exact document');

$GLOBALS['search_test_rows'] = [
    ['id' => 41, 'company_id' => 7, 'created_at' => '2026-12-01 10:00:00', 'search_text' => 'Kampala job', 'values' => ['name' => 'Kampala job']],
    ['id' => 42, 'company_id' => 8, 'created_at' => '2026-12-02 10:00:00', 'search_text' => 'Other company', 'values' => ['name' => 'Other company']],
    ['id' => 43, 'company_id' => 7, 'created_at' => '2026-12-03 10:00:00', 'search_text' => 'Hidden branch', 'values' => ['name' => 'Hidden branch'], 'blocked' => true],
];

$hits = search_desk_records('Kampala', 7, 8);
$check(count($hits) === 1 && (int) $hits[0]['id'] === 41, 'matching record from this company is returned');
$check(($hits[0]['href'] ?? '') === '/records.php?record=41' && !empty($hits[0]['no_list_nav']), 'record hit opens that record');
$check(!in_array(42, array_column($hits, 'id'), true), 'record from another company is left out');
$check(!in_array(43, array_column(search_desk_records('Hidden', 7, 8), 'id'), true), 'record the user cannot reach is left out');

$GLOBALS['search_test_can_view'] = false;
$check(search_desk_records('Kampala', 7, 8) === [], 'no record hits without records_view');
$GLOBALS['search_test_can_view'] = true;
$check(search_desk_records('Kampala', 8, 8) === [], 'asking for another company id returns nothing');

echo $fail === 0 ? "\nAll search records checks passed.\n" : "\n$fail check(s) FAILED.\n";
exit($fail === 0 ? 0 : 1);
