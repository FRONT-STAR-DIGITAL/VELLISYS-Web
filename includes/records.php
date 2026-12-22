<?php
declare(strict_types=1);

/**
 * Records: plain record keeping with columns the super admin defines per company.
 * Not documents - no invoices, stock or payments. Off by default.
 *
 * Column status: active = table + form + download; hidden = form + view only, not in the
 * table or download; archived = nowhere, but stored values are kept and come back if restored.
 */

const RECORDS_MAX_ACTIVE_FIELDS = 30;
const RECORDS_MAX_TOTAL_FIELDS = 60;
const RECORDS_MAX_OPTIONS = 50;
const RECORDS_PER_PAGE = 25;
const RECORDS_SCAN_LIMIT = 5000;

/** @return array<string,string> */
function records_field_types(): array
{
    return [
        'text' => 'Text',
        'longtext' => 'Long text',
        'number' => 'Number',
        'date' => 'Date',
        'phone' => 'Phone',
        'email' => 'Email',
        'dropdown' => 'Dropdown',
        'yesno' => 'Yes / No',
    ];
}

/** @return array<string,string> */
function records_field_statuses(): array
{
    return [
        'active' => 'Shown',
        'hidden' => 'Hidden from table',
        'archived' => 'Archived',
    ];
}

function records_ensure_schema(): void
{
    if (function_exists('folio_ensure_company_records') && function_exists('db')) {
        try {
            folio_ensure_company_records(db());
        } catch (Throwable $e) {
            error_log('Vellisys records schema: ' . $e->getMessage());
        }
    }
}

function company_records_enabled(?array $company = null): bool
{
    $company = $company ?? (function_exists('current_company') ? current_company() : null);
    return $company && (int) ($company['records_enabled'] ?? 0) === 1;
}

/** Records-only desk: Records is the whole desk (plus settings / profile / billing). */
function company_records_only(?array $company = null): bool
{
    $company = $company ?? (function_exists('current_company') ? current_company() : null);
    return $company && (int) ($company['records_enabled'] ?? 0) === 1 && (int) ($company['records_only'] ?? 0) === 1;
}

/** Pages a records-only desk may open. Everything else (sales, stock, documents) is closed. */
function records_only_scripts(): array
{
    return [
        'records.php', 'records_export.php', 'dashboard.php',
        'settings.php', 'branding.php', 'account.php',
        'help.php', 'tutorials.php', 'feedback.php', 'notify_action.php',
        'company_sms.php', 'company_sms_buy.php',
        'activities.php', 'branches.php',
        'search.php', 'search_api.php',
    ];
}

function records_only_allows(string $script): bool
{
    return in_array(basename($script), records_only_scripts(), true);
}

/** @param string $action view|create|edit|delete|export */
function user_can_records(string $action, ?array $user = null, ?array $company = null): bool
{
    if (!company_records_enabled($company)) {
        return false;
    }
    if (!in_array($action, ['view', 'create', 'edit', 'delete', 'export'], true)) {
        return false;
    }
    if (function_exists('is_desk_admin') && is_desk_admin($user)) {
        return true;
    }
    return function_exists('user_can_feature') && user_can_feature('records_' . $action, $user);
}

/* ── Columns ── */

/** @return list<string> */
function records_parse_options(string $raw): array
{
    $out = [];
    foreach (preg_split('/\R/u', $raw) ?: [] as $line) {
        $line = trim(preg_replace('/\s+/u', ' ', strip_tags($line)) ?? '');
        if ($line === '') {
            continue;
        }
        $line = mb_substr($line, 0, 80);
        if (!in_array($line, $out, true)) {
            $out[] = $line;
        }
        if (count($out) >= RECORDS_MAX_OPTIONS) {
            break;
        }
    }
    return $out;
}

function records_clean_label(string $label): string
{
    $label = trim(preg_replace('/\s+/u', ' ', strip_tags(str_replace("\0", '', $label))) ?? '');
    return mb_substr($label, 0, 80);
}

/**
 * Works Done is a company column that is often stored as short text.
 * Match the label so that one field can be a tall bullet list.
 */
function records_is_works_done(array $field): bool
{
    $type = (string) ($field['type'] ?? 'text');
    if (!in_array($type, ['text', 'longtext'], true)) {
        return false;
    }
    $label = strtolower(trim(preg_replace('/\s+/u', ' ', (string) ($field['label'] ?? '')) ?? ''));
    return $label === 'works done';
}

/** Long text columns, and Works Done even when it is short text, use the tall bullet box. */
function records_is_bullet_list(array $field): bool
{
    return (string) ($field['type'] ?? 'text') === 'longtext' || records_is_works_done($field);
}

/** Keep one item per line. Drop blank lines and a leftover empty "-". */
function records_normalize_works_done(string $raw): string
{
    $raw = str_replace(["\r\n", "\r"], "\n", $raw);
    $out = [];
    foreach (explode("\n", $raw) as $line) {
        $line = trim($line);
        if ($line === '' || $line === '-') {
            continue;
        }
        $out[] = $line;
    }
    return implode("\n", $out);
}

