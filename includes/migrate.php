<?php
declare(strict_types=1);

function db_has_column(mysqli $db, string $table, string $column, bool $refresh = false): bool
{
    static $cache = [];
    static $diskLoaded = false;
    $key = $table . '.' . $column;
    if ($refresh) {
        unset($cache[$key]);
    }
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    // Cross-request bag under storage/cache - avoids repeating SHOW COLUMNS after warm schema.
    if (!$diskLoaded && !$refresh && function_exists('folio_cache_dir')) {
        $diskLoaded = true;
        $bagFile = folio_cache_dir() . '/columns-' . (function_exists('folio_schema_stamp') ? folio_schema_stamp() : '0') . '.json';
        if (is_file($bagFile)) {
            $decoded = json_decode((string) @file_get_contents($bagFile), true);
            if (is_array($decoded)) {
                foreach ($decoded as $k => $v) {
                    if (is_string($k) && !array_key_exists($k, $cache)) {
                        $cache[$k] = (bool) $v;
                    }
                }
                if (array_key_exists($key, $cache)) {
                    return $cache[$key];
                }
            }
        }
    }
    $t = $db->real_escape_string($table);
    $c = $db->real_escape_string($column);
    try {
        $row = @$db->query("SHOW COLUMNS FROM `$t` LIKE '$c'");
        $cache[$key] = $row && $row->num_rows > 0;
    } catch (Throwable $e) {
        $cache[$key] = false;
    }
    if (function_exists('folio_cache_dir')) {
        $bagFile = folio_cache_dir() . '/columns-' . (function_exists('folio_schema_stamp') ? folio_schema_stamp() : '0') . '.json';
        $disk = [];
        if (is_file($bagFile)) {
            $decoded = json_decode((string) @file_get_contents($bagFile), true);
            if (is_array($decoded)) {
                $disk = $decoded;
            }
        }
        $disk[$key] = $cache[$key];
        @file_put_contents($bagFile, json_encode($disk), LOCK_EX);
    }
    return $cache[$key];
}

/** Bump when folio_ensure_* / migrate paths change so one request re-runs schema ensures after deploy. */
function folio_schema_stamp(): string
{
    return '99';
}

/**
 * Platform desk presence history for Reports graphs:
 * first open of the day per person, plus throttled active heartbeats.
 */
