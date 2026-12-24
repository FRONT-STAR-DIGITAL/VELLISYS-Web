<?php
declare(strict_types=1);

function current_user(): ?array
{
    if (!empty($GLOBALS['folio_user_override']) && is_array($GLOBALS['folio_user_override'])) {
        return $GLOBALS['folio_user_override'];
    }
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    static $cachedId = 0;
    static $cachedUser = false;
    $id = (int) $_SESSION['user_id'];
    if ($cachedUser !== false && $cachedId === $id) {
        return $cachedUser;
    }
    try {
        $user = db_one('SELECT * FROM users WHERE id = ?', 'i', [$id]);
    } catch (Throwable $e) {
        $cachedId = $id;
        $cachedUser = null;
        return null;
    }
    if (!$user) {
        $cachedId = $id;
        $cachedUser = null;
        return null;
    }
    $user['job_title'] = (string) ($user['job_title'] ?? '');
    $user['access'] = (string) ($user['access'] ?? (($user['role'] ?? '') === 'admin' ? 'admin' : 'books'));
    $user['role'] = (string) ($user['role'] ?? 'member');
    $user['status'] = (string) ($user['status'] ?? 'live');
    $user['branch_id'] = isset($user['branch_id']) && (int) $user['branch_id'] > 0 ? (int) $user['branch_id'] : null;
    if (($user['role'] ?? '') !== 'platform' && ($user['status'] ?? 'live') === 'suspended') {
        unset($_SESSION['user_id'], $_SESSION['company_id'], $_SESSION['role'], $_SESSION['acting_company_id']);
        if (function_exists('clear_remember_cookies')) {
            clear_remember_cookies();
        }
        $cachedId = $id;
        $cachedUser = null;
        return null;
    }
    $cachedId = $id;
    $cachedUser = $user;
    return $user;
}

function require_login(): array
{
    $user = current_user();
    if (!$user) {
        redirect('login.php');
    }
    return $user;
}

/**
 * Super admin may open any desk (including expired tests / subscriptions) to see what happened.
 * Company users and sales agents are never exempt.
 */
function platform_expiry_bypass(): bool
{
    if (function_exists('is_acting_admin') && is_acting_admin()) {
        return true;
    }
    if (function_exists('sales_demo_active') && sales_demo_active()
        && (string) ($_SESSION['sales_demo_return']['role'] ?? '') === 'platform') {
        return true;
    }
    return false;
}

function require_member(): array
{
    $user = require_login();
    if (($user['role'] ?? '') === 'sales_agent') {
        redirect(function_exists('sales_home') ? sales_home() : 'sales_home.php');
    }
    if (($user['role'] ?? '') === 'platform') {
        $acting = (int) ($_SESSION['acting_company_id'] ?? 0);
        if ($acting <= 0 && !(function_exists('sales_demo_active') && sales_demo_active())) {
            redirect(platform_home());
        }
        if ($acting > 0) {
            $_SESSION['company_id'] = $acting;
        }
    }
    $cid = (int) ($_SESSION['company_id'] ?? ($user['company_id'] ?? 0));
    if (($user['role'] ?? '') !== 'platform' && $cid > 0) {
        $co = db_one(
            'SELECT testing_mode, testing_expires_at, status, expires_at, paid_from, fee_amount, fee_paid FROM companies WHERE id = ?',
            'i',
            [$cid]
        );
        // Expired testing / paid term: keep the login and show the subscribe gate
        // on the desk. Sales demos still leave so agents are not stuck on a dead desk.
        if ($co && function_exists('company_access_expired') && company_access_expired($co) && !platform_expiry_bypass()) {
            if (function_exists('sms_expired_check_later')) {
                sms_expired_check_later($cid);
            }
            if (function_exists('sales_demo_active') && sales_demo_active() && function_exists('sales_demo_leave')) {
                sales_demo_leave();
                $msg = (function_exists('company_is_testing') && company_is_testing($co))
                    ? 'That testing desk has ended.'
                    : 'Account expired. Please pay some money to login.';
                flash($msg, 'err');
                redirect(function_exists('sales_home') ? sales_home() : 'sales_home.php');
            }
        }
    }
    return $user;
}