/** @return list<array> Columns in order. $statuses limits which are returned. */
function records_fields(int $companyId, array $statuses = ['active', 'hidden']): array
{
    if ($companyId < 1) {
        return [];
    }
    try {
        $rows = db_all(
            'SELECT * FROM company_record_fields WHERE company_id = ? ORDER BY sort_order ASC, id ASC',
            'i',
            [$companyId]
        );
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    foreach ($rows as $row) {
        if (!in_array((string) ($row['status'] ?? 'active'), $statuses, true)) {
            continue;
        }
        $row['options_list'] = records_decode_options($row['options'] ?? null);
        $out[] = $row;
    }
    return $out;
}

/** @return list<string> */
function records_decode_options(mixed $raw): array
{
    $list = json_decode((string) $raw, true);
    if (!is_array($list)) {
        return [];
    }
    $out = [];
    foreach ($list as $item) {
        $item = trim((string) $item);
        if ($item !== '' && !in_array($item, $out, true)) {
            $out[] = $item;
        }
    }
    return $out;
}

/** @return array{ok:bool,error?:string,id?:int} */
function records_field_add(int $companyId, string $label, string $type, string $optionsRaw, bool $required): array
{
    $label = records_clean_label($label);
    if ($label === '') {
        return ['ok' => false, 'error' => 'Name the column.'];
    }
    if (!isset(records_field_types()[$type])) {
        return ['ok' => false, 'error' => 'Pick a column type.'];
    }
    $options = $type === 'dropdown' ? records_parse_options($optionsRaw) : [];
    if ($type === 'dropdown' && count($options) < 2) {
        return ['ok' => false, 'error' => 'A dropdown needs at least two options, one per line.'];
    }
    $all = records_fields($companyId, ['active', 'hidden', 'archived']);
    if (count($all) >= RECORDS_MAX_TOTAL_FIELDS) {
        return ['ok' => false, 'error' => 'This company already has ' . RECORDS_MAX_TOTAL_FIELDS . ' columns including archived ones.'];
    }
    $live = 0;
    $maxOrder = 0;
    foreach ($all as $f) {
        if (($f['status'] ?? '') !== 'archived') {
            $live++;
        }
        $maxOrder = max($maxOrder, (int) ($f['sort_order'] ?? 0));
    }
    if ($live >= RECORDS_MAX_ACTIVE_FIELDS) {
        return ['ok' => false, 'error' => 'Up to ' . RECORDS_MAX_ACTIVE_FIELDS . ' columns can be in use. Archive one first.'];
    }
    $key = 'f_' . bin2hex(random_bytes(4));
    $now = date('Y-m-d H:i:s');
    $id = db_exec(
        'INSERT INTO company_record_fields (company_id, field_key, label, type, options, required, sort_order, status, created_at, updated_at)
         VALUES (?,?,?,?,?,?,?,?,?,?)',
        'issssiisss',
        [$companyId, $key, $label, $type, json_encode($options, JSON_UNESCAPED_UNICODE) ?: '[]', $required ? 1 : 0, $maxOrder + 10, 'active', $now, $now]
    );
    return ['ok' => true, 'id' => (int) $id];
}

/**
 * Save edits for existing columns (rename, options, required, order, status). Type never changes.
 *
 * @param array<int|string,array> $posted field id => values
 * @return array{ok:bool,error?:string}
 */
function records_fields_save(int $companyId, array $posted): array
{
    $current = [];
    foreach (records_fields($companyId, ['active', 'hidden', 'archived']) as $f) {
        $current[(int) $f['id']] = $f;
    }
    $updates = [];
    $live = 0;
    foreach ($current as $id => $f) {
        $p = $posted[$id] ?? null;
        if (!is_array($p)) {
            $p = [];
        }
        $label = records_clean_label((string) ($p['label'] ?? $f['label']));
        if ($label === '') {
            return ['ok' => false, 'error' => 'Every column needs a name.'];
        }
        $status = (string) ($p['status'] ?? $f['status']);
        if (!isset(records_field_statuses()[$status])) {
            $status = (string) $f['status'];
        }
        $options = (array) ($f['options_list'] ?? []);
        if (($f['type'] ?? '') === 'dropdown' && isset($p['options'])) {
            $options = records_parse_options((string) $p['options']);
            if (count($options) < 2) {
                return ['ok' => false, 'error' => 'Dropdown "' . $label . '" needs at least two options.'];
            }
        }
        $required = array_key_exists('required', $p) ? (!empty($p['required']) ? 1 : 0) : (int) $f['required'];
        $order = isset($p['sort_order']) ? max(-9999, min(9999, (int) $p['sort_order'])) : (int) $f['sort_order'];
        if ($status !== 'archived') {
            $live++;
        }
        $updates[$id] = [$label, $status, $options, $required, $order];
    }
    if ($live > RECORDS_MAX_ACTIVE_FIELDS) {
        return ['ok' => false, 'error' => 'Up to ' . RECORDS_MAX_ACTIVE_FIELDS . ' columns can be in use. Archive some first.'];
    }
    $now = date('Y-m-d H:i:s');
    foreach ($updates as $id => [$label, $status, $options, $required, $order]) {
        db_exec(
            'UPDATE company_record_fields SET label=?, status=?, options=?, required=?, sort_order=?, updated_at=? WHERE id=? AND company_id=?',
            'sssiisii',
            [$label, $status, json_encode($options, JSON_UNESCAPED_UNICODE) ?: '[]', $required, $order, $now, $id, $companyId]
        );
    }
    return ['ok' => true];
}

/** Super admin: turn Records on/off and records-only mode for a company. */
function records_company_flags_save(int $companyId, bool $enabled, bool $only): void
{
    records_ensure_schema();
    db_exec(
        'UPDATE companies SET records_enabled = ?, records_only = ? WHERE id = ?',
        'iii',
        [$enabled ? 1 : 0, ($enabled && $only) ? 1 : 0, $companyId]
    );
    if (function_exists('current_company')) {
        current_company(true);
    }
}

/* ── Values ── */

/**
 * Validate one posted value for a column.
 *
 * @return array{0:bool,1:string,2:string} ok, clean value, error
 */
function records_clean_value(array $field, string $raw): array
{
    $label = (string) ($field['label'] ?? 'This field');
    $type = (string) ($field['type'] ?? 'text');
    $raw = str_replace("\0", '', $raw);
    $raw = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $raw) ?? $raw;
    $bullets = records_is_bullet_list($field);
    if ($bullets) {
        $raw = records_normalize_works_done($raw);
    } else {
        $raw = trim($raw);
    }
    if ($raw === '') {
        if (!empty($field['required'])) {
            return [false, '', $label . ' is required.'];
        }
        return [true, '', ''];
    }
    if ($bullets) {
        if (mb_strlen($raw) > 5000) {
            return [false, '', $label . ' is too long (5000 characters at most).'];
        }
        return [true, $raw, ''];
    }
    switch ($type) {
        case 'longtext':
            if (mb_strlen($raw) > 5000) {
                return [false, '', $label . ' is too long (5000 characters at most).'];
            }
            return [true, $raw, ''];
        case 'number':
            $num = str_replace([',', ' '], '', $raw);
            if (!preg_match('/^-?\d{1,15}(\.\d{1,6})?$/', $num)) {
                return [false, '', $label . ' must be a number.'];
            }
            return [true, $num, ''];
        case 'date':
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
            if (!$d || $d->format('Y-m-d') !== $raw) {
                return [false, '', $label . ' must be a valid date.'];
            }
            return [true, $raw, ''];
        case 'phone':
            if (!preg_match('/^\+?[0-9][0-9 \-()]{4,28}$/', $raw)) {
                return [false, '', $label . ' must be a phone number such as 0772 123456 or +256772123456.'];
            }
            return [true, $raw, ''];
        case 'email':
            if (mb_strlen($raw) > 190 || !filter_var($raw, FILTER_VALIDATE_EMAIL)) {
                return [false, '', $label . ' must be a valid email address.'];
            }
            return [true, $raw, ''];
        case 'dropdown':
            if (!in_array($raw, (array) ($field['options_list'] ?? []), true)) {
                return [false, '', 'Pick one of the listed options for ' . $label . '.'];
            }
            return [true, $raw, ''];
        case 'yesno':
            $v = strtolower($raw);
            if (!in_array($v, ['yes', 'no'], true)) {
                return [false, '', 'Choose Yes or No for ' . $label . '.'];
            }
            return [true, $v, ''];
        default:
            $raw = trim(preg_replace('/\s+/u', ' ', $raw) ?? $raw);
            if (mb_strlen($raw) > 255) {
                return [false, '', $label . ' is too long (255 characters at most).'];
            }
            return [true, $raw, ''];
    }
}

