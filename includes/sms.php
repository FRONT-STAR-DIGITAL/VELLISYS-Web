<?php
declare(strict_types=1);

/**
 * Pahappa EgoSMS (Comms API) — platform SMS for expiry + payment notices.
 * Docs: https://developers.pahappa.com/
 * Live endpoint: POST https://comms.egosms.co/api/v1/json/
 */

const SMS_MAX_LEN = 160;
const SMS_API_URL = 'https://comms.egosms.co/api/v1/json/';

/** @return array{username:string,password:string,enabled:bool,sender_id:string} */
function sms_egosms_config(): array
{
    $user = trim((string) (getenv('EGOSMS_USERNAME') ?: ''));
    $pass = (string) (getenv('EGOSMS_PASSWORD') ?: '');
    if ($user === '' && function_exists('platform_setting')) {
        $user = trim(platform_setting('egosms_username', ''));
    }
    if ($pass === '' && function_exists('platform_setting')) {
        $pass = (string) platform_setting('egosms_password', '');
    }
    $enabled = true;
    if (function_exists('platform_setting')) {
        $enabled = platform_setting('egosms_enabled', '0') === '1';
    }
    $envOn = strtolower(trim((string) (getenv('EGOSMS_ENABLED') ?: '')));
    if ($envOn === '1' || $envOn === 'true' || $envOn === 'yes') {
        $enabled = true;
    } elseif ($envOn === '0' || $envOn === 'false' || $envOn === 'no') {
        $enabled = false;
    }
    $sender = trim((string) (getenv('EGOSMS_SENDER_ID') ?: ''));
    if ($sender === '' && function_exists('platform_setting')) {
        $sender = trim(platform_setting('egosms_sender_id', ''));
    }
    return [
        'username' => $user,
        'password' => $pass,
        'enabled' => $enabled,
        'sender_id' => $sender,
    ];
}

function sms_egosms_ready(): bool
{
    $c = sms_egosms_config();
    return $c['enabled'] && $c['username'] !== '' && $c['password'] !== '';
}

/** Default ≤160-char templates (placeholders: {name} {date} {amount}). */
function sms_default_templates(): array
{
    return [
        'soon' => 'Vellisys: {name} expires {date} (2 days). Renew to keep your desk open. Thank you.',
        'expired' => 'Vellisys: {name} access ended {date}. Renew now to restore your desk. Thank you.',
        'payment' => 'Vellisys: Payment received for {name}: {amount}. Access until {date}. Thank you.',
    ];
}

function sms_template(string $key): string
{
    $defaults = sms_default_templates();
    if (!isset($defaults[$key])) {
        return '';
    }
    $raw = '';
    if (function_exists('platform_setting')) {
        $raw = trim(platform_setting('egosms_tpl_' . $key, ''));
    }
    if ($raw === '') {
        $raw = $defaults[$key];
    }
    return $raw;
}

/**
 * @param array<string,string> $vars
 */
function sms_render_template(string $key, array $vars): string
{
    $tpl = sms_template($key);
    $name = trim((string) ($vars['name'] ?? 'your desk'));
    if (function_exists('mb_strlen') && mb_strlen($name) > 40) {
        $name = mb_substr($name, 0, 37) . '…';
    } elseif (strlen($name) > 40) {
        $name = substr($name, 0, 37) . '...';
    }
    $date = trim((string) ($vars['date'] ?? ''));
    $amount = trim((string) ($vars['amount'] ?? ''));
    $msg = str_replace(
        ['{name}', '{date}', '{amount}'],
        [$name, $date !== '' ? $date : 'soon', $amount !== '' ? $amount : ''],
        $tpl
    );
    $msg = trim(preg_replace('/\s+/', ' ', $msg) ?? $msg);
    if (function_exists('mb_strlen') && mb_strlen($msg) > SMS_MAX_LEN) {
        $msg = mb_substr($msg, 0, SMS_MAX_LEN - 1) . '…';
    } elseif (strlen($msg) > SMS_MAX_LEN) {
        $msg = substr($msg, 0, SMS_MAX_LEN - 3) . '...';
    }
    return $msg;
}