function is_acting_admin(): bool
{
    return is_platform() && (int) ($_SESSION['acting_company_id'] ?? 0) > 0;
}

function require_platform(): array
{
    $user = require_login();
    if (($user['role'] ?? '') !== 'platform') {
        if (($user['role'] ?? '') === 'sales_agent') {
            redirect(function_exists('sales_home') ? sales_home() : 'sales_home.php');
        }
        redirect('dashboard.php');
    }
    if (function_exists('sms_expired_sweep_later')) {
        sms_expired_sweep_later();
    }
    return $user;
}

function is_desk_admin(?array $user = null): bool
{
    $user = $user ?? current_user();
    if (!$user) {
        return false;
    }
    if (($user['role'] ?? '') === 'platform') {
        return true;
    }
    return ($user['role'] ?? '') === 'admin';
}

function require_desk_admin(): array
{
    $user = require_member();
    if (!is_desk_admin($user)) {
        flash('Only the company admin can open that page.', 'err');
        redirect(function_exists('desk_home') ? desk_home($user) : 'dashboard.php');
    }
    return $user;
}

function user_access(?array $user = null): string
{
    $user = $user ?? current_user();
    if (!$user) {
        return 'books';
    }
    if (is_desk_admin($user)) {
        return 'admin';
    }
    $access = (string) ($user['access'] ?? 'books');
    return $access === 'sales' ? 'sales' : 'books';
}

function desk_staff_access_levels(): array
{
    return [
        'books' => [
            'label' => 'Desk',
            'hint' => 'Documents, stock, clients and email. No reports, profit, settings, branches or activities.',
        ],
        'sales' => [
            'label' => 'Sales',
            'hint' => 'Sale till, quotations, invoices, receipts, purchases, clients and email. No reports or admin pages.',
        ],
    ];
}

function desk_feature_catalog(): array
{
    return [
        'sale' => 'Sale till',
        'stock' => 'Stock',
        'purchases' => 'Purchases / restock',
        'quotation' => 'Quotations',
        'invoice' => 'Invoices',
        'receipt' => 'Receipts',
        'expense' => 'Expenses',
        'delivery' => 'Delivery notes',
        'letter' => 'Letters',
        'custom' => 'Custom documents',
        'clients' => 'Clients',
        'debtors' => 'Debtors',
        'creditors' => 'Creditors',
        'email' => 'Email',
        'edit_documents' => 'Editing documents',
        'delete_documents' => 'Deleting documents',
        'delete_stock' => 'Deleting products',
        'backdate_documents' => 'Creating backdated documents',
        'sms' => 'Send SMS',
        'records_view' => 'Records - view',
        'records_create' => 'Records - add',
        'records_edit' => 'Records - edit',
        'records_delete' => 'Records - delete',
        'records_export' => 'Records - download Excel / PDF',
    ];
}

function desk_feature_defaults(string $access): array
{
    if ($access === 'sales') {
        return ['sale', 'stock', 'purchases', 'quotation', 'invoice', 'receipt', 'clients', 'debtors', 'email', 'records_view', 'records_create', 'records_edit'];
    }
    // SMS, deleting and downloading records are opt-in for staff; company admins always have them.
    return array_values(array_diff(array_keys(desk_feature_catalog()), ['sms', 'records_delete', 'records_export']));
}

function parse_user_features(mixed $raw, string $access = 'books'): array
{
    $allowed = array_keys(desk_feature_catalog());
    $fromStore = is_string($raw);
    $decoded = $raw;
    if ($fromStore && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
    }
    if (!is_array($decoded)) {
        return desk_feature_defaults($access === 'sales' ? 'sales' : 'books');
    }
    $out = [];
    foreach ($decoded as $key) {
        $key = (string) $key;
        if (in_array($key, $allowed, true)) {
            $out[] = $key;
        }
    }
    $out = array_values(array_unique($out));
    if ($access !== 'sales' && in_array('stock', $out, true) && !in_array('delete_stock', $out, true)) {
        // Ignore later opt-in keys (e.g. sms) when detecting “had every legacy feature”.
        $legacy = array_values(array_diff($allowed, ['delete_stock', 'sms', 'records_view', 'records_create', 'records_edit', 'records_delete', 'records_export']));
        if (array_diff($legacy, $out) === []) {
            $out[] = 'delete_stock';
        }
    }
    return $out;
}