/**
 * @param list<array> $fields columns shown on the form
 * @param array<string,mixed> $post posted values keyed by "rf_" + field key
 * @return array{ok:bool,errors:list<string>,data:array<string,string>}
 */
function records_validate(array $fields, array $post): array
{
    $errors = [];
    $data = [];
    foreach ($fields as $f) {
        $key = (string) $f['field_key'];
        $raw = $post['rf_' . $key] ?? '';
        if (is_array($raw)) {
            $raw = '';
        }
        [$ok, $val, $err] = records_clean_value($f, (string) $raw);
        if (!$ok) {
            $errors[] = $err;
            continue;
        }
        $data[$key] = $val;
    }
    return ['ok' => $errors === [], 'errors' => $errors, 'data' => $data];
}

/** @param array<string,string> $data */
function records_search_text(array $data): string
{
    $parts = [];
    foreach ($data as $v) {
        $v = trim((string) $v);
        if ($v !== '') {
            $parts[] = $v;
        }
    }
    return mb_substr(implode(' ', $parts), 0, 4000);
}

/** @param array<string,string> $data */
function records_title(array $fields, array $data, int $id = 0): string
{
    foreach ($fields as $f) {
        $v = trim((string) ($data[(string) $f['field_key']] ?? ''));
        if ($v !== '' && (string) $f['type'] !== 'yesno' && !records_is_bullet_list($f)) {
            return mb_substr($v, 0, 80);
        }
    }
    return $id > 0 ? 'Record #' . $id : 'Record';
}