function folio_ensure_desk_presence_log(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    @$db->query("CREATE TABLE IF NOT EXISTS desk_presence_log (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      user_id INT UNSIGNED NOT NULL DEFAULT 0,
      company_id INT UNSIGNED NOT NULL DEFAULT 0,
      event VARCHAR(12) NOT NULL DEFAULT 'active',
      occurred_at DATETIME NOT NULL,
      KEY desk_presence_occurred (occurred_at),
      KEY desk_presence_event_occurred (event, occurred_at),
      KEY desk_presence_user_occurred (user_id, occurred_at),
      KEY desk_presence_company_occurred (company_id, occurred_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Wholesale price list: stock.wholesale_price + parties.price_list (module-gated). */
function folio_ensure_wholesale_prices(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    if (!db_has_column($db, 'stock_items', 'wholesale_price')) {
        @$db->query('ALTER TABLE stock_items ADD COLUMN wholesale_price DECIMAL(14,2) NULL');
        db_has_column($db, 'stock_items', 'wholesale_price', true);
    }
    if (!db_has_column($db, 'parties', 'price_list')) {
        @$db->query("ALTER TABLE parties ADD COLUMN price_list VARCHAR(20) NOT NULL DEFAULT 'retail'");
        db_has_column($db, 'parties', 'price_list', true);
    }
}

/** Per-company SMS credits on the shared EgoSMS pool (manual desk send only). */
/**
 * Account-expired SMS: which expiry was notified (sms_expired_for), when it was
 * delivered, and the last attempt (failed sends retry after a cool-down).
 */
function folio_ensure_sms_expired_notice(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    $cols = [
        'sms_expired_for' => 'VARCHAR(40) NULL',
        'sms_expired_sent_at' => 'DATETIME NULL',
        'sms_expired_tried_at' => 'DATETIME NULL',
    ];
    foreach ($cols as $col => $def) {
        if (!db_has_column($db, 'companies', $col)) {
            @$db->query('ALTER TABLE companies ADD COLUMN ' . $col . ' ' . $def);
            db_has_column($db, 'companies', $col, true);
        }
    }
}

/** Once-per-expiry renewal invoice email (Pay with Pesapal link). */
function folio_ensure_renewal_invoice(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    $cols = [
        'renewal_invoice_for' => 'VARCHAR(40) NULL',
        'renewal_invoice_sent_at' => 'DATETIME NULL',
    ];
    foreach ($cols as $col => $def) {
        if (!db_has_column($db, 'companies', $col)) {
            @$db->query('ALTER TABLE companies ADD COLUMN ' . $col . ' ' . $def);
            db_has_column($db, 'companies', $col, true);
        }
    }
}

/**
 * EFRIS opt-in per desk. Default 0 - only super admin enables it.
 * Document FDN / verification columns live on documents (schema + ensure below).
 */
function folio_ensure_company_efris(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    if (!db_has_column($db, 'companies', 'efris_enabled')) {
        @$db->query('ALTER TABLE companies ADD COLUMN efris_enabled TINYINT(1) NOT NULL DEFAULT 0');
        db_has_column($db, 'companies', 'efris_enabled', true);
    }
    // Ensure document mark columns exist even on older DBs that predate schema.sql.
    $docsOk = @$db->query("SHOW TABLES LIKE 'documents'");
    if ($docsOk && $docsOk->num_rows > 0) {
        if (!db_has_column($db, 'documents', 'efris_fdn')) {
            @$db->query('ALTER TABLE documents ADD COLUMN efris_fdn VARCHAR(40) DEFAULT NULL');
            db_has_column($db, 'documents', 'efris_fdn', true);
        }
        if (!db_has_column($db, 'documents', 'efris_verification')) {
            @$db->query('ALTER TABLE documents ADD COLUMN efris_verification VARCHAR(16) DEFAULT NULL');
            db_has_column($db, 'documents', 'efris_verification', true);
        }
        if (!db_has_column($db, 'documents', 'efris_payload')) {
            @$db->query('ALTER TABLE documents ADD COLUMN efris_payload TEXT');
            db_has_column($db, 'documents', 'efris_payload', true);
        }
    }
}

function folio_ensure_company_sms_credits(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    if (!db_has_column($db, 'companies', 'sms_enabled')) {
        @$db->query('ALTER TABLE companies ADD COLUMN sms_enabled TINYINT(1) NOT NULL DEFAULT 0');
        db_has_column($db, 'companies', 'sms_enabled', true);
    }
    if (!db_has_column($db, 'companies', 'sms_credits')) {
        @$db->query('ALTER TABLE companies ADD COLUMN sms_credits INT UNSIGNED NOT NULL DEFAULT 0');
        db_has_column($db, 'companies', 'sms_credits', true);
    }
    @$db->query("CREATE TABLE IF NOT EXISTS company_sms_log (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NOT NULL DEFAULT 0,
      party_id INT UNSIGNED NOT NULL DEFAULT 0,
      document_id INT UNSIGNED NOT NULL DEFAULT 0,
      user_id INT UNSIGNED NOT NULL DEFAULT 0,
      kind VARCHAR(40) NOT NULL DEFAULT '',
      phone VARCHAR(40) NOT NULL DEFAULT '',
      body VARCHAR(200) NOT NULL DEFAULT '',
      status VARCHAR(20) NOT NULL DEFAULT '',
      error VARCHAR(190) NOT NULL DEFAULT '',
      created_at DATETIME NOT NULL,
      KEY company_sms_log_created (created_at),
      KEY company_sms_log_company (company_id),
      KEY company_sms_log_party (party_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    @$db->query("CREATE TABLE IF NOT EXISTS company_sms_orders (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      public_id VARCHAR(32) NOT NULL,
      merchant_ref VARCHAR(64) NOT NULL,
      company_id INT UNSIGNED NOT NULL DEFAULT 0,
      user_id INT UNSIGNED NOT NULL DEFAULT 0,
      qty INT UNSIGNED NOT NULL DEFAULT 0,
      unit_price INT UNSIGNED NOT NULL DEFAULT 45,
      amount_ugx DECIMAL(12,2) NOT NULL DEFAULT 0,
      method VARCHAR(20) NOT NULL DEFAULT 'pesapal',
      status VARCHAR(20) NOT NULL DEFAULT 'pending',
      pesapal_tracking VARCHAR(100) NOT NULL DEFAULT '',
      pesapal_redirect VARCHAR(500) NOT NULL DEFAULT '',
      last_error VARCHAR(255) NOT NULL DEFAULT '',
      confirmed_by INT UNSIGNED NOT NULL DEFAULT 0,
      paid_at DATETIME NULL,
      note VARCHAR(255) NOT NULL DEFAULT '',
      created_at DATETIME NOT NULL,
      updated_at DATETIME NOT NULL,
      UNIQUE KEY company_sms_orders_public (public_id),
      UNIQUE KEY company_sms_orders_ref (merchant_ref),
      KEY company_sms_orders_company (company_id),
      KEY company_sms_orders_status (status),
      KEY company_sms_orders_tracking (pesapal_tracking)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    folio_ensure_company_sms_schedules($db);
    folio_ensure_company_sms_templates($db);
}

/**
 * Records module: plain custom-column record keeping (off by default per company).
 * companies.records_enabled / records_only, company_record_fields (columns), company_records (rows).
 */
function folio_ensure_company_records(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    foreach (['records_enabled', 'records_only'] as $col) {
        if (!db_has_column($db, 'companies', $col)) {
            @$db->query('ALTER TABLE companies ADD COLUMN ' . $col . ' TINYINT(1) NOT NULL DEFAULT 0');
            db_has_column($db, 'companies', $col, true);
        }
    }
    @$db->query("CREATE TABLE IF NOT EXISTS company_record_fields (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NOT NULL DEFAULT 0,
      field_key VARCHAR(24) NOT NULL DEFAULT '',
      label VARCHAR(80) NOT NULL DEFAULT '',
      type VARCHAR(20) NOT NULL DEFAULT 'text',
      options TEXT NULL,
      required TINYINT(1) NOT NULL DEFAULT 0,
      sort_order INT NOT NULL DEFAULT 0,
      status VARCHAR(12) NOT NULL DEFAULT 'active',
      created_at DATETIME NOT NULL,
      updated_at DATETIME NOT NULL,
      UNIQUE KEY company_record_fields_key (company_id, field_key),
      KEY company_record_fields_company (company_id, sort_order)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    @$db->query("CREATE TABLE IF NOT EXISTS company_records (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NOT NULL DEFAULT 0,
      branch_id INT UNSIGNED NULL,
      data MEDIUMTEXT NULL,
      search_text TEXT NULL,
      created_by INT UNSIGNED NOT NULL DEFAULT 0,
      updated_by INT UNSIGNED NOT NULL DEFAULT 0,
      created_at DATETIME NOT NULL,
      updated_at DATETIME NOT NULL,
      KEY company_records_company (company_id, id),
      KEY company_records_branch (company_id, branch_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Per-invoice auto SMS reminders from Debtors → Send SMS. */
function folio_ensure_company_sms_schedules(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    @$db->query("CREATE TABLE IF NOT EXISTS company_sms_schedules (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NOT NULL DEFAULT 0,
      document_id INT UNSIGNED NOT NULL DEFAULT 0,
      party_id INT UNSIGNED NOT NULL DEFAULT 0,
      user_id INT UNSIGNED NOT NULL DEFAULT 0,
      cadence VARCHAR(20) NOT NULL DEFAULT 'every_7',
      max_sends TINYINT UNSIGNED NOT NULL DEFAULT 3,
      remaining TINYINT UNSIGNED NOT NULL DEFAULT 3,
      next_run_at DATETIME NOT NULL,
      status VARCHAR(20) NOT NULL DEFAULT 'active',
      last_claim_key VARCHAR(64) NOT NULL DEFAULT '',
      last_sent_at DATETIME NULL,
      pause_reason VARCHAR(80) NOT NULL DEFAULT '',
      created_at DATETIME NOT NULL,
      updated_at DATETIME NOT NULL,
      UNIQUE KEY company_sms_schedules_doc (company_id, document_id),
      KEY company_sms_schedules_run (status, next_run_at),
      KEY company_sms_schedules_company (company_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Optional one-shot body for Send later / first auto fire (then cleared).
    if (!db_has_column($db, 'company_sms_schedules', 'message_body', true)) {
        @$db->query("ALTER TABLE company_sms_schedules ADD COLUMN message_body VARCHAR(200) NOT NULL DEFAULT ''");
        // Re-check from SHOW COLUMNS - never force-cache true if ALTER failed.
        db_has_column($db, 'company_sms_schedules', 'message_body', true);
    }
}

/** Per-company editable client SMS templates (balance / overdue / payment / received). */
function folio_ensure_company_sms_templates(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    @$db->query("CREATE TABLE IF NOT EXISTS company_sms_templates (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NOT NULL DEFAULT 0,
      kind VARCHAR(40) NOT NULL DEFAULT '',
      body VARCHAR(200) NOT NULL DEFAULT '',
      updated_at DATETIME NOT NULL,
      UNIQUE KEY company_sms_templates_kind (company_id, kind),
      KEY company_sms_templates_company (company_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Company id on platform alerts so password-reset Open lands on that desk. */
function folio_ensure_platform_alert_company(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    @$db->query("CREATE TABLE IF NOT EXISTS platform_alerts (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      kind VARCHAR(40) NOT NULL DEFAULT 'alert',
      urgency VARCHAR(20) NOT NULL DEFAULT 'normal',
      title VARCHAR(190) NOT NULL DEFAULT '',
      meta VARCHAR(255) NOT NULL DEFAULT '',
      href VARCHAR(255) NOT NULL DEFAULT '',
      ref_email VARCHAR(190) NOT NULL DEFAULT '',
      company_id INT UNSIGNED NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY kind_created (kind, created_at),
      KEY urgency_created (urgency, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!db_has_column($db, 'platform_alerts', 'company_id')) {
        @$db->query('ALTER TABLE platform_alerts ADD COLUMN company_id INT UNSIGNED NULL');
        db_has_column($db, 'platform_alerts', 'company_id', true);
    }
}

/** One-time client 2-day expiry grace request (subscribe gate). */
function folio_ensure_expiry_grace(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    if (!db_has_column($db, 'companies', 'expiry_grace_at')) {
        @$db->query('ALTER TABLE companies ADD COLUMN expiry_grace_at DATETIME NULL');
        db_has_column($db, 'companies', 'expiry_grace_at', true);
    }
}

/** Desk self-renewal via Pesapal (purpose + days on website_orders). */
function folio_ensure_renewal_orders(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    if (!db_has_column($db, 'website_orders', 'purpose')) {
        @$db->query("ALTER TABLE website_orders ADD COLUMN purpose VARCHAR(20) NOT NULL DEFAULT 'checkout'");
        db_has_column($db, 'website_orders', 'purpose', true);
    }
    if (!db_has_column($db, 'website_orders', 'renew_days')) {
        @$db->query('ALTER TABLE website_orders ADD COLUMN renew_days INT UNSIGNED NOT NULL DEFAULT 0');
        db_has_column($db, 'website_orders', 'renew_days', true);
    }
    if (!db_has_column($db, 'website_orders', 'company_id')) {
        @$db->query('ALTER TABLE website_orders ADD COLUMN company_id INT UNSIGNED NULL');
        db_has_column($db, 'website_orders', 'company_id', true);
    }
}

/**
 * Fee payments activate time in proportion to amount paid / fee.
 * Adds remind tracking and rewrites expires_at for existing companies.
 */
function folio_ensure_fee_proportional_expiry(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    if (!db_has_column($db, 'companies', 'fee_remind_sent')) {
        @$db->query('ALTER TABLE companies ADD COLUMN fee_remind_sent VARCHAR(40) NULL');
        db_has_column($db, 'companies', 'fee_remind_sent', true);
    }
    if (!db_has_column($db, 'companies', 'sms_remind_sent')) {
        @$db->query('ALTER TABLE companies ADD COLUMN sms_remind_sent VARCHAR(40) NULL');
        db_has_column($db, 'companies', 'sms_remind_sent', true);
    }
    @$db->query("CREATE TABLE IF NOT EXISTS sms_log (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NOT NULL DEFAULT 0,
      kind VARCHAR(40) NOT NULL DEFAULT '',
      phone VARCHAR(40) NOT NULL DEFAULT '',
      body VARCHAR(200) NOT NULL DEFAULT '',
      status VARCHAR(20) NOT NULL DEFAULT '',
      error VARCHAR(190) NOT NULL DEFAULT '',
      created_at DATETIME NOT NULL,
      KEY sms_log_created (created_at),
      KEY sms_log_company (company_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    @$db->query("CREATE TABLE IF NOT EXISTS schema_meta (
      k VARCHAR(40) PRIMARY KEY,
      v VARCHAR(40) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $flag = @$db->query("SELECT v FROM schema_meta WHERE k='fee_prop_expiry_v1'");
    if ($flag && ($flag->fetch_assoc())) {
        return;
    }
    if (!function_exists('compute_fee_expiry_date')) {
        return;
    }
    $rows = @$db->query(
        "SELECT id, paid_term, paid_unit, paid_from, expires_at, fee_amount, fee_paid
         FROM companies
         WHERE COALESCE(testing_mode, 0) = 0
           AND paid_term IS NOT NULL AND paid_term > 0
           AND paid_from IS NOT NULL AND paid_from <> ''
           AND fee_amount IS NOT NULL AND fee_amount > 0"
    );
    if ($rows) {
        while ($c = $rows->fetch_assoc()) {
            $id = (int) ($c['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            $term = (float) ($c['paid_term'] ?? 0);
            $unit = normalize_paid_unit((string) ($c['paid_unit'] ?? 'months'));
            $from = substr((string) ($c['paid_from'] ?? ''), 0, 10);
            $feeAmount = (float) ($c['fee_amount'] ?? 0);
            $feePaid = (float) ($c['fee_paid'] ?? 0);
            $next = compute_fee_expiry_date($from, $term, $unit, $feeAmount, $feePaid);
            $prev = trim((string) ($c['expires_at'] ?? ''));
            if ($next === null) {
                if ($prev !== '') {
                    @$db->query('UPDATE companies SET expires_at=NULL, fee_remind_sent=NULL WHERE id=' . $id);
                }
                continue;
            }
            if ($prev === $next) {
                continue;
            }
            $esc = $db->real_escape_string($next);
            @$db->query("UPDATE companies SET expires_at='{$esc}', fee_remind_sent=NULL WHERE id={$id}");
        }
    }
    @$db->query("INSERT INTO schema_meta (k, v) VALUES ('fee_prop_expiry_v1', '1')
        ON DUPLICATE KEY UPDATE v=VALUES(v)");
}

/** Optional explicit desk modules JSON. Null/empty = infer from existing flags (no change for live desks). */
function folio_ensure_company_modules(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    if (!db_has_column($db, 'companies', 'company_modules')) {
        @$db->query('ALTER TABLE companies ADD COLUMN company_modules TEXT NULL');
        db_has_column($db, 'companies', 'company_modules', true);
    }
}

/** Per-kind document designs (quotation / invoice / receipt), falling back to branding.doc_template. */
function folio_ensure_kind_doc_templates(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    foreach (['doc_template_quotation', 'doc_template_invoice', 'doc_template_receipt'] as $col) {
        if (!db_has_column($db, 'branding', $col)) {
            @$db->query("ALTER TABLE branding ADD COLUMN {$col} VARCHAR(40) NULL");
            db_has_column($db, 'branding', $col, true);
        }
    }
}

/** Push public package prices when defaults change (DB rows already exist). */
function folio_ensure_landing_package_prices(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    $has = @$db->query("SHOW TABLES LIKE 'landing_packages'");
    if (!$has || $has->num_rows < 1) {
        return;
    }
    // Starter / Business / Pro (keys solo, studio, practice - and common display names).
    $prices = [
        'solo' => [200000.0, 250000.0],
        'studio' => [250000.0, 320000.0],
        'practice' => [300000.0, 400000.0],
    ];
    $byName = [
        'starter' => 'solo',
        'vellisys start' => 'solo',
        'vellisys starter' => 'solo',
        'start' => 'solo',
        'business' => 'studio',
        'vellisys business' => 'studio',
        'pro' => 'practice',
        'vellisys pro' => 'practice',
    ];
    try {
        $stmt = $db->prepare('UPDATE landing_packages SET price_ugx = ?, was_ugx = ? WHERE pkg_key = ?');
        if ($stmt) {
            foreach ($prices as $key => [$price, $was]) {
                $k = (string) $key;
                $p = (float) $price;
                $w = (float) $was;
                $stmt->bind_param('dds', $p, $w, $k);
                $stmt->execute();
            }
            $stmt->close();
        }
        $rows = @$db->query('SELECT id, pkg_key, name, price_ugx, was_ugx FROM landing_packages');
        if ($rows) {
            $up = $db->prepare('UPDATE landing_packages SET price_ugx = ?, was_ugx = ? WHERE id = ?');
            while ($up && ($row = $rows->fetch_assoc())) {
                $key = strtolower(trim((string) ($row['pkg_key'] ?? '')));
                $name = strtolower(trim((string) ($row['name'] ?? '')));
                $name = preg_replace('/\s+/', ' ', $name) ?? $name;
                $mapKey = $prices[$key] ?? null;
                if ($mapKey === null && isset($byName[$name])) {
                    $mapKey = $prices[$byName[$name]] ?? null;
                }
                if ($mapKey === null) {
                    foreach ($byName as $label => $pkgKey) {
                        if ($label !== '' && str_contains($name, $label)) {
                            $mapKey = $prices[$pkgKey] ?? null;
                            break;
                        }
                    }
                }
                if ($mapKey === null) {
                    continue;
                }
                [$price, $was] = $mapKey;
                if ((float) ($row['price_ugx'] ?? 0) === $price && (float) ($row['was_ugx'] ?? 0) === $was) {
                    continue;
                }
                $id = (int) $row['id'];
                $p = (float) $price;
                $w = (float) $was;
                $up->bind_param('ddi', $p, $w, $id);
                $up->execute();
            }
            if ($up) {
                $up->close();
            }
        }
    } catch (Throwable $e) {
        // Non-fatal: admin can still edit prices by hand.
    }
    if (function_exists('folio_cache_bust')) {
        folio_cache_bust();
    } elseif (function_exists('pricing_cache_clear')) {
        pricing_cache_clear();
    }
}

/** Branding phone used to be VARCHAR(40); multi-line / multi-number desks overflowed and fatals on save. */
function folio_ensure_branding_phone_wide(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    try {
        $row = @$db->query("SHOW COLUMNS FROM branding LIKE 'phone'");
        if (!$row || $row->num_rows < 1) {
            return;
        }
        $col = $row->fetch_assoc();
        $type = strtolower((string) ($col['Type'] ?? ''));
        if (preg_match('/varchar\((\d+)\)/', $type, $m) && (int) $m[1] >= 190) {
            return;
        }
        @$db->query("ALTER TABLE branding MODIFY phone VARCHAR(190) NOT NULL DEFAULT ''");
    } catch (Throwable $e) {
        // Keep desk usable if ALTER is blocked; app still truncates on write.
    }
}

/**
 * Creditors quick-add entries are a personal ledger - retag older "Amount owed"
 * bills so they stop counting as business expenses.
 */
function folio_ensure_personal_creditors(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    $cat = 'Personal creditor';
    @$db->query(
        "UPDATE documents d
         INNER JOIN document_items i ON i.document_id = d.id
         SET d.expense_category = '" . $db->real_escape_string($cat) . "'
         WHERE d.kind = 'expense'
           AND i.item_name = 'Amount owed'
           AND (d.expense_category IS NULL OR d.expense_category = '' OR d.expense_category = 'Other')"
    );
}

/** Supplier / expense payments - clears bills without creating receipts. */
function folio_ensure_document_payments(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    @$db->query("CREATE TABLE IF NOT EXISTS document_payments (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NOT NULL,
      document_id INT UNSIGNED NOT NULL,
      amount DECIMAL(16,2) NOT NULL DEFAULT 0,
      currency CHAR(3) NOT NULL DEFAULT 'UGX',
      payment_method VARCHAR(40) NULL,
      payment_ref VARCHAR(120) NULL,
      paid_on DATE NOT NULL,
      notes VARCHAR(500) NULL,
      created_by INT UNSIGNED NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY company_document (company_id, document_id),
      KEY document_id (document_id),
      KEY paid_on (paid_on)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/**
 * Testing desks get Pro addons at create time (sales.php).
 * Do not re-force plan or features here - super-admin edits must stick
 * (e.g. moving a trial desk onto Vellisys Start).
 */
function folio_ensure_testing_pro_addons(mysqli $db): void
{
    // Kept as a no-op hook so existing migrate call sites stay valid.
}

/**
 * Clear the seeded Ofagros logo path from every non-Ofagros desk so new/test
 * companies show initials until they upload their own mark.
 */
function folio_ensure_clear_ofagros_logo_leak(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    $flag = @$db->query("SELECT v FROM schema_meta WHERE k = 'clear_ofagros_logo_leak_v1'");
    if ($flag && ($row = $flag->fetch_assoc()) && (string) ($row['v'] ?? '') === '1') {
        return;
    }
    @$db->query(
        "UPDATE branding
         SET logo_path = ''
         WHERE (logo_path LIKE '%ofagros-logo.%' OR logo_path = 'assets/img/ofagros-logo.png' OR logo_path = 'assets/img/ofagros-logo.svg')
           AND LOWER(COALESCE(name, '')) NOT LIKE '%ofagros%'
           AND LOWER(COALESCE(email, '')) NOT LIKE '%ofagros%'"
    );
    @$db->query("REPLACE INTO schema_meta (k, v) VALUES ('clear_ofagros_logo_leak_v1', '1')");
}

/** Super-admin platform expenses (Vellisys operating costs). */
function folio_ensure_platform_expenses(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    @$db->query("CREATE TABLE IF NOT EXISTS platform_expenses (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      title VARCHAR(190) NOT NULL DEFAULT '',
      amount DECIMAL(14,2) NOT NULL DEFAULT 0,
      currency CHAR(3) NOT NULL DEFAULT 'USD',
      amount_usd DECIMAL(14,2) NOT NULL DEFAULT 0,
      occurred_on DATE NOT NULL,
      note VARCHAR(500) NOT NULL DEFAULT '',
      created_by INT UNSIGNED NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY occurred_on (occurred_on),
      KEY title (title)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Super-admin banking: savings deposits and withdrawals. */
function folio_ensure_platform_banking(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    @$db->query("CREATE TABLE IF NOT EXISTS platform_bank_moves (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      kind VARCHAR(20) NOT NULL DEFAULT 'save',
      amount DECIMAL(14,2) NOT NULL DEFAULT 0,
      currency CHAR(3) NOT NULL DEFAULT 'USD',
      amount_usd DECIMAL(14,2) NOT NULL DEFAULT 0,
      occurred_on DATE NOT NULL,
      note VARCHAR(500) NOT NULL DEFAULT '',
      created_by INT UNSIGNED NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY occurred_on (occurred_on),
      KEY kind (kind)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Trial desks: FirstWord@vellisys.com + Folio2026 (once per deploy via schema_meta). */
function folio_migrate_testing_logins_vellisys(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    @$db->query("CREATE TABLE IF NOT EXISTS schema_meta (
      k VARCHAR(40) PRIMARY KEY,
      v VARCHAR(40) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $flag = @$db->query("SELECT v FROM schema_meta WHERE k = 'testing_login_vellisys_v1'");
    if ($flag && ($r = $flag->fetch_assoc()) && (string) $r['v'] === '1') {
        return;
    }
    if (!function_exists('sales_testing_normalize_logins')) {
        $sales = dirname(__DIR__) . '/includes/sales.php';
        if (is_file($sales)) {
            require_once $sales;
        }
    }
    if (function_exists('sales_testing_normalize_logins')) {
        try {
            sales_testing_normalize_logins();
        } catch (Throwable $e) {
            // Leave flag unset so the next request can retry.
            return;
        }
    }
    @$db->query("REPLACE INTO schema_meta (k, v) VALUES ('testing_login_vellisys_v1', '1')");
}

/** Strip temporary desk login addresses off document letterheads. */
function folio_ensure_doc_email_not_login(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    @$db->query("CREATE TABLE IF NOT EXISTS schema_meta (
      k VARCHAR(40) PRIMARY KEY,
      v VARCHAR(40) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $flag = @$db->query("SELECT v FROM schema_meta WHERE k = 'doc_email_sep_v1'");
    if ($flag && ($r = $flag->fetch_assoc()) && (string) $r['v'] === '1') {
        return;
    }
    // Sales onboard used @onboard.vellisys.ug as both login and branding email.
    @$db->query("UPDATE branding SET email = '' WHERE email LIKE '%@onboard.vellisys.ug'");
    @$db->query("REPLACE INTO schema_meta (k, v) VALUES ('doc_email_sep_v1', '1')");
}

function folio_ensure_php_sessions(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    @$db->query("CREATE TABLE IF NOT EXISTS php_sessions (
        id VARCHAR(128) NOT NULL PRIMARY KEY,
        data MEDIUMBLOB NOT NULL,
        expires_at INT UNSIGNED NOT NULL,
        KEY idx_php_sessions_expires (expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function folio_schema_ready_file(): string
{
    $dir = function_exists('folio_cache_dir') ? folio_cache_dir() : (rtrim(sys_get_temp_dir(), '/\\') . '/vellisys-cache');
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir . '/schema-' . folio_schema_stamp() . '.ok';
}

function folio_ensure_optional_doc_party(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    $col = @$db->query("SHOW COLUMNS FROM documents LIKE 'party_id'");
    $info = $col ? $col->fetch_assoc() : null;
    if (!$info) {
        return;
    }
    if (strtoupper((string) ($info['Null'] ?? '')) === 'YES') {
        return;
    }
    @$db->query('ALTER TABLE documents DROP FOREIGN KEY fk_doc_party');
    @$db->query('ALTER TABLE documents MODIFY party_id INT UNSIGNED NULL');
    @$db->query('ALTER TABLE documents ADD CONSTRAINT fk_doc_party FOREIGN KEY (party_id) REFERENCES parties (id)');
}

function folio_ensure_receipt_comments(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    if (!db_has_column($db, 'branding', 'receipt_comments')) {
        @$db->query('ALTER TABLE branding ADD COLUMN receipt_comments TEXT NULL');
        db_has_column($db, 'branding', 'receipt_comments', true);
    }
}

function folio_ensure_thanks_message(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    if (!db_has_column($db, 'branding', 'thanks_message')) {
        @$db->query("ALTER TABLE branding ADD COLUMN thanks_message VARCHAR(120) NOT NULL DEFAULT 'Thank you'");
        db_has_column($db, 'branding', 'thanks_message', true);
    }
}

/** Pocket Bluetooth printers are usually 58mm; counter rolls are 80mm. */
function folio_ensure_thermal_width_mm(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    if (!db_has_column($db, 'branding', 'thermal_width_mm')) {
        // Default 58mm so handheld Bluetooth printers fill the roll (80mm layout
        // was shrinking to a tiny strip on 58mm paper). Counter desks can pick 80.
        @$db->query('ALTER TABLE branding ADD COLUMN thermal_width_mm TINYINT UNSIGNED NOT NULL DEFAULT 58');
        db_has_column($db, 'branding', 'thermal_width_mm', true);
    }
}

function folio_ensure_logo_bg(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    if (!db_has_column($db, 'branding', 'logo_bg')) {
        @$db->query('ALTER TABLE branding ADD COLUMN logo_bg TINYINT(1) NOT NULL DEFAULT 0');
    }
    if (!db_has_column($db, 'branding', 'number_format')) {
        @$db->query("ALTER TABLE branding ADD COLUMN number_format VARCHAR(80) NOT NULL DEFAULT '{prefix}-{kind}-{yyyy}-{seq:4}'");
    }
    if (!db_has_column($db, 'documents', 'letterhead')) {
        @$db->query('ALTER TABLE documents ADD COLUMN letterhead TEXT NULL');
    }
}

function folio_ensure_signature(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    if (!db_has_column($db, 'branding', 'signature_path')) {
        @$db->query('ALTER TABLE branding ADD COLUMN signature_path VARCHAR(255) NULL');
    }
    if (!db_has_column($db, 'documents', 'add_signature')) {
        @$db->query('ALTER TABLE documents ADD COLUMN add_signature TINYINT(1) NOT NULL DEFAULT 0');
    }
    folio_ensure_brand_assets($db);
}

function folio_ensure_brand_assets(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    @$db->query("CREATE TABLE IF NOT EXISTS branding_assets (
      company_id INT UNSIGNED NOT NULL,
      kind VARCHAR(20) NOT NULL,
      mime VARCHAR(80) NOT NULL DEFAULT 'image/png',
      path VARCHAR(255) NOT NULL DEFAULT '',
      bin MEDIUMBLOB NOT NULL,
      PRIMARY KEY (company_id, kind)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function folio_ensure_company_tax(mysqli $db): void
{
    if (!db_has_column($db, 'branding', 'tax_name')) {
        @$db->query("ALTER TABLE branding ADD COLUMN tax_name VARCHAR(40) NOT NULL DEFAULT 'VAT'");
    }
    if (!db_has_column($db, 'branding', 'tax_rate')) {
        @$db->query('ALTER TABLE branding ADD COLUMN tax_rate DECIMAL(8,4) NOT NULL DEFAULT 0.1800');
    }
    if (!db_has_column($db, 'branding', 'tax_default')) {
        @$db->query('ALTER TABLE branding ADD COLUMN tax_default TINYINT(1) NOT NULL DEFAULT 0');
    }
}

function folio_ensure_company_admins(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    $companies = @$db->query('SELECT id FROM companies');
    if (!$companies) {
        return;
    }
    while ($c = $companies->fetch_assoc()) {
        $cid = (int) $c['id'];
        $has = @$db->query("SELECT id FROM users WHERE company_id = {$cid} AND role = 'admin' LIMIT 1");
        if ($has && $has->num_rows > 0) {
            continue;
        }
        $first = @$db->query("SELECT id FROM users WHERE company_id = {$cid} AND role <> 'platform' ORDER BY id ASC LIMIT 1");
        $row = $first ? $first->fetch_assoc() : null;
        if ($row) {
            $uid = (int) $row['id'];
            @$db->query("UPDATE users SET role = 'admin', access = 'admin' WHERE id = {$uid}");
        }
    }
}

function folio_ensure_notification_dismissals(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    @$db->query("CREATE TABLE IF NOT EXISTS notification_dismissals (
      user_id INT NOT NULL,
      dismiss_key VARCHAR(64) NOT NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      UNIQUE KEY user_dismiss (user_id, dismiss_key),
      KEY user_id (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** OTP codes for public Create Account (self-register) flow. */
function folio_ensure_self_register_otps(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    @$db->query("CREATE TABLE IF NOT EXISTS self_register_otps (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      email VARCHAR(190) NOT NULL,
      code_hash VARCHAR(255) NOT NULL,
      attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
      sent_count TINYINT UNSIGNED NOT NULL DEFAULT 1,
      ip_hash CHAR(64) NOT NULL DEFAULT '',
      expires_at DATETIME NOT NULL,
      verified_at DATETIME NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY email_exp (email, expires_at),
      KEY created_at (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function folio_ensure_ofagros_pro_plan(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    $email = $db->real_escape_string('accounts@ofagros.org');
    @$db->query(
        "UPDATE companies c
         JOIN users u ON u.company_id = c.id
         SET c.plan = 'office', c.planner_enabled = 1, c.pnl_enabled = 1
         WHERE u.email = '{$email}'"
    );
    @$db->query("UPDATE companies SET plan = 'office', planner_enabled = 1, pnl_enabled = 1 WHERE name = 'Ofagros Limited' AND plan IN ('sme','starter')");
}

function folio_ensure_stock(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    if (!db_has_column($db, 'companies', 'stock_enabled')) {
        @$db->query('ALTER TABLE companies ADD COLUMN stock_enabled TINYINT(1) NOT NULL DEFAULT 0');
    }
    if (!db_has_column($db, 'companies', 'till_day_enabled')) {
        @$db->query('ALTER TABLE companies ADD COLUMN till_day_enabled TINYINT(1) NOT NULL DEFAULT 0');
    }
    if (!db_has_column($db, 'document_items', 'stock_item_id')) {
        @$db->query('ALTER TABLE document_items ADD COLUMN stock_item_id INT UNSIGNED NULL AFTER document_id');
        @$db->query('ALTER TABLE document_items ADD KEY stock_item_id (stock_item_id)');
    }
    $db->query("CREATE TABLE IF NOT EXISTS stock_items (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NOT NULL,
      branch_id INT UNSIGNED NOT NULL DEFAULT 0,
      sku VARCHAR(80) NOT NULL DEFAULT '',
      name VARCHAR(190) NOT NULL,
      description VARCHAR(500) NOT NULL DEFAULT '',
      unit VARCHAR(40) NOT NULL DEFAULT 'pc',
      buy_price DECIMAL(14,2) NOT NULL DEFAULT 0,
      sell_price DECIMAL(14,2) NOT NULL DEFAULT 0,
      reorder_level DECIMAL(14,2) NOT NULL DEFAULT 0,
      qty_on_hand DECIMAL(14,2) NOT NULL DEFAULT 0,
      is_service TINYINT(1) NOT NULL DEFAULT 0,
      taxed TINYINT(1) NOT NULL DEFAULT 1,
      active TINYINT(1) NOT NULL DEFAULT 1,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY company_name (company_id, name),
      KEY company_sku (company_id, sku),
      KEY stock_items_branch (company_id, branch_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!db_has_column($db, 'stock_items', 'is_service')) {
        @$db->query('ALTER TABLE stock_items ADD COLUMN is_service TINYINT(1) NOT NULL DEFAULT 0 AFTER qty_on_hand');
        db_has_column($db, 'stock_items', 'is_service', true);
    }
    $db->query("CREATE TABLE IF NOT EXISTS stock_moves (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NOT NULL,
      item_id INT UNSIGNED NOT NULL,
      kind VARCHAR(20) NOT NULL DEFAULT 'adjust',
      qty DECIMAL(14,2) NOT NULL DEFAULT 0,
      unit_cost DECIMAL(14,2) NOT NULL DEFAULT 0,
      document_id INT UNSIGNED NULL,
      note VARCHAR(190) NULL,
      user_id INT UNSIGNED NOT NULL DEFAULT 0,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY company_item (company_id, item_id),
      KEY document_id (document_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->query("CREATE TABLE IF NOT EXISTS stock_counts (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NOT NULL,
      counted_on DATE NOT NULL,
      status ENUM('draft','posted') NOT NULL DEFAULT 'draft',
      notes VARCHAR(500) NOT NULL DEFAULT '',
      user_id INT UNSIGNED NOT NULL DEFAULT 0,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY company_date (company_id, counted_on)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->query("CREATE TABLE IF NOT EXISTS stock_count_lines (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      count_id INT UNSIGNED NOT NULL,
      item_id INT UNSIGNED NOT NULL,
      system_qty DECIMAL(14,2) NOT NULL DEFAULT 0,
      counted_qty DECIMAL(14,2) NOT NULL DEFAULT 0,
      KEY count_id (count_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->query("CREATE TABLE IF NOT EXISTS stock_days (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NOT NULL,
      day_date DATE NOT NULL,
      open_cash DECIMAL(14,2) NOT NULL DEFAULT 0,
      close_cash DECIMAL(14,2) NULL,
      opened_by INT UNSIGNED NOT NULL DEFAULT 0,
      closed_by INT UNSIGNED NOT NULL DEFAULT 0,
      opened_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      closed_at DATETIME NULL,
      income DECIMAL(14,2) NOT NULL DEFAULT 0,
      expense DECIMAL(14,2) NOT NULL DEFAULT 0,
      tax DECIMAL(14,2) NOT NULL DEFAULT 0,
      notes VARCHAR(500) NOT NULL DEFAULT '',
      UNIQUE KEY company_day (company_id, day_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    folio_ensure_stock_branches($db);
    $email = $db->real_escape_string('accounts@ofagros.org');
    @$db->query(
        "UPDATE companies c
         JOIN users u ON u.company_id = c.id
         SET c.stock_enabled = 1
         WHERE u.email = '{$email}'"
    );
}

function folio_ensure_stock_branches(mysqli $db): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $db->query("CREATE TABLE IF NOT EXISTS stock_branch_qty (
      company_id INT UNSIGNED NOT NULL,
      item_id INT UNSIGNED NOT NULL,
      branch_id INT UNSIGNED NOT NULL DEFAULT 0,
      qty_on_hand DECIMAL(14,2) NOT NULL DEFAULT 0,
      PRIMARY KEY (item_id, branch_id),
      KEY company_branch (company_id, branch_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!db_has_column($db, 'stock_moves', 'branch_id')) {
        @$db->query('ALTER TABLE stock_moves ADD COLUMN branch_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER company_id');
        @$db->query('ALTER TABLE stock_moves ADD KEY stock_moves_branch (company_id, branch_id)');
    }
    if (!db_has_column($db, 'stock_counts', 'branch_id')) {
        @$db->query('ALTER TABLE stock_counts ADD COLUMN branch_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER company_id');
        @$db->query('ALTER TABLE stock_counts ADD KEY stock_counts_branch (company_id, branch_id)');
    }
    if (!db_has_column($db, 'stock_days', 'branch_id')) {
        @$db->query('ALTER TABLE stock_days ADD COLUMN branch_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER company_id');
    }
    $idx = @$db->query("SHOW INDEX FROM stock_days WHERE Key_name = 'company_day'");
    if ($idx && $idx->num_rows > 0) {
        @$db->query('ALTER TABLE stock_days DROP INDEX company_day');
    }
    $uniq = @$db->query("SHOW INDEX FROM stock_days WHERE Key_name = 'company_branch_day'");
    if (!$uniq || $uniq->num_rows === 0) {
        @$db->query('ALTER TABLE stock_days ADD UNIQUE KEY company_branch_day (company_id, branch_id, day_date)');
    }
    if (!db_has_column($db, 'stock_items', 'branch_id')) {
        @$db->query('ALTER TABLE stock_items ADD COLUMN branch_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER company_id');
        db_has_column($db, 'stock_items', 'branch_id', true);
    }
    $idx = @$db->query("SHOW INDEX FROM stock_items WHERE Key_name = 'stock_items_branch'");
    if (!$idx || $idx->num_rows === 0) {
        @$db->query('ALTER TABLE stock_items ADD KEY stock_items_branch (company_id, branch_id)');
    }
    @$db->query(
        'INSERT IGNORE INTO stock_branch_qty (company_id, item_id, branch_id, qty_on_hand)
         SELECT company_id, id, 0, qty_on_hand FROM stock_items WHERE COALESCE(is_service, 0) = 0'
    );
    folio_split_stock_item_catalogs($db);
    folio_dedupe_stock_items($db);
}

/**
 * Merge same-location stock rows that share a name or the same non-empty SKU.
 * Remaps moves, document lines, counts and qty so nothing is lost, then enforces
 * UNIQUE (company_id, branch_id, name) so duplicates cannot return.
 *
 * v3 keeps the lowest positive on-hand among twins (not the sum) and repairs
 * desks that already received the summed v2 merge.
 */
function folio_dedupe_stock_items(mysqli $db): void
{
    static $ran = false;
    if ($ran) {
        return;
    }
    $ran = true;
    if (!db_has_column($db, 'stock_items', 'branch_id')) {
        return;
    }
    @$db->query("CREATE TABLE IF NOT EXISTS schema_meta (
      k VARCHAR(40) PRIMARY KEY,
      v VARCHAR(40) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $flag = @$db->query("SELECT v FROM schema_meta WHERE k = 'stock_dedupe_v3'");
    $already = $flag && ($row = $flag->fetch_assoc()) && (string) ($row['v'] ?? '') === '1';
    if (!$already) {
        // Repeat until stable - one pass can leave name twins after SKU merges.
        for ($pass = 0; $pass < 4; $pass++) {
            folio_merge_stock_duplicate_groups($db, 'sku');
            folio_merge_stock_duplicate_groups($db, 'name');
            if (!folio_stock_has_duplicate_groups($db)) {
                break;
            }
        }
        // v2 wrongly summed twin on-hands (e.g. 0+10+9+0 → 19). Moves were only
        // remapped, not inflated - pull qty back down to the ledger when higher.
        folio_fix_stock_qty_to_moves_ledger($db);
        @$db->query("REPLACE INTO schema_meta (k, v) VALUES ('stock_dedupe_v3', '1')");
        @$db->query("REPLACE INTO schema_meta (k, v) VALUES ('stock_dedupe_v2', '1')");
        @$db->query("REPLACE INTO schema_meta (k, v) VALUES ('stock_dedupe_v1', '1')");
    }
    folio_clamp_negative_stock_qty($db);
    folio_ensure_stock_name_unique($db);
}

/**
 * Last-unit sales that were applied twice left on-hand at -1. Floor those at 0
 * and keep stock_branch_qty in sync with stock_items.
 */
function folio_clamp_negative_stock_qty(mysqli $db): void
{
    $flag = @$db->query("SELECT v FROM schema_meta WHERE k = 'stock_qty_floor_v1'");
    $already = $flag && ($row = $flag->fetch_assoc()) && (string) ($row['v'] ?? '') === '1';
    if ($already) {
        return;
    }
    $itemsOk = @$db->query("SHOW TABLES LIKE 'stock_items'");
    if (!$itemsOk || $itemsOk->num_rows < 1) {
        return;
    }
    @$db->query('UPDATE stock_items SET qty_on_hand = 0 WHERE qty_on_hand < 0');
    if (db_has_column($db, 'stock_branch_qty', 'qty_on_hand')) {
        @$db->query('UPDATE stock_branch_qty SET qty_on_hand = 0 WHERE qty_on_hand < 0');
        // Prefer stock_items as the synced value for the item home branch.
        $hasBranch = db_has_column($db, 'stock_items', 'branch_id');
        if ($hasBranch) {
            @$db->query(
                'UPDATE stock_branch_qty b
                 INNER JOIN stock_items i ON i.id = b.item_id AND i.company_id = b.company_id
                 SET b.qty_on_hand = i.qty_on_hand
                 WHERE b.branch_id = i.branch_id'
            );
        }
    }
    @$db->query("REPLACE INTO schema_meta (k, v) VALUES ('stock_qty_floor_v1', '1')");
}

/**
 * Repair overstated on-hand left by the v2 "sum twins" merge.
 * Prefer the lowest positive signal among: moves ledger (when below on-hand)
 * and any retired __merged_ ghost rows that still hold their last qty.
 */
function folio_fix_stock_qty_to_moves_ledger(mysqli $db): void
{
    $itemsOk = @$db->query("SHOW TABLES LIKE 'stock_items'");
    $movesOk = @$db->query("SHOW TABLES LIKE 'stock_moves'");
    if (!$itemsOk || $itemsOk->num_rows < 1 || !$movesOk || $movesOk->num_rows < 1) {
        return;
    }
    $hasQty = db_has_column($db, 'stock_branch_qty', 'qty_on_hand');
    $hasBranch = db_has_column($db, 'stock_items', 'branch_id');
    $res = @$db->query(
        "SELECT i.id, i.company_id, " . ($hasBranch ? 'i.branch_id' : '0 AS branch_id') . ", i.qty_on_hand, i.name,
                COALESCE((SELECT SUM(m.qty) FROM stock_moves m
                          WHERE m.item_id = i.id AND m.company_id = i.company_id), 0) AS ledger
         FROM stock_items i
         WHERE i.active = 1"
    );
    if (!$res) {
        return;
    }
    while ($row = $res->fetch_assoc()) {
        $sid = (int) ($row['id'] ?? 0);
        $cid = (int) ($row['company_id'] ?? 0);
        $home = (int) ($row['branch_id'] ?? 0);
        $onHand = (float) ($row['qty_on_hand'] ?? 0);
        $ledger = (float) ($row['ledger'] ?? 0);
        $name = trim((string) ($row['name'] ?? ''));
        if ($sid < 1 || $cid < 1) {
            continue;
        }
        $candidates = [];
        // Retired twins kept as "Name __merged_123" still carry their last qty.
        if ($name !== '') {
            $esc = $db->real_escape_string($name);
            $ghosts = @$db->query(
                "SELECT qty_on_hand FROM stock_items
                 WHERE company_id = {$cid}
                   AND active = 0
                   AND name LIKE '{$esc} __merged_%'"
                . ($hasBranch ? " AND branch_id = {$home}" : '')
            );
            if ($ghosts) {
                while ($g = $ghosts->fetch_assoc()) {
                    $gq = (float) ($g['qty_on_hand'] ?? 0);
                    if ($gq > 0.0001) {
                        $candidates[] = $gq;
                    }
                }
            }
        }
        $anyMove = @$db->query(
            "SELECT 1 FROM stock_moves WHERE item_id = {$sid} AND company_id = {$cid} LIMIT 1"
        );
        $hasMoves = $anyMove && $anyMove->num_rows > 0;
        // Only use the ledger when on-hand was inflated above it (summed merge).
        if ($hasMoves && $onHand > $ledger + 0.0001) {
            $candidates[] = $ledger;
        }
        // Twin "Opening quantity" moves were remapped together - keep the largest
        // opening and drop the extras so remaining matches one physical stock.
        if ($hasMoves) {
            $openRes = @$db->query(
                "SELECT qty FROM stock_moves
                 WHERE item_id = {$sid} AND company_id = {$cid}
                   AND kind = 'in'
                   AND note LIKE 'Opening%'"
            );
            $opens = [];
            if ($openRes) {
                while ($o = $openRes->fetch_assoc()) {
                    $oq = (float) ($o['qty'] ?? 0);
                    if ($oq > 0.0001) {
                        $opens[] = $oq;
                    }
                }
            }
            if (count($opens) >= 2) {
                $extra = array_sum($opens) - max($opens);
                $adj = $ledger - $extra;
                if ($onHand > $adj + 0.0001) {
                    $candidates[] = $adj;
                }
            }
        }
        if (!$candidates) {
            continue;
        }
        $qtyKeep = min($candidates);
        // Never raise; only repair when we can lower to a recorded lower qty.
        if ($qtyKeep > $onHand - 0.0001) {
            continue;
        }
        if ($qtyKeep < 0) {
            $qtyKeep = 0.0;
        }
        folio_stock_write_on_hand($db, $cid, $sid, $home, $qtyKeep, $hasQty);
    }
}

function folio_stock_write_on_hand(
    mysqli $db,
    int $cid,
    int $sid,
    int $home,
    float $qty,
    bool $hasQty
): void {
    $qtySql = number_format($qty, 2, '.', '');
    @$db->query(
        "UPDATE stock_items SET qty_on_hand = {$qtySql} WHERE id = {$sid} AND company_id = {$cid}"
    );
    if (!$hasQty) {
        return;
    }
    $exists = @$db->query(
        "SELECT 1 FROM stock_branch_qty WHERE item_id = {$sid} AND company_id = {$cid} AND branch_id = {$home} LIMIT 1"
    );
    if ($exists && $exists->num_rows > 0) {
        @$db->query(
            "UPDATE stock_branch_qty SET qty_on_hand = {$qtySql}
             WHERE item_id = {$sid} AND company_id = {$cid} AND branch_id = {$home}"
        );
    } else {
        @$db->query(
            "INSERT INTO stock_branch_qty (company_id, item_id, branch_id, qty_on_hand)
             VALUES ({$cid}, {$sid}, {$home}, {$qtySql})"
        );
    }
}

function folio_stock_has_duplicate_groups(mysqli $db): bool
{
    $skuDup = @$db->query(
        "SELECT 1 FROM stock_items
         WHERE sku IS NOT NULL AND TRIM(sku) <> ''
         GROUP BY company_id, branch_id, LOWER(TRIM(sku))
         HAVING COUNT(*) > 1 LIMIT 1"
    );
    if ($skuDup && $skuDup->num_rows > 0) {
        return true;
    }
    $nameDup = @$db->query(
        "SELECT 1 FROM stock_items
         WHERE name IS NOT NULL AND TRIM(name) <> ''
         GROUP BY company_id, branch_id, LOWER(TRIM(name))
         HAVING COUNT(*) > 1 LIMIT 1"
    );
    return $nameDup && $nameDup->num_rows > 0;
}

function folio_ensure_stock_name_unique(mysqli $db): void
{
    if (!db_has_column($db, 'stock_items', 'branch_id')) {
        return;
    }
    $idx = @$db->query("SHOW INDEX FROM stock_items WHERE Key_name = 'stock_items_branch_name'");
    if ($idx && $idx->num_rows > 0) {
        return;
    }
    // Last safety pass before the unique key - ignore failures on empty desks.
    folio_merge_stock_duplicate_groups($db, 'name');
    @$db->query('ALTER TABLE stock_items ADD UNIQUE KEY stock_items_branch_name (company_id, branch_id, name)');
}

/**
 * @param 'sku'|'name' $by
 */
function folio_merge_stock_duplicate_groups(mysqli $db, string $by, ?int $onlyCompanyId = null): void
{
    $hasBranch = db_has_column($db, 'stock_items', 'branch_id');
    $branchSel = $hasBranch ? 'branch_id' : '0 AS branch_id';
    $sql = "SELECT id, company_id, {$branchSel}, sku, name, qty_on_hand, active, buy_price, sell_price, description, unit
            FROM stock_items";
    if ($onlyCompanyId !== null && $onlyCompanyId > 0) {
        $sql .= ' WHERE company_id = ' . (int) $onlyCompanyId;
    }
    $sql .= ' ORDER BY company_id ASC, branch_id ASC, id ASC';
    $res = @$db->query($sql);
    if (!$res) {
        return;
    }
    $groups = [];
    while ($row = $res->fetch_assoc()) {
        $cid = (int) ($row['company_id'] ?? 0);
        $bid = (int) ($row['branch_id'] ?? 0);
        if ($by === 'sku') {
            $key = strtoupper(preg_replace('/\s+/', '', trim((string) ($row['sku'] ?? ''))) ?? '');
            if ($key === '') {
                continue;
            }
            $groupKey = $cid . "\0" . $bid . "\0sku\0" . $key;
        } else {
            $key = trim((string) ($row['name'] ?? ''));
            if ($key === '') {
                continue;
            }
            // Case-insensitive group so UNIQUE (company_id, branch_id, name) can land cleanly.
            $groupKey = $cid . "\0" . $bid . "\0name\0" . mb_strtolower($key);
        }
        $groups[$groupKey][] = $row;
    }
    foreach ($groups as $rows) {
        if (count($rows) < 2) {
            continue;
        }
        folio_merge_stock_row_group($db, $rows);
    }
}

function folio_stock_company_has_duplicates(mysqli $db, int $companyId): bool
{
    $cid = (int) $companyId;
    if ($cid < 1) {
        return false;
    }
    $skuDup = @$db->query(
        "SELECT 1 FROM stock_items
         WHERE company_id = {$cid} AND sku IS NOT NULL AND TRIM(sku) <> ''
         GROUP BY branch_id, UPPER(REPLACE(TRIM(sku), ' ', ''))
         HAVING COUNT(*) > 1 LIMIT 1"
    );
    if ($skuDup && $skuDup->num_rows > 0) {
        return true;
    }
    $nameDup = @$db->query(
        "SELECT 1 FROM stock_items
         WHERE company_id = {$cid} AND name IS NOT NULL AND TRIM(name) <> ''
         GROUP BY branch_id, LOWER(TRIM(name))
         HAVING COUNT(*) > 1 LIMIT 1"
    );
    return $nameDup && $nameDup->num_rows > 0;
}

/** Effective on-hand for merge: branch qty row when present, else stock_items.qty_on_hand. */
function folio_stock_row_effective_qty(mysqli $db, array $row, bool $hasQty): float
{
    $id = (int) ($row['id'] ?? 0);
    $cid = (int) ($row['company_id'] ?? 0);
    $bid = (int) ($row['branch_id'] ?? 0);
    if ($hasQty && $id > 0 && $cid > 0) {
        $qr = @$db->query(
            "SELECT qty_on_hand FROM stock_branch_qty
             WHERE item_id = {$id} AND company_id = {$cid} AND branch_id = {$bid} LIMIT 1"
        );
        if ($qr && ($qrow = $qr->fetch_assoc())) {
            return (float) ($qrow['qty_on_hand'] ?? 0);
        }
    }
    return (float) ($row['qty_on_hand'] ?? 0);
}

/** @param list<array<string,mixed>> $rows */
function folio_merge_stock_row_group(mysqli $db, array $rows): void
{
    if (count($rows) < 2) {
        return;
    }
    // Keep the newest row; fold older duplicates into it (lowest positive qty, remap links, delete old).
    usort($rows, static function (array $a, array $b): int {
        $aa = (int) ($a['active'] ?? 1);
        $ba = (int) ($b['active'] ?? 1);
        if ($aa !== $ba) {
            return $ba <=> $aa;
        }
        return (int) ($b['id'] ?? 0) <=> (int) ($a['id'] ?? 0);
    });
    $survivor = $rows[0];
    $sid = (int) ($survivor['id'] ?? 0);
    $cid = (int) ($survivor['company_id'] ?? 0);
    if ($sid < 1 || $cid < 1) {
        return;
    }
    $hasQty = db_has_column($db, 'stock_branch_qty', 'qty_on_hand');
    $hasCounts = db_has_column($db, 'stock_count_lines', 'item_id');
    // Do NOT add twin quantities. Keep the lowest positive on-hand among the
    // copies (e.g. 0/10/9/0 → 9). Empty 0 twins are ignored; if none are
    // positive, keep the lowest recorded value (0 or negative).
    $qtys = [];
    foreach ($rows as $row) {
        $qtys[] = folio_stock_row_effective_qty($db, $row, $hasQty);
    }
    $positive = [];
    foreach ($qtys as $q) {
        if ((float) $q > 0.0001) {
            $positive[] = (float) $q;
        }
    }
    if ($positive) {
        $qtyKeep = min($positive);
    } elseif ($qtys) {
        $qtyKeep = min($qtys);
    } else {
        $qtyKeep = 0.0;
    }
    $bestSku = trim((string) ($survivor['sku'] ?? ''));
    $bestBuy = (float) ($survivor['buy_price'] ?? 0);
    $bestSell = (float) ($survivor['sell_price'] ?? 0);
    $bestDesc = trim((string) ($survivor['description'] ?? ''));
    $bestUnit = trim((string) ($survivor['unit'] ?? ''));
    for ($i = 1, $n = count($rows); $i < $n; $i++) {
        $loser = $rows[$i];
        $lid = (int) ($loser['id'] ?? 0);
        if ($lid < 1 || $lid === $sid) {
            continue;
        }
        if ($bestSku === '') {
            $bestSku = trim((string) ($loser['sku'] ?? ''));
        }
        if ($bestDesc === '') {
            $bestDesc = trim((string) ($loser['description'] ?? ''));
        }
        if ($bestUnit === '') {
            $bestUnit = trim((string) ($loser['unit'] ?? ''));
        }
        if ($bestBuy <= 0 && (float) ($loser['buy_price'] ?? 0) > 0) {
            $bestBuy = (float) $loser['buy_price'];
        }
        if ($bestSell <= 0 && (float) ($loser['sell_price'] ?? 0) > 0) {
            $bestSell = (float) $loser['sell_price'];
        }
        @$db->query("UPDATE stock_moves SET item_id = {$sid} WHERE item_id = {$lid} AND company_id = {$cid}");
        @$db->query(
            "UPDATE document_items i
             INNER JOIN documents d ON d.id = i.document_id
             SET i.stock_item_id = {$sid}
             WHERE i.stock_item_id = {$lid} AND d.company_id = {$cid}"
        );
        if ($hasCounts) {
            @$db->query(
                "UPDATE stock_count_lines cl
                 INNER JOIN stock_counts c ON c.id = cl.count_id
                 SET cl.item_id = {$sid}
                 WHERE cl.item_id = {$lid} AND c.company_id = {$cid}"
            );
        }
        if ($hasQty) {
            // Drop loser's branch qty rows - survivor on-hand is set to qtyKeep below,
            // not the sum of twins.
            @$db->query("DELETE FROM stock_branch_qty WHERE item_id = {$lid} AND company_id = {$cid}");
        }
        // Remove older duplicate. If a FK blocks delete, retire the row so it leaves the list.
        $del = @$db->query("DELETE FROM stock_items WHERE id = {$lid} AND company_id = {$cid}");
        if ($del === false) {
            $tag = $db->real_escape_string('__merged_' . $lid);
            @$db->query(
                "UPDATE stock_items
                 SET active = 0,
                     name = CONCAT(name, ' ', '{$tag}'),
                     sku = IF(sku IS NULL OR sku = '', '{$tag}', CONCAT(sku, '-{$lid}'))
                 WHERE id = {$lid} AND company_id = {$cid}"
            );
        }
    }
    $qtySql = number_format($qtyKeep, 2, '.', '');
    $escSku = $db->real_escape_string($bestSku);
    $escDesc = $db->real_escape_string(mb_substr($bestDesc, 0, 500));
    $escUnit = $db->real_escape_string(mb_substr($bestUnit !== '' ? $bestUnit : 'pc', 0, 40));
    $buySql = number_format($bestBuy, 2, '.', '');
    $sellSql = number_format($bestSell, 2, '.', '');
    @$db->query(
        "UPDATE stock_items
         SET qty_on_hand = {$qtySql},
             sku = IF(sku IS NULL OR sku = '', '{$escSku}', sku),
             description = IF(description IS NULL OR description = '', '{$escDesc}', description),
             unit = IF(unit IS NULL OR unit = '', '{$escUnit}', unit),
             buy_price = IF(buy_price <= 0, {$buySql}, buy_price),
             sell_price = IF(sell_price <= 0, {$sellSql}, sell_price),
             active = 1
         WHERE id = {$sid} AND company_id = {$cid}"
    );
    if ($hasQty) {
        $home = (int) ($survivor['branch_id'] ?? 0);
        $exists = @$db->query(
            "SELECT qty_on_hand FROM stock_branch_qty WHERE item_id = {$sid} AND company_id = {$cid} AND branch_id = {$home} LIMIT 1"
        );
        if ($exists && $exists->num_rows > 0) {
            @$db->query(
                "UPDATE stock_branch_qty SET qty_on_hand = {$qtySql}
                 WHERE item_id = {$sid} AND company_id = {$cid} AND branch_id = {$home}"
            );
        } else {
            @$db->query(
                "INSERT INTO stock_branch_qty (company_id, item_id, branch_id, qty_on_hand)
                 VALUES ({$cid}, {$sid}, {$home}, {$qtySql})"
            );
        }
    }
}

/**
 * Shared catalog → one product row per location. A shop that already used an
 * item keeps its own copy; unused Head office products stay off that shop.
 */
function folio_split_stock_item_catalogs(mysqli $db): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    if (!db_has_column($db, 'stock_items', 'branch_id')) {
        return;
    }
    @$db->query("CREATE TABLE IF NOT EXISTS schema_meta (
      k VARCHAR(40) PRIMARY KEY,
      v VARCHAR(40) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $flag = @$db->query("SELECT v FROM schema_meta WHERE k = 'stock_split_catalogs_v2'");
    if ($flag && ($row = $flag->fetch_assoc()) && (string) ($row['v'] ?? '') === '1') {
        return;
    }
    $hasMovesBranch = db_has_column($db, 'stock_moves', 'branch_id');
    $hasQty = db_has_column($db, 'stock_branch_qty', 'qty_on_hand');
    $hasCountsBranch = db_has_column($db, 'stock_counts', 'branch_id');
    $hasDocsBranch = db_has_column($db, 'documents', 'branch_id');
    $hasService = db_has_column($db, 'stock_items', 'is_service');
    $items = @$db->query('SELECT id, company_id FROM stock_items');
    if (!$items) {
        return;
    }
    while ($item = $items->fetch_assoc()) {
        $id = (int) ($item['id'] ?? 0);
        $cid = (int) ($item['company_id'] ?? 0);
        if ($id < 1 || $cid < 1) {
            continue;
        }
        $used = [];
        if ($hasQty) {
            $q = @$db->query("SELECT DISTINCT branch_id FROM stock_branch_qty WHERE item_id = {$id} AND company_id = {$cid} AND ABS(qty_on_hand) > 0.0001");
            if ($q) {
                while ($row = $q->fetch_assoc()) {
                    $used[(int) ($row['branch_id'] ?? 0)] = true;
                }
            }
        }
        if ($hasMovesBranch) {
            $q = @$db->query("SELECT DISTINCT branch_id FROM stock_moves WHERE item_id = {$id} AND company_id = {$cid}");
            if ($q) {
                while ($row = $q->fetch_assoc()) {
                    $used[(int) ($row['branch_id'] ?? 0)] = true;
                }
            }
        }
        if ($hasDocsBranch) {
            $q = @$db->query(
                "SELECT DISTINCT COALESCE(d.branch_id, 0) AS branch_id
                 FROM document_items i
                 INNER JOIN documents d ON d.id = i.document_id
                 WHERE i.stock_item_id = {$id} AND d.company_id = {$cid}"
            );
            if ($q) {
                while ($row = $q->fetch_assoc()) {
                    $used[(int) ($row['branch_id'] ?? 0)] = true;
                }
            }
        }
        if (!$used) {
            continue;
        }
        $homes = array_keys($used);
        sort($homes, SORT_NUMERIC);
        $keep = in_array(0, $homes, true) ? 0 : (int) $homes[0];
        @$db->query("UPDATE stock_items SET branch_id = {$keep} WHERE id = {$id} AND company_id = {$cid}");
        $src = @$db->query("SELECT sku, name FROM stock_items WHERE id = {$id} AND company_id = {$cid} LIMIT 1");
        $srcRow = $src ? $src->fetch_assoc() : null;
        $srcName = trim((string) ($srcRow['name'] ?? ''));
        $srcSku = trim((string) ($srcRow['sku'] ?? ''));
        foreach ($homes as $bid) {
            $bid = (int) $bid;
            if ($bid === $keep) {
                continue;
            }
            $qty = 0.0;
            if ($hasQty) {
                $qr = @$db->query("SELECT qty_on_hand FROM stock_branch_qty WHERE item_id = {$id} AND company_id = {$cid} AND branch_id = {$bid} LIMIT 1");
                if ($qr && ($qrow = $qr->fetch_assoc())) {
                    $qty = (float) ($qrow['qty_on_hand'] ?? 0);
                }
            }
            $qtySql = number_format($qty, 2, '.', '');
            // Never clone again when this location already has the same name or SKU.
            $newId = 0;
            if ($srcName !== '') {
                $escName = $db->real_escape_string($srcName);
                $exist = @$db->query(
                    "SELECT id FROM stock_items
                     WHERE company_id = {$cid} AND branch_id = {$bid} AND name = '{$escName}'
                     ORDER BY id ASC LIMIT 1"
                );
                if ($exist && ($er = $exist->fetch_assoc())) {
                    $newId = (int) ($er['id'] ?? 0);
                }
            }
            if ($newId < 1 && $srcSku !== '') {
                $escSku = $db->real_escape_string($srcSku);
                $exist = @$db->query(
                    "SELECT id FROM stock_items
                     WHERE company_id = {$cid} AND branch_id = {$bid} AND sku = '{$escSku}' AND sku <> ''
                     ORDER BY id ASC LIMIT 1"
                );
                if ($exist && ($er = $exist->fetch_assoc())) {
                    $newId = (int) ($er['id'] ?? 0);
                }
            }
            if ($newId < 1) {
                $svcCol = $hasService ? 'is_service' : '0';
                $ok = @$db->query(
                    "INSERT INTO stock_items (company_id, branch_id, sku, name, description, unit, buy_price, sell_price, reorder_level, qty_on_hand, taxed, active, is_service)
                     SELECT company_id, {$bid}, sku, name, description, unit, buy_price, sell_price, reorder_level, {$qtySql}, taxed, active, {$svcCol}
                     FROM stock_items WHERE id = {$id} AND company_id = {$cid}"
                );
                if ($ok === false) {
                    @$db->query(
                        "INSERT INTO stock_items (company_id, branch_id, sku, name, description, unit, buy_price, sell_price, reorder_level, qty_on_hand, taxed, active)
                         SELECT company_id, {$bid}, sku, name, description, unit, buy_price, sell_price, reorder_level, {$qtySql}, taxed, active
                         FROM stock_items WHERE id = {$id} AND company_id = {$cid}"
                    );
                }
                $newId = (int) $db->insert_id;
            } elseif ($hasQty && abs($qty) > 0.0001) {
                // Existing twin: fold leftover branch qty onto it.
                @$db->query(
                    "UPDATE stock_items SET qty_on_hand = qty_on_hand + ({$qtySql})
                     WHERE id = {$newId} AND company_id = {$cid}"
                );
            }
            if ($newId < 1) {
                continue;
            }
            if ($hasMovesBranch) {
                @$db->query("UPDATE stock_moves SET item_id = {$newId} WHERE item_id = {$id} AND company_id = {$cid} AND branch_id = {$bid}");
            }
            if ($hasQty) {
                @$db->query("UPDATE stock_branch_qty SET item_id = {$newId} WHERE item_id = {$id} AND company_id = {$cid} AND branch_id = {$bid}");
            }
            if ($hasDocsBranch) {
                @$db->query(
                    "UPDATE document_items i
                     INNER JOIN documents d ON d.id = i.document_id
                     SET i.stock_item_id = {$newId}
                     WHERE i.stock_item_id = {$id} AND d.company_id = {$cid} AND COALESCE(d.branch_id, 0) = {$bid}"
                );
            }
            if ($hasCountsBranch) {
                @$db->query(
                    "UPDATE stock_count_lines cl
                     INNER JOIN stock_counts c ON c.id = cl.count_id
                     SET cl.item_id = {$newId}
                     WHERE cl.item_id = {$id} AND c.company_id = {$cid} AND c.branch_id = {$bid}"
                );
            }
        }
    }
    @$db->query("REPLACE INTO schema_meta (k, v) VALUES ('stock_split_catalogs_v2', '1')");
}

function folio_ensure_access_addons(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    if (!db_has_column($db, 'users', 'features')) {
        @$db->query("ALTER TABLE users ADD COLUMN features TEXT NULL AFTER access");
    }
    if (!db_has_column($db, 'users', 'status')) {
        @$db->query("ALTER TABLE users ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'live' AFTER role");
    }
    if (db_has_column($db, 'website_orders', 'plan') && !db_has_column($db, 'website_orders', 'stock_addon')) {
        @$db->query('ALTER TABLE website_orders ADD COLUMN stock_addon TINYINT(1) NOT NULL DEFAULT 0 AFTER plan');
    }
    $db->query("CREATE TABLE IF NOT EXISTS platform_settings (
      setting_key VARCHAR(80) NOT NULL PRIMARY KEY,
      setting_value TEXT NOT NULL,
      updated_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->query("CREATE TABLE IF NOT EXISTS pnl_savings (
      company_id INT UNSIGNED NOT NULL PRIMARY KEY,
      target_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
      saved_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
      note VARCHAR(500) NOT NULL DEFAULT '',
      updated_at DATETIME NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function folio_ensure_branches(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    @$db->query("CREATE TABLE IF NOT EXISTS branches (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NOT NULL,
      name VARCHAR(120) NOT NULL,
      address VARCHAR(255) NOT NULL DEFAULT '',
      city VARCHAR(120) NOT NULL DEFAULT '',
      phone VARCHAR(80) NOT NULL DEFAULT '',
      email VARCHAR(160) NOT NULL DEFAULT '',
      brand_color VARCHAR(20) NOT NULL DEFAULT '',
      brand_accent VARCHAR(20) NOT NULL DEFAULT '',
      logo_path VARCHAR(255) NOT NULL DEFAULT '',
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY company_id (company_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!db_has_column($db, 'branches', 'brand_color')) {
        @$db->query("ALTER TABLE branches ADD COLUMN brand_color VARCHAR(20) NOT NULL DEFAULT '' AFTER email");
        db_has_column($db, 'branches', 'brand_color', true);
    }
    if (!db_has_column($db, 'branches', 'brand_accent')) {
        @$db->query("ALTER TABLE branches ADD COLUMN brand_accent VARCHAR(20) NOT NULL DEFAULT '' AFTER brand_color");
        db_has_column($db, 'branches', 'brand_accent', true);
    }
    if (!db_has_column($db, 'branches', 'logo_path')) {
        @$db->query("ALTER TABLE branches ADD COLUMN logo_path VARCHAR(255) NOT NULL DEFAULT '' AFTER brand_accent");
        db_has_column($db, 'branches', 'logo_path', true);
    }
    if (!db_has_column($db, 'users', 'branch_id')) {
        @$db->query('ALTER TABLE users ADD COLUMN branch_id INT UNSIGNED NULL AFTER company_id');
        @$db->query('ALTER TABLE users ADD KEY user_branch (company_id, branch_id)');
    }
    if (!db_has_column($db, 'documents', 'branch_id')) {
        @$db->query('ALTER TABLE documents ADD COLUMN branch_id INT UNSIGNED NULL AFTER company_id');
        @$db->query('ALTER TABLE documents ADD KEY document_branch (company_id, branch_id)');
    }
    $actTable = @$db->query("SHOW TABLES LIKE 'company_activities'");
    if ($actTable && $actTable->num_rows > 0 && !db_has_column($db, 'company_activities', 'branch_id')) {
        @$db->query('ALTER TABLE company_activities ADD COLUMN branch_id INT UNSIGNED NULL AFTER user_id');
        @$db->query('ALTER TABLE company_activities ADD KEY activity_branch (company_id, branch_id)');
        @$db->query("UPDATE company_activities a
            INNER JOIN documents d ON a.ref_type = 'document' AND a.ref_id = d.id AND a.company_id = d.company_id
            SET a.branch_id = d.branch_id
            WHERE a.branch_id IS NULL AND d.branch_id IS NOT NULL AND d.branch_id > 0");
        @$db->query("UPDATE company_activities a
            INNER JOIN users u ON u.id = a.user_id AND u.company_id = a.company_id
            SET a.branch_id = u.branch_id
            WHERE a.branch_id IS NULL AND u.branch_id IS NOT NULL AND u.branch_id > 0");
    }
}

function folio_ensure_trust_logos(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    folio_migrate_trust_clients($db);
    if (!db_has_column($db, 'trust_clients', 'logo_bin')) {
        @$db->query('ALTER TABLE trust_clients ADD COLUMN logo_bin MEDIUMBLOB NULL');
    }
    if (!db_has_column($db, 'trust_clients', 'logo_mime')) {
        @$db->query("ALTER TABLE trust_clients ADD COLUMN logo_mime VARCHAR(80) NOT NULL DEFAULT ''");
    }
    $res = @$db->query("SELECT id, name, logo_path FROM trust_clients WHERE logo_bin IS NULL OR LENGTH(logo_bin) = 0");
    if (!$res) {
        return;
    }
    while ($row = $res->fetch_assoc()) {
        $rel = ltrim((string) ($row['logo_path'] ?? ''), '/');
        $full = $rel !== '' ? dirname(__DIR__) . '/' . $rel : '';
        if ($full === '' || !is_file($full)) {
            continue;
        }
        $bin = (string) file_get_contents($full);
        if ($bin === '') {
            continue;
        }
        $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            default => 'application/octet-stream',
        };
        $stmt = $db->prepare('UPDATE trust_clients SET logo_bin=?, logo_mime=? WHERE id=?');
        if (!$stmt) {
            continue;
        }
        $id = (int) $row['id'];
        $stmt->bind_param('ssi', $bin, $mime, $id);
        $stmt->execute();
        $stmt->close();
    }
}

function folio_ensure_user_limits(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    if (!db_has_column($db, 'companies', 'user_limit')) {
        @$db->query('ALTER TABLE companies ADD COLUMN user_limit TINYINT UNSIGNED NOT NULL DEFAULT 3');
    }
    @$db->query("UPDATE companies SET user_limit = 2 WHERE plan IN ('starter','solo') AND user_limit > 2");
    @$db->query("UPDATE companies SET user_limit = 3 WHERE plan IN ('sme','studio') AND user_limit > 3");
    @$db->query("UPDATE companies SET user_limit = 4 WHERE plan IN ('office','practice') AND user_limit > 4");
    @$db->query("UPDATE companies SET user_limit = 1 WHERE user_limit < 1");
}

function folio_ensure_package_branch_copy(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    @$db->query("CREATE TABLE IF NOT EXISTS schema_meta (
      k VARCHAR(40) PRIMARY KEY,
      v VARCHAR(40) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $flag = @$db->query("SELECT v FROM schema_meta WHERE k = 'pkg_copy_vellisys'");
    if ($flag && ($r = $flag->fetch_assoc()) && (string) $r['v'] === '4') {
        return;
    }
    if (!function_exists('pricing_package_defaults')) {
        require_once ROOT_PATH . '/includes/pricing.php';
    }
    $changed = false;
    foreach (pricing_package_defaults() as $key => $want) {
        $name = (string) $want['name'];
        $cta = (string) $want['cta'];
        $seats = (int) $want['seats'];
        $lead = (string) $want['lead'];
        $points = implode("\n", $want['points'] ?? []);
        $stmt = $db->prepare('UPDATE landing_packages SET name=?, cta=?, seats=?, lead=?, points=? WHERE pkg_key=?');
        if (!$stmt) {
            continue;
        }
        $stmt->bind_param('ssisss', $name, $cta, $seats, $lead, $points, $key);
        $stmt->execute();
        if ($stmt->affected_rows > 0) {
            $changed = true;
        }
        $stmt->close();
    }
    @$db->query("REPLACE INTO schema_meta (k, v) VALUES ('pkg_copy_vellisys', '4')");
    if ($changed && function_exists('folio_cache_bust')) {
        folio_cache_bust();
    }
}

function folio_ensure_party_status(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    if (!function_exists('db_has_column') || !db_has_column($db, 'parties', 'status')) {
        @$db->query("ALTER TABLE parties ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'active' AFTER kind");
        @$db->query("ALTER TABLE parties ADD KEY party_status (company_id, status)");
    }
}

function folio_ensure_party_branches(mysqli $db): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    if (!db_has_column($db, 'parties', 'branch_id')) {
        @$db->query('ALTER TABLE parties ADD COLUMN branch_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER company_id');
        db_has_column($db, 'parties', 'branch_id', true);
    }
    $idx = @$db->query("SHOW INDEX FROM parties WHERE Key_name = 'parties_branch'");
    if (!$idx || $idx->num_rows === 0) {
        @$db->query('ALTER TABLE parties ADD KEY parties_branch (company_id, branch_id)');
    }
    folio_split_party_catalogs($db);
}

/**
 * Shared client list → one party row per location that used them.
 * Unused Head office names stay off a branch portal until that shop adds its own.
 */
function folio_split_party_catalogs(mysqli $db): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    if (!db_has_column($db, 'parties', 'branch_id') || !db_has_column($db, 'documents', 'branch_id')) {
        return;
    }
    $hasEntity = db_has_column($db, 'parties', 'entity');
    $hasProfile = db_has_column($db, 'parties', 'profile');
    $hasStatus = db_has_column($db, 'parties', 'status');
    $parties = @$db->query('SELECT id, company_id FROM parties');
    if (!$parties) {
        return;
    }
    while ($party = $parties->fetch_assoc()) {
        $id = (int) ($party['id'] ?? 0);
        $cid = (int) ($party['company_id'] ?? 0);
        if ($id < 1 || $cid < 1) {
            continue;
        }
        $used = [];
        $q = @$db->query(
            "SELECT DISTINCT COALESCE(branch_id, 0) AS branch_id
             FROM documents WHERE company_id = {$cid} AND party_id = {$id}"
        );
        if ($q) {
            while ($row = $q->fetch_assoc()) {
                $used[(int) ($row['branch_id'] ?? 0)] = true;
            }
        }
        if (!$used) {
            continue;
        }
        $homes = array_keys($used);
        sort($homes, SORT_NUMERIC);
        $keep = in_array(0, $homes, true) ? 0 : (int) $homes[0];
        @$db->query("UPDATE parties SET branch_id = {$keep} WHERE id = {$id} AND company_id = {$cid}");
        foreach ($homes as $bid) {
            $bid = (int) $bid;
            if ($bid === $keep) {
                continue;
            }
            $cols = 'company_id, branch_id, name, kind, tin, phone, phone2, email, address, city, country, contact_person, notes';
            $sel = "company_id, {$bid}, name, kind, tin, phone, phone2, email, address, city, country, contact_person, notes";
            if ($hasStatus) {
                $cols .= ', status';
                $sel .= ', COALESCE(status, \'active\')';
            }
            if ($hasEntity) {
                $cols .= ', entity';
                $sel .= ', COALESCE(entity, \'person\')';
            }
            if ($hasProfile) {
                $cols .= ', profile';
                $sel .= ', profile';
            }
            $ok = @$db->query(
                "INSERT INTO parties ({$cols})
                 SELECT {$sel} FROM parties WHERE id = {$id} AND company_id = {$cid}"
            );
            $newId = (int) $db->insert_id;
            if (!$ok || $newId < 1) {
                continue;
            }
            @$db->query(
                "UPDATE documents SET party_id = {$newId}
                 WHERE company_id = {$cid} AND party_id = {$id} AND COALESCE(branch_id, 0) = {$bid}"
            );
        }
    }
}

function folio_migrate(mysqli $db): void
{
    static $done = false;
    if ($done) {
        return;
    }
    // Soft schema ensures use @query / failed prepares; PHP 8+ mysqli exceptions abort otherwise.
    mysqli_report(MYSQLI_REPORT_OFF);

    // Fast path: after the first successful ensure pass, skip dozens of SHOW COLUMNS per request.
    // Stamp filename already includes the schema stamp, so a code change invalidates the file.
    // Do not SHOW COLUMNS here - that was re-introducing a schema round-trip on every warm hit.
    $ready = folio_schema_ready_file();
    if (is_file($ready)) {
        // One-shot stock cleanup can still run after warm (flagged in schema_meta).
        folio_dedupe_stock_items($db);
        $done = true;
        return;
    }

    try {
    folio_ensure_php_sessions($db);
    folio_ensure_doc_email_not_login($db);
    folio_ensure_branding_phone_wide($db);
    folio_ensure_landing_package_prices($db);
    folio_migrate_testing_logins_vellisys($db);
    folio_ensure_platform_expenses($db);
    folio_ensure_platform_banking($db);
    folio_ensure_logo_bg($db);
    folio_ensure_optional_doc_party($db);
    folio_ensure_receipt_comments($db);
    folio_ensure_kind_doc_templates($db);
    folio_ensure_company_modules($db);
    folio_ensure_thanks_message($db);
    folio_ensure_thermal_width_mm($db);
    folio_ensure_party_status($db);
    folio_ensure_branches($db);
    folio_ensure_trust_logos($db);
    folio_ensure_user_limits($db);
    folio_ensure_package_branch_copy($db);
    folio_ensure_signature($db);
    folio_ensure_brand_assets($db);
    folio_ensure_company_tax($db);
    folio_ensure_company_admins($db);
    folio_ensure_notification_dismissals($db);
    if (function_exists('folio_ensure_self_register_otps')) {
        folio_ensure_self_register_otps($db);
    }
    if (function_exists('vapid_ensure_tables')) {
        vapid_ensure_tables();
    }
    folio_ensure_ofagros_pro_plan($db);
    folio_ensure_clear_ofagros_logo_leak($db);
    folio_ensure_stock($db);
    folio_ensure_stock_branches($db);
    folio_ensure_party_branches($db);
    folio_ensure_access_addons($db);
    folio_ensure_testing_pro_addons($db);
    folio_migrate_client_profile($db);
    folio_ensure_banking($db);
    folio_ensure_pnl_branch_books($db);
    folio_ensure_document_payments($db);
    folio_ensure_personal_creditors($db);
    folio_migrate_sales_field($db);
    folio_ensure_purge_ofagros_fees($db);
    folio_ensure_company_sales_agent($db);
    folio_ensure_fee_proportional_expiry($db);
    folio_ensure_expiry_grace($db);
    folio_ensure_renewal_orders($db);
    folio_ensure_platform_alert_company($db);
    folio_ensure_company_sms_credits($db);
    // company_sms_orders + schedules live inside folio_ensure_company_sms_credits (stamp 94).
    folio_ensure_company_sms_schedules($db);
    folio_ensure_company_sms_templates($db);
    folio_ensure_company_efris($db);
    folio_ensure_sms_expired_notice($db);
    folio_ensure_renewal_invoice($db);
    folio_ensure_wholesale_prices($db);
    folio_ensure_company_records($db);
    folio_ensure_desk_presence_log($db);

    $tables = $db->query("SHOW TABLES LIKE 'users'");
    if (!$tables || $tables->num_rows === 0) {
        return;
    }

    $db->query("CREATE TABLE IF NOT EXISTS schema_meta (
      k VARCHAR(40) PRIMARY KEY,
      v VARCHAR(40) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $verRow = $db->query("SELECT v FROM schema_meta WHERE k='version'");
    $ver = 0;
    if ($verRow && ($r = $verRow->fetch_assoc())) {
        $ver = (int) $r['v'];
    }

    // Numbered migrations below must still run when version is already 50+.
    // (Older code returned early at >= 50 / >= 48 and skipped testing_mode, sales_agent_id, etc.)
    try {
        folio_ensure_public_tables($db);
    } catch (Throwable $e) {
        error_log('Vellisys public tables: ' . $e->getMessage());
    }

    if ($ver < 16) {
    $db->query("CREATE TABLE IF NOT EXISTS companies (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      name VARCHAR(160) NOT NULL,
      status ENUM('onboarding','live','suspended') NOT NULL DEFAULT 'onboarding',
      plan ENUM('starter','sme','office') NOT NULL DEFAULT 'sme',
      notes TEXT,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    if (!db_has_column($db, 'users', 'role')) {
        $db->query("ALTER TABLE users ADD COLUMN role ENUM('platform','member') NOT NULL DEFAULT 'member'");
    }
    if (!db_has_column($db, 'users', 'company_id')) {
        $db->query("ALTER TABLE users ADD COLUMN company_id INT UNSIGNED NULL");
    }
    if (!db_has_column($db, 'branding', 'company_id')) {
        $db->query("ALTER TABLE branding ADD COLUMN company_id INT UNSIGNED NULL");
    }
    if (!db_has_column($db, 'parties', 'company_id')) {
        $db->query("ALTER TABLE parties ADD COLUMN company_id INT UNSIGNED NULL");
    }
    if (!db_has_column($db, 'documents', 'company_id')) {
        $db->query("ALTER TABLE documents ADD COLUMN company_id INT UNSIGNED NULL");
    }
    if (!db_has_column($db, 'documents', 'letter_template')) {
        $db->query("ALTER TABLE documents ADD COLUMN letter_template VARCHAR(40) NULL");
    }
    if (!db_has_column($db, 'branding', 'currency')) {
        $db->query("ALTER TABLE branding ADD COLUMN currency CHAR(3) NOT NULL DEFAULT 'UGX'");
    }
    if (!db_has_column($db, 'documents', 'currency')) {
        $db->query("ALTER TABLE documents ADD COLUMN currency CHAR(3) NOT NULL DEFAULT 'UGX'");
    }

    $itemRate = $db->query("SHOW COLUMNS FROM document_items LIKE 'rate'");
    $itemCol = $itemRate ? $itemRate->fetch_assoc() : null;
    if ($itemCol && (stripos((string) $itemCol['Type'], 'bigint') !== false || stripos((string) $itemCol['Type'], 'int') !== false)) {
        $db->query('ALTER TABLE document_items MODIFY rate DECIMAL(16,2) NOT NULL DEFAULT 0');
    }
    $itemQty = $db->query("SHOW COLUMNS FROM document_items LIKE 'qty'");
    $qtyCol = $itemQty ? $itemQty->fetch_assoc() : null;
    if ($qtyCol && (stripos((string) $qtyCol['Type'], 'int') !== false || stripos((string) $qtyCol['Type'], 'decimal(10') !== false)) {
        $db->query('ALTER TABLE document_items MODIFY qty DECIMAL(12,2) NOT NULL DEFAULT 1');
    }
    $alloc = $db->query("SHOW COLUMNS FROM documents LIKE 'allocated_amount'");
    $allocCol = $alloc ? $alloc->fetch_assoc() : null;
    if ($allocCol && (stripos((string) $allocCol['Type'], 'bigint') !== false || stripos((string) $allocCol['Type'], 'int') !== false)) {
        $db->query('ALTER TABLE documents MODIFY allocated_amount DECIMAL(16,2) NULL');
    }

    $brandId = $db->query("SHOW COLUMNS FROM branding LIKE 'id'");
    $brandCol = $brandId ? $brandId->fetch_assoc() : null;
    if ($brandCol && stripos((string) $brandCol['Type'], 'tinyint') !== false) {
        $db->query('ALTER TABLE branding MODIFY id INT UNSIGNED NOT NULL AUTO_INCREMENT');
    }

    $co = $db->query('SELECT COUNT(*) c FROM companies')->fetch_assoc();
    if ((int) $co['c'] === 0) {
        $db->query("INSERT INTO companies (name, status, plan) VALUES ('Ofagros Limited', 'live', 'office')");
    }
    $cid = (int) $db->query('SELECT id FROM companies ORDER BY id LIMIT 1')->fetch_assoc()['id'];
    $db->query("UPDATE users SET company_id = {$cid} WHERE role = 'member' AND company_id IS NULL");
    $db->query("UPDATE branding SET company_id = {$cid} WHERE company_id IS NULL");
    $db->query("UPDATE parties SET company_id = {$cid} WHERE company_id IS NULL");
    $db->query("UPDATE documents SET company_id = {$cid} WHERE company_id IS NULL");

    $brandCoIdx = $db->query("SHOW INDEX FROM branding WHERE Key_name = 'company_id'");
    if (!$brandCoIdx || $brandCoIdx->num_rows === 0) {
        $db->query('ALTER TABLE branding ADD UNIQUE KEY company_id (company_id)');
    }

    $idx = $db->query("SHOW INDEX FROM documents WHERE Key_name = 'number'");
    if ($idx && $idx->num_rows > 0) {
        $db->query('ALTER TABLE documents DROP INDEX number');
    }
    $idx2 = $db->query("SHOW INDEX FROM documents WHERE Key_name = 'company_number'");
    if (!$idx2 || $idx2->num_rows === 0) {
        $db->query('ALTER TABLE documents ADD UNIQUE KEY company_number (company_id, number)');
    }
    $idx3 = $db->query("SHOW INDEX FROM documents WHERE Key_name = 'company_kind_date'");
    if (!$idx3 || $idx3->num_rows === 0) {
        $db->query('ALTER TABLE documents ADD KEY company_kind_date (company_id, kind, date)');
    }
    if (!db_has_column($db, 'branding', 'letter_templates')) {
        $db->query('ALTER TABLE branding ADD COLUMN letter_templates TEXT NULL');
    }
    if (!db_has_column($db, 'branding', 'doc_template')) {
        $db->query("ALTER TABLE branding ADD COLUMN doc_template VARCHAR(40) NOT NULL DEFAULT 'folio'");
    }
    if (!db_has_column($db, 'documents', 'doc_template')) {
        $db->query('ALTER TABLE documents ADD COLUMN doc_template VARCHAR(40) NULL');
    }
    if (!db_has_column($db, 'branding', 'brand_accent')) {
        $db->query("ALTER TABLE branding ADD COLUMN brand_accent VARCHAR(7) NOT NULL DEFAULT '#C6A15B'");
    }
    if (!db_has_column($db, 'branding', 'brand_deep')) {
        $db->query("ALTER TABLE branding ADD COLUMN brand_deep VARCHAR(7) NOT NULL DEFAULT '#1F3A12'");
    }

    if (!db_has_column($db, 'document_items', 'item_name')) {
        $db->query("ALTER TABLE document_items ADD COLUMN item_name VARCHAR(160) NOT NULL DEFAULT '' AFTER document_id");
    }
    $descCol = $db->query("SHOW COLUMNS FROM document_items LIKE 'description'");
    $descInfo = $descCol ? $descCol->fetch_assoc() : null;
    if ($descInfo && stripos((string) $descInfo['Type'], 'text') === false) {
        $db->query('ALTER TABLE document_items MODIFY description TEXT NOT NULL');
    }
    if (!db_has_column($db, 'branding', 'fx_ugx_per_usd')) {
        $db->query('ALTER TABLE branding ADD COLUMN fx_ugx_per_usd DECIMAL(12,4) NOT NULL DEFAULT 3700');
    }

    $db->query("CREATE TABLE IF NOT EXISTS signups (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      name VARCHAR(160) NOT NULL,
      company VARCHAR(160) NOT NULL,
      email VARCHAR(190) NOT NULL,
      phone VARCHAR(40) NOT NULL DEFAULT '',
      status ENUM('new','contacted','onboarded','declined') NOT NULL DEFAULT 'new',
      company_id INT UNSIGNED NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY status_created (status, created_at),
      KEY email (email)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    folio_ensure_platform_admin($db);

    folio_migrate_landing_cards($db);
    folio_refresh_landing_copy($db);

    $db->query("CREATE TABLE IF NOT EXISTS questions (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      name VARCHAR(120) NOT NULL,
      email VARCHAR(190) NOT NULL,
      phone VARCHAR(40) NOT NULL DEFAULT '',
      message TEXT NOT NULL,
      ip_hash CHAR(64) NOT NULL DEFAULT '',
      status ENUM('new','read','replied') NOT NULL DEFAULT 'new',
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY status_created (status, created_at),
      KEY email (email)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    folio_migrate_trust_clients($db);
    folio_migrate_subscriptions($db);
    }

    if ($ver < 20) {
        folio_migrate_mailboxes($db);
        folio_migrate_fees($db);
        folio_migrate_email_from($db);
        folio_refresh_landing_copy($db);
    }

    folio_migrate_landing_reviews($db);
    if ($ver < 22) {
        folio_migrate_desk_kinds($db);
    }
    if ($ver < 23) {
        folio_migrate_signup_source($db);
    }
    if ($ver < 24) {
        folio_migrate_landing_ticker($db);
    }
    if ($ver < 25) {
        folio_migrate_desk_users($db);
    }
    if ($ver < 26) {
        folio_migrate_website_orders($db);
    }
    if ($ver < 27) {
        folio_migrate_landing_pricing($db);
    }
    if ($ver < 28) {
        folio_migrate_order_country($db);
    }
    if ($ver < 29) {
        folio_migrate_order_pending_mail($db);
    }
    if ($ver < 30) {
        folio_migrate_landing_testimonials($db);
    }
    if ($ver < 31) {
        folio_migrate_positioning_ticker($db);
    }
    if ($ver < 32) {
        $db->query("UPDATE landing_pricing SET term_label = 'per year' WHERE LOWER(TRIM(term_label)) = 'first year'");
        $db->query("UPDATE landing_pricing SET lead = REPLACE(lead, 'First year,', 'Billed per year,')");
    }
    if ($ver < 33) {
        folio_migrate_form_indexes($db);
    }
    if ($ver < 34) {
        folio_migrate_onboard_steps($db);
    }
    if ($ver < 35) {
        folio_migrate_self_onboard($db);
        folio_migrate_site_visits($db);
    }
    if ($ver < 36) {
        folio_migrate_join_and_copy($db);
    }
    if ($ver < 37) {
        folio_migrate_planner($db);
    }
    if ($ver < 38) {
        folio_migrate_pnl($db);
    }
    if ($ver < 39) {
        folio_ensure_notification_dismissals($db);
        folio_ensure_ofagros_pro_plan($db);
    }
    if ($ver < 40) {
        folio_ensure_company_tax($db);
    }
    if ($ver < 41) {
        folio_migrate_desk_activity($db);
        folio_migrate_planner_goals($db);
    }
    if ($ver < 42) {
        folio_migrate_public_voice($db);
    }
    if ($ver < 44) {
        folio_migrate_platform_ops($db);
    }
    if ($ver < 45) {
        folio_migrate_company_locations($db);
    }
    if ($ver < 46) {
        folio_migrate_term_and_welcome($db);
    }
    if ($ver < 47) {
        folio_migrate_company_timezone($db);
    }
    if ($ver < 48) {
        folio_migrate_client_profile($db);
    }
    if ($ver < 49) {
        folio_ensure_banking($db);
    }
    if ($ver < 50) {
        folio_migrate_sales_field($db);
    }
    if ($ver < 51) {
        folio_migrate_purge_ofagros_fees($db);
    }
    if ($ver < 52) {
        folio_migrate_testing_mode($db);
    }
    if ($ver < 53) {
        folio_migrate_branding_tagline_from_nature($db);
    }
    if ($ver < 54) {
        folio_migrate_clear_unsaved_taglines($db);
    }
    if ($ver < 55) {
        folio_migrate_company_sales_agent($db);
    }

    $db->query("REPLACE INTO schema_meta (k, v) VALUES ('version', '55')");
    // Mark schema warm so the next HTTP request skips ensure_* work.
    @file_put_contents($ready, folio_schema_stamp() . "\n" . date('c'), LOCK_EX);
    $done = true;
    } finally {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    }
}

/** Always-safe ensure: companies.sales_agent_id for assignment / sales portal. */
function folio_ensure_company_sales_agent(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    folio_migrate_company_sales_agent($db);
}

/** Sales-agent testing desks: trial companies owned by an agent (default 1 month). */
function folio_migrate_testing_mode(mysqli $db): void
{
    if (!db_has_column($db, 'companies', 'testing_mode')) {
        @$db->query('ALTER TABLE companies ADD COLUMN testing_mode TINYINT(1) NOT NULL DEFAULT 0');
        db_has_column($db, 'companies', 'testing_mode', true);
    }
    if (!db_has_column($db, 'companies', 'testing_owner_id')) {
        @$db->query('ALTER TABLE companies ADD COLUMN testing_owner_id INT UNSIGNED NULL');
        db_has_column($db, 'companies', 'testing_owner_id', true);
    }
    if (!db_has_column($db, 'companies', 'testing_expires_at')) {
        @$db->query('ALTER TABLE companies ADD COLUMN testing_expires_at DATETIME NULL');
        db_has_column($db, 'companies', 'testing_expires_at', true);
    }
    @$db->query('CREATE INDEX idx_companies_testing ON companies (testing_mode, testing_owner_id)');
}

/** Legacy: previously copied nature into tagline (no longer desired). */
function folio_migrate_branding_tagline_from_nature(mysqli $db): void
{
    // Intentionally empty - taglines are client-saved only.
    unset($db);
}

/** Clear taglines that were auto-copied from nature of business (client never saved them). */
function folio_migrate_clear_unsaved_taglines(mysqli $db): void
{
    if (!db_has_column($db, 'companies', 'nature_of_business') || !db_has_column($db, 'branding', 'tagline')) {
        return;
    }
    @$db->query(
        "UPDATE branding b
         INNER JOIN companies c ON c.id = b.company_id
         SET b.tagline = ''
         WHERE c.nature_of_business IS NOT NULL
           AND TRIM(c.nature_of_business) <> ''
           AND (
             TRIM(b.tagline) = TRIM(c.nature_of_business)
             OR TRIM(b.tagline) = LEFT(TRIM(c.nature_of_business), 180)
           )"
    );
}

/** Permanent sales-agent owner on a company (support + counted sale). */
function folio_migrate_company_sales_agent(mysqli $db): void
{
    if (!db_has_column($db, 'companies', 'sales_agent_id')) {
        @$db->query('ALTER TABLE companies ADD COLUMN sales_agent_id INT UNSIGNED NULL');
        db_has_column($db, 'companies', 'sales_agent_id', true);
    }
    @$db->query('CREATE INDEX idx_companies_sales_agent ON companies (sales_agent_id)');
    // Backfill from the newest onboarded lead linked to each live company.
    if (db_has_column($db, 'sales_leads', 'company_id') && db_has_column($db, 'sales_leads', 'agent_id')) {
        @$db->query(
            "UPDATE companies c
             INNER JOIN sales_leads l ON l.id = (
               SELECT l2.id FROM sales_leads l2
               WHERE l2.company_id = c.id
                 AND l2.status = 'onboarded'
                 AND l2.deleted_at IS NULL
               ORDER BY l2.updated_at DESC, l2.id DESC
               LIMIT 1
             )
             SET c.sales_agent_id = l.agent_id
             WHERE c.sales_agent_id IS NULL
               AND COALESCE(c.testing_mode, 0) = 0"
        );
    }
}

function folio_migrate_platform_ops(mysqli $db): void
{
    if (!db_has_column($db, 'users', 'last_seen_at')) {
        $db->query('ALTER TABLE users ADD COLUMN last_seen_at DATETIME NULL');
        db_has_column($db, 'users', 'last_seen_at', true);
    }
    if (!db_has_column($db, 'users', 'last_login_at')) {
        $db->query('ALTER TABLE users ADD COLUMN last_login_at DATETIME NULL');
        $db->query('UPDATE users SET last_login_at = first_login_at WHERE last_login_at IS NULL AND first_login_at IS NOT NULL');
        db_has_column($db, 'users', 'last_login_at', true);
    }
    $db->query("CREATE TABLE IF NOT EXISTS platform_fee_ledger (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NULL,
      source VARCHAR(20) NOT NULL DEFAULT 'term',
      amount DECIMAL(14,2) NOT NULL DEFAULT 0,
      currency CHAR(3) NOT NULL DEFAULT 'USD',
      amount_usd DECIMAL(14,2) NOT NULL DEFAULT 0,
      occurred_at DATETIME NOT NULL,
      note VARCHAR(190) NULL,
      KEY occurred (occurred_at),
      KEY company (company_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->query("CREATE TABLE IF NOT EXISTS platform_perf_samples (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      ms INT UNSIGNED NOT NULL DEFAULT 0,
      path VARCHAR(120) NOT NULL DEFAULT '',
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY created_at (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $count = $db->query('SELECT COUNT(*) AS c FROM platform_fee_ledger');
    $n = $count ? (int) $count->fetch_assoc()['c'] : 0;
    if ($n === 0) {
        $orders = @$db->query("SELECT company_id, amount, currency, updated_at FROM website_orders WHERE status = 'paid' AND amount > 0");
        if ($orders) {
            $ins = $db->prepare('INSERT INTO platform_fee_ledger (company_id, source, amount, currency, amount_usd, occurred_at, note) VALUES (?,?,?,?,?,?,?)');
            while ($o = $orders->fetch_assoc()) {
                $amt = (float) $o['amount'];
                $ccy = strtoupper((string) ($o['currency'] ?: 'USD'));
                $usd = $amt;
                if (function_exists('platform_convert')) {
                    $usd = platform_convert($amt, $ccy, 'USD');
                }
                $src = 'checkout';
                $note = 'Package payment';
                $when = (string) ($o['updated_at'] ?? date('Y-m-d H:i:s'));
                $cid = (int) ($o['company_id'] ?? 0);
                $ins->bind_param('isdsdss', $cid, $src, $amt, $ccy, $usd, $when, $note);
                $ins->execute();
            }
        }
        $cos = @$db->query("SELECT id, name, fee_paid, fee_currency, paid_from, created_at FROM companies WHERE fee_paid > 0");
        if ($cos) {
            $ins = $db->prepare('INSERT INTO platform_fee_ledger (company_id, source, amount, currency, amount_usd, occurred_at, note) VALUES (?,?,?,?,?,?,?)');
            while ($c = $cos->fetch_assoc()) {
                $cid = (int) $c['id'];
                $has = $db->query('SELECT id FROM platform_fee_ledger WHERE company_id = ' . $cid . " AND source = 'checkout' LIMIT 1");
                if ($has && $has->num_rows > 0) {
                    continue;
                }
                $amt = (float) $c['fee_paid'];
                $ccy = strtoupper((string) ($c['fee_currency'] ?: 'USD'));
                $usd = function_exists('platform_convert') ? platform_convert($amt, $ccy, 'USD') : $amt;
                $src = 'term';
                $note = 'Paid term for ' . (string) $c['name'];
                $when = (string) (($c['paid_from'] ?? '') !== '' ? $c['paid_from'] . ' 12:00:00' : ($c['created_at'] ?? date('Y-m-d H:i:s')));
                $ins->bind_param('isdsdss', $cid, $src, $amt, $ccy, $usd, $when, $note);
                $ins->execute();
            }
        }
    }
    @$db->query("UPDATE landing_ticker SET body = REPLACE(REPLACE(body, '-', '-'), '-', '-')");
    @$db->query("UPDATE landing_cards SET body = REPLACE(REPLACE(body, '-', '-'), '-', '-')");
    if (function_exists('folio_cache_bust')) {
        folio_cache_bust();
    }
}

function folio_migrate_company_locations(mysqli $db): void
{
    $cols = [
        'loc_office' => 'VARCHAR(80) NOT NULL DEFAULT \'\'',
        'loc_street' => 'VARCHAR(160) NOT NULL DEFAULT \'\'',
        'loc_city' => 'VARCHAR(120) NOT NULL DEFAULT \'\'',
        'loc_region' => 'VARCHAR(120) NOT NULL DEFAULT \'\'',
        'loc_country' => 'VARCHAR(80) NOT NULL DEFAULT \'\'',
    ];
    foreach ($cols as $col => $def) {
        if (!db_has_column($db, 'companies', $col)) {
            $db->query("ALTER TABLE companies ADD COLUMN `$col` $def");
            db_has_column($db, 'companies', $col, true);
        }
    }
}

function folio_migrate_planner(mysqli $db): void
{
    if (!db_has_column($db, 'companies', 'planner_enabled')) {
        $db->query('ALTER TABLE companies ADD COLUMN planner_enabled TINYINT(1) NOT NULL DEFAULT 0');
        // Business (sme) and Pro (office) get Planner on by default when the flag is introduced.
        $db->query("UPDATE companies SET planner_enabled = 1 WHERE plan IN ('sme','office')");
    }

    $db->query("CREATE TABLE IF NOT EXISTS planner_notes (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NOT NULL,
      user_id INT UNSIGNED NOT NULL DEFAULT 0,
      title VARCHAR(190) NOT NULL,
      body TEXT NULL,
      priority ENUM('low','normal','high','essential') NOT NULL DEFAULT 'normal',
      pinned TINYINT(1) NOT NULL DEFAULT 0,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      KEY company_id (company_id),
      KEY company_priority (company_id, priority)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->query("CREATE TABLE IF NOT EXISTS planner_budget_items (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NOT NULL,
      user_id INT UNSIGNED NOT NULL DEFAULT 0,
      title VARCHAR(190) NOT NULL,
      category VARCHAR(120) NOT NULL DEFAULT 'General',
      kind ENUM('income','expense') NOT NULL DEFAULT 'expense',
      amount DECIMAL(14,2) NOT NULL DEFAULT 0,
      month_key CHAR(7) NOT NULL,
      notes TEXT NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY company_month (company_id, month_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->query("CREATE TABLE IF NOT EXISTS planner_events (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NOT NULL,
      user_id INT UNSIGNED NOT NULL DEFAULT 0,
      title VARCHAR(190) NOT NULL,
      body TEXT NULL,
      event_date DATE NOT NULL,
      event_time TIME NULL,
      end_date DATE NULL,
      kind ENUM('appointment','deadline','program','reminder','other') NOT NULL DEFAULT 'appointment',
      priority ENUM('low','normal','high','essential') NOT NULL DEFAULT 'normal',
      party_id INT UNSIGNED NULL,
      document_id INT UNSIGNED NULL,
      done TINYINT(1) NOT NULL DEFAULT 0,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      KEY company_date (company_id, event_date),
      KEY company_done (company_id, done)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    folio_migrate_planner_goals($db);
}

function folio_migrate_onboard_steps(mysqli $db): void
{
    if (!db_has_column($db, 'companies', 'onboard_steps')) {
        $db->query('ALTER TABLE companies ADD COLUMN onboard_steps TEXT NULL');
    }
}

function folio_migrate_join_and_copy(mysqli $db): void
{
    $db->query("UPDATE landing_ticker SET body = 'Branded books for companies anywhere in the world.' WHERE body LIKE '%QuickBooks%'");
    $db->query("UPDATE landing_pricing SET register_label = 'register without paying', register_copy = 'Prefer we onboard you? {register}. You can also {demo}.' WHERE id > 0 AND (register_label = 'register without paying' OR register_copy LIKE '%Prefer we onboard you%' OR register_copy LIKE '%Prefer a call first%')");
    $pkgs = [];
    $res = $db->query('SELECT id, pkg_key, name, cta, points FROM landing_packages ORDER BY sort, id');
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $pkgs[] = $row;
        }
    }
    foreach ($pkgs as $i => $pkg) {
        $name = (string) ($pkg['name'] ?? '');
        $cta = (string) ($pkg['cta'] ?? '');
        $points = (string) ($pkg['points'] ?? '');
        $nextCta = $cta;
        if ($name !== '' && preg_match('/^Select\s+(Quill|Ledger|Crest)$/iu', $cta) && stripos($cta, $name) === false) {
            $nextCta = 'Select ' . $name;
        }
        $nextPoints = $points;
        if ($i > 0 && preg_match('/Everything in (Quill|Ledger|Crest)/iu', $points)) {
            $prev = (string) ($pkgs[$i - 1]['name'] ?? '');
            if ($prev !== '') {
                $nextPoints = preg_replace('/Everything in (Quill|Ledger|Crest)/iu', 'Everything in ' . $prev, $points) ?? $points;
            }
        }
        if ($nextCta !== $cta || $nextPoints !== $points) {
            $stmt = $db->prepare('UPDATE landing_packages SET cta=?, points=? WHERE id=?');
            if ($stmt) {
                $id = (int) $pkg['id'];
                $stmt->bind_param('ssi', $nextCta, $nextPoints, $id);
                $stmt->execute();
            }
        }
    }
}

function folio_migrate_self_onboard(mysqli $db): void
{
    if (!db_has_column($db, 'website_orders', 'company_id')) {
        $db->query('ALTER TABLE website_orders ADD COLUMN company_id INT UNSIGNED NULL');
    }
    if (!db_has_column($db, 'website_orders', 'onboard_token')) {
        $db->query('ALTER TABLE website_orders ADD COLUMN onboard_token VARCHAR(64) NULL');
    }
    if (!db_has_column($db, 'users', 'first_login_at')) {
        $db->query('ALTER TABLE users ADD COLUMN first_login_at DATETIME NULL');
        $db->query("UPDATE users SET first_login_at = created_at WHERE first_login_at IS NULL AND role <> 'platform'");
    }
    $db->query("UPDATE landing_pricing SET register_label = 'Ask a question', register_copy = 'Prefer a call first? {register}', lead = REPLACE(lead, 'Pay, then a Vellisys admin contacts you to open the desk.', 'Pay, then set your admin email and password and finish branding on Settings.') WHERE id > 0");
}

function folio_migrate_site_visits(mysqli $db): void
{
    $db->query("CREATE TABLE IF NOT EXISTS site_visits (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      occurred_at DATETIME NOT NULL,
      path VARCHAR(190) NOT NULL DEFAULT '',
      page_kind VARCHAR(20) NOT NULL DEFAULT 'other',
      country CHAR(2) NOT NULL DEFAULT '',
      country_name VARCHAR(80) NOT NULL DEFAULT '',
      is_app TINYINT UNSIGNED NOT NULL DEFAULT 0,
      device VARCHAR(20) NOT NULL DEFAULT 'desktop',
      ip_hash CHAR(40) NOT NULL DEFAULT '',
      KEY occurred_at (occurred_at),
      KEY page_kind (page_kind),
      KEY country (country)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function folio_migrate_form_indexes(mysqli $db): void
{
    $add = static function (mysqli $db, string $table, string $name, string $ddl): void {
        $exists = @$db->query("SHOW TABLES LIKE '" . $db->real_escape_string($table) . "'");
        if (!$exists || $exists->num_rows === 0) {
            return;
        }
        $idx = @$db->query("SHOW INDEX FROM `{$table}` WHERE Key_name = '" . $db->real_escape_string($name) . "'");
        if ($idx && $idx->num_rows === 0) {
            $db->query($ddl);
        }
    };
    $add($db, 'questions', 'ip_hash_created', 'ALTER TABLE questions ADD KEY ip_hash_created (ip_hash, created_at)');
    $add($db, 'signups', 'email_status', 'ALTER TABLE signups ADD KEY email_status (email, status)');
    $add($db, 'website_orders', 'email_created', 'ALTER TABLE website_orders ADD KEY email_created (email, created_at)');
}

function folio_migrate_desk_users(mysqli $db): void
{
    if (!db_has_column($db, 'companies', 'user_limit')) {
        $db->query('ALTER TABLE companies ADD COLUMN user_limit TINYINT UNSIGNED NOT NULL DEFAULT 3');
    }
    $db->query('UPDATE companies SET user_limit = 3 WHERE user_limit IS NULL OR user_limit < 1 OR user_limit > 3');
    if (!db_has_column($db, 'users', 'job_title')) {
        $db->query("ALTER TABLE users ADD COLUMN job_title VARCHAR(80) NOT NULL DEFAULT '' AFTER name");
    }
    if (!db_has_column($db, 'users', 'access')) {
        $db->query("ALTER TABLE users ADD COLUMN access VARCHAR(20) NOT NULL DEFAULT 'books' AFTER role");
    }
    $db->query("ALTER TABLE users MODIFY role ENUM('platform','admin','member') NOT NULL DEFAULT 'member'");
    $companies = $db->query('SELECT id FROM companies');
    if ($companies) {
        while ($c = $companies->fetch_assoc()) {
            $cid = (int) $c['id'];
            $first = $db->query('SELECT id FROM users WHERE company_id = ' . $cid . " AND role <> 'platform' ORDER BY id ASC LIMIT 1");
            $row = $first ? $first->fetch_assoc() : null;
            if ($row) {
                $uid = (int) $row['id'];
                $db->query("UPDATE users SET role = 'admin', access = 'admin' WHERE id = " . $uid);
            }
            $db->query("UPDATE users SET access = 'books' WHERE company_id = " . $cid . " AND role = 'member' AND (access = '' OR access = 'admin')");
        }
    }
}

function folio_migrate_landing_ticker(mysqli $db): void
{
    $db->query("CREATE TABLE IF NOT EXISTS landing_ticker (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      body VARCHAR(220) NOT NULL,
      sort INT NOT NULL DEFAULT 0,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY sort_id (sort, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $count = $db->query('SELECT COUNT(*) AS c FROM landing_ticker');
    $n = $count ? (int) ($count->fetch_assoc()['c'] ?? 0) : 0;
    if ($n > 0) {
        return;
    }
    foreach (landing_ticker_defaults() as $c) {
        $stmt = $db->prepare('INSERT INTO landing_ticker (body, sort) VALUES (?,?)');
        $stmt->bind_param('si', $c['body'], $c['sort']);
        $stmt->execute();
        $stmt->close();
    }
}

function folio_ensure_public_tables(mysqli $db): void
{
    try {
        if (!db_has_column($db, 'users', 'job_title')) {
            $db->query("ALTER TABLE users ADD COLUMN job_title VARCHAR(80) NOT NULL DEFAULT '' AFTER name");
        }
        if (!db_has_column($db, 'users', 'access')) {
            $db->query("ALTER TABLE users ADD COLUMN access VARCHAR(20) NOT NULL DEFAULT 'books' AFTER role");
        }
    } catch (Throwable $e) {
        error_log('Vellisys users columns: ' . $e->getMessage());
    }
    try {
        if (!db_has_column($db, 'companies', 'user_limit')) {
            $db->query('ALTER TABLE companies ADD COLUMN user_limit TINYINT UNSIGNED NOT NULL DEFAULT 3');
        }
    } catch (Throwable $e) {
        error_log('Vellisys companies columns: ' . $e->getMessage());
    }
    try {
        folio_migrate_website_orders($db);
        folio_migrate_order_country($db);
        folio_migrate_order_pending_mail($db);
    } catch (Throwable $e) {
        error_log('Vellisys website_orders: ' . $e->getMessage());
    }

    $db->query("CREATE TABLE IF NOT EXISTS signups (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      name VARCHAR(160) NOT NULL,
      company VARCHAR(160) NOT NULL,
      email VARCHAR(190) NOT NULL,
      phone VARCHAR(40) NOT NULL DEFAULT '',
      status ENUM('new','contacted','onboarded','declined') NOT NULL DEFAULT 'new',
      source VARCHAR(20) NOT NULL DEFAULT 'register',
      note TEXT NULL,
      company_id INT UNSIGNED NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY status_created (status, created_at),
      KEY email (email)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    folio_migrate_signup_source($db);

    $db->query("CREATE TABLE IF NOT EXISTS questions (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      name VARCHAR(120) NOT NULL,
      email VARCHAR(190) NOT NULL,
      phone VARCHAR(40) NOT NULL DEFAULT '',
      message TEXT NOT NULL,
      ip_hash CHAR(64) NOT NULL DEFAULT '',
      status ENUM('new','read','replied') NOT NULL DEFAULT 'new',
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY status_created (status, created_at),
      KEY email (email)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    try {
        folio_migrate_landing_pricing($db);
    } catch (Throwable $e) {
        error_log('Vellisys landing pricing: ' . $e->getMessage());
    }
    try {
        $db->query("UPDATE landing_cards SET title = 'We call you', body = 'A Vellisys admin sees the sign-up and reaches out to onboard the company.' WHERE slot = 'steps_2' AND title = 'Request a quote'");
    } catch (Throwable $e) {
        error_log('Vellisys landing steps: ' . $e->getMessage());
    }
}

function folio_migrate_signup_source(mysqli $db): void
{
    if (!db_has_column($db, 'signups', 'source')) {
        $db->query("ALTER TABLE signups ADD COLUMN source VARCHAR(20) NOT NULL DEFAULT 'register'");
    }
    if (!db_has_column($db, 'signups', 'note')) {
        $db->query('ALTER TABLE signups ADD COLUMN note TEXT NULL');
    }
}

function folio_migrate_desk_kinds(mysqli $db): void
{
    if (!db_has_column($db, 'companies', 'enabled_kinds')) {
        $db->query("ALTER TABLE companies ADD COLUMN enabled_kinds TEXT NULL");
    }
    if (!db_has_column($db, 'companies', 'custom_doc')) {
        $db->query("ALTER TABLE companies ADD COLUMN custom_doc TEXT NULL");
    }
    $db->query("ALTER TABLE documents MODIFY kind ENUM('quotation','invoice','receipt','expense','letter','delivery','custom') NOT NULL");
    if (!db_has_column($db, 'documents', 'custom_values')) {
        $db->query("ALTER TABLE documents ADD COLUMN custom_values TEXT NULL");
    }
    if (!db_has_column($db, 'parties', 'contact_person')) {
        $db->query("ALTER TABLE parties ADD COLUMN contact_person VARCHAR(160) NULL");
    }
    if (!db_has_column($db, 'parties', 'phone2')) {
        $db->query("ALTER TABLE parties ADD COLUMN phone2 VARCHAR(40) NULL");
    }
    if (!db_has_column($db, 'parties', 'city')) {
        $db->query("ALTER TABLE parties ADD COLUMN city VARCHAR(120) NULL");
    }
    if (!db_has_column($db, 'parties', 'country')) {
        $db->query("ALTER TABLE parties ADD COLUMN country VARCHAR(80) NULL");
    }
    if (!db_has_column($db, 'parties', 'notes')) {
        $db->query("ALTER TABLE parties ADD COLUMN notes TEXT NULL");
    }
    $addr = $db->query("SHOW COLUMNS FROM parties LIKE 'address'");
    $col = $addr ? $addr->fetch_assoc() : null;
    if ($col && stripos((string) ($col['Type'] ?? ''), 'varchar') !== false) {
        $db->query('ALTER TABLE parties MODIFY address TEXT NULL');
    }
    $defaults = json_encode(['quotation', 'invoice', 'receipt', 'letter']);
    $db->query("UPDATE companies SET enabled_kinds = '" . $db->real_escape_string($defaults) . "' WHERE enabled_kinds IS NULL OR enabled_kinds = ''");
}

function folio_migrate_email_from(mysqli $db): void
{
    if (!db_has_column($db, 'emails', 'from_email')) {
        $db->query("ALTER TABLE emails ADD COLUMN from_email VARCHAR(190) NOT NULL DEFAULT '' AFTER to_email");
    }
}

function folio_migrate_term_and_welcome(mysqli $db): void
{
    $col = $db->query("SHOW COLUMNS FROM companies LIKE 'paid_term'");
    $info = $col ? $col->fetch_assoc() : null;
    $type = strtolower((string) ($info['Type'] ?? ''));
    if (!$info) {
        $db->query('ALTER TABLE companies ADD COLUMN paid_term DECIMAL(8,2) NOT NULL DEFAULT 0');
    } elseif (!str_contains($type, 'decimal')) {
        $db->query('ALTER TABLE companies MODIFY paid_term DECIMAL(8,2) NOT NULL DEFAULT 0');
    }
    $unit = $db->query("SHOW COLUMNS FROM companies LIKE 'paid_unit'");
    $uinfo = $unit ? $unit->fetch_assoc() : null;
    $utype = strtolower((string) ($uinfo['Type'] ?? ''));
    if (!$uinfo) {
        $db->query("ALTER TABLE companies ADD COLUMN paid_unit ENUM('weeks','months','years') NOT NULL DEFAULT 'months'");
    } elseif (!str_contains($utype, 'weeks')) {
        $db->query("ALTER TABLE companies MODIFY paid_unit ENUM('weeks','months','years') NOT NULL DEFAULT 'months'");
    }
    if (!db_has_column($db, 'users', 'welcome_pop_seen_at')) {
        $db->query('ALTER TABLE users ADD COLUMN welcome_pop_seen_at DATETIME NULL');
        $db->query("UPDATE users SET welcome_pop_seen_at = COALESCE(first_login_at, created_at, NOW()) WHERE welcome_pop_seen_at IS NULL AND role <> 'platform' AND first_login_at IS NOT NULL");
        db_has_column($db, 'users', 'welcome_pop_seen_at', true);
    }
}

function folio_migrate_company_timezone(mysqli $db): void
{
    if (!db_has_column($db, 'companies', 'timezone')) {
        $db->query("ALTER TABLE companies ADD COLUMN timezone VARCHAR(64) NOT NULL DEFAULT 'Africa/Kampala'");
        db_has_column($db, 'companies', 'timezone', true);
    }
}

function folio_migrate_client_profile(mysqli $db): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    if (!db_has_column($db, 'companies', 'nature_of_business')) {
        @$db->query("ALTER TABLE companies ADD COLUMN nature_of_business VARCHAR(120) NOT NULL DEFAULT ''");
        db_has_column($db, 'companies', 'nature_of_business', true);
    }
    if (!db_has_column($db, 'companies', 'client_audience')) {
        @$db->query("ALTER TABLE companies ADD COLUMN client_audience VARCHAR(20) NOT NULL DEFAULT 'both'");
        db_has_column($db, 'companies', 'client_audience', true);
    }
    if (!db_has_column($db, 'companies', 'client_fields')) {
        @$db->query('ALTER TABLE companies ADD COLUMN client_fields TEXT NULL');
        db_has_column($db, 'companies', 'client_fields', true);
    }
    if (!db_has_column($db, 'companies', 'line_columns')) {
        @$db->query('ALTER TABLE companies ADD COLUMN line_columns TEXT NULL');
        db_has_column($db, 'companies', 'line_columns', true);
    }
    if (!db_has_column($db, 'document_items', 'extra')) {
        @$db->query('ALTER TABLE document_items ADD COLUMN extra TEXT NULL');
        db_has_column($db, 'document_items', 'extra', true);
    }
    if (!db_has_column($db, 'parties', 'entity')) {
        @$db->query("ALTER TABLE parties ADD COLUMN entity VARCHAR(20) NOT NULL DEFAULT 'person'");
        db_has_column($db, 'parties', 'entity', true);
    }
    if (!db_has_column($db, 'parties', 'profile')) {
        @$db->query('ALTER TABLE parties ADD COLUMN profile TEXT NULL');
        db_has_column($db, 'parties', 'profile', true);
    }
    if (!db_has_column($db, 'documents', 'party_extras')) {
        @$db->query('ALTER TABLE documents ADD COLUMN party_extras TEXT NULL');
        db_has_column($db, 'documents', 'party_extras', true);
    }
    if (!db_has_column($db, 'signups', 'nature_of_business')) {
        @$db->query("ALTER TABLE signups ADD COLUMN nature_of_business VARCHAR(120) NOT NULL DEFAULT ''");
        db_has_column($db, 'signups', 'nature_of_business', true);
    }
}

function folio_migrate_subscriptions(mysqli $db): void
{
    if (!db_has_column($db, 'companies', 'paid_term')) {
        $db->query('ALTER TABLE companies ADD COLUMN paid_term DECIMAL(8,2) NOT NULL DEFAULT 0');
    }
    if (!db_has_column($db, 'companies', 'paid_unit')) {
        $db->query("ALTER TABLE companies ADD COLUMN paid_unit ENUM('weeks','months','years') NOT NULL DEFAULT 'months'");
    }
    if (!db_has_column($db, 'companies', 'paid_from')) {
        $db->query('ALTER TABLE companies ADD COLUMN paid_from DATE NULL');
    }
    if (!db_has_column($db, 'companies', 'expires_at')) {
        $db->query('ALTER TABLE companies ADD COLUMN expires_at DATE NULL');
    }
    if (!db_has_column($db, 'companies', 'renewal_notice_sent_at')) {
        $db->query('ALTER TABLE companies ADD COLUMN renewal_notice_sent_at DATETIME NULL');
    }
    $db->query("CREATE TABLE IF NOT EXISTS renewal_notices (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NOT NULL,
      to_email VARCHAR(190) NOT NULL,
      subject VARCHAR(255) NOT NULL,
      body TEXT,
      status ENUM('sent','queued','failed') NOT NULL DEFAULT 'queued',
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY company_id (company_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function folio_migrate_fees(mysqli $db): void
{
    if (!db_has_column($db, 'companies', 'fee_amount')) {
        $db->query('ALTER TABLE companies ADD COLUMN fee_amount DECIMAL(14,2) NOT NULL DEFAULT 0');
    }
    if (!db_has_column($db, 'companies', 'fee_paid')) {
        $db->query('ALTER TABLE companies ADD COLUMN fee_paid DECIMAL(14,2) NOT NULL DEFAULT 0');
    }
    if (!db_has_column($db, 'companies', 'fee_currency')) {
        $db->query("ALTER TABLE companies ADD COLUMN fee_currency CHAR(3) NOT NULL DEFAULT 'UGX'");
    }
    $db->query("UPDATE companies SET fee_amount = 450000, fee_paid = 450000, fee_currency = 'UGX' WHERE name = 'Ofagros Limited' AND fee_amount = 0 AND fee_paid = 0");
}

/**
 * Drop demo Ofagros fee rows (UGX 450k) and orphan ledger lines left after company delete.
 * Uses separate DELETEs - a single OR+subquery statement can fail silently under @.
 */
function folio_migrate_purge_ofagros_fees(mysqli $db): void
{
    $has = @$db->query("SHOW TABLES LIKE 'platform_fee_ledger'");
    if (!$has || $has->num_rows < 1) {
        return;
    }
    @$db->query("DELETE FROM platform_fee_ledger WHERE note LIKE '%Ofagro%'");
    @$db->query("DELETE FROM platform_fee_ledger WHERE note LIKE '%Ofagros%'");
    @$db->query("DELETE FROM platform_fee_ledger WHERE company_id IS NULL OR company_id = 0");
    $cos = @$db->query("SELECT id FROM companies WHERE name LIKE '%Ofagro%'");
    if ($cos) {
        while ($c = $cos->fetch_assoc()) {
            $cid = (int) ($c['id'] ?? 0);
            if ($cid > 0) {
                @$db->query('DELETE FROM platform_fee_ledger WHERE company_id = ' . $cid);
            }
        }
    }
    // Orphans: fee rows whose company no longer exists.
    $orphans = @$db->query(
        'SELECT l.id FROM platform_fee_ledger l
         LEFT JOIN companies c ON c.id = l.company_id
         WHERE l.company_id IS NOT NULL AND l.company_id > 0 AND c.id IS NULL'
    );
    if ($orphans) {
        $ids = [];
        while ($r = $orphans->fetch_assoc()) {
            $ids[] = (int) $r['id'];
        }
        if ($ids) {
            @$db->query('DELETE FROM platform_fee_ledger WHERE id IN (' . implode(',', $ids) . ')');
        }
    }
}

/** One-shot purge so it runs even when schema version already skipped the numbered migrate path. */
function folio_ensure_purge_ofagros_fees(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    @$db->query("CREATE TABLE IF NOT EXISTS schema_meta (
      k VARCHAR(40) PRIMARY KEY,
      v VARCHAR(40) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $flag = @$db->query("SELECT v FROM schema_meta WHERE k = 'purge_ofagros_fees_v2'");
    if ($flag && ($r = $flag->fetch_assoc()) && (string) $r['v'] === '1') {
        return;
    }
    folio_migrate_purge_ofagros_fees($db);
    @$db->query("REPLACE INTO schema_meta (k, v) VALUES ('purge_ofagros_fees_v2', '1')");
}

function folio_migrate_mailboxes(mysqli $db): void
{
    $cols = [
        'mail_provider' => "VARCHAR(20) NOT NULL DEFAULT 'hostinger'",
        'mail_email' => "VARCHAR(190) NOT NULL DEFAULT ''",
        'mail_password' => 'TEXT NULL',
        'mail_from_name' => "VARCHAR(160) NOT NULL DEFAULT ''",
        'smtp_host' => "VARCHAR(190) NOT NULL DEFAULT 'smtp.hostinger.com'",
        'smtp_port' => 'INT UNSIGNED NOT NULL DEFAULT 465',
        'smtp_secure' => "VARCHAR(10) NOT NULL DEFAULT 'ssl'",
        'pop_host' => "VARCHAR(190) NOT NULL DEFAULT 'pop.hostinger.com'",
        'pop_port' => 'INT UNSIGNED NOT NULL DEFAULT 995',
        'imap_host' => "VARCHAR(190) NOT NULL DEFAULT 'imap.hostinger.com'",
        'imap_port' => 'INT UNSIGNED NOT NULL DEFAULT 993',
    ];
    foreach ($cols as $col => $ddl) {
        if (!db_has_column($db, 'companies', $col)) {
            $db->query("ALTER TABLE companies ADD COLUMN {$col} {$ddl}");
        }
    }
}

function folio_migrate_landing_cards(mysqli $db): void
{
    $db->query("CREATE TABLE IF NOT EXISTS landing_cards (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      slot VARCHAR(40) NOT NULL UNIQUE,
      section VARCHAR(40) NOT NULL,
      title VARCHAR(180) NOT NULL,
      body TEXT NOT NULL,
      image_path VARCHAR(255) NOT NULL DEFAULT '',
      sort INT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    foreach (landing_card_defaults() as $c) {
        $slot = $db->real_escape_string($c['slot']);
        $found = $db->query("SELECT id FROM landing_cards WHERE slot = '$slot' LIMIT 1");
        if ($found && $found->num_rows > 0) {
            continue;
        }
        $stmt = $db->prepare('INSERT INTO landing_cards (slot, section, title, body, image_path, sort) VALUES (?,?,?,?,?,?)');
        $stmt->bind_param('sssssi', $c['slot'], $c['section'], $c['title'], $c['body'], $c['image_path'], $c['sort']);
        $stmt->execute();
    }
}

function folio_refresh_landing_copy(mysqli $db): void
{
    foreach (landing_card_defaults() as $c) {
        $stmt = $db->prepare('UPDATE landing_cards SET title = ?, body = ? WHERE slot = ?');
        if (!$stmt) {
            continue;
        }
        $stmt->bind_param('sss', $c['title'], $c['body'], $c['slot']);
        $stmt->execute();
    }
}

function folio_migrate_public_voice(mysqli $db): void
{
    folio_refresh_landing_copy($db);
    require_once ROOT_PATH . '/includes/pricing.php';
    $s = pricing_section_defaults();
    $stmt = $db->prepare('UPDATE landing_pricing SET lead = ?, register_copy = ?, register_label = ? WHERE id = 1');
    if ($stmt) {
        $lead = $s['lead'];
        $copy = $s['register_copy'];
        $label = $s['register_label'];
        $stmt->bind_param('sss', $lead, $copy, $label);
        $stmt->execute();
    }
    $tickers = landing_ticker_defaults();
    $res = @$db->query('SELECT id, body FROM landing_ticker ORDER BY sort, id');
    if ($res) {
        $i = 0;
        while ($row = $res->fetch_assoc()) {
            $next = $tickers[$i]['body'] ?? '';
            $i++;
            $body = (string) ($row['body'] ?? '');
            if ($next === '' || $body === $next) {
                continue;
            }
            if (stripos($body, 'admin') !== false || stripos($body, 'Stop losing') !== false || stripos($body, 'Branded books for companies') !== false) {
                $up = $db->prepare('UPDATE landing_ticker SET body = ? WHERE id = ?');
                if ($up) {
                    $id = (int) $row['id'];
                    $up->bind_param('si', $next, $id);
                    $up->execute();
                }
            }
        }
    }
    $pkgs = pricing_package_defaults();
    foreach ($pkgs as $pkg) {
        $key = (string) $pkg['key'];
        $lead = (string) $pkg['lead'];
        $points = implode("\n", $pkg['points']);
        $up = $db->prepare('UPDATE landing_packages SET lead = ?, points = ? WHERE pkg_key = ?');
        if ($up) {
            $up->bind_param('sss', $lead, $points, $key);
            $up->execute();
        }
    }
    if (function_exists('folio_cache_bust')) {
        folio_cache_bust();
    }
}

function folio_migrate_landing_reviews(mysqli $db): void
{
    $db->query("CREATE TABLE IF NOT EXISTS landing_reviews (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      name VARCHAR(120) NOT NULL,
      role VARCHAR(160) NOT NULL DEFAULT '',
      quote TEXT NOT NULL,
      sort INT NOT NULL DEFAULT 0,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY sort_id (sort, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $count = $db->query('SELECT COUNT(*) AS c FROM landing_reviews');
    $n = $count ? (int) ($count->fetch_assoc()['c'] ?? 0) : 0;
    if ($n > 0) {
        return;
    }
    foreach (landing_review_defaults() as $c) {
        $stmt = $db->prepare('INSERT INTO landing_reviews (name, role, quote, sort) VALUES (?,?,?,?)');
        $stmt->bind_param('sssi', $c['name'], $c['role'], $c['quote'], $c['sort']);
        $stmt->execute();
        $stmt->close();
    }
}

function folio_migrate_trust_clients(mysqli $db): void
{
    $db->query("CREATE TABLE IF NOT EXISTS trust_clients (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      name VARCHAR(160) NOT NULL,
      logo_path VARCHAR(255) NOT NULL DEFAULT '',
      sort INT NOT NULL DEFAULT 0,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY sort_id (sort, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $count = $db->query('SELECT COUNT(*) AS c FROM trust_clients');
    $n = $count ? (int) ($count->fetch_assoc()['c'] ?? 0) : 0;
    if ($n > 0) {
        return;
    }
    foreach (trust_client_defaults() as $c) {
        $stmt = $db->prepare('INSERT INTO trust_clients (name, logo_path, sort) VALUES (?,?,?)');
        $stmt->bind_param('ssi', $c['name'], $c['logo_path'], $c['sort']);
        $stmt->execute();
        $stmt->close();
    }
}

function folio_ensure_platform_admin(mysqli $db): void
{
    $email = 'admin@vellisys.ug';
    $found = $db->query("SELECT id FROM users WHERE email = '" . $db->real_escape_string($email) . "' LIMIT 1");
    if ($found && $found->num_rows > 0) {
        // Never touch an existing password: a deploy must not undo the one Mark chose.
        $id = (int) $found->fetch_assoc()['id'];
        $stmt = $db->prepare('UPDATE users SET name = ?, role = ?, company_id = NULL WHERE id = ?');
        $n = 'Vellisys Admin';
        $role = 'platform';
        $stmt->bind_param('ssi', $n, $role, $id);
        $stmt->execute();
    } else {
        $initial = (string) (getenv('FOLIO_PLATFORM_ADMIN_PASSWORD') ?: '');
        if (strlen($initial) < 8) {
            $initial = platform_admin_password();
        }
        $hash = password_hash($initial, PASSWORD_DEFAULT);
        $stmt = $db->prepare('INSERT INTO users (name, email, password_hash, role, company_id) VALUES (?,?,?,?,NULL)');
        $n = 'Vellisys Admin';
        $role = 'platform';
        $stmt->bind_param('ssss', $n, $email, $hash, $role);
        $stmt->execute();
    }
    $db->query("UPDATE users SET name = 'Vellisys Admin' WHERE role = 'platform' AND email = 'admin@folio.ug'");
}

function folio_migrate_website_orders(mysqli $db): void
{
    $db->query("CREATE TABLE IF NOT EXISTS website_orders (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      public_id CHAR(16) NOT NULL,
      merchant_ref VARCHAR(50) NOT NULL,
      plan VARCHAR(20) NOT NULL,
      currency CHAR(3) NOT NULL DEFAULT 'UGX',
      amount DECIMAL(14,2) NOT NULL DEFAULT 0,
      amount_ugx DECIMAL(14,2) NOT NULL DEFAULT 0,
      name VARCHAR(160) NOT NULL DEFAULT '',
      company VARCHAR(160) NOT NULL DEFAULT '',
      email VARCHAR(190) NOT NULL DEFAULT '',
      phone VARCHAR(40) NOT NULL DEFAULT '',
      city VARCHAR(120) NOT NULL DEFAULT '',
      country VARCHAR(80) NOT NULL DEFAULT '',
      status ENUM('draft','pending','paid','failed','cancelled') NOT NULL DEFAULT 'draft',
      pesapal_tracking VARCHAR(80) NOT NULL DEFAULT '',
      pesapal_redirect TEXT NULL,
      signup_id INT UNSIGNED NULL,
      notified_draft TINYINT UNSIGNED NOT NULL DEFAULT 0,
      notified_pending TINYINT UNSIGNED NOT NULL DEFAULT 0,
      last_error TEXT NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      UNIQUE KEY public_id (public_id),
      UNIQUE KEY merchant_ref (merchant_ref),
      KEY status_created (status, created_at),
      KEY email (email)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function folio_migrate_landing_pricing(mysqli $db): void
{
    require_once ROOT_PATH . '/includes/pricing.php';
    $db->query("CREATE TABLE IF NOT EXISTS landing_packages (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      pkg_key VARCHAR(20) NOT NULL,
      name VARCHAR(80) NOT NULL,
      kicker VARCHAR(80) NOT NULL DEFAULT '',
      ribbon VARCHAR(80) NOT NULL DEFAULT '',
      seats TINYINT UNSIGNED NOT NULL DEFAULT 1,
      price_ugx DECIMAL(14,2) NOT NULL DEFAULT 0,
      was_ugx DECIMAL(14,2) NOT NULL DEFAULT 0,
      cta VARCHAR(80) NOT NULL DEFAULT '',
      lead TEXT NOT NULL,
      points TEXT NOT NULL,
      popular TINYINT UNSIGNED NOT NULL DEFAULT 0,
      sort INT NOT NULL DEFAULT 0,
      UNIQUE KEY pkg_key (pkg_key),
      KEY sort_id (sort, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->query("CREATE TABLE IF NOT EXISTS landing_pricing (
      id TINYINT UNSIGNED PRIMARY KEY,
      kicker VARCHAR(80) NOT NULL DEFAULT '',
      heading VARCHAR(180) NOT NULL DEFAULT '',
      lead TEXT NOT NULL,
      clock_label VARCHAR(80) NOT NULL DEFAULT '',
      term_label VARCHAR(40) NOT NULL DEFAULT '',
      register_copy TEXT NOT NULL,
      register_label VARCHAR(80) NOT NULL DEFAULT '',
      countdown_days TINYINT UNSIGNED NOT NULL DEFAULT 3,
      countdown_hours TINYINT UNSIGNED NOT NULL DEFAULT 12,
      rates_json TEXT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $count = $db->query('SELECT COUNT(*) AS c FROM landing_packages');
    $n = $count ? (int) $count->fetch_assoc()['c'] : 0;
    if ($n === 0) {
        $stmt = $db->prepare('INSERT INTO landing_packages (pkg_key, name, kicker, ribbon, seats, price_ugx, was_ugx, cta, lead, points, popular, sort) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
        foreach (pricing_package_defaults() as $pkg) {
            $key = (string) $pkg['key'];
            $name = (string) $pkg['name'];
            $kicker = (string) ($pkg['kicker'] ?? '');
            $ribbon = (string) ($pkg['ribbon'] ?? '');
            $seats = (int) $pkg['seats'];
            $price = (float) $pkg['price_ugx'];
            $was = (float) $pkg['was_ugx'];
            $cta = (string) $pkg['cta'];
            $lead = (string) $pkg['lead'];
            $points = implode("\n", $pkg['points']);
            $popular = !empty($pkg['popular']) ? 1 : 0;
            $sort = (int) $pkg['sort'];
            $stmt->bind_param('ssssiddsssii', $key, $name, $kicker, $ribbon, $seats, $price, $was, $cta, $lead, $points, $popular, $sort);
            $stmt->execute();
        }
    }

    $exists = $db->query('SELECT id FROM landing_pricing WHERE id = 1');
    if (!$exists || $exists->num_rows === 0) {
        $s = pricing_section_defaults();
        $rates = $s['rates'];
        unset($rates['UGX']);
        $json = json_encode($rates);
        $stmt = $db->prepare('INSERT INTO landing_pricing (id, kicker, heading, lead, clock_label, term_label, register_copy, register_label, countdown_days, countdown_hours, rates_json) VALUES (1,?,?,?,?,?,?,?,?,?,?)');
        $kicker = $s['kicker'];
        $heading = $s['heading'];
        $lead = $s['lead'];
        $clock = $s['clock_label'];
        $term = $s['term_label'];
        $reg = $s['register_copy'];
        $regLabel = $s['register_label'];
        $days = (int) $s['countdown_days'];
        $hours = (int) $s['countdown_hours'];
        $stmt->bind_param('sssssssiis', $kicker, $heading, $lead, $clock, $term, $reg, $regLabel, $days, $hours, $json);
        $stmt->execute();
    }
}

function folio_migrate_order_country(mysqli $db): void
{
    if (!db_has_column($db, 'website_orders', 'country')) {
        $db->query("ALTER TABLE website_orders ADD COLUMN country VARCHAR(80) NOT NULL DEFAULT '' AFTER city");
    }
}

function folio_migrate_order_pending_mail(mysqli $db): void
{
    if (!db_has_column($db, 'website_orders', 'notified_pending')) {
        $db->query("ALTER TABLE website_orders ADD COLUMN notified_pending TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER notified_draft");
    }
}

function folio_migrate_landing_testimonials(mysqli $db): void
{
    require_once ROOT_PATH . '/includes/helpers.php';
    $db->query("CREATE TABLE IF NOT EXISTS landing_review_section (
      id TINYINT UNSIGNED PRIMARY KEY,
      kicker VARCHAR(80) NOT NULL DEFAULT '',
      heading VARCHAR(180) NOT NULL DEFAULT ''
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $exists = $db->query('SELECT id FROM landing_review_section WHERE id = 1');
    if (!$exists || $exists->num_rows === 0) {
        $s = landing_review_section_defaults();
        $stmt = $db->prepare('INSERT INTO landing_review_section (id, kicker, heading) VALUES (1,?,?)');
        $kicker = $s['kicker'];
        $heading = $s['heading'];
        $stmt->bind_param('ss', $kicker, $heading);
        $stmt->execute();
    }
}

function folio_migrate_positioning_ticker(mysqli $db): void
{
    require_once ROOT_PATH . '/includes/helpers.php';
    folio_migrate_landing_ticker($db);
    $lines = [
        ['body' => 'Built for East Africa. Used across Africa and worldwide.', 'sort' => 30],
        ['body' => 'Branded books for companies anywhere in the world.', 'sort' => 40],
    ];
    foreach ($lines as $c) {
        $stmt = $db->prepare('SELECT id FROM landing_ticker WHERE body = ? LIMIT 1');
        if (!$stmt) {
            continue;
        }
        $stmt->bind_param('s', $c['body']);
        $stmt->execute();
        $exists = $stmt->get_result();
        if ($exists && $exists->num_rows > 0) {
            continue;
        }
        $ins = $db->prepare('INSERT INTO landing_ticker (body, sort) VALUES (?,?)');
        if (!$ins) {
            continue;
        }
        $ins->bind_param('si', $c['body'], $c['sort']);
        $ins->execute();
    }
}


function folio_migrate_pnl(mysqli $db): void
{
    if (!db_has_column($db, 'companies', 'pnl_enabled')) {
        $db->query('ALTER TABLE companies ADD COLUMN pnl_enabled TINYINT(1) NOT NULL DEFAULT 0');
        $db->query("UPDATE companies SET pnl_enabled = 1 WHERE plan = 'office'");
    }

    $db->query("ALTER TABLE documents MODIFY kind ENUM('quotation','invoice','receipt','expense','letter','delivery','custom','refund','return_note') NOT NULL");

    $db->query("CREATE TABLE IF NOT EXISTS pnl_entries (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NOT NULL,
      user_id INT UNSIGNED NOT NULL DEFAULT 0,
      entry_date DATE NOT NULL,
      kind ENUM('income','expense') NOT NULL DEFAULT 'expense',
      category VARCHAR(120) NOT NULL DEFAULT 'General',
      title VARCHAR(190) NOT NULL,
      amount DECIMAL(14,2) NOT NULL DEFAULT 0,
      notes TEXT NULL,
      document_id INT UNSIGNED NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY company_date (company_id, entry_date),
      KEY company_kind (company_id, kind)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Keep marketing packages in step with Pro bookkeeping.
    $res = $db->query("SELECT id, pkg_key, points FROM landing_packages");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $key = (string) ($row['pkg_key'] ?? '');
            $points = (string) ($row['points'] ?? '');
            $next = $points;
            if ($key === 'studio' && stripos($points, 'Planner') === false) {
                $next = trim($points . "\nPlanner notes, budget, calendar, and tasks");
            }
            if ($key === 'practice') {
                if (stripos($points, 'Planner') === false) {
                    $next = trim($next . "\nPlanner notes, budget, calendar, and tasks");
                }
                if (stripos($next, 'Profit') === false && stripos($next, 'P&L') === false) {
                    $next = trim($next . "\nProfit & Loss bookkeeping with refunds and returns");
                }
            }
            if ($next !== $points) {
                $stmt = $db->prepare('UPDATE landing_packages SET points=? WHERE id=?');
                if ($stmt) {
                    $id = (int) $row['id'];
                    $stmt->bind_param('si', $next, $id);
                    $stmt->execute();
                }
            }
        }
    }
}

function folio_migrate_planner_goals(mysqli $db): void
{
    $db->query("CREATE TABLE IF NOT EXISTS planner_goals (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NOT NULL,
      user_id INT UNSIGNED NOT NULL DEFAULT 0,
      title VARCHAR(190) NOT NULL,
      body TEXT NULL,
      due_date DATE NULL,
      status ENUM('open','hit') NOT NULL DEFAULT 'open',
      priority ENUM('low','normal','high','essential') NOT NULL DEFAULT 'normal',
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      KEY company_status (company_id, status),
      KEY company_due (company_id, due_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function folio_migrate_desk_activity(mysqli $db): void
{
    $db->query("CREATE TABLE IF NOT EXISTS company_activities (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NOT NULL,
      user_id INT UNSIGNED NOT NULL DEFAULT 0,
      kind VARCHAR(20) NOT NULL DEFAULT 'document',
      title VARCHAR(190) NOT NULL,
      detail VARCHAR(500) NULL,
      href VARCHAR(190) NULL,
      ref_type VARCHAR(40) NULL,
      ref_id INT UNSIGNED NULL,
      occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY company_occurred (company_id, id),
      KEY company_kind (company_id, kind),
      KEY ref_lookup (ref_type, ref_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $res = @$db->query('SELECT id, pkg_key, points FROM landing_packages');
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $points = (string) ($row['points'] ?? '');
            $next = $points;
            if (stripos($points, 'Activity log') === false && stripos($points, 'Activities') === false) {
                $next = trim($points . "\nActivity log of major desk events");
            }
            if ((string) ($row['pkg_key'] ?? '') !== 'solo' && stripos($next, 'tasks') === false && stripos($next, 'Planner') !== false) {
                $replaced = str_ireplace(
                    'Planner notes, budget and calendar',
                    'Planner notes, budget, calendar, and tasks',
                    $next
                );
                $next = is_string($replaced) ? $replaced : $next;
            }
            if ($next !== $points) {
                $stmt = $db->prepare('UPDATE landing_packages SET points=? WHERE id=?');
                if ($stmt) {
                    $id = (int) $row['id'];
                    $stmt->bind_param('si', $next, $id);
                    $stmt->execute();
                }
            }
        }
    }

    $companies = @$db->query('SELECT id FROM companies');
    if (!$companies) {
        return;
    }
    while ($c = $companies->fetch_assoc()) {
        $cid = (int) $c['id'];
        $has = @$db->query('SELECT id FROM company_activities WHERE company_id = ' . $cid . ' LIMIT 1');
        if ($has && $has->num_rows > 0) {
            continue;
        }
        $docs = @$db->query(
            'SELECT d.id, d.kind, d.number, d.status, d.created_by, d.created_at, p.name AS party_name
             FROM documents d
             LEFT JOIN parties p ON p.id = d.party_id
             WHERE d.company_id = ' . $cid . '
             ORDER BY d.id DESC
             LIMIT 80'
        );
        if (!$docs) {
            continue;
        }
        $stmt = $db->prepare(
            'INSERT INTO company_activities (company_id, user_id, kind, title, detail, href, ref_type, ref_id, occurred_at) VALUES (?,?,?,?,?,?,?,?,?)'
        );
        if (!$stmt) {
            continue;
        }
        while ($d = $docs->fetch_assoc()) {
            $kind = (string) ($d['kind'] ?? 'document');
            $actKind = in_array($kind, ['receipt', 'expense', 'refund'], true) ? 'payment' : 'document';
            $label = ucfirst(str_replace('_', ' ', $kind)) . ' ' . (string) $d['number'];
            $detail = trim((string) ($d['party_name'] ?? '') . ((string) ($d['status'] ?? '') === 'void' ? ' · voided' : ' issued'));
            $href = 'document_view.php?id=' . (int) $d['id'];
            $refType = 'document';
            $refId = (int) $d['id'];
            $uid = (int) ($d['created_by'] ?? 0);
            $when = (string) ($d['created_at'] ?? date('Y-m-d H:i:s'));
            $stmt->bind_param('iisssssis', $cid, $uid, $actKind, $label, $detail, $href, $refType, $refId, $when);
            $stmt->execute();
        }
    }
}

function folio_ensure_banking(mysqli $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    $db->query("CREATE TABLE IF NOT EXISTS bank_accounts (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NOT NULL,
      branch_id INT UNSIGNED NOT NULL DEFAULT 0,
      name VARCHAR(120) NOT NULL,
      bank_name VARCHAR(160) NOT NULL DEFAULT '',
      account_number VARCHAR(80) NOT NULL DEFAULT '',
      opening_balance DECIMAL(14,2) NOT NULL DEFAULT 0,
      notes VARCHAR(500) NOT NULL DEFAULT '',
      is_active TINYINT(1) NOT NULL DEFAULT 1,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY company_id (company_id),
      KEY bank_accounts_branch (company_id, branch_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->query("CREATE TABLE IF NOT EXISTS bank_transactions (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NOT NULL,
      branch_id INT UNSIGNED NOT NULL DEFAULT 0,
      account_id INT UNSIGNED NOT NULL,
      kind VARCHAR(20) NOT NULL,
      txn_date DATE NOT NULL,
      amount DECIMAL(14,2) NOT NULL DEFAULT 0,
      person_name VARCHAR(160) NOT NULL DEFAULT '',
      purpose VARCHAR(255) NOT NULL DEFAULT '',
      notes VARCHAR(500) NOT NULL DEFAULT '',
      user_id INT UNSIGNED NOT NULL DEFAULT 0,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY company_date (company_id, txn_date),
      KEY account (account_id),
      KEY company_kind (company_id, kind),
      KEY bank_transactions_branch (company_id, branch_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->query("CREATE TABLE IF NOT EXISTS pnl_savings_moves (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NOT NULL,
      branch_id INT UNSIGNED NOT NULL DEFAULT 0,
      kind VARCHAR(20) NOT NULL,
      move_date DATE NOT NULL,
      amount DECIMAL(14,2) NOT NULL DEFAULT 0,
      person_name VARCHAR(160) NOT NULL DEFAULT '',
      purpose VARCHAR(255) NOT NULL DEFAULT '',
      notes VARCHAR(500) NOT NULL DEFAULT '',
      user_id INT UNSIGNED NOT NULL DEFAULT 0,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY company_date (company_id, move_date),
      KEY company_kind (company_id, kind),
      KEY pnl_savings_moves_branch (company_id, branch_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $savings = @$db->query('SELECT company_id, saved_amount, note, updated_at FROM pnl_savings WHERE saved_amount > 0');
    if (!$savings) {
        return;
    }
    $check = $db->prepare('SELECT id FROM pnl_savings_moves WHERE company_id = ? LIMIT 1');
    $ins = $db->prepare('INSERT INTO pnl_savings_moves (company_id, kind, move_date, amount, person_name, purpose, notes, user_id) VALUES (?,?,?,?,?,?,?,0)');
    if (!$check || !$ins) {
        return;
    }
    while ($row = $savings->fetch_assoc()) {
        $cid = (int) $row['company_id'];
        $check->bind_param('i', $cid);
        $check->execute();
        $got = $check->get_result();
        if ($got && $got->num_rows > 0) {
            continue;
        }
        $kind = 'deposit';
        $when = substr((string) ($row['updated_at'] ?? date('Y-m-d')), 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $when)) {
            $when = date('Y-m-d');
        }
        $amt = (float) $row['saved_amount'];
        $person = 'Opening balance';
        $purpose = '';
        $note = trim((string) ($row['note'] ?? '')) ?: 'Amount already set aside';
        $ins->bind_param('issdsss', $cid, $kind, $when, $amt, $person, $purpose, $note);
        $ins->execute();
    }
}

function folio_ensure_pnl_branch_books(mysqli $db): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $tables = [
        'pnl_entries' => 'AFTER company_id',
        'pnl_savings' => 'AFTER company_id',
        'pnl_savings_moves' => 'AFTER company_id',
        'bank_accounts' => 'AFTER company_id',
        'bank_transactions' => 'AFTER company_id',
    ];
    foreach ($tables as $table => $after) {
        if (!db_has_column($db, $table, 'branch_id')) {
            @$db->query("ALTER TABLE `{$table}` ADD COLUMN branch_id INT UNSIGNED NOT NULL DEFAULT 0 {$after}");
            @$db->query("ALTER TABLE `{$table}` ADD KEY `{$table}_branch` (company_id, branch_id)");
        }
    }
    $pk = @$db->query("SHOW INDEX FROM pnl_savings WHERE Key_name = 'PRIMARY'");
    $pkCols = [];
    if ($pk) {
        while ($row = $pk->fetch_assoc()) {
            $pkCols[] = (string) ($row['Column_name'] ?? '');
        }
    }
    if ($pkCols === ['company_id'] || (count($pkCols) === 1 && ($pkCols[0] ?? '') === 'company_id')) {
        @$db->query('ALTER TABLE pnl_savings DROP PRIMARY KEY, ADD PRIMARY KEY (company_id, branch_id)');
    }
}

function folio_migrate_sales_field(mysqli $db): void
{
    // Extend users.role for field sales agents (platform staff, not desk).
    $col = @$db->query("SHOW COLUMNS FROM users LIKE 'role'");
    if ($col && ($info = $col->fetch_assoc())) {
        $type = strtolower((string) ($info['Type'] ?? ''));
        if (!str_contains($type, 'sales_agent')) {
            @$db->query("ALTER TABLE users MODIFY COLUMN role ENUM('platform','admin','member','sales_agent') NOT NULL DEFAULT 'member'");
        }
    }
    if (!db_has_column($db, 'users', 'phone')) {
        @$db->query("ALTER TABLE users ADD COLUMN phone VARCHAR(40) NOT NULL DEFAULT ''");
        db_has_column($db, 'users', 'phone', true);
    }
    if (!db_has_column($db, 'users', 'avatar_path')) {
        @$db->query("ALTER TABLE users ADD COLUMN avatar_path VARCHAR(255) NOT NULL DEFAULT '' AFTER phone");
        db_has_column($db, 'users', 'avatar_path', true);
    }
    if (!db_has_column($db, 'users', 'employee_id')) {
        @$db->query("ALTER TABLE users ADD COLUMN employee_id VARCHAR(40) NOT NULL DEFAULT '' AFTER phone");
        db_has_column($db, 'users', 'employee_id', true);
    }
    $db->query("CREATE TABLE IF NOT EXISTS sales_clock_ins (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      user_id INT UNSIGNED NOT NULL,
      day_date DATE NOT NULL,
      clocked_at DATETIME NOT NULL,
      clocked_out_at DATETIME NULL,
      minutes_accrued INT UNSIGNED NOT NULL DEFAULT 0,
      location_city VARCHAR(120) NOT NULL DEFAULT '',
      notes VARCHAR(500) NOT NULL DEFAULT '',
      UNIQUE KEY user_day (user_id, day_date),
      KEY day_date (day_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!db_has_column($db, 'sales_clock_ins', 'clocked_out_at')) {
        @$db->query("ALTER TABLE sales_clock_ins ADD COLUMN clocked_out_at DATETIME NULL AFTER clocked_at");
        db_has_column($db, 'sales_clock_ins', 'clocked_out_at', true);
    }
    if (!db_has_column($db, 'sales_clock_ins', 'minutes_accrued')) {
        @$db->query("ALTER TABLE sales_clock_ins ADD COLUMN minutes_accrued INT UNSIGNED NOT NULL DEFAULT 0 AFTER clocked_out_at");
        db_has_column($db, 'sales_clock_ins', 'minutes_accrued', true);
    }
    $db->query("CREATE TABLE IF NOT EXISTS sales_leads (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      agent_id INT UNSIGNED NOT NULL,
      status VARCHAR(20) NOT NULL DEFAULT 'follow_up',
      business_name VARCHAR(190) NOT NULL DEFAULT '',
      address VARCHAR(190) NOT NULL DEFAULT '',
      contact_name VARCHAR(120) NOT NULL DEFAULT '',
      contact_phone VARCHAR(40) NOT NULL DEFAULT '',
      city VARCHAR(120) NOT NULL DEFAULT '',
      nature_of_business VARCHAR(190) NOT NULL DEFAULT '',
      package_chosen VARCHAR(40) NOT NULL DEFAULT '',
      onboard_date DATE NULL,
      follow_up_date DATE NULL,
      follow_up_time TIME NULL,
      follow_up_done_at DATETIME NULL,
      rejected_reason VARCHAR(500) NOT NULL DEFAULT '',
      notes TEXT NULL,
      signup_id INT UNSIGNED NULL,
      company_id INT UNSIGNED NULL,
      deleted_at DATETIME NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      KEY agent_id (agent_id),
      KEY status (status),
      KEY follow_up_date (follow_up_date),
      KEY created_at (created_at),
      KEY deleted_at (deleted_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->query("CREATE TABLE IF NOT EXISTS sales_lead_events (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      lead_id INT UNSIGNED NOT NULL,
      agent_id INT UNSIGNED NOT NULL,
      event_type VARCHAR(40) NOT NULL DEFAULT 'update',
      from_status VARCHAR(20) NULL,
      to_status VARCHAR(20) NULL,
      note VARCHAR(500) NOT NULL DEFAULT '',
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY lead_id (lead_id),
      KEY agent_id (agent_id),
      KEY created_at (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->query("CREATE TABLE IF NOT EXISTS sales_targets (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      agent_id INT UNSIGNED NULL,
      period_start DATE NOT NULL,
      period_end DATE NOT NULL,
      reach_target INT UNSIGNED NOT NULL DEFAULT 0,
      sales_target INT UNSIGNED NOT NULL DEFAULT 0,
      notes VARCHAR(500) NOT NULL DEFAULT '',
      created_by INT UNSIGNED NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY agent_period (agent_id, period_start, period_end)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->query("CREATE TABLE IF NOT EXISTS sales_messages (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      from_user_id INT UNSIGNED NOT NULL,
      to_user_id INT UNSIGNED NOT NULL,
      body TEXT NOT NULL,
      read_at DATETIME NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY to_user (to_user_id, read_at),
      KEY from_user (from_user_id),
      KEY created_at (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->query("CREATE TABLE IF NOT EXISTS sales_vault (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NULL,
      company_name VARCHAR(190) NOT NULL DEFAULT '',
      email VARCHAR(190) NOT NULL DEFAULT '',
      password_enc TEXT NOT NULL,
      notes VARCHAR(1000) NOT NULL DEFAULT '',
      created_by INT UNSIGNED NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      KEY company_id (company_id),
      KEY email (email)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->query("CREATE TABLE IF NOT EXISTS sales_goal_defaults (
      id TINYINT UNSIGNED NOT NULL PRIMARY KEY DEFAULT 1,
      daily_reach INT UNSIGNED NOT NULL DEFAULT 10,
      daily_sales INT UNSIGNED NOT NULL DEFAULT 2,
      weekly_reach INT UNSIGNED NOT NULL DEFAULT 0,
      weekly_sales INT UNSIGNED NOT NULL DEFAULT 10,
      monthly_reach INT UNSIGNED NOT NULL DEFAULT 0,
      monthly_sales INT UNSIGNED NOT NULL DEFAULT 30,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $exists = @$db->query('SELECT id FROM sales_goal_defaults WHERE id = 1 LIMIT 1');
    if ($exists && $exists->num_rows === 0) {
        @$db->query('INSERT INTO sales_goal_defaults (id, daily_reach, daily_sales, weekly_reach, weekly_sales, monthly_reach, monthly_sales)
            VALUES (1, 10, 2, 0, 10, 0, 30)');
    }
    // Rolling weekly planner: one row per agent per weekday; new week overwrites the same weekday.
    $db->query("CREATE TABLE IF NOT EXISTS sales_week_plans (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      agent_id INT UNSIGNED NOT NULL,
      weekday TINYINT UNSIGNED NOT NULL,
      week_start DATE NOT NULL,
      activities TEXT NOT NULL,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      UNIQUE KEY agent_weekday (agent_id, weekday),
      KEY week_start (week_start),
      KEY agent_week (agent_id, week_start)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!db_has_column($db, 'sales_leads', 'rejected_category')) {
        @$db->query("ALTER TABLE sales_leads ADD COLUMN rejected_category VARCHAR(60) NOT NULL DEFAULT '' AFTER rejected_reason");
        db_has_column($db, 'sales_leads', 'rejected_category', true);
    }
    if (!db_has_column($db, 'sales_leads', 'interest_rating')) {
        @$db->query('ALTER TABLE sales_leads ADD COLUMN interest_rating TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER follow_up_done_at');
        db_has_column($db, 'sales_leads', 'interest_rating', true);
    }
    if (!db_has_column($db, 'sales_leads', 'follow_up_time')) {
        @$db->query('ALTER TABLE sales_leads ADD COLUMN follow_up_time TIME NULL AFTER follow_up_date');
        db_has_column($db, 'sales_leads', 'follow_up_time', true);
    }
    $db->query("CREATE TABLE IF NOT EXISTS platform_alerts (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      kind VARCHAR(40) NOT NULL DEFAULT 'alert',
      urgency VARCHAR(20) NOT NULL DEFAULT 'normal',
      title VARCHAR(190) NOT NULL DEFAULT '',
      meta VARCHAR(255) NOT NULL DEFAULT '',
      href VARCHAR(255) NOT NULL DEFAULT '',
      ref_email VARCHAR(190) NOT NULL DEFAULT '',
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY kind_created (kind, created_at),
      KEY urgency_created (urgency, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    folio_ensure_sales_demo($db);
    if (!db_has_column($db, 'questions', 'topic')) {
        @$db->query("ALTER TABLE questions ADD COLUMN topic VARCHAR(60) NOT NULL DEFAULT '' AFTER phone");
        db_has_column($db, 'questions', 'topic', true);
    }
    $db->query("CREATE TABLE IF NOT EXISTS desk_feedback (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      company_id INT UNSIGNED NOT NULL,
      user_id INT UNSIGNED NOT NULL,
      message TEXT NOT NULL,
      status VARCHAR(20) NOT NULL DEFAULT 'new',
      reply_body TEXT NULL,
      replied_by INT UNSIGNED NULL,
      replied_at DATETIME NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      KEY company_status (company_id, status),
      KEY user_id (user_id),
      KEY status_created (status, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    folio_migrate_testing_mode($db);
}

function folio_ensure_sales_demo(mysqli $db): void
{
    $email = 'demo@vellisys.ug';
    $esc = $db->real_escape_string($email);
    $userRes = @$db->query("SELECT u.id, u.company_id FROM users u WHERE u.email = '{$esc}' LIMIT 1");
    $user = $userRes ? $userRes->fetch_assoc() : null;
    $cid = $user ? (int) ($user['company_id'] ?? 0) : 0;
    if ($cid < 1) {
        $coRes = @$db->query("SELECT id FROM companies WHERE name = 'Vellisys Sales Demo' LIMIT 1");
        $co = $coRes ? $coRes->fetch_assoc() : null;
        $cid = $co ? (int) $co['id'] : 0;
    }
    if ($cid < 1) {
        $kinds = $db->real_escape_string('quotation,invoice,receipt,expense,letter,delivery');
        $ok = @$db->query("INSERT INTO companies (name, status, plan, enabled_kinds, user_limit, stock_enabled, nature_of_business, fee_currency)
            VALUES ('Vellisys Sales Demo', 'live', 'office', '{$kinds}', 5, 1, 'Software and business services', 'UGX')");
        if ($ok) {
            $cid = (int) $db->insert_id;
        }
    }
    if ($cid < 1) {
        return;
    }
    @$db->query("UPDATE companies SET status='live', stock_enabled=1, name='Vellisys Sales Demo', plan='office',
        planner_enabled=1, pnl_enabled=1,
        paid_term=12, paid_unit='months', paid_from=CURDATE(),
        expires_at=DATE_ADD(CURDATE(), INTERVAL 5 YEAR),
        fee_currency=COALESCE(NULLIF(fee_currency,''),'UGX')
        WHERE id = {$cid}");

    $brandRes = @$db->query("SELECT id FROM branding WHERE company_id = {$cid} LIMIT 1");
    if (!$brandRes || $brandRes->num_rows === 0) {
        @$db->query("INSERT INTO branding (company_id, name, tagline, brand_color, brand_accent, currency, prefix, payment_note, invoice_comments)
            VALUES ({$cid}, 'Vellisys Sales Demo', 'Demo desk for field sales', '#1E4EFF', '#8EB0FF', 'UGX', 'VSD',
            'Make payment to Vellisys Sales Demo.',
            '1. Payment is due by the date shown above.\\n2. Quote the invoice number on the transfer.')");
    } else {
        @$db->query("UPDATE branding SET name='Vellisys Sales Demo', tagline='Demo desk for field sales',
            brand_color=COALESCE(NULLIF(brand_color,''),'#1E4EFF'),
            brand_accent=COALESCE(NULLIF(brand_accent,''),'#8EB0FF'),
            currency=COALESCE(NULLIF(currency,''),'UGX'),
            prefix=COALESCE(NULLIF(prefix,''),'VSD')
            WHERE company_id = {$cid}");
    }

    $hash = $db->real_escape_string(password_hash('demo-sales-2026', PASSWORD_DEFAULT));
    if ($user) {
        @$db->query("UPDATE users SET name='Sales Demo', job_title='Demo desk', role='admin', access='admin', company_id={$cid}, status='live', password_hash='{$hash}', welcome_pop_seen_at=COALESCE(welcome_pop_seen_at, NOW()) WHERE id = " . (int) $user['id']);
        $uid = (int) $user['id'];
    } else {
        @$db->query("INSERT INTO users (name, job_title, email, password_hash, role, access, company_id, status, welcome_pop_seen_at)
            VALUES ('Sales Demo', 'Demo desk', '{$esc}', '{$hash}', 'admin', 'admin', {$cid}, 'live', NOW())");
        $uid = (int) $db->insert_id;
    }
    if ($uid < 1) {
        return;
    }

    $partyCount = 0;
    $pc = @$db->query("SELECT COUNT(*) c FROM parties WHERE company_id = {$cid}");
    if ($pc && ($row = $pc->fetch_assoc())) {
        $partyCount = (int) $row['c'];
    }
    if ($partyCount < 1) {
        @$db->query("INSERT INTO parties (company_id, name, kind, phone, email, address, city, contact_person, entity, status)
            VALUES
            ({$cid}, 'Kampala Retail Co.', 'customer', '+256700100200', 'buyer@kampalaretail.ug', 'Plot 12 Kampala Road', 'Kampala', 'Amina N.', 'company', 'active'),
            ({$cid}, 'Nansana Traders', 'customer', '+256701200300', 'ops@nansanatraders.ug', 'Nansana Main Street', 'Nansana', 'John K.', 'company', 'active'),
            ({$cid}, 'Office Supplies UG', 'supplier', '+256702300400', 'sales@officesupplies.ug', 'Industrial Area', 'Kampala', 'Grace M.', 'company', 'active')");
    }

    $stockCount = 0;
    $sc = @$db->query("SELECT COUNT(*) c FROM stock_items WHERE company_id = {$cid}");
    if ($sc && ($row = $sc->fetch_assoc())) {
        $stockCount = (int) $row['c'];
    }
    if ($stockCount < 1) {
        @$db->query("INSERT INTO stock_items (company_id, sku, name, description, unit, buy_price, sell_price, reorder_level, qty_on_hand, taxed, active, is_service) VALUES
            ({$cid}, 'SVC-START', 'Vellisys Start setup', 'Desk onboarding and branding', 'job', 0, 450000, 0, 0, 1, 1, 1),
            ({$cid}, 'SVC-BIZ', 'Vellisys Business setup', 'Multi-user desk with stock', 'job', 0, 950000, 0, 0, 1, 1, 1),
            ({$cid}, 'SVC-TRAIN', 'Team training session', 'Half-day walkthrough for staff', 'session', 0, 250000, 0, 0, 1, 1, 1),
            ({$cid}, 'PRD-RCPT', 'Branded receipt booklet', 'Printed booklet for the desk', 'pack', 12000, 25000, 5, 40, 1, 1, 0),
            ({$cid}, 'PRD-INV', 'Invoice paper pack', 'A4 branded paper', 'ream', 18000, 35000, 3, 20, 1, 1, 0)");
    }

    $docCount = 0;
    $dc = @$db->query("SELECT COUNT(*) c FROM documents WHERE company_id = {$cid}");
    if ($dc && ($row = $dc->fetch_assoc())) {
        $docCount = (int) $row['c'];
    }
    if ($docCount < 1) {
        $partyId = 0;
        $pr = @$db->query("SELECT id FROM parties WHERE company_id = {$cid} AND kind IN ('customer','both') ORDER BY id ASC LIMIT 1");
        if ($pr && ($prow = $pr->fetch_assoc())) {
            $partyId = (int) $prow['id'];
        }
        if ($partyId > 0) {
            $today = date('Y-m-d');
            $due = date('Y-m-d', strtotime('+14 days'));
            @$db->query("INSERT INTO documents (company_id, kind, sequence, number, date, due_date, party_id, vat_rate, notes, status, created_by, currency)
                VALUES
                ({$cid}, 'quotation', 1, 'VSD-QT-0001', '{$today}', '{$due}', {$partyId}, 0.18, 'Demo quotation for walkthrough', 'issued', {$uid}, 'UGX'),
                ({$cid}, 'invoice', 1, 'VSD-INV-0001', '{$today}', '{$due}', {$partyId}, 0.18, 'Demo invoice for walkthrough', 'issued', {$uid}, 'UGX'),
                ({$cid}, 'receipt', 1, 'VSD-RCT-0001', '{$today}', NULL, {$partyId}, 0, 'Demo receipt', 'issued', {$uid}, 'UGX')");
            $map = [
                'quotation' => [['Vellisys Business setup', 1, 950000]],
                'invoice' => [['Vellisys Business setup', 1, 950000], ['Team training session', 1, 250000]],
                'receipt' => [['Payment received', 1, 600000]],
            ];
            foreach ($map as $kind => $lines) {
                $docRes = @$db->query("SELECT id FROM documents WHERE company_id = {$cid} AND kind = '" . $db->real_escape_string($kind) . "' ORDER BY id ASC LIMIT 1");
                $doc = $docRes ? $docRes->fetch_assoc() : null;
                if (!$doc) {
                    continue;
                }
                $did = (int) $doc['id'];
                foreach ($lines as [$name, $qty, $rate]) {
                    $ename = $db->real_escape_string($name);
                    @$db->query("INSERT INTO document_items (document_id, item_name, description, qty, unit, rate, taxed)
                        VALUES ({$did}, '{$ename}', '{$ename}', {$qty}, 'job', {$rate}, 1)");
                }
            }
            @$db->query("UPDATE documents SET allocated_amount = 600000, payment_method = 'mobile-money', payment_ref = 'DEMO-MM-001'
                WHERE company_id = {$cid} AND kind = 'receipt'");
        }
    }

    folio_ensure_sales_demo_presentation($db, $cid, $uid);
}

/**
 * Months of presentation sales + healthy stock for the shared demo desk.
 * Idempotent via PRES-SEED-v1 notes marker; always tops up on-hand qty.
 */
function folio_ensure_sales_demo_presentation(mysqli $db, int $cid, int $uid): void
{
    if ($cid < 1 || $uid < 1) {
        return;
    }

    // Extra clients for walkthrough variety.
    $pc = @$db->query("SELECT COUNT(*) c FROM parties WHERE company_id = {$cid}");
    $partyCount = ($pc && ($row = $pc->fetch_assoc())) ? (int) $row['c'] : 0;
    if ($partyCount < 6) {
        @$db->query("INSERT INTO parties (company_id, name, kind, phone, email, address, city, contact_person, entity, status)
            VALUES
            ({$cid}, 'Entebbe Guest House', 'customer', '+256703400500', 'front@entebbeguest.ug', 'Portal Road', 'Entebbe', 'Sarah A.', 'company', 'active'),
            ({$cid}, 'Jinja Agro Hub', 'customer', '+256704500600', 'buy@jinjaagro.ug', 'Main Street', 'Jinja', 'Peter O.', 'company', 'active'),
            ({$cid}, 'Mbarara Hardware', 'customer', '+256705600700', 'counter@mbararahw.ug', 'High Street', 'Mbarara', 'Ruth T.', 'company', 'active')");
    }

    $catalog = [
        // sku, name, description, unit, buy, sell, reorder, qty, taxed, is_service
        ['SVC-START', 'Vellisys Start setup', 'Desk onboarding and branding', 'job', 0, 450000, 0, 0, 1, 1],
        ['SVC-BIZ', 'Vellisys Business setup', 'Multi-user desk with stock', 'job', 0, 950000, 0, 0, 1, 1],
        ['SVC-PRO', 'Vellisys Pro setup', 'Full desk with P&L and branches', 'job', 0, 1450000, 0, 0, 1, 1],
        ['SVC-TRAIN', 'Team training session', 'Half-day walkthrough for staff', 'session', 0, 250000, 0, 0, 1, 1],
        ['SVC-SUPPORT', 'Priority support month', 'Priority help for one month', 'month', 0, 180000, 0, 0, 1, 1],
        ['PRD-RCPT', 'Branded receipt booklet', 'Printed booklet for the desk', 'pack', 12000, 25000, 10, 180, 1, 0],
        ['PRD-INV', 'Invoice paper pack', 'A4 branded paper', 'ream', 18000, 35000, 8, 140, 1, 0],
        ['PRD-THERM', 'Thermal roll pack', '80mm rolls for the counter', 'pack', 8000, 18000, 12, 220, 1, 0],
        ['PRD-INK', 'Stamp ink pad', 'Desk stamp ink', 'pcs', 5000, 12000, 6, 160, 1, 0],
        ['PRD-FOLDER', 'Client folder pack', 'Branded client folders', 'pack', 15000, 30000, 8, 120, 1, 0],
        ['PRD-CARD', 'Business card pack', 'Company cards', 'box', 22000, 45000, 5, 90, 1, 0],
        ['PRD-USB', 'Branded USB drive', '8GB promo drive', 'pcs', 14000, 28000, 10, 150, 1, 0],
    ];
    foreach ($catalog as [$sku, $name, $desc, $unit, $buy, $sell, $reorder, $qty, $taxed, $svc]) {
        $esku = $db->real_escape_string($sku);
        $ename = $db->real_escape_string($name);
        $edesc = $db->real_escape_string($desc);
        $eunit = $db->real_escape_string($unit);
        $exists = @$db->query("SELECT id FROM stock_items WHERE company_id = {$cid} AND sku = '{$esku}' LIMIT 1");
        if ($exists && $exists->num_rows > 0) {
            $id = (int) $exists->fetch_assoc()['id'];
            if ($svc) {
                @$db->query("UPDATE stock_items SET name='{$ename}', description='{$edesc}', sell_price={$sell}, taxed={$taxed}, active=1, is_service=1 WHERE id={$id}");
            } else {
                @$db->query("UPDATE stock_items SET name='{$ename}', description='{$edesc}', unit='{$eunit}',
                    buy_price={$buy}, sell_price={$sell}, reorder_level={$reorder},
                    qty_on_hand=GREATEST(COALESCE(qty_on_hand,0), {$qty}), taxed={$taxed}, active=1, is_service=0
                    WHERE id={$id}");
            }
        } else {
            @$db->query("INSERT INTO stock_items (company_id, sku, name, description, unit, buy_price, sell_price, reorder_level, qty_on_hand, taxed, active, is_service)
                VALUES ({$cid}, '{$esku}', '{$ename}', '{$edesc}', '{$eunit}', {$buy}, {$sell}, {$reorder}, {$qty}, {$taxed}, 1, {$svc})");
        }
    }

    // Always keep goods looking stocked for presentations.
    @$db->query("UPDATE stock_items SET qty_on_hand = GREATEST(COALESCE(qty_on_hand,0), 100),
        reorder_level = GREATEST(COALESCE(reorder_level,0), 5)
        WHERE company_id = {$cid} AND COALESCE(is_service,0) = 0 AND active = 1");
    @$db->query("UPDATE stock_branch_qty b
        INNER JOIN stock_items s ON s.id = b.item_id
        SET b.qty_on_hand = GREATEST(COALESCE(b.qty_on_hand,0), 100)
        WHERE s.company_id = {$cid} AND COALESCE(s.is_service,0) = 0");

    $mark = @$db->query("SELECT id FROM documents WHERE company_id = {$cid} AND notes LIKE 'PRES-SEED-v1%' LIMIT 1");
    if ($mark && $mark->num_rows > 0) {
        return;
    }

    $parties = [];
    $pr = @$db->query("SELECT id FROM parties WHERE company_id = {$cid} AND kind IN ('customer','both') AND status = 'active' ORDER BY id ASC");
    if ($pr) {
        while ($row = $pr->fetch_assoc()) {
            $parties[] = (int) $row['id'];
        }
    }
    if (!$parties) {
        return;
    }

    $goods = [];
    $services = [];
    $ir = @$db->query("SELECT id, name, unit, sell_price, is_service FROM stock_items WHERE company_id = {$cid} AND active = 1 ORDER BY id ASC");
    if ($ir) {
        while ($row = $ir->fetch_assoc()) {
            $item = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'unit' => (string) ($row['unit'] ?: 'pc'),
                'rate' => (float) $row['sell_price'],
            ];
            if ((int) ($row['is_service'] ?? 0) === 1) {
                $services[] = $item;
            } else {
                $goods[] = $item;
            }
        }
    }
    if (!$goods && !$services) {
        return;
    }

    $nextSeq = static function (mysqli $db, int $cid, string $kind): int {
        $ek = $db->real_escape_string($kind);
        $r = @$db->query("SELECT COALESCE(MAX(sequence), 0) m FROM documents WHERE company_id = {$cid} AND kind = '{$ek}'");
        $m = ($r && ($row = $r->fetch_assoc())) ? (int) $row['m'] : 0;
        return $m + 1;
    };
    $invSeq = $nextSeq($db, $cid, 'invoice');
    $rctSeq = $nextSeq($db, $cid, 'receipt');
    $expSeq = $nextSeq($db, $cid, 'expense');
    $qtnSeq = $nextSeq($db, $cid, 'quotation');

    $methods = ['cash', 'mobile-money', 'bank', 'card'];
    $expenseCats = ['Fuel', 'Rent', 'Internet', 'Airtime', 'Office supplies', 'Transport'];
    $supplierId = 0;
    $sr = @$db->query("SELECT id FROM parties WHERE company_id = {$cid} AND kind IN ('supplier','both') ORDER BY id ASC LIMIT 1");
    if ($sr && ($srow = $sr->fetch_assoc())) {
        $supplierId = (int) $srow['id'];
    }

    $today = new DateTimeImmutable('today');
    for ($offset = 89; $offset >= 0; $offset--) {
        $day = $today->modify('-' . $offset . ' days');
        $date = $day->format('Y-m-d');
        $seed = crc32($date . '|pres|' . $cid);
        // Skip ~1 in 5 days so charts look natural.
        if (($seed % 5) === 0) {
            continue;
        }
        $tickets = 1 + ($seed % 3);
        for ($t = 0; $t < $tickets; $t++) {
            $partyId = $parties[($seed + $t * 17) % count($parties)];
            $useService = (($seed + $t) % 3) === 0 && $services;
            $pool = $useService ? $services : ($goods ?: $services);
            if (!$pool) {
                continue;
            }
            $lineCount = 1 + (($seed + $t) % min(3, count($pool)));
            $lines = [];
            $total = 0.0;
            for ($li = 0; $li < $lineCount; $li++) {
                $item = $pool[($seed + $t * 3 + $li * 11) % count($pool)];
                $qty = $useService ? 1.0 : (float) (1 + (($seed + $li) % 4));
                $rate = (float) $item['rate'];
                if ($rate <= 0) {
                    $rate = $useService ? 250000 : 18000;
                }
                $lines[] = [$item, $qty, $rate];
                $total += round($qty * $rate, 2);
            }
            if ($total <= 0) {
                continue;
            }
            $due = $day->modify('+14 days')->format('Y-m-d');
            $invNo = 'VSD-INV-' . str_pad((string) $invSeq, 4, '0', STR_PAD_LEFT);
            $note = $db->real_escape_string('PRES-SEED-v1 sale ' . $date);
            $ok = @$db->query("INSERT INTO documents (company_id, kind, sequence, number, date, due_date, party_id, vat_rate, notes, status, created_by, currency)
                VALUES ({$cid}, 'invoice', {$invSeq}, '{$invNo}', '{$date}', '{$due}', {$partyId}, 0.18, '{$note}', 'issued', {$uid}, 'UGX')");
            if (!$ok) {
                continue;
            }
            $invId = (int) $db->insert_id;
            $invSeq++;
            foreach ($lines as [$item, $qty, $rate]) {
                $ename = $db->real_escape_string($item['name']);
                $eunit = $db->real_escape_string($item['unit']);
                $sid = (int) $item['id'];
                $sidSql = $sid > 0 ? (string) $sid : 'NULL';
                @$db->query("INSERT INTO document_items (document_id, stock_item_id, item_name, description, qty, unit, rate, taxed)
                    VALUES ({$invId}, {$sidSql}, '{$ename}', '{$ename}', {$qty}, '{$eunit}', {$rate}, 1)");
            }

            // Most sales are paid the same day; some left open for debtors.
            $paidShare = (($seed + $t) % 7) === 0 ? 0.0 : ((($seed + $t) % 11) === 0 ? 0.5 : 1.0);
            if ($paidShare > 0) {
                $paid = round($total * $paidShare, 2);
                $rctNo = 'VSD-RCT-' . str_pad((string) $rctSeq, 4, '0', STR_PAD_LEFT);
                $method = $methods[($seed + $t) % count($methods)];
                $emethod = $db->real_escape_string($method);
                $rnote = $db->real_escape_string('PRES-SEED-v1 payment ' . $date);
                @$db->query("INSERT INTO documents (company_id, kind, sequence, number, date, due_date, party_id, vat_rate, notes, status, related_id, payment_method, payment_ref, allocated_amount, created_by, currency)
                    VALUES ({$cid}, 'receipt', {$rctSeq}, '{$rctNo}', '{$date}', NULL, {$partyId}, 0, '{$rnote}', 'issued', {$invId}, '{$emethod}', 'DEMO-{$rctSeq}', {$paid}, {$uid}, 'UGX')");
                $rctSeq++;
            }
        }

        // Occasional operating expense for spend charts.
        if (($seed % 4) === 1 && $supplierId > 0) {
            $cat = $expenseCats[$seed % count($expenseCats)];
            $amt = (float) (40000 + ($seed % 9) * 15000);
            $expNo = 'VSD-EXP-' . str_pad((string) $expSeq, 4, '0', STR_PAD_LEFT);
            $ecat = $db->real_escape_string($cat);
            $enote = $db->real_escape_string('PRES-SEED-v1 expense ' . $date);
            @$db->query("INSERT INTO documents (company_id, kind, sequence, number, date, due_date, party_id, vat_rate, notes, status, expense_category, created_by, currency)
                VALUES ({$cid}, 'expense', {$expSeq}, '{$expNo}', '{$date}', '{$date}', {$supplierId}, 0, '{$enote}', 'issued', '{$ecat}', {$uid}, 'UGX')");
            $expId = (int) $db->insert_id;
            if ($expId > 0) {
                $ename = $db->real_escape_string($cat);
                @$db->query("INSERT INTO document_items (document_id, item_name, description, qty, unit, rate, taxed)
                    VALUES ({$expId}, '{$ename}', '{$ename}', 1, 'lot', {$amt}, 0)");
            }
            $expSeq++;
        }

        // A few quotations across the window.
        if (($seed % 13) === 0 && $services) {
            $partyId = $parties[$seed % count($parties)];
            $item = $services[$seed % count($services)];
            $qtnNo = 'VSD-QT-' . str_pad((string) $qtnSeq, 4, '0', STR_PAD_LEFT);
            $due = $day->modify('+30 days')->format('Y-m-d');
            $qnote = $db->real_escape_string('PRES-SEED-v1 quote ' . $date);
            @$db->query("INSERT INTO documents (company_id, kind, sequence, number, date, due_date, party_id, vat_rate, notes, status, created_by, currency)
                VALUES ({$cid}, 'quotation', {$qtnSeq}, '{$qtnNo}', '{$date}', '{$due}', {$partyId}, 0.18, '{$qnote}', 'issued', {$uid}, 'UGX')");
            $qid = (int) $db->insert_id;
            if ($qid > 0) {
                $ename = $db->real_escape_string($item['name']);
                $rate = (float) $item['rate'];
                @$db->query("INSERT INTO document_items (document_id, stock_item_id, item_name, description, qty, unit, rate, taxed)
                    VALUES ({$qid}, {$item['id']}, '{$ename}', '{$ename}', 1, 'job', {$rate}, 1)");
            }
            $qtnSeq++;
        }
    }

    // Presentation shelves stay full after historical sales were recorded.
    @$db->query("UPDATE stock_items SET qty_on_hand = GREATEST(COALESCE(qty_on_hand,0), 100)
        WHERE company_id = {$cid} AND COALESCE(is_service,0) = 0 AND active = 1");
    @$db->query("UPDATE stock_branch_qty b
        INNER JOIN stock_items s ON s.id = b.item_id
        SET b.qty_on_hand = GREATEST(COALESCE(b.qty_on_hand,0), 100)
        WHERE s.company_id = {$cid} AND COALESCE(s.is_service,0) = 0");
}