/** International digits without + (EgoSMS format), e.g. 2567…. */
function sms_normalize_number(string $phone): string
{
    if (function_exists('phone_whatsapp_digits')) {
        return phone_whatsapp_digits($phone);
    }
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if (str_starts_with($digits, '00')) {
        $digits = substr($digits, 2);
    }
    return $digits;
}

/**
 * Phone fallback: branding → company admin user → sales lead contact.
 */
function sms_company_phone(array $company): string
{
    $cid = (int) ($company['id'] ?? 0);
    if ($cid < 1) {
        return '';
    }
    try {
        if (function_exists('branding_for')) {
            $brand = branding_for($cid) ?: [];
            $p = trim((string) ($brand['phone'] ?? ''));
            if ($p !== '' && sms_normalize_number($p) !== '') {
                return $p;
            }
        }
        $admin = db_one(
            "SELECT phone FROM users WHERE company_id = ? AND role = 'admin' ORDER BY id ASC LIMIT 1",
            'i',
            [$cid]
        );
        $p = trim((string) ($admin['phone'] ?? ''));
        if ($p !== '' && sms_normalize_number($p) !== '') {
            return $p;
        }
        $leadSql = "SELECT contact_phone FROM sales_leads WHERE company_id = ?";
        if (function_exists('db_has_column') && db_has_column(db(), 'sales_leads', 'deleted_at')) {
            $leadSql .= ' AND deleted_at IS NULL';
        }
        $leadSql .= " ORDER BY (status = 'onboarded') DESC, updated_at DESC, id DESC LIMIT 1";
        $lead = db_one($leadSql, 'i', [$cid]);
        $p = trim((string) ($lead['contact_phone'] ?? ''));
        if ($p !== '' && sms_normalize_number($p) !== '') {
            return $p;
        }
    } catch (Throwable $e) {
        return '';
    }
    return '';
}

function sms_company_excluded(array $company): bool
{
    $status = strtolower(trim((string) ($company['status'] ?? '')));
    if (in_array($status, ['suspended', 'cancelled', 'canceled', 'deleted', 'archived'], true)) {
        return true;
    }
    return false;
}

/**
 * Expiry date Y-m-d for SMS: testing desks use testing_expires_at; else paid expires_at.
 */
function sms_company_expires_on(array $company): ?string
{
    if (function_exists('company_is_testing') && company_is_testing($company)) {
        if (function_exists('company_testing_expires_at')) {
            $exp = company_testing_expires_at($company);
            return $exp ? $exp->format('Y-m-d') : null;
        }
        $raw = trim((string) ($company['testing_expires_at'] ?? ''));
        return $raw !== '' ? substr($raw, 0, 10) : null;
    }
    if (function_exists('company_expires_on')) {
        return company_expires_on($company);
    }
    $d = trim((string) ($company['expires_at'] ?? ''));
    return $d !== '' ? substr($d, 0, 10) : null;
}

/** @return list<string> */
function sms_remind_sent_list(array $company): array
{
    $raw = trim((string) ($company['sms_remind_sent'] ?? ''));
    if ($raw === '') {
        return [];
    }
    $out = [];
    foreach (explode(',', $raw) as $bit) {
        $bit = strtolower(trim($bit));
        if ($bit === '2' || $bit === 'soon' || $bit === 'expired') {
            $out[] = $bit === '2' ? 'soon' : $bit;
        }
    }
    return array_values(array_unique($out));
}

function sms_remind_mark_sent(int $companyId, string $milestone): void
{
    $milestone = $milestone === '2' ? 'soon' : strtolower($milestone);
    if ($companyId < 1 || !in_array($milestone, ['soon', 'expired'], true)) {
        return;
    }
    if (!function_exists('db_has_column') || !db_has_column(db(), 'companies', 'sms_remind_sent')) {
        return;
    }
    try {
        $co = db_one('SELECT sms_remind_sent FROM companies WHERE id = ?', 'i', [$companyId]);
        $have = $co ? sms_remind_sent_list($co) : [];
        if (in_array($milestone, $have, true)) {
            return;
        }
        $have[] = $milestone;
        db_exec(
            'UPDATE companies SET sms_remind_sent=? WHERE id=?',
            'si',
            [implode(',', $have), $companyId]
        );
    } catch (Throwable $e) {
    }
}