function records_display_value(array $field, string $value): string
{
    if ($value === '') {
        return '';
    }
    switch ((string) ($field['type'] ?? 'text')) {
        case 'yesno':
            return $value === 'yes' ? 'Yes' : ($value === 'no' ? 'No' : $value);
        case 'date':
            return function_exists('format_date') ? format_date($value) : $value;
        case 'number':
            $dec = str_contains($value, '.') ? min(6, strlen(substr($value, (int) strpos($value, '.') + 1))) : 0;
            return number_format((float) $value, $dec);
        default:
            return $value;
    }
}

/* ── Storage ── */

/** @return array<string,mixed>|null record row with decoded "values" */
function records_get(int $id, ?int $companyId = null): ?array
{
    $cid = $companyId ?? (function_exists('current_company_id') ? current_company_id() : 0);
    if ($id < 1 || $cid < 1) {
        return null;
    }
    $row = db_one('SELECT * FROM company_records WHERE id = ? AND company_id = ?', 'ii', [$id, $cid]);
    if (!$row) {
        return null;
    }
    $row['values'] = records_decode_data($row['data'] ?? null);
    return $row;
}

/** @return array<string,string> */
function records_decode_data(mixed $raw): array
{
    $data = json_decode((string) $raw, true);
    if (!is_array($data)) {
        return [];
    }
    $out = [];
    foreach ($data as $k => $v) {
        if (is_string($k) && (is_string($v) || is_numeric($v))) {
            $out[$k] = (string) $v;
        }
    }
    return $out;
}

/** Branch scoping: staff only reach their own branch; company admins reach every branch. */
function records_user_can_reach(array $row, ?array $user = null): bool
{
    if (!function_exists('company_branches_enabled') || !company_branches_enabled()) {
        return true;
    }
    $user = $user ?? current_user();
    if (function_exists('is_desk_admin') && is_desk_admin($user)) {
        return true;
    }
    return (int) ($row['branch_id'] ?? 0) === (int) ($user['branch_id'] ?? 0);
}

/**
 * @param array<string,string> $data validated values for the columns on the form
 * @return array{ok:bool,error?:string,id?:int}
 */
function records_save(int $companyId, ?int $id, array $data, array $fields, ?int $branchId, int $userId): array
{
    $now = date('Y-m-d H:i:s');
    $branch = $branchId !== null && $branchId > 0 ? $branchId : null;
    if ($id) {
        $existing = records_get($id, $companyId);
        if (!$existing) {
            return ['ok' => false, 'error' => 'That record could not be found.'];
        }
        $merged = array_merge($existing['values'], $data);
        db_exec(
            'UPDATE company_records SET data=?, search_text=?, branch_id=?, updated_by=?, updated_at=? WHERE id=? AND company_id=?',
            'ssiisii',
            [json_encode($merged, JSON_UNESCAPED_UNICODE) ?: '{}', records_search_text($merged), $branch, $userId, $now, $id, $companyId]
        );
        return ['ok' => true, 'id' => $id];
    }
    $newId = db_exec(
        'INSERT INTO company_records (company_id, branch_id, data, search_text, created_by, updated_by, created_at, updated_at)
         VALUES (?,?,?,?,?,?,?,?)',
        'iissiiss',
        [$companyId, $branch, json_encode($data, JSON_UNESCAPED_UNICODE) ?: '{}', records_search_text($data), $userId, $userId, $now, $now]
    );
    return ['ok' => true, 'id' => (int) $newId];
}

function records_delete(int $companyId, int $id): bool
{
    if ($id < 1 || !records_get($id, $companyId)) {
        return false;
    }
    db_exec('DELETE FROM company_records WHERE id = ? AND company_id = ?', 'ii', [$id, $companyId]);
    return true;
}

/* ── Listing (search, filters, sort, pagination) ── */

/** @param list<array> $fields */
function records_normalize_query(array $fields, array $src): array
{
    $sortable = ['created' => true, 'updated' => true];
    $filters = [];
    foreach ($fields as $f) {
        if (($f['status'] ?? '') === 'active') {
            $sortable[(string) $f['field_key']] = true;
        }
        if (in_array((string) $f['type'], ['dropdown', 'yesno'], true)) {
            $v = trim((string) ($src['f_' . $f['field_key']] ?? ''));
            if ($v !== '') {
                $filters[(string) $f['field_key']] = $v;
            }
        }
    }
    $sort = (string) ($src['sort'] ?? 'created');
    if (!isset($sortable[$sort])) {
        $sort = 'created';
    }
    $dir = strtolower((string) ($src['dir'] ?? '')) === 'asc' ? 'asc' : 'desc';
    if (!isset($src['dir']) && $sort !== 'created' && $sort !== 'updated') {
        $dir = 'asc';
    }
    $dateOk = static fn (string $d): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1 ? $d : '';
    return [
        'q' => mb_substr(trim((string) ($src['q'] ?? '')), 0, 120),
        'sort' => $sort,
        'dir' => $dir,
        'filters' => $filters,
        'from' => $dateOk(trim((string) ($src['from'] ?? ''))),
        'to' => $dateOk(trim((string) ($src['to'] ?? ''))),
        'page' => max(1, (int) ($src['page'] ?? 1)),
    ];
}

