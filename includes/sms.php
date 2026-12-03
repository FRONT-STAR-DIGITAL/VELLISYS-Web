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