function sms_remind_clear(int $companyId): void
{
    if ($companyId < 1 || !function_exists('db_has_column') || !db_has_column(db(), 'companies', 'sms_remind_sent')) {
        return;
    }
    try {
        db_exec('UPDATE companies SET sms_remind_sent=NULL WHERE id=?', 'i', [$companyId]);
    } catch (Throwable $e) {
    }
}

/**
 * POST JSON to EgoSMS Comms API. Credentials required even when sending is “off”
 * (balance check still needs a signed-in API user).
 *
 * @param array<string,mixed> $payload
 * @return array{ok:bool,data?:array<string,mixed>,error?:string}
 */
function sms_egosms_api(array $payload, bool $requireEnabled = true): array
{
    $cfg = sms_egosms_config();
    if ($cfg['username'] === '' || $cfg['password'] === '') {
        return ['ok' => false, 'error' => 'EgoSMS credentials are missing.'];
    }
    if ($requireEnabled && !$cfg['enabled']) {
        return ['ok' => false, 'error' => 'EgoSMS is turned off.'];
    }
    if (!isset($payload['userdata']) || !is_array($payload['userdata'])) {
        $payload['userdata'] = [
            'username' => $cfg['username'],
            'password' => $cfg['password'],
        ];
    }
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        return ['ok' => false, 'error' => 'Could not encode EgoSMS request.'];
    }
    $body = '';
    $err = '';
    if (function_exists('curl_init')) {
        $ch = curl_init(SMS_API_URL);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 12,
            CURLOPT_TIMEOUT => 30,
        ]);
        $body = (string) curl_exec($ch);
        if ($body === '' && curl_errno($ch)) {
            $err = curl_error($ch) ?: 'Network error';
        }
        curl_close($ch);
    } else {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\nAccept: application/json\r\n",
                'content' => $json,
                'timeout' => 30,
                'ignore_errors' => true,
            ],
        ]);
        $body = (string) @file_get_contents(SMS_API_URL, false, $ctx);
        if ($body === '') {
            $err = 'Network error';
        }
    }
    if ($body === '') {
        return ['ok' => false, 'error' => $err !== '' ? $err : 'Empty EgoSMS response.'];
    }
    $data = json_decode($body, true);
    if (!is_array($data)) {
        return ['ok' => false, 'error' => 'Bad EgoSMS response.'];
    }
    // API returns HTTP 200 even on failure — check Status.
    $status = strtoupper(trim((string) ($data['Status'] ?? '')));
    if ($status === 'OK') {
        return ['ok' => true, 'data' => $data];
    }
    return [
        'ok' => false,
        'error' => trim((string) ($data['Message'] ?? 'EgoSMS request failed')),
        'data' => $data,
    ];
}

/**
 * Local wallet credit. Works with credentials even if auto-send is disabled.
 *
 * @return array{ok:bool,balance?:float|int|string,error?:string}
 */
function sms_egosms_balance(): array
{
    $cfg = sms_egosms_config();
    if ($cfg['username'] === '' || $cfg['password'] === '') {
        return ['ok' => false, 'error' => 'Add EgoSMS credentials to see balance.'];
    }
    // Omit walletType for Local default — API rejects null.
    $res = sms_egosms_api(['method' => 'Balance'], false);
    if (empty($res['ok'])) {
        return ['ok' => false, 'error' => (string) ($res['error'] ?? 'Balance check failed')];
    }
    $bal = $res['data']['Balance'] ?? null;
    if ($bal === null || $bal === '') {
        return ['ok' => false, 'error' => 'No balance in EgoSMS response.'];
    }
    return ['ok' => true, 'balance' => $bal];
}

function sms_kind_label(string $kind): string
{
    return match (strtolower(trim($kind))) {
        'soon' => 'Soon expiring',
        'expired' => 'Expired',
        'payment' => 'Payment received',
        'test' => 'Test (soon template)',
        'custom' => 'Custom',
        default => $kind !== '' ? $kind : 'SMS',
    };
}

/**
 * Send one SMS via EgoSMS JSON API.
 *
 * @return array{ok:bool,error?:string,cost?:mixed,code?:string}
 */