function posted_user_features(string $access): array
{
    $posted = $_POST['features'] ?? null;
    if (!is_array($posted)) {
        if (isset($_POST['features_posted'])) {
            return [];
        }
        return desk_feature_defaults($access);
    }
    return parse_user_features($posted, $access);
}

function user_features(?array $user = null): array
{
    $user = $user ?? current_user();
    if (!$user) {
        return [];
    }
    if (is_desk_admin($user)) {
        return array_keys(desk_feature_catalog());
    }
    $access = ((string) ($user['access'] ?? 'books')) === 'sales' ? 'sales' : 'books';
    return parse_user_features($user['features'] ?? '', $access);
}

function user_can_feature(string $key, ?array $user = null): bool
{
    if (is_desk_admin($user)) {
        return true;
    }
    return in_array($key, user_features($user), true);
}

/**
 * Staff whose only desk page is the Sale till.
 * Extra document ticks (edit, delete, backdate) do not add another page.
 */
function user_is_till_only(?array $user = null): bool
{
    $user = $user ?? current_user();
    if (!$user || is_desk_admin($user)) {
        return false;
    }
    if (!function_exists('company_stock_enabled') || !company_stock_enabled()) {
        return false;
    }
    if (!user_can_feature('sale', $user)) {
        return false;
    }
    $ignore = ['sale', 'edit_documents', 'delete_documents', 'delete_stock', 'backdate_documents'];
    foreach (user_features($user) as $key) {
        if (!in_array((string) $key, $ignore, true)) {
            return false;
        }
    }
    return true;
}

/** Documents list this login can open, or empty when none of the lists are allowed. */
function desk_documents_href(?array $user = null): string
{
    if (!function_exists('user_can_open')) {
        return 'documents.php';
    }
    foreach (['invoice', 'receipt', 'quotation', 'expense', 'delivery', 'letter', 'custom'] as $kind) {
        if (user_can_open('documents.php', $kind)) {
            return 'documents.php?kind=' . $kind;
        }
    }
    return '';
}

/** First desk page this login can actually open. */
function desk_home(?array $user = null): string
{
    if (function_exists('company_records_only') && company_records_only()) {
        if (function_exists('user_can_records') && user_can_records('view', $user)) {
            return 'records.php';
        }
    }
    if (!function_exists('user_can_open') || user_can_open('dashboard.php')) {
        return 'dashboard.php';
    }
    $pages = [
        ['sale.php', ''],
        ['stock.php', ''],
        ['purchases.php', ''],
        ['documents.php', 'quotation'],
        ['documents.php', 'invoice'],
        ['documents.php', 'receipt'],
        ['documents.php', 'expense'],
        ['documents.php', 'delivery'],
        ['documents.php', 'letter'],
        ['documents.php', 'custom'],
        ['clients.php', ''],
        ['debtors.php', ''],
        ['creditors.php', ''],
        ['desk_mail.php', ''],
        ['records.php', ''],
        ['company_sms.php', ''],
        ['tutorials.php', ''],
        ['help.php', ''],
        ['feedback.php', ''],
    ];
    foreach ($pages as [$script, $kind]) {
        if (user_can_open($script, $kind)) {
            return $kind !== '' ? ($script . '?kind=' . $kind) : $script;
        }
    }
    return 'help.php';
}

function user_can_see_profit(?array $user = null): bool
{
    return is_desk_admin($user);
}

function user_can_edit_documents(?array $user = null): bool
{
    return is_desk_admin($user) || user_can_feature('edit_documents', $user);
}

function user_can_delete_documents(?array $user = null): bool
{
    return is_desk_admin($user) || user_can_feature('delete_documents', $user);
}

function user_can_delete_stock(?array $user = null): bool
{
    if (function_exists('company_stock_enabled') && !company_stock_enabled()) {
        return false;
    }
    return is_desk_admin($user) || user_can_feature('delete_stock', $user);
}