/** @param list<array> $fields @param list<array> $rows rows with decoded "values" */
function records_apply_filters_sort(array $fields, array $rows, array $query): array
{
    if ($query['filters']) {
        $rows = array_values(array_filter($rows, static function (array $r) use ($query): bool {
            foreach ($query['filters'] as $key => $want) {
                if ((string) ($r['values'][$key] ?? '') !== (string) $want) {
                    return false;
                }
            }
            return true;
        }));
    }
    $type = 'text';
    foreach ($fields as $f) {
        if ((string) $f['field_key'] === $query['sort']) {
            $type = (string) $f['type'];
        }
    }
    $key = $query['sort'];
    $val = static function (array $r) use ($key): string {
        if ($key === 'created') {
            return (string) ($r['created_at'] ?? '');
        }
        if ($key === 'updated') {
            return (string) ($r['updated_at'] ?? '');
        }
        return (string) ($r['values'][$key] ?? '');
    };
    $mult = $query['dir'] === 'asc' ? 1 : -1;
    usort($rows, static function (array $a, array $b) use ($val, $type, $mult): int {
        $x = $val($a);
        $y = $val($b);
        if ($x === '' && $y === '') {
            return (int) $b['id'] <=> (int) $a['id'];
        }
        if ($x === '') {
            return 1;
        }
        if ($y === '') {
            return -1;
        }
        if ($type === 'number') {
            $c = (float) $x <=> (float) $y;
        } elseif ($type === 'date') {
            $c = strcmp($x, $y);
        } else {
            $c = strnatcasecmp($x, $y);
        }
        return $c === 0 ? ((int) $b['id'] <=> (int) $a['id']) : $c * $mult;
    });
    return $rows;
}

/**
 * All matching rows for a company, branch-scoped, filtered and sorted (no paging).
 *
 * @return array{rows:list<array>,capped:bool}
 */
function records_query(int $companyId, array $fields, array $query): array
{
    $sql = 'SELECT r.* FROM company_records r WHERE r.company_id = ?';
    $types = 'i';
    $params = [$companyId];
    if (function_exists('desk_branch_sql')) {
        [$bSql, $bTypes, $bArgs] = desk_branch_sql('r.branch_id');
        $sql .= $bSql;
        $types .= $bTypes;
        $params = array_merge($params, $bArgs);
    }
    if ($query['q'] !== '') {
        $sql .= ' AND r.search_text LIKE ?';
        $types .= 's';
        $params[] = '%' . addcslashes($query['q'], '%_\\') . '%';
    }
    if ($query['from'] !== '') {
        $sql .= ' AND r.created_at >= ?';
        $types .= 's';
        $params[] = $query['from'] . ' 00:00:00';
    }
    if ($query['to'] !== '') {
        $sql .= ' AND r.created_at <= ?';
        $types .= 's';
        $params[] = $query['to'] . ' 23:59:59';
    }
    $sql .= ' ORDER BY r.id DESC LIMIT ' . (RECORDS_SCAN_LIMIT + 1);
    $rows = db_all($sql, $types, $params);
    $capped = count($rows) > RECORDS_SCAN_LIMIT;
    if ($capped) {
        array_pop($rows);
    }
    foreach ($rows as &$row) {
        $row['values'] = records_decode_data($row['data'] ?? null);
    }
    unset($row);
    return ['rows' => records_apply_filters_sort($fields, $rows, $query), 'capped' => $capped];
}

/* ── Export ── */

/** @return array{0:list<string>,1:list<list<string>>} headers, rows */
function records_export_matrix(array $fields, array $rows, bool $withBranch = false): array
{
    $headers = [];
    foreach ($fields as $f) {
        $headers[] = (string) $f['label'];
    }
    if ($withBranch) {
        $headers[] = 'Branch';
    }
    $headers[] = 'Added';
    $out = [];
    foreach ($rows as $r) {
        $line = [];
        foreach ($fields as $f) {
            $v = (string) ($r['values'][(string) $f['field_key']] ?? '');
            $line[] = (string) $f['type'] === 'number' ? $v : records_display_value($f, $v);
        }
        if ($withBranch) {
            $line[] = function_exists('company_branch_label')
                ? company_branch_label((int) ($r['branch_id'] ?? 0))
                : '';
        }
        $line[] = function_exists('format_date') ? format_date(substr((string) ($r['created_at'] ?? ''), 0, 10)) : (string) ($r['created_at'] ?? '');
        $out[] = $line;
    }
    return [$headers, $out];
}

/** Prevent spreadsheet formula injection from typed values. */
function records_sheet_safe(string $cell): string
{
    return $cell !== '' && str_contains('=+-@', $cell[0]) && !is_numeric($cell) ? "'" . $cell : $cell;
}

function records_xlsx_bytes(array $headers, array $rows): string
{
    $matrix = [array_map('strval', $headers)];
    foreach ($rows as $row) {
        $matrix[] = array_map(static fn ($c): string => records_sheet_safe((string) $c), $row);
    }
    return import_xlsx_bytes($matrix, 'Records');
}

/**
 * Plain table PDF with the company header. Landscape when there are many columns.
 *
 * @param list<string> $headers
 * @param list<list<string>> $rows
 */