function sms_egosms_send(string $number, string $message): array
{
    if (!sms_egosms_ready()) {
        return ['ok' => false, 'error' => 'EgoSMS is off or credentials are missing.'];
    }
    $to = sms_normalize_number($number);
    if ($to === '' || strlen($to) < 9) {
        return ['ok' => false, 'error' => 'Invalid phone number.'];
    }
    $message = trim($message);
    if ($message === '') {
        return ['ok' => false, 'error' => 'Empty message.'];
    }
    if (function_exists('mb_strlen') && mb_strlen($message) > SMS_MAX_LEN) {
        $message = mb_substr($message, 0, SMS_MAX_LEN);
    } elseif (strlen($message) > SMS_MAX_LEN) {
        $message = substr($message, 0, SMS_MAX_LEN);
    }
    $cfg = sms_egosms_config();
    $row = [
        'number' => $to,
        'message' => $message,
        'priority' => 1,
    ];
    // Only send senderid when Mark pasted an approved Pahappa ID — never invent one.
    if ($cfg['sender_id'] !== '') {
        $row['senderid'] = $cfg['sender_id'];
    }
    $res = sms_egosms_api([
        'method' => 'SendSms',
        'msgdata' => [$row],
    ], true);
    if (empty($res['ok'])) {
        return ['ok' => false, 'error' => (string) ($res['error'] ?? 'SMS failed')];
    }
    $data = $res['data'] ?? [];
    return [
        'ok' => true,
        'cost' => $data['Cost'] ?? null,
        'code' => (string) ($data['MsgFollowUpUniqueCode'] ?? ''),
    ];
}

/**
 * Manual custom SMS from Super admin (logged as kind=custom).
 *
 * @return array{ok:bool,error?:string,skipped?:bool}
 */
function sms_send_custom(string $phone, string $message, int $companyId = 0): array
{
    $message = trim($message);
    $len = function_exists('mb_strlen') ? mb_strlen($message) : strlen($message);
    if ($message === '') {
        return ['ok' => false, 'error' => 'Write a message.'];
    }
    if ($len > SMS_MAX_LEN) {
        return ['ok' => false, 'error' => 'Message must be ' . SMS_MAX_LEN . ' characters or fewer.'];
    }
    if ($companyId > 0 && $phone === '') {
        $co = db_one('SELECT * FROM companies WHERE id = ?', 'i', [$companyId]);
        if ($co) {
            $phone = sms_company_phone($co);
        }
    }
    if ($phone === '') {
        return ['ok' => false, 'error' => 'Enter a phone number (or pick a company with one on file).'];
    }
    $sent = sms_egosms_send($phone, $message);
    sms_log($companyId, 'custom', $phone, $message, !empty($sent['ok']), (string) ($sent['error'] ?? ''));
    return $sent;
}

function sms_log(int $companyId, string $kind, string $number, string $message, bool $ok, string $error = ''): void
{
    if (!function_exists('db_exec')) {
        return;
    }
    try {
        $cut = static function (string $s, int $n): string {
            if (function_exists('mb_substr')) {
                return mb_substr($s, 0, $n);
            }
            return substr($s, 0, $n);
        };
        db_exec(
            'INSERT INTO sms_log (company_id, kind, phone, body, status, error, created_at) VALUES (?,?,?,?,?,?,NOW())',
            'isssss',
            [
                $companyId > 0 ? $companyId : 0,
                $cut($kind, 40),
                $cut(sms_normalize_number($number), 40),
                $cut($message, 200),
                $ok ? 'sent' : 'failed',
                $cut($error, 190),
            ]
        );
    } catch (Throwable $e) {
        // Logging must never block send paths (table may not exist yet).
    }
}

/**
 * @return array{ok:bool,skipped?:bool,error?:string}
 */
function sms_notify_company(array $company, string $kind, array $vars): array
{
    if (sms_company_excluded($company)) {
        return ['ok' => false, 'skipped' => true, 'error' => 'Excluded status'];
    }
    if (!sms_egosms_ready()) {
        return ['ok' => false, 'skipped' => true, 'error' => 'SMS off'];
    }
    $phone = sms_company_phone($company);
    if ($phone === '') {
        return ['ok' => false, 'skipped' => true, 'error' => 'No phone'];
    }
    $msg = sms_render_template($kind, $vars);
    $sent = sms_egosms_send($phone, $msg);
    sms_log((int) ($company['id'] ?? 0), $kind, $phone, $msg, !empty($sent['ok']), (string) ($sent['error'] ?? ''));
    return $sent;
}

