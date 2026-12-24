<?php
declare(strict_types=1);

/**
 * Sale-till-only staff: open the till, keep other access combinations, hide pages they were not given.
 * Run: php tests/till_only_access_test.php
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
$auth = $src('includes/auth.php');
$layout = $src('includes/layout.php');
$login = $src('login.php');
$sale = $src('sale.php');
$stock = $src('includes/stock.php');
$deskDay = $src('includes/desk_day.php');
$documents = $src('documents.php');

$check(str_contains($auth, "return user_can_feature('sale');"), 'sale.php opens from the Sale till tick alone');
$check(!str_contains($auth, "user_can_feature('sale') && user_can_kind('invoice')"), 'sale.php is not gated on Invoices');
$check(str_contains($auth, 'function user_is_till_only'), 'till-only helper exists');
$check(str_contains($auth, 'function desk_home'), 'desk home helper exists');
$check(str_contains($layout, "['sale.php', 'Sale till', 'cart']"), 'nav labels the till Sale till');
$check(str_contains($login, 'desk_home'), 'sign-in lands on a page the login can open');
$check(str_contains($sale, "user_can_kind('receipt')"), 'All receipts stays hidden unless Receipts is ticked');
$check(str_contains($stock, "user_can_feature('sale')"), 'product lookup on the till is allowed with Sale till');
$check(str_contains($deskDay, "user_can_open('sale.php')"), 'dashboard Sale button follows Sale till access');
$check(str_contains($deskDay, 'desk_documents_href'), 'dashboard Documents link opens a list this login can use');
$check(str_contains($auth, 'function desk_documents_href'), 'documents list helper exists');
$check(str_contains($documents, 'desk_documents_href'), 'documents page falls back to a list this login can open');

function company_records_only(): bool { return false; }
function records_only_allows(string $script): bool { return true; }
function company_planner_enabled(): bool { return false; }
function company_branches_enabled(): bool { return false; }
function company_pnl_enabled(): bool { return false; }
function company_stock_enabled(?array $company = null): bool { return true; }
function company_has_module(string $mod, ?array $company = null): bool { return true; }
function company_allows_kind(string $kind, ?array $company = null): bool { return true; }
function user_can_records(string $action, ?array $user = null): bool { return false; }
function db_one(string $sql, string $types = '', array $args = []): ?array { return null; }

require_once $root . '/includes/auth.php';

$asUser = static function (array $user): void {
    $GLOBALS['folio_user_override'] = $user;
};

$admin = ['id' => 1, 'role' => 'admin', 'access' => 'admin', 'features' => '[]', 'status' => 'live'];
$till = ['id' => 2, 'role' => 'member', 'access' => 'sales', 'features' => '["sale"]', 'status' => 'live'];
$tillBooks = ['id' => 3, 'role' => 'member', 'access' => 'books', 'features' => '["sale"]', 'status' => 'live'];
$salesDefault = [
    'id' => 4,
    'role' => 'member',
    'access' => 'sales',
    'features' => json_encode(desk_feature_defaults('sales')),
    'status' => 'live',
];
$booksDefault = [
    'id' => 5,
    'role' => 'member',
    'access' => 'books',
    'features' => json_encode(desk_feature_defaults('books')),
    'status' => 'live',
];
$invoiceOnly = ['id' => 6, 'role' => 'member', 'access' => 'sales', 'features' => '["invoice"]', 'status' => 'live'];

$asUser($till);
$check(desk_documents_href() === '', 'till-only staff have no documents list');
$check(user_is_till_only(), 'sales staff with only Sale till is till-only');
$check(user_can_open('sale.php'), 'till-only staff can open sale.php');
$check(user_can_open('stock_search.php'), 'till-only staff can look up till products');
$check(desk_home() === 'sale.php', 'till-only staff land on the Sale till');
$check(!user_can_open('dashboard.php'), 'till-only staff cannot open Desk');
$check(!user_can_open('stock.php'), 'till-only staff cannot open Stock');
$check(!user_can_open('purchases.php'), 'till-only staff cannot open Purchases');
$check(!user_can_open('clients.php'), 'till-only staff cannot open Clients');
$check(!user_can_open('client_edit.php'), 'till-only staff cannot open client edit');
$check(!user_can_open('documents.php', 'invoice'), 'till-only staff cannot open Invoices');
$check(!user_can_open('documents.php', 'receipt'), 'till-only staff cannot open the Receipts list');
$check(user_can_open('document_view.php', 'receipt'), 'till-only staff can open a till receipt');
$check(!user_can_open('document_view.php', 'invoice'), 'till-only staff cannot open an invoice sheet');
$check(!user_can_open('settings.php'), 'till-only staff cannot open Settings');
$check(!user_can_open('reports.php'), 'till-only staff cannot open Reports');
$check(!user_can_open('debtors.php'), 'till-only staff cannot open Debtors');

$asUser($tillBooks);
$check(user_can_open('sale.php') && desk_home() === 'sale.php', 'Desk access with only Sale till still opens the till');

$asUser($salesDefault);
$check(!user_is_till_only(), 'default Sales access is not till-only');
$check(user_can_open('dashboard.php') && desk_home() === 'dashboard.php', 'default Sales still lands on Desk');
$check(user_can_open('sale.php'), 'default Sales still opens the till');
$check(user_can_open('documents.php', 'invoice'), 'default Sales still opens Invoices');
$check(user_can_open('clients.php'), 'default Sales still opens Clients');
$check(user_can_open('stock.php'), 'default Sales still opens Stock');

$asUser($booksDefault);
$check(user_can_open('dashboard.php') && desk_home() === 'dashboard.php', 'default Desk access still lands on Desk');
$check(user_can_open('sale.php'), 'default Desk access still opens the till');
$check(user_can_open('documents.php', 'quotation'), 'default Desk access still opens Quotations');

$asUser($invoiceOnly);
$check(desk_documents_href() === 'documents.php?kind=invoice', 'invoice staff open the invoices list');
$check(!user_can_open('sale.php'), 'Invoices without Sale till still cannot open the till');
$check(user_can_open('dashboard.php'), 'Invoices-only staff still open Desk');
$check(user_can_open('documents.php', 'invoice'), 'Invoices-only staff still open Invoices');

$saleStock = ['id' => 7, 'role' => 'member', 'access' => 'sales', 'features' => '["sale","stock","clients"]', 'status' => 'live'];
$asUser($saleStock);
$check(user_can_open('sale.php'), 'sale, stock and clients without invoices still opens the till');
$check(user_can_open('dashboard.php'), 'sale, stock and clients can still open Desk');
$check(desk_documents_href() === '', 'sale, stock and clients have no document list to open');
$check(!user_can_open('activities.php'), 'sale, stock and clients cannot open Activities');

$asUser($admin);
$check(desk_documents_href() === 'documents.php?kind=invoice', 'desk admin documents list stays invoices');
$check(!user_is_till_only(), 'desk admin is not till-only');
$check(user_can_open('dashboard.php') && desk_home() === 'dashboard.php', 'desk admin still lands on Desk');
$check(user_can_open('sale.php'), 'desk admin still opens the till');
$check(user_can_open('settings.php'), 'desk admin still opens Settings');
$check(user_can_open('reports.php'), 'desk admin still opens Reports');

echo $fail === 0 ? "\nAll till-only access checks passed.\n" : "\n{$fail} check(s) FAILED.\n";
exit($fail === 0 ? 0 : 1);