function user_can_backdate_documents(?array $user = null): bool
{
    return is_desk_admin($user) || user_can_feature('backdate_documents', $user);
}

function user_can_send_sms(?array $user = null): bool
{
    return is_desk_admin($user) || user_can_feature('sms', $user);
}

function login_fail_reason(?string $set = null): string
{
    static $reason = '';
    if ($set !== null) {
        $reason = $set;
    }
    return $reason;
}

function user_is_suspended(?array $user = null): bool
{
    $user = $user ?? current_user();
    return $user && (($user['status'] ?? 'live') === 'suspended');
}

function render_desk_feature_checks(array $selected, string $name = 'features[]', ?array $company = null): void
{
    $stockOn = function_exists('company_stock_enabled') && company_stock_enabled($company);
    ?>
    <input type="hidden" name="features_posted" value="1">
    <div class="feature-checks">
      <?php foreach (desk_feature_catalog() as $key => $label): ?>
        <?php if (in_array($key, ['sale', 'stock', 'purchases', 'delete_stock'], true) && !$stockOn) { continue; } ?>
        <?php if (str_starts_with($key, 'records_') && !(function_exists('company_records_enabled') && company_records_enabled($company))) { continue; } ?>
        <label class="check">
          <input type="checkbox" name="<?= h($name) ?>" value="<?= h($key) ?>" <?= in_array($key, $selected, true) ? 'checked' : '' ?>>
          <?= h($label) ?>
        </label>
      <?php endforeach; ?>
    </div>
    <?php
}

function user_allowed_kinds(?array $user = null): ?array
{
    if (is_desk_admin($user)) {
        return null;
    }
    $kinds = [];
    foreach (['quotation', 'invoice', 'receipt', 'expense', 'delivery', 'letter', 'custom', 'refund', 'return_note'] as $kind) {
        if (user_can_kind($kind, $user)) {
            $kinds[] = $kind;
        }
    }
    return $kinds;
}

function user_can_kind(string $kind, ?array $user = null): bool
{
    if (!company_allows_kind($kind) && $kind !== 'expense') {
        return false;
    }
    if (is_desk_admin($user)) {
        return true;
    }
    if (in_array($kind, ['refund', 'return_note'], true)) {
        return false;
    }
    if (isset(desk_feature_catalog()[$kind])) {
        return user_can_feature($kind, $user);
    }
    return user_access($user) === 'books';
}

/**
 * Same permission check the HTML pages get from layout_start(), for endpoints that never render a layout
 * (downloads, PDFs, exports, JSON). $as: page (flash + back to the desk), json or text (plain 403).
 */
function require_endpoint_access(string $script, string $kind = '', string $as = 'page'): void
{
    if (!function_exists('user_can_open') || user_can_open($script, $kind)) {
        return;
    }
    if (function_exists('security_log')) {
        security_log('access_denied', 'script=' . basename($script) . ($kind !== '' ? ' kind=' . $kind : ''));
    }
    if ($as === 'json') {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Your login cannot open that.']);
        exit;
    }
    if ($as === 'text') {
        http_response_code(403);
        exit('Your login cannot open that.');
    }
    flash('Your login cannot open that page.', 'err');
    redirect(function_exists('desk_home') ? desk_home() : 'dashboard.php');
}