function sms_notify_payment_received(int $companyId, float $payAmount, string $currency, ?array $company = null): void
{
    if ($companyId < 1 || $payAmount <= 0.009 || !sms_egosms_ready()) {
        return;
    }
    $company = $company ?: db_one('SELECT * FROM companies WHERE id = ?', 'i', [$companyId]);
    if (!$company || sms_company_excluded($company)) {
        return;
    }
    $currency = strtoupper(trim($currency)) ?: 'UGX';
    $amountLabel = function_exists('money') ? money($payAmount, $currency) : ($currency . ' ' . number_format($payAmount, 0, '.', ','));
    $expires = sms_company_expires_on($company);
    $date = $expires && function_exists('format_date') ? format_date($expires) : ($expires ?: '');
    sms_remind_clear($companyId);
    sms_notify_company($company, 'payment', [
        'name' => (string) ($company['name'] ?? 'your desk'),
        'amount' => $amountLabel,
        'date' => $date,
    ]);
}

/**
 * Daily job: soon (≤2 days left, once) + expired (once).
 *
 * @return array{checked:int,soon:int,expired:int,skipped:int,failed:int}
 */
function sms_run_expiry_cron(): array
{
    $stats = ['checked' => 0, 'soon' => 0, 'expired' => 0, 'skipped' => 0, 'failed' => 0];
    if (!sms_egosms_ready()) {
        return $stats;
    }
    try {
        $rows = db_all(
            "SELECT * FROM companies
             WHERE COALESCE(status,'') NOT IN ('suspended','cancelled','canceled','deleted','archived')
             ORDER BY id ASC
             LIMIT 5000"
        );
    } catch (Throwable $e) {
        return $stats;
    }
    foreach ($rows as $co) {
        $stats['checked']++;
        if (sms_company_excluded($co)) {
            $stats['skipped']++;
            continue;
        }
        $expires = sms_company_expires_on($co);
        if (!$expires) {
            $stats['skipped']++;
            continue;
        }
        $days = function_exists('company_days_left') ? company_days_left($expires) : null;
        if ($days === null) {
            $stats['skipped']++;
            continue;
        }
        $sent = sms_remind_sent_list($co);
        $cid = (int) ($co['id'] ?? 0);
        $date = function_exists('format_date') ? format_date($expires) : $expires;
        $vars = [
            'name' => (string) ($co['name'] ?? 'your desk'),
            'date' => $date,
            'amount' => '',
        ];
        // Soon: once when 0–2 days remain (covers daily cron jitter around “2 days before”).
        if ($days >= 0 && $days <= 2 && !in_array('soon', $sent, true)) {
            $phone = sms_company_phone($co);
            if ($phone === '') {
                $stats['skipped']++;
            } else {
                $res = sms_notify_company($co, 'soon', $vars);
                if (!empty($res['ok'])) {
                    sms_remind_mark_sent($cid, 'soon');
                    $stats['soon']++;
                } elseif (!empty($res['skipped'])) {
                    $stats['skipped']++;
                } else {
                    $stats['failed']++;
                }
            }
            continue;
        }
        if ($days < 0 && !in_array('expired', $sent, true)) {
            $phone = sms_company_phone($co);
            if ($phone === '') {
                $stats['skipped']++;
            } else {
                $res = sms_notify_company($co, 'expired', $vars);
                if (!empty($res['ok'])) {
                    sms_remind_mark_sent($cid, 'expired');
                    $stats['expired']++;
                } elseif (!empty($res['skipped'])) {
                    $stats['skipped']++;
                } else {
                    $stats['failed']++;
                }
            }
            continue;
        }
        $stats['skipped']++;
    }
    return $stats;
}

function sms_cron_secret(): string
{
    $env = trim((string) (getenv('FOLIO_CRON_SMS_SECRET') ?: getenv('EGOSMS_CRON_SECRET') ?: ''));
    if ($env !== '') {
        return $env;
    }
    if (function_exists('platform_setting')) {
        return trim(platform_setting('egosms_cron_secret', ''));
    }
    return '';
}

function sms_cron_authorized(?string $key): bool
{
    $secret = sms_cron_secret();
    if ($secret === '' || $key === null || $key === '') {
        return false;
    }
    return hash_equals($secret, $key);
}