function records_pdf_bytes(array $brand, string $title, string $subtitle, array $headers, array $rows): string
{
    $cols = max(1, count($headers));
    $landscape = $cols > 5;
    $w = $landscape ? 841.89 : 595.28;
    $h = $landscape ? 595.28 : 841.89;
    $m = 32.0;
    $fs = $cols > 14 ? 6.0 : ($cols > 9 ? 7.0 : 8.0);
    $usable = $w - $m * 2;
    $lat = static fn (string $s): string => vellisys_pdf_latin($s);

    $weights = [];
    foreach ($headers as $i => $head) {
        $len = mb_strlen($head);
        $sum = 0;
        $n = 0;
        foreach (array_slice($rows, 0, 80) as $r) {
            $sum += min(60, mb_strlen((string) ($r[$i] ?? '')));
            $n++;
        }
        $avg = $n > 0 ? $sum / $n : 8;
        $weights[$i] = max(6.0, min(40.0, max($len * 0.9, $avg)));
    }
    $totalW = array_sum($weights);
    $minW = $cols > 14 ? 26.0 : 38.0;
    $widths = [];
    foreach ($weights as $i => $wt) {
        $widths[$i] = max($minW, $usable * $wt / $totalW);
    }
    $scale = $usable / array_sum($widths);
    foreach ($widths as $i => $cw) {
        $widths[$i] = $cw * $scale;
    }

    $hex = static function (string $c, string $fallback): array {
        $c = ltrim($c, '#');
        if (strlen($c) !== 6 || !ctype_xdigit($c)) {
            $c = ltrim($fallback, '#');
        }
        return [hexdec(substr($c, 0, 2)) / 255, hexdec(substr($c, 2, 2)) / 255, hexdec(substr($c, 4, 2)) / 255];
    };
    [$br, $bg, $bb] = $hex((string) ($brand['brand_color'] ?? ''), '#1E4EFF');
    [$nr, $ng, $nb] = $hex((string) ($brand['brand_deep'] ?? ''), '#08143A');

    $pages = [];
    $content = '';
    $y = 0.0;
    $txt = static function (float $x, float $yy, string $s, float $size, string $font = 'F1') use (&$content): void {
        $content .= sprintf("BT /%s %.2f Tf 1 0 0 1 %.2f %.2f Tm (%s) Tj ET\n", $font, $size, $x, $yy, vellisys_pdf_escape($s));
    };
    $drawHead = static function () use (&$content, &$y, $headers, $widths, $m, $fs, $br, $bg, $bb, $lat, $txt): void {
        $rowH = $fs + 8;
        $content .= sprintf("%.3f %.3f %.3f rg\n%.2f %.2f %.2f %.2f re f\n1 1 1 rg\n", $br, $bg, $bb, $m, $y - $rowH + 2, array_sum($widths), $rowH);
        $x = $m;
        foreach ($headers as $i => $head) {
            $chars = max(3, (int) floor(($widths[$i] - 6) / ($fs * 0.52)));
            $line = vellisys_pdf_wrap($lat($head), $chars)[0] ?? '';
            $txt($x + 3, $y - $fs - 1, $line, $fs, 'F2');
            $x += $widths[$i];
        }
        $content .= "0 0 0 rg\n";
        $y -= $rowH;
    };
    $newPage = static function (bool $first) use (&$pages, &$content, &$y, $h, $m, $txt, $brand, $title, $subtitle, $nr, $ng, $nb, $br, $bg, $bb, $drawHead): void {
        if ($content !== '') {
            $pages[] = $content;
        }
        $content = '';
        $y = $h - $m;
        if ($first) {
            $content .= sprintf("%.3f %.3f %.3f rg\n", $nr, $ng, $nb);
            $txt($m, $y - 12, (string) ($brand['name'] ?? 'Company'), 15, 'F2');
            $y -= 30;
            $content .= "0.25 0.25 0.25 rg\n";
            $tag = trim(implode(', ', array_filter([
                (string) ($brand['address'] ?? ''),
                (string) ($brand['city'] ?? ''),
                (string) ($brand['phone'] ?? ''),
                (string) ($brand['email'] ?? ''),
            ])));
            if ($tag !== '') {
                $txt($m, $y, mb_substr($tag, 0, 150), 8.5);
                $y -= 13;
            }
            $content .= sprintf("%.3f %.3f %.3f rg\n", $br, $bg, $bb);
            $txt($m, $y - 4, $title, 12, 'F2');
            $y -= 17;
            $content .= "0.35 0.35 0.35 rg\n";
            $txt($m, $y - 2, $subtitle, 8.5);
            $y -= 16;
        }
        $drawHead();
    };

    $newPage(true);
    $zebra = false;
    foreach ($rows as $row) {
        $cells = [];
        $maxLines = 1;
        foreach ($headers as $i => $_) {
            $chars = max(3, (int) floor(($widths[$i] - 6) / ($fs * 0.52)));
            $lines = vellisys_pdf_wrap($lat(str_replace("\n", ' ', (string) ($row[$i] ?? ''))), $chars);
            if (count($lines) > 6) {
                $lines = array_slice($lines, 0, 6);
                $lines[5] = rtrim(substr($lines[5], 0, max(0, $chars - 3))) . '...';
            }
            $cells[$i] = $lines;
            $maxLines = max($maxLines, count($lines));
        }
        $rowH = $maxLines * ($fs + 2) + 6;
        if ($y - $rowH < $m + 18) {
            $newPage(false);
            $zebra = false;
        }
        if ($zebra) {
            $content .= sprintf("0.965 0.972 0.988 rg\n%.2f %.2f %.2f %.2f re f\n0 0 0 rg\n", $m, $y - $rowH + 2, array_sum($widths), $rowH);
        }
        $zebra = !$zebra;
        $x = $m;
        foreach ($headers as $i => $_) {
            foreach ($cells[$i] as $li => $line) {
                $txt($x + 3, $y - $fs - 1 - $li * ($fs + 2), $line, $fs);
            }
            $x += $widths[$i];
        }
        $y -= $rowH;
    }
    if ($rows === []) {
        $txt($m, $y - 14, 'No records.', 10);
    }
    $pages[] = $content;

    $n = count($pages);
    foreach ($pages as $i => $body) {
        $foot = sprintf("0.45 0.45 0.45 rg\nBT /F1 7.5 Tf 1 0 0 1 %.2f %.2f Tm (%s) Tj ET\n", $m, 18.0, vellisys_pdf_escape('Page ' . ($i + 1) . ' of ' . $n));
        $pages[$i] = $body . $foot;
    }

    $objs = ['<< /Type /Catalog /Pages 2 0 R >>'];
    $kids = [];
    $objN = 3;
    $contentIds = [];
    for ($i = 0; $i < $n; $i++) {
        $contentIds[] = $objN + 1;
        $kids[] = $objN . ' 0 R';
        $objN += 2;
    }
    $objs[] = '<< /Type /Pages /Count ' . $n . ' /Kids [' . implode(' ', $kids) . '] >>';
    foreach ($pages as $i => $body) {
        $objs[] = sprintf(
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2f %.2f] /Contents %d 0 R /Resources << /Font << /F1 %d 0 R /F2 %d 0 R >> >> >>',
            $w,
            $h,
            $contentIds[$i],
            $objN,
            $objN + 1
        );
        $objs[] = "<< /Length " . strlen($body) . " >>\nstream\n" . $body . 'endstream';
    }
    $objs[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
    $objs[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';
    $out = "%PDF-1.4\n";
    $xref = [0];
    foreach ($objs as $i => $body) {
        $xref[] = strlen($out);
        $out .= ($i + 1) . " 0 obj\n" . $body . "\nendobj\n";
    }
    $start = strlen($out);
    $out .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
    for ($i = 1; $i <= count($objs); $i++) {
        $out .= sprintf("%010d 00000 n \n", $xref[$i]);
    }
    return $out . 'trailer << /Size ' . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n" . $start . "\n%%EOF";
}

/* ── Desk URLs ── */

/** @return array{total:int,today:int,month:int} Added counts for the whole desk (current branch view), ignoring list filters. */
function records_counts(int $companyId): array
{
    $today = today();
    $monthStart = date('Y-m-01', strtotime($today));
    $sql = 'SELECT COUNT(*) AS total, SUM(created_at >= ?) AS today, SUM(created_at >= ?) AS month
            FROM company_records WHERE company_id = ?';
    $types = 'ssi';
    $params = [$today . ' 00:00:00', $monthStart . ' 00:00:00', $companyId];
    if (function_exists('desk_branch_sql')) {
        [$bSql, $bTypes, $bArgs] = desk_branch_sql('branch_id');
        $sql .= $bSql;
        $types .= $bTypes;
        $params = array_merge($params, $bArgs);
    }
    $row = db_one($sql, $types, $params) ?: [];
    return ['total' => (int) ($row['total'] ?? 0), 'today' => (int) ($row['today'] ?? 0), 'month' => (int) ($row['month'] ?? 0)];
}

function records_href(array $extra = []): string
{
    $extra = array_filter($extra, static fn ($v): bool => $v !== '' && $v !== null && $v !== []);
    return url('records.php' . ($extra ? '?' . http_build_query($extra) : ''));
}

/* ── Column editor (super admin): usual choices and one-save apply ── */

/** @return array<string,array{label:string,type:string,options:list<string>}> */
function records_usual_fields(): array
{
    return [
        'name' => ['label' => 'Name', 'type' => 'text', 'options' => []],
        'phone' => ['label' => 'Phone / Tel', 'type' => 'phone', 'options' => []],
        'email' => ['label' => 'Email', 'type' => 'email', 'options' => []],
        'date' => ['label' => 'Date', 'type' => 'date', 'options' => []],
        'remarks' => ['label' => 'Remarks', 'type' => 'longtext', 'options' => []],
        'address' => ['label' => 'Address', 'type' => 'text', 'options' => []],
        'amount' => ['label' => 'Amount', 'type' => 'number', 'options' => []],
        'status' => ['label' => 'Status', 'type' => 'dropdown', 'options' => ['Open', 'In progress', 'Done']],
    ];
}

/**
 * Read the editor post: rows in the order the admin left them.
 * Row token is the column id for saved columns, or "n<digits>" for new ones.
 * "archived" wins over "vis" (shown / hidden from the table).
 *
 * @return array{order:list<string>,rows:array<string,array<string,mixed>>}
 */
function records_columns_parse_post(array $post): array
{
    $order = [];
    $rows = [];
    $cols = is_array($post['col'] ?? null) ? $post['col'] : [];
    foreach ((array) ($post['col_order'] ?? []) as $tok) {
        $tok = (string) $tok;
        if (!preg_match('/^(\d+|n\d+)$/', $tok) || isset($rows[$tok]) || !is_array($cols[$tok] ?? null)) {
            continue;
        }
        $c = $cols[$tok];
        $status = !empty($c['archived']) ? 'archived' : (((string) ($c['vis'] ?? '')) === 'hidden' ? 'hidden' : 'active');
        $rows[$tok] = [
            'id' => ctype_digit($tok) ? (int) $tok : 0,
            'label' => records_clean_label((string) ($c['label'] ?? '')),
            'type' => (string) ($c['type'] ?? 'text'),
            'options' => is_string($c['options'] ?? null) ? $c['options'] : '',
            'required' => !empty($c['required']),
            'status' => $status,
        ];
        $order[] = $tok;
    }
    return ['order' => $order, 'rows' => $rows];
}

/**
 * Check a parsed editor post against the columns already saved. Nothing is written here.
 *
 * @param list<array> $current rows from records_fields(..., all statuses)
 */
function records_columns_check(array $parsed, array $current): string
{
    $currentById = [];
    foreach ($current as $f) {
        $currentById[(int) $f['id']] = $f;
    }
    $live = 0;
    $total = count($current);
    $seen = [];
    foreach ($parsed['rows'] as $row) {
        if ($row['id'] > 0) {
            if (!isset($currentById[$row['id']])) {
                return 'A column on this page no longer exists. Reload and try again.';
            }
            $seen[$row['id']] = true;
            if ($row['label'] === '') {
                return 'Every column needs a name.';
            }
            if ($row['status'] !== 'archived') {
                $live++;
            }
            continue;
        }
        if ($row['status'] === 'archived') {
            continue;
        }
        if ($row['label'] === '') {
            return 'Name every new column, or remove the empty row.';
        }
        if (!isset(records_field_types()[$row['type']])) {
            return 'Pick a type for "' . $row['label'] . '".';
        }
        if ($row['type'] === 'dropdown' && count(records_parse_options($row['options'])) < 2) {
            return 'Dropdown "' . $row['label'] . '" needs at least two options, one per line.';
        }
        $live++;
        $total++;
    }
    foreach ($currentById as $id => $f) {
        if (!isset($seen[$id]) && ($f['status'] ?? '') !== 'archived') {
            $live++;
        }
    }
    if ($live > RECORDS_MAX_ACTIVE_FIELDS) {
        return 'Up to ' . RECORDS_MAX_ACTIVE_FIELDS . ' columns can be in use. Archive some first.';
    }
    if ($total > RECORDS_MAX_TOTAL_FIELDS) {
        return 'A company can have ' . RECORDS_MAX_TOTAL_FIELDS . ' columns including archived ones.';
    }
    return '';
}

/**
 * Save the whole column editor: edits, new columns, archive/restore and order in one go.
 * Columns are never deleted; X archives.
 *
 * @return array{ok:bool,error?:string}
 */
function records_columns_apply(int $companyId, array $post): array
{
    $parsed = records_columns_parse_post($post);
    if (!$parsed['order']) {
        return ['ok' => false, 'error' => 'There are no columns to save.'];
    }
    $current = records_fields($companyId, ['active', 'hidden', 'archived']);
    $err = records_columns_check($parsed, $current);
    if ($err !== '') {
        return ['ok' => false, 'error' => $err];
    }
    $existing = [];
    foreach ($parsed['order'] as $pos => $tok) {
        $row = $parsed['rows'][$tok];
        if ($row['id'] > 0) {
            $entry = [
                'label' => $row['label'],
                'required' => $row['required'],
                'sort_order' => ($pos + 1) * 10,
                'status' => $row['status'],
            ];
            $field = null;
            foreach ($current as $f) {
                if ((int) $f['id'] === $row['id']) {
                    $field = $f;
                }
            }
            if ($field && $field['type'] === 'dropdown') {
                $entry['options'] = $row['options'];
            }
            $existing[$row['id']] = $entry;
        }
    }
    $saved = records_fields_save($companyId, $existing);
    if (empty($saved['ok'])) {
        return $saved;
    }
    $finalIds = [];
    foreach ($parsed['order'] as $tok) {
        $row = $parsed['rows'][$tok];
        if ($row['id'] > 0) {
            $finalIds[] = $row['id'];
            continue;
        }
        if ($row['status'] === 'archived') {
            continue;
        }
        $added = records_field_add($companyId, $row['label'], $row['type'], $row['options'], $row['required']);
        if (empty($added['ok'])) {
            return ['ok' => false, 'error' => (string) ($added['error'] ?? 'Could not add a column.') . ' Other changes were saved.'];
        }
        $newId = (int) $added['id'];
        if ($row['status'] === 'hidden') {
            db_exec('UPDATE company_record_fields SET status = ? WHERE id = ? AND company_id = ?', 'sii', ['hidden', $newId, $companyId]);
        }
        $finalIds[] = $newId;
    }
    foreach ($finalIds as $i => $fid) {
        db_exec('UPDATE company_record_fields SET sort_order = ? WHERE id = ? AND company_id = ?', 'iii', [($i + 1) * 10, $fid, $companyId]);
    }
    return ['ok' => true];
}