function user_can_open(string $script, string $kind = ''): bool
{
    $script = basename($script);
    if (function_exists('company_records_only') && company_records_only() && !records_only_allows($script)) {
        return false;
    }
    $plannerScripts = ['planner.php', 'planner_notes.php', 'planner_goals.php', 'planner_budget.php', 'planner_calendar.php'];
    if (in_array($script, $plannerScripts, true)) {
        return company_planner_enabled() && is_desk_admin();
    }
    if ($script === 'branches.php') {
        return company_branches_enabled() && is_desk_admin();
    }
    if ($script === 'notify_action.php') {
        // Any portal login may dismiss their own bell items.
        return true;
    }
    if (in_array($script, ['records.php', 'records_export.php'], true)) {
        if (!function_exists('user_can_records')) {
            return false;
        }
        return $script === 'records_export.php' ? user_can_records('export') : user_can_records('view');
    }
    if ($script === 'activities.php') {
        return is_desk_admin();
    }
    $pnlScripts = ['pnl.php', 'pnl_entries.php', 'pnl_savings.php', 'pnl_banking.php'];
    if (in_array($script, $pnlScripts, true)) {
        return company_pnl_enabled() && is_desk_admin();
    }
    if (in_array($script, ['search.php', 'search_api.php'], true)) {
        return true;
    }
    if (in_array($script, ['stock.php', 'sale.php', 'stock_search.php', 'purchases.php'], true)) {
        if (!company_stock_enabled()) {
            return false;
        }
        if ($script === 'sale.php') {
            // Till sales save as receipts. Sale till does not need Invoices or Receipts ticked.
            return user_can_feature('sale');
        }
        if ($script === 'stock_search.php') {
            return user_can_feature('stock') || user_can_feature('sale');
        }
        if ($script === 'purchases.php') {
            return user_can_feature('purchases');
        }
        return user_can_feature('stock');
    }
    // Credit module gates everyone (including desk admins) before the admin bypass.
    if (in_array($script, ['debtors.php', 'creditors.php'], true)) {
        if (function_exists('company_has_module') && !company_has_module('credit')) {
            return false;
        }
        if (is_desk_admin()) {
            return true;
        }
        return $script === 'debtors.php'
            ? user_can_feature('debtors')
            : user_can_feature('creditors');
    }
    if (is_desk_admin()) {
        return true;
    }
    if ($script === 'dashboard.php') {
        return !user_is_till_only();
    }
    $adminOnly = ['settings.php', 'reports.php', 'branding.php'];
    if (in_array($script, $adminOnly, true)) {
        return false;
    }
    $kindScripts = ['documents.php', 'document_new.php', 'document_view.php', 'document_email.php', 'document_action.php', 'document_download.php', 'document_pdf.php', 'document_sheet.php', 'document_api.php'];
    if (in_array($script, $kindScripts, true)) {
        $tillReceipt = $kind === 'receipt'
            && user_can_feature('sale')
            && function_exists('company_stock_enabled')
            && company_stock_enabled()
            && in_array($script, ['document_view.php', 'document_download.php', 'document_pdf.php', 'document_sheet.php'], true);
        if ($tillReceipt) {
            return true;
        }
        if ($kind === '') {
            return !user_is_till_only();
        }
        return user_can_kind($kind);
    }
    if ($script === 'letter_docx.php') {
        return user_can_kind('letter');
    }
    if ($script === 'export.php') {
        return $kind === '' || user_can_kind($kind);
    }
    if (in_array($script, ['clients.php', 'client_view.php', 'client_edit.php', 'client_action.php'], true)) {
        return user_can_feature('clients');
    }
    if ($script === 'desk_mail.php') {
        return user_can_feature('email');
    }
    if (in_array($script, ['company_sms.php', 'company_sms_buy.php'], true)) {
        // Buy stays company-admin only (they already returned true above).
        if ($script === 'company_sms_buy.php') {
            return false;
        }
        return user_can_feature('sms');
    }
    return true;
}

function attempt_login(string $email, string $password): bool
{
    login_fail_reason('');
    $user = db_one('SELECT * FROM users WHERE email = ?', 's', [strtolower($email)]);
    if (!$user || !password_verify($password, $user['password_hash'])) {
        return false;
    }
    if (($user['role'] ?? '') !== 'platform' && (($user['status'] ?? 'live') === 'suspended')) {
        login_fail_reason('This login is suspended. Ask your company admin to restore it.');
        return false;
    }
    $cid = (int) ($user['company_id'] ?? 0);
    if (($user['role'] ?? '') !== 'platform' && $cid > 0) {
        $co = db_one(
            'SELECT status, testing_mode, testing_expires_at, expires_at, paid_from, fee_amount, fee_paid FROM companies WHERE id = ?',
            'i',
            [$cid]
        );
        if ($co && (($co['status'] ?? '') === 'suspended')) {
            login_fail_reason('This company desk is suspended. Contact Vellisys.');
            return false;
        }
        // Expired desks may still sign in - the subscribe / 2-day gate appears after login.
    }
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['company_id'] = $cid;
    $_SESSION['role'] = $user['role'] ?? 'member';
    if (function_exists('touch_user_seen')) {
        touch_user_seen((int) $user['id'], true);
    }
    return true;
}