/* ── Company SMS credits (manual desk send; separate from platform admin SMS) ── */

function company_sms_enabled(?array $company = null): bool
{
    $company = $company ?? (function_exists('current_company') ? current_company() : null);
    if (!$company) {
        return false;
    }
    if (!function_exists('db_has_column') || !db_has_column(db(), 'companies', 'sms_enabled')) {
        return false;
    }
    return (int) ($company['sms_enabled'] ?? 0) === 1;
}

function company_sms_credits(?array $company = null): int
{
    $company = $company ?? (function_exists('current_company') ? current_company() : null);
    if (!$company) {
        return 0;
    }
    if (!function_exists('db_has_column') || !db_has_column(db(), 'companies', 'sms_credits')) {
        return 0;
    }
    return max(0, (int) ($company['sms_credits'] ?? 0));
}

/** Phone already on the client/party (primary, then phone2). Never ask again on the SMS form. */
function company_sms_party_phone(?array $party): string
{
    if (!$party) {
        return '';
    }
    $phone = trim((string) ($party['phone'] ?? ''));
    if ($phone === '' || sms_normalize_number($phone) === '') {
        $phone = trim((string) ($party['phone2'] ?? ''));
    }
    if ($phone === '' || sms_normalize_number($phone) === '') {
        return '';
    }
    return $phone;
}

/** Default ≤160-char templates for desk client reminders. */
function company_sms_default_templates(): array
{
    return [
        'balance' => '{brand}: Hi {name}, balance due is {amount}. Please settle soon. Thank you.',
        'overdue' => '{brand}: Hi {name}, {amount} is overdue. Please pay to keep your account current. Thank you.',
        'payment' => '{brand}: Reminder for {name} — please pay {amount}. Thank you.',
    ];
}

/**
 * @return array<string,string>
 */
function company_sms_template_labels(): array
{
    return [
        'balance' => 'Balance due',
        'overdue' => 'Overdue',
        'payment' => 'Payment reminder',
    ];
}

/**
 * @param array<string,string> $vars brand, name, amount
 */
function company_sms_render(string $kind, array $vars): string
{
    $defaults = company_sms_default_templates();
    if (!isset($defaults[$kind])) {
        $kind = 'balance';
    }
    $brand = trim((string) ($vars['brand'] ?? 'Vellisys'));
    $name = trim((string) ($vars['name'] ?? 'client'));
    $amount = trim((string) ($vars['amount'] ?? ''));
    $cut = static function (string $s, int $n): string {
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            return mb_strlen($s) > $n ? (mb_substr($s, 0, max(1, $n - 1)) . '…') : $s;
        }
        return strlen($s) > $n ? (substr($s, 0, max(1, $n - 3)) . '...') : $s;
    };
    $brand = $cut($brand, 28);
    $name = $cut($name, 36);
    $msg = str_replace(
        ['{brand}', '{name}', '{amount}'],
        [$brand, $name, $amount !== '' ? $amount : 'an amount'],
        $defaults[$kind]
    );
    $msg = trim(preg_replace('/\s+/', ' ', $msg) ?? $msg);
    if (function_exists('mb_strlen') && mb_strlen($msg) > SMS_MAX_LEN) {
        $msg = mb_substr($msg, 0, SMS_MAX_LEN - 1) . '…';
    } elseif (strlen($msg) > SMS_MAX_LEN) {
        $msg = substr($msg, 0, SMS_MAX_LEN - 3) . '...';
    }
    return $msg;
}

function company_sms_log(
    int $companyId,
    int $partyId,
    int $documentId,
    int $userId,
    string $kind,
    string $number,
    string $message,
    bool $ok,
    string $error = ''
): void {
    if (!function_exists('db_exec')) {
        return;
    }
    try {
        $cut = static function (string $s, int $n): string {
            if (function_exists('mb_substr')) {
                return mb_substr($s, 0, $n);
            }
            return substr($s, 0, $n);
        };
        db_exec(
            'INSERT INTO company_sms_log (company_id, party_id, document_id, user_id, kind, phone, body, status, error, created_at)
             VALUES (?,?,?,?,?,?,?,?,?,NOW())',
            'iiiisssss',
            [
                $companyId,
                $partyId,
                $documentId,
                $userId,
                $cut($kind, 40),
                $cut(sms_normalize_number($number), 40),
                $cut($message, 200),
                $ok ? 'sent' : 'failed',
                $cut($error, 190),
            ]
        );
    } catch (Throwable $e) {
        // Never block the send path if the log table is missing.
    }
}

/**
 * Atomically spend 1 company SMS credit. Returns false when none left / SMS off.
 */
function company_sms_spend_credit(int $companyId): bool
{
    if ($companyId < 1) {
        return false;
    }
    if (!function_exists('db_has_column')
        || !db_has_column(db(), 'companies', 'sms_credits')
        || !db_has_column(db(), 'companies', 'sms_enabled')) {
        return false;
    }
    try {
        $stmt = db_prepare(
            'UPDATE companies SET sms_credits = sms_credits - 1
             WHERE id = ? AND sms_enabled = 1 AND sms_credits > 0',
            'i',
            [$companyId]
        );
        $stmt->execute();
        $n = (int) $stmt->affected_rows;
        $stmt->close();
        return $n === 1;
    } catch (Throwable $e) {
        return false;
    }
}

function company_sms_refund_credit(int $companyId): void
{
    if ($companyId < 1
        || !function_exists('db_has_column')
        || !db_has_column(db(), 'companies', 'sms_credits')) {
        return;
    }
    try {
        db_exec('UPDATE companies SET sms_credits = sms_credits + 1 WHERE id = ?', 'i', [$companyId]);
    } catch (Throwable $e) {
    }
}

/**
 * Super-admin: enable/disable + optional top-up (credits added, never reduced here).
 *
 * @return array{ok:bool,error?:string,credits?:int,enabled?:bool}
 */
function company_sms_admin_save(int $companyId, bool $enabled, int $topUp): array
{
    if ($companyId < 1) {
        return ['ok' => false, 'error' => 'Company not found.'];
    }
    if (!function_exists('db_has_column')
        || !db_has_column(db(), 'companies', 'sms_enabled')
        || !db_has_column(db(), 'companies', 'sms_credits')) {
        return ['ok' => false, 'error' => 'SMS credit columns are not ready yet. Reload and try again.'];
    }
    if ($topUp < 0) {
        return ['ok' => false, 'error' => 'Top-up cannot be negative.'];
    }
    if ($topUp > 100000) {
        return ['ok' => false, 'error' => 'Top-up is too large (max 100,000).'];
    }
    try {
        if ($topUp > 0) {
            db_exec(
                'UPDATE companies SET sms_enabled = ?, sms_credits = sms_credits + ? WHERE id = ?',
                'iii',
                [$enabled ? 1 : 0, $topUp, $companyId]
            );
        } else {
            db_exec(
                'UPDATE companies SET sms_enabled = ? WHERE id = ?',
                'ii',
                [$enabled ? 1 : 0, $companyId]
            );
        }
        $row = db_one('SELECT sms_enabled, sms_credits FROM companies WHERE id = ?', 'i', [$companyId]);
        return [
            'ok' => true,
            'enabled' => (int) ($row['sms_enabled'] ?? 0) === 1,
            'credits' => (int) ($row['sms_credits'] ?? 0),
        ];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Could not save SMS credits.'];
    }
}

/**
 * Manual company SMS to a client. Uses party phone only (no separate phone input).
 * Deducts 1 credit before EgoSMS; refunds if the gateway fails.
 *
 * @return array{ok:bool,error?:string,credits?:int,phone?:string,body?:string}
 */