/** Remember-me marker cookie (separate from the PHP session id). */
function remember_cookie_name(): string
{
    return 'vellisys_rm';
}

function session_is_platform(): bool
{
    return (string) ($_SESSION['role'] ?? '') === 'platform';
}

/** Cookie lifetime - until Sign out (no idle cut-off). */
function remember_lifetime_seconds(): int
{
    if (function_exists('folio_session_persist_seconds')) {
        return folio_session_persist_seconds();
    }
    return defined('REMEMBER_LIFETIME_SECONDS')
        ? (int) REMEMBER_LIFETIME_SECONDS
        : (60 * 60 * 24 * 365 * 10);
}

function platform_lifetime_seconds(): int
{
    return remember_lifetime_seconds();
}

function session_cookie_seconds(): int
{
    return remember_lifetime_seconds();
}

function active_session_lifetime_seconds(): int
{
    return remember_lifetime_seconds();
}

function remember_requested(): bool
{
    // Every signed-in user stays signed in until they click Sign out.
    return true;
}

function folio_session_cookie_options(int $expires): array
{
    return [
        'expires' => $expires,
        'path' => '/',
        'secure' => function_exists('folio_request_is_https') && folio_request_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ];
}

/**
 * Slide session + remember + durable auth cookies.
 * Never call session_set_cookie_params() here - the session is already active
 * (started in bootstrap). Doing so emits a warning, which sends output, which
 * blocks Set-Cookie and logs everyone out on the next navigation/app switch.
 */
function folio_emit_session_cookies(int $lifetime, bool $remember = true): void
{
    if (headers_sent()) {
        return;
    }
    $lifetime = max(3600, $lifetime);
    $expires = time() + $lifetime;
    @ini_set('session.gc_maxlifetime', (string) $lifetime);
    @ini_set('session.cookie_lifetime', (string) $lifetime);
    $opts = folio_session_cookie_options($expires);
    setcookie(remember_cookie_name(), '1', $opts);
    $sid = session_id();
    if ($sid !== '') {
        setcookie(session_name(), $sid, $opts);
    }
    $uid = (int) ($_SESSION['user_id'] ?? 0);
    if ($uid > 0 && function_exists('folio_auth_cookie_set')) {
        folio_auth_cookie_set($uid);
    }
}

function expire_active_session(): void
{
    $_SESSION = [];
    clear_remember_cookies();
}

/** @deprecated Use expire_active_session() */
function expire_remembered_session(): void
{
    expire_active_session();
}

function remember_login(bool $remember = true): void
{
    // Ignore the checkbox - stay signed in until Sign out (VPS-safe).
    $_SESSION['remember'] = 1;
    $_SESSION['last_activity'] = time();
    folio_emit_session_cookies(active_session_lifetime_seconds(), true);
}

/**
 * Keep every logged-in portal alive. No idle expiry - only Sign out clears login.
 * Never uses a browser-session cookie (lifetime 0) - those die on mobile.
 */
function refresh_remembered_session(): void
{
    if (empty($_SESSION['user_id'])) {
        return;
    }
    $_SESSION['remember'] = 1;
    $_SESSION['last_activity'] = time();
    if (headers_sent()) {
        return;
    }
    // Re-emit cookies at most once every 10 minutes to avoid Set-Cookie storms.
    $now = time();
    $lastEmit = (int) ($_SESSION['cookie_emit_at'] ?? 0);
    if ($lastEmit > 0 && ($now - $lastEmit) < 600) {
        return;
    }
    $_SESSION['cookie_emit_at'] = $now;
    folio_emit_session_cookies(active_session_lifetime_seconds(), true);
}

function clear_remember_cookies(): void
{
    if (headers_sent()) {
        return;
    }
    $opts = folio_session_cookie_options(time() - 3600);
    setcookie(remember_cookie_name(), '', $opts);
    setcookie(session_name(), '', $opts);
    if (function_exists('folio_auth_cookie_clear')) {
        folio_auth_cookie_clear();
    }
}