function company_sms_send_manual(
    array $company,
    array $party,
    string $kind,
    string $amountLabel = '',
    int $documentId = 0,
    int $userId = 0
): array {
    $companyId = (int) ($company['id'] ?? 0);
    $partyId = (int) ($party['id'] ?? 0);
    if ($companyId < 1 || $partyId < 1) {
        return ['ok' => false, 'error' => 'Client or company is missing.'];
    }
    if (!company_sms_enabled($company)) {
        return ['ok' => false, 'error' => 'SMS is not enabled for this desk. Ask Vellisys to turn it on.'];
    }
    $credits = company_sms_credits($company);
    if ($credits < 1) {
        return [
            'ok' => false,
            'error' => 'No SMS credits left. Ask Vellisys to top up (even if the EgoSMS pool still has balance).',
            'credits' => 0,
        ];
    }
    $phone = company_sms_party_phone($party);
    if ($phone === '') {
        return [
            'ok' => false,
            'error' => 'This client has no phone on file. Edit the client and add a phone number, then send again.',
        ];
    }
    $labels = company_sms_template_labels();
    if (!isset($labels[$kind])) {
        $kind = 'balance';
    }
    $brand = '';
    if (function_exists('branding_for')) {
        $b = branding_for($companyId) ?: [];
        $brand = trim((string) ($b['name'] ?? ''));
    }
    if ($brand === '') {
        $brand = trim((string) ($company['name'] ?? 'Desk'));
    }
    $body = company_sms_render($kind, [
        'brand' => $brand,
        'name' => (string) ($party['name'] ?? 'client'),
        'amount' => $amountLabel,
    ]);

    if (!company_sms_spend_credit($companyId)) {
        return [
            'ok' => false,
            'error' => 'No SMS credits left. Ask Vellisys to top up (even if the EgoSMS pool still has balance).',
            'credits' => 0,
        ];
    }

    $sent = sms_egosms_send($phone, $body);
    $ok = !empty($sent['ok']);
    if (!$ok) {
        company_sms_refund_credit($companyId);
    }
    company_sms_log(
        $companyId,
        $partyId,
        $documentId,
        $userId,
        $kind,
        $phone,
        $body,
        $ok,
        (string) ($sent['error'] ?? '')
    );
    $left = 0;
    try {
        $row = db_one('SELECT sms_credits FROM companies WHERE id = ?', 'i', [$companyId]);
        $left = max(0, (int) ($row['sms_credits'] ?? 0));
    } catch (Throwable $e) {
        $left = max(0, $credits - ($ok ? 1 : 0));
    }
    if (!$ok) {
        return [
            'ok' => false,
            'error' => (string) ($sent['error'] ?? 'SMS failed'),
            'credits' => $left,
            'phone' => $phone,
            'body' => $body,
        ];
    }
    return [
        'ok' => true,
        'credits' => $left,
        'phone' => $phone,
        'body' => $body,
    ];
}

function company_sms_href(?int $partyId = null, ?int $documentId = null, string $kind = 'balance'): string
{
    $q = [];
    if ($documentId !== null && $documentId > 0) {
        $q['document'] = (string) $documentId;
    }
    if ($partyId !== null && $partyId > 0) {
        $q['party'] = (string) $partyId;
    }
    if ($kind !== '' && isset(company_sms_template_labels()[$kind])) {
        $q['kind'] = $kind;
    }
    $qs = $q ? ('?' . http_build_query($q)) : '';
    return url('company_sms.php' . $qs);
}

function render_company_sms_button(?array $doc = null, ?array $party = null, bool $labeled = true): void
{
    if (!company_sms_enabled()) {
        return;
    }
    $docId = (int) ($doc['id'] ?? 0);
    $partyId = (int) ($party['id'] ?? ($doc['party_id'] ?? 0));
    if ($docId < 1 && $partyId < 1) {
        return;
    }
    // Prefer document context for amount; skip non-debtor docs when given.
    if ($doc && function_exists('document_is_open_debtor') && !document_is_open_debtor($doc) && $partyId < 1) {
        return;
    }
    $kind = 'balance';
    if ($doc && function_exists('document_is_open_debtor') && document_is_open_debtor($doc)) {
        $dueDate = trim((string) ($doc['due_date'] ?? ''));
        if ($dueDate !== '' && $dueDate < date('Y-m-d')) {
            $kind = 'overdue';
        } else {
            $kind = 'payment';
        }
    }
    $href = company_sms_href($partyId > 0 ? $partyId : null, $docId > 0 ? $docId : null, $kind);
    $cls = $labeled ? 'btn ghost sm' : 'btn ghost sm icon-only';
    $credits = company_sms_credits();
    $title = $credits > 0
        ? ('Send SMS (' . $credits . ' left)')
        : 'Send SMS (no credits left)';
    ?>
      <a class="<?= h($cls) ?>" href="<?= h($href) ?>" title="<?= h($title) ?>" aria-label="<?= h($title) ?>"><?= icon('phone', 15) ?><?php if ($labeled): ?> SMS<?php endif; ?></a>
    <?php
}
