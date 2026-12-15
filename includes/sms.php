<?php
declare(strict_types=1);

/**
 * Pahappa EgoSMS (Comms API) - platform SMS for expiry + payment notices.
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
    // API returns HTTP 200 even on failure - check Status.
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
    // Omit walletType for Local default - API rejects null.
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
        'expired_testing' => 'Testing expired',
        'expired_paid' => 'Subscription expired',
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
    // Only send senderid when Mark pasted an approved Pahappa ID - never invent one.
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
 * Daily sent/failed counts for super-admin analytics (platform sms_log + desk company_sms_log).
 *
 * @return array{days:list<array{date:string,sent:int,failed:int}>,sent:int,failed:int,total:int}
 */
function sms_admin_daily_stats(string $from, string $to, int $companyId = 0): array
{
    $out = ['days' => [], 'sent' => 0, 'failed' => 0, 'total' => 0];
    $from = trim($from);
    $to = trim($to);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
        return $out;
    }
    if ($from > $to) {
        [$from, $to] = [$to, $from];
    }
    $bucket = [];
    $add = static function (string $date, int $sent, int $failed) use (&$bucket): void {
        if (!isset($bucket[$date])) {
            $bucket[$date] = ['date' => $date, 'sent' => 0, 'failed' => 0];
        }
        $bucket[$date]['sent'] += max(0, $sent);
        $bucket[$date]['failed'] += max(0, $failed);
    };
    try {
        $platformSql = "SELECT DATE(created_at) AS d,
                SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) AS sent_n,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_n
             FROM sms_log
             WHERE DATE(created_at) >= ? AND DATE(created_at) <= ?";
        $platformParams = [$from, $to];
        $platformTypes = 'ss';
        if ($companyId > 0) {
            $platformSql .= ' AND company_id = ?';
            $platformTypes .= 'i';
            $platformParams[] = $companyId;
        }
        $platformSql .= ' GROUP BY DATE(created_at) ORDER BY d ASC';
        foreach (db_all($platformSql, $platformTypes, $platformParams) as $row) {
            $d = (string) ($row['d'] ?? '');
            if ($d !== '') {
                $add($d, (int) ($row['sent_n'] ?? 0), (int) ($row['failed_n'] ?? 0));
            }
        }
    } catch (Throwable $e) {
    }
    try {
        $deskSql = "SELECT DATE(created_at) AS d,
                SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) AS sent_n,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_n
             FROM company_sms_log
             WHERE DATE(created_at) >= ? AND DATE(created_at) <= ?";
        $deskParams = [$from, $to];
        $deskTypes = 'ss';
        if ($companyId > 0) {
            $deskSql .= ' AND company_id = ?';
            $deskTypes .= 'i';
            $deskParams[] = $companyId;
        }
        $deskSql .= ' GROUP BY DATE(created_at) ORDER BY d ASC';
        foreach (db_all($deskSql, $deskTypes, $deskParams) as $row) {
            $d = (string) ($row['d'] ?? '');
            if ($d !== '') {
                $add($d, (int) ($row['sent_n'] ?? 0), (int) ($row['failed_n'] ?? 0));
            }
        }
    } catch (Throwable $e) {
    }
    ksort($bucket);
    foreach ($bucket as $day) {
        $out['days'][] = $day;
        $out['sent'] += (int) $day['sent'];
        $out['failed'] += (int) $day['failed'];
    }
    $out['total'] = $out['sent'] + $out['failed'];
    return $out;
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

/* ── Account expired notice (platform EgoSMS, once per expiry) ── */

const SMS_EXPIRED_RETRY_SECONDS = 21600;

function sms_expired_templates(): array
{
    return [
        'expired_testing' => 'Vellisys: The testing account for {name} has expired. Call Vellisys on {phone} for more time or make payment to go live.',
        'expired_paid' => 'Vellisys: The subscription for {name} has expired. Make payment or call Vellisys on {phone} for more time.',
    ];
}

function sms_vellisys_contact_phone(): string
{
    $p = function_exists('platform_setting') ? trim(platform_setting('support_phone', '')) : '';
    return $p !== '' ? $p : COMPANY_SMS_MM_PHONE;
}

/** Single-SMS body; the company name shrinks so the contact line always fits. */
function sms_expired_message(string $kind, string $name, string $phone, int $max = 160): string
{
    $tpls = sms_expired_templates();
    $tpl = $tpls[$kind] ?? $tpls['expired_paid'];
    $len = static fn (string $s): int => function_exists('mb_strlen') ? mb_strlen($s) : strlen($s);
    $cut = static fn (string $s, int $n): string => function_exists('mb_substr') ? mb_substr($s, 0, $n) : substr($s, 0, $n);
    $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
    if ($name === '') {
        $name = 'your desk';
    }
    $body = str_replace('{phone}', $phone, $tpl);
    $room = $max - $len(str_replace('{name}', '', $body));
    if ($room < 1) {
        return $cut(str_replace('{name}', '', $body), $max);
    }
    if ($len($name) > $room) {
        $name = $room > 3 ? rtrim($cut($name, $room - 1)) . '.' : $cut($name, $room);
    }
    return str_replace('{name}', $name, $body);
}

function sms_expired_kind(array $company): string
{
    $testing = function_exists('company_is_testing') && company_is_testing($company);
    return $testing ? 'expired_testing' : 'expired_paid';
}

/** Identifies one expiry; a renewal or extension changes it, which re-arms the notice. */
function sms_expired_key(array $company): string
{
    if (sms_expired_kind($company) === 'expired_testing') {
        $at = trim((string) ($company['testing_expires_at'] ?? ''));
        return 't:' . ($at !== '' ? $at : 'none');
    }
    $at = function_exists('company_expires_on') ? (string) company_expires_on($company) : trim((string) ($company['expires_at'] ?? ''));
    return $at !== '' ? 'p:' . substr($at, 0, 10) : '';
}

/** Send unless this expiry already got a delivered SMS; failed tries wait $retryAfter seconds. */
function sms_expired_should_send(string $key, ?string $sentFor, ?string $sentAt, ?string $triedAt, int $now, int $retryAfter = SMS_EXPIRED_RETRY_SECONDS): bool
{
    if ($key === '') {
        return false;
    }
    if ((string) $sentFor !== $key) {
        return true;
    }
    if (trim((string) $sentAt) !== '') {
        return false;
    }
    if (trim((string) $triedAt) === '') {
        return true;
    }
    $t = strtotime((string) $triedAt);
    return $t === false || ($now - $t) >= $retryAfter;
}

const SMS_EXPIRED_MAX_AGE_DAYS = 30;

/** Desks that lapsed long before this notice existed are not messaged out of the blue. */
function sms_expired_too_old(array $company, int $now): bool
{
    $at = sms_expired_kind($company) === 'expired_testing'
        ? trim((string) ($company['testing_expires_at'] ?? ''))
        : trim((string) ($company['expires_at'] ?? ''));
    if ($at === '') {
        return false;
    }
    $t = strtotime(strlen($at) === 10 ? $at . ' 23:59:59' : $at);
    return $t !== false && ($now - $t) > SMS_EXPIRED_MAX_AGE_DAYS * 86400;
}

function sms_expired_columns_ready(): bool
{
    if (!function_exists('db_has_column')) {
        return false;
    }
    if (!db_has_column(db(), 'companies', 'sms_expired_for') && function_exists('folio_ensure_sms_expired_notice')) {
        folio_ensure_sms_expired_notice(db());
    }
    return db_has_column(db(), 'companies', 'sms_expired_for');
}

/** Atomically take the send slot so parallel requests / cron cannot double-send. */
function sms_expired_claim(int $companyId, string $key): bool
{
    $stmt = db_prepare(
        'UPDATE companies SET sms_expired_for=?, sms_expired_sent_at=NULL, sms_expired_tried_at=NOW()
         WHERE id=? AND (sms_expired_for IS NULL OR sms_expired_for<>?
           OR (sms_expired_sent_at IS NULL AND (sms_expired_tried_at IS NULL
               OR sms_expired_tried_at < NOW() - INTERVAL ' . (int) SMS_EXPIRED_RETRY_SECONDS . ' SECOND)))',
        'sis',
        [$key, $companyId, $key]
    );
    $stmt->execute();
    $won = $stmt->affected_rows > 0;
    $stmt->close();
    return $won;
}

/**
 * Tell the company its testing account / subscription expired. Never throws.
 *
 * @return array{ok:bool,skipped?:bool,error?:string}
 */
function sms_notify_company_expired(array $company): array
{
    $cid = (int) ($company['id'] ?? 0);
    $invoiceOrder = null;
    try {
        if ($cid < 1 || sms_company_excluded($company)) {
            return ['ok' => false, 'skipped' => true, 'error' => 'Excluded'];
        }
        if (!function_exists('company_access_expired') || !company_access_expired($company)) {
            return ['ok' => false, 'skipped' => true, 'error' => 'Not expired'];
        }
        // Renewal invoice email (once per expiry) - independent of SMS / phone.
        if (function_exists('company_renewal_invoice_send') && !sms_expired_too_old($company, time())) {
            try {
                $inv = company_renewal_invoice_send($company);
                if (!empty($inv['order'])) {
                    $invoiceOrder = $inv['order'];
                }
            } catch (Throwable $eInv) {
                error_log('renewal invoice alongside SMS #' . $cid . ': ' . $eInv->getMessage());
            }
        }
        if (!sms_egosms_ready() || !sms_expired_columns_ready()) {
            return ['ok' => false, 'skipped' => true, 'error' => 'SMS off'];
        }
        $key = sms_expired_key($company);
        $state = db_one('SELECT sms_expired_for, sms_expired_sent_at, sms_expired_tried_at FROM companies WHERE id=?', 'i', [$cid]) ?: [];
        if (!sms_expired_should_send($key, $state['sms_expired_for'] ?? null, $state['sms_expired_sent_at'] ?? null, $state['sms_expired_tried_at'] ?? null, time())) {
            return ['ok' => false, 'skipped' => true, 'error' => 'Already sent'];
        }
        if (sms_expired_too_old($company, time())) {
            return ['ok' => false, 'skipped' => true, 'error' => 'Expired too long ago'];
        }
        if (($state['sms_expired_for'] ?? null) === null && in_array('expired', sms_remind_sent_list($company), true)) {
            db_exec('UPDATE companies SET sms_expired_for=?, sms_expired_sent_at=NOW() WHERE id=? AND sms_expired_for IS NULL', 'si', [$key, $cid]);
            return ['ok' => false, 'skipped' => true, 'error' => 'Already sent'];
        }
        $phone = sms_company_phone($company);
        if ($phone === '' || sms_normalize_number($phone) === '') {
            return ['ok' => false, 'skipped' => true, 'error' => 'No phone'];
        }
        if (!sms_expired_claim($cid, $key)) {
            return ['ok' => false, 'skipped' => true, 'error' => 'Already sent'];
        }
        $kind = sms_expired_kind($company);
        $msg = sms_expired_message($kind, (string) ($company['name'] ?? ''), sms_vellisys_contact_phone());
        // Optionally append a short pay link when the renewal invoice order exists and it fits.
        if ($invoiceOrder && function_exists('company_renewal_pay_url')) {
            $payUrl = company_renewal_pay_url($invoiceOrder);
            $withLink = rtrim($msg) . ' Pay: ' . $payUrl;
            $len = function_exists('mb_strlen') ? mb_strlen($withLink) : strlen($withLink);
            if ($len <= 160) {
                $msg = $withLink;
            }
        }
        $sent = sms_egosms_send($phone, $msg);
        $ok = !empty($sent['ok']);
        sms_log($cid, $kind, $phone, $msg, $ok, (string) ($sent['error'] ?? ''));
        if ($ok) {
            db_exec('UPDATE companies SET sms_expired_sent_at=NOW() WHERE id=? AND sms_expired_for=?', 'is', [$cid, $key]);
            sms_remind_mark_sent($cid, 'expired');
        }
        return $sent;
    } catch (Throwable $e) {
        error_log('sms_notify_company_expired #' . $cid . ': ' . $e->getMessage());
        sms_log($cid, sms_expired_kind($company), '', '', false, 'Error: ' . $e->getMessage());
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/** Hand the finished page to the browser before slow work (mod_php has no fastcgi_finish_request). */
function sms_release_client(): void
{
    ignore_user_abort(true);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
        return;
    }
    while (ob_get_level() > 0) {
        @ob_end_flush();
    }
    @flush();
}

/** Run the notice after the response is flushed so the desk never waits on EgoSMS. */
function sms_expired_check_later(int $companyId): void
{
    static $queued = [];
    if ($companyId < 1 || isset($queued[$companyId])) {
        return;
    }
    $queued[$companyId] = true;
    $throttle = 'sms_expired_checked_' . $companyId;
    if (session_status() === PHP_SESSION_ACTIVE) {
        if ((int) ($_SESSION[$throttle] ?? 0) > time() - 900) {
            return;
        }
        $_SESSION[$throttle] = time();
    }
    register_shutdown_function(static function () use ($companyId): void {
        try {
            $co = db_one('SELECT * FROM companies WHERE id=?', 'i', [$companyId]);
            if ($co && company_access_expired($co)) {
                sms_release_client();
                sms_notify_company_expired($co);
            }
        } catch (Throwable $e) {
            error_log('sms_expired_check_later #' . $companyId . ': ' . $e->getMessage());
        }
    });
}

/** Hourly lazy sweep from platform admin pages, for desks nobody is logging into. */
function sms_expired_sweep_later(): void
{
    static $queued = false;
    if ($queued || !function_exists('platform_setting') || !function_exists('save_platform_setting')) {
        return;
    }
    $queued = true;
    try {
        if ((int) platform_setting('sms_expired_sweep_at', '0') > time() - 3600 || !sms_egosms_ready()) {
            return;
        }
        save_platform_setting('sms_expired_sweep_at', (string) time());
    } catch (Throwable $e) {
        return;
    }
    register_shutdown_function(static function (): void {
        try {
            sms_release_client();
            sms_run_expired_sweep();
        } catch (Throwable $e) {
            error_log('sms_expired_sweep_later: ' . $e->getMessage());
        }
    });
}

/** @return array{checked:int,expired:int,skipped:int,failed:int} */
function sms_run_expired_sweep(int $limit = 5000): array
{
    $stats = ['checked' => 0, 'expired' => 0, 'skipped' => 0, 'failed' => 0];
    try {
        $rows = db_all(
            "SELECT * FROM companies
             WHERE COALESCE(status,'') NOT IN ('suspended','cancelled','canceled','deleted','archived')
             ORDER BY id ASC LIMIT " . max(1, $limit)
        );
    } catch (Throwable $e) {
        return $stats;
    }
    foreach ($rows as $co) {
        if (!function_exists('company_access_expired') || !company_access_expired($co)) {
            continue;
        }
        $stats['checked']++;
        $res = sms_notify_company_expired($co);
        if (!empty($res['ok'])) {
            $stats['expired']++;
        } elseif (!empty($res['skipped'])) {
            $stats['skipped']++;
        } else {
            $stats['failed']++;
        }
    }
    return $stats;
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
        if (function_exists('company_access_expired') && company_access_expired($co)) {
            $res = sms_notify_company_expired($co);
            if (!empty($res['ok'])) {
                $stats['expired']++;
            } elseif (!empty($res['skipped'])) {
                $stats['skipped']++;
            } else {
                $stats['failed']++;
            }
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
        // Soon: once when 0-2 days remain (covers daily cron jitter around “2 days before”).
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

/**
 * Commercial unit price for desk SMS (UGX per credit).
 * ceil(10000 / 45) = 223 SMS for the minimum load.
 */
const COMPANY_SMS_UNIT_PRICE = 45;

/** Minimum company Load SMS purchase amount (UGX, whole shillings). */
const COMPANY_SMS_MIN_AMOUNT_UGX = 10000;

/** Soft cap on a single Load SMS amount (UGX). */
const COMPANY_SMS_MAX_AMOUNT_UGX = 10000000;

/** Mobile-money top-up number shown on the buy page (FS Digital). */
const COMPANY_SMS_MM_PHONE = '0779971024';

function company_sms_unit_price(): int
{
    return COMPANY_SMS_UNIT_PRICE;
}

/**
 * Credits granted for a paid UGX amount (round UP).
 * Example: UGX 10,000 → 223; UGX 15,000 → 334 at unit price 45.
 */
function company_sms_credits_for_amount(int $amountUgx): int
{
    $unit = company_sms_unit_price();
    if ($unit < 1 || $amountUgx < 1) {
        return 0;
    }
    return (int) ceil($amountUgx / $unit);
}

/** Minimum SMS quantity implied by the minimum amount (ceil). */
function company_sms_min_qty(): int
{
    return max(1, company_sms_credits_for_amount(COMPANY_SMS_MIN_AMOUNT_UGX));
}

function company_sms_min_amount_ugx(): int
{
    return COMPANY_SMS_MIN_AMOUNT_UGX;
}

function company_sms_max_amount_ugx(): int
{
    return COMPANY_SMS_MAX_AMOUNT_UGX;
}

/** Quick-pick Load SMS amounts (UGX). */
function company_sms_amount_presets(): array
{
    return [10000, 20000, 50000];
}

function company_sms_mm_phone(): string
{
    return COMPANY_SMS_MM_PHONE;
}

function company_sms_announce_key(): string
{
    return 'sms-announce';
}

/** Desk admins see the SMS feature popup / bell until they dismiss or buy. */
function company_sms_announce_pending(?array $user = null): bool
{
    $user = $user ?? (function_exists('current_user') ? current_user() : null);
    if (!$user || ($user['role'] ?? '') === 'platform' || ($user['role'] ?? '') === 'sales_agent') {
        return false;
    }
    if (function_exists('is_acting_admin') && is_acting_admin()) {
        return false;
    }
    if (function_exists('sales_demo_active') && sales_demo_active()) {
        return false;
    }
    if (!function_exists('is_desk_admin') || !is_desk_admin($user)) {
        return false;
    }
    $company = function_exists('current_company') ? current_company() : null;
    if ($company && function_exists('company_access_expired') && company_access_expired($company)) {
        return false;
    }
    if (function_exists('notification_is_dismissed') && notification_is_dismissed(company_sms_announce_key())) {
        return false;
    }
    return true;
}

function company_sms_announce_dismiss(?int $userId = null): void
{
    $key = company_sms_announce_key();
    // Always seed the session bag first so a failed / delayed DB write still
    // hides the popup on the next paint in this browser session.
    if (!isset($_SESSION['notif_dismissed']) || !is_array($_SESSION['notif_dismissed'])) {
        $_SESSION['notif_dismissed'] = [];
    }
    $_SESSION['notif_dismissed'][$key] = time();

    $uid = ($userId !== null && $userId > 0)
        ? $userId
        : (int) ((function_exists('current_user') ? (current_user()['id'] ?? 0) : 0) ?: ($_SESSION['user_id'] ?? 0));
    if ($uid > 0) {
        try {
            db_exec(
                'INSERT IGNORE INTO notification_dismissals (user_id, dismiss_key, created_at) VALUES (?,?,NOW())',
                'is',
                [$uid, $key]
            );
        } catch (Throwable $e) {
            // Table may not exist yet; session bag still hides the popup.
        }
    }
    // Keep bell / enrich path in sync when the shared helper is available.
    if (function_exists('notification_dismiss')) {
        notification_dismiss($key);
    }
}

/**
 * @return list<array{type:string,tone:string,title:string,meta:string,href:string,key:string,sort:string}>
 */
function company_sms_announce_notifications(): array
{
    if (!company_sms_announce_pending()) {
        return [];
    }
    $price = company_sms_unit_price();
    return [[
        'type' => 'sms_announce',
        'tone' => 'info',
        'title' => 'New! Remind customers with SMS',
        'meta' => 'Debtors, invoices, payments - UGX ' . $price . ' per SMS',
        'href' => url('company_sms_buy.php'),
        'key' => company_sms_announce_key(),
        'sort' => '0-sms-announce',
    ]];
}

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

/** Default ≤160-char templates for desk client reminders. Placeholders: {brand}/{company} {name} {amount} {date} {ref}. */
function company_sms_default_templates(): array
{
    return [
        'balance' => '{brand}: Hi {name}, balance due is {amount}. Please settle soon. Thank you.',
        'overdue' => '{brand}: Hi {name}, {amount} is overdue. Please pay to keep your account current. Thank you.',
        'payment' => '{brand}: Reminder for {name} - please pay {amount}. Thank you.',
        'received' => '{brand}: Payment received from {name}: {amount}{ref}. Thank you.',
    ];
}

/**
 * Kinds companies may edit (not platform expiry SMS, not log-only auto_reminder).
 *
 * @return list<string>
 */
function company_sms_editable_kinds(): array
{
    return array_keys(company_sms_default_templates());
}

/**
 * @return array<string,string> placeholder => short hint
 */
function company_sms_template_placeholders(): array
{
    return [
        '{name}' => 'client name',
        '{amount}' => 'money amount',
        '{brand}' => 'your business name',
        '{company}' => 'same as brand',
        '{date}' => 'due date or today',
        '{ref}' => 'document number (payment received)',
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
        'received' => 'Payment received',
        'auto_reminder' => 'Auto reminder',
    ];
}

function company_sms_templates_ready(): bool
{
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    try {
        if (function_exists('folio_ensure_company_sms_templates') && function_exists('db')) {
            folio_ensure_company_sms_templates(db());
        }
        // Probe once; CREATE IF NOT EXISTS runs in ensure.
        db_one('SELECT 1 AS ok FROM company_sms_templates LIMIT 1');
        $ok = true;
    } catch (Throwable $e) {
        $ok = false;
    }
    return $ok;
}

function company_sms_template_len(string $s): int
{
    return function_exists('mb_strlen') ? mb_strlen($s) : strlen($s);
}

/**
 * True when a custom body is usable (non-empty, within limit, no unknown {tokens}).
 */
function company_sms_template_body_valid(string $body): bool
{
    $body = trim($body);
    if ($body === '') {
        return false;
    }
    if (company_sms_template_len($body) > SMS_MAX_LEN) {
        return false;
    }
    if (preg_match_all('/\{[a-zA-Z0-9_]+\}/', $body, $m)) {
        $allowed = array_keys(company_sms_template_placeholders());
        foreach ($m[0] as $token) {
            if (!in_array($token, $allowed, true)) {
                return false;
            }
        }
    }
    return true;
}

/**
 * Stored custom body for one kind, or '' when using the default.
 */
function company_sms_template_custom(int $companyId, string $kind): string
{
    if ($companyId < 1 || !isset(company_sms_default_templates()[$kind]) || !company_sms_templates_ready()) {
        return '';
    }
    try {
        $row = db_one(
            'SELECT body FROM company_sms_templates WHERE company_id = ? AND kind = ?',
            'is',
            [$companyId, $kind]
        );
        return trim((string) ($row['body'] ?? ''));
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * Effective template text for a company + kind (custom if valid, else default).
 */
function company_sms_template_body(int $companyId, string $kind): string
{
    $defaults = company_sms_default_templates();
    if (!isset($defaults[$kind])) {
        $kind = 'balance';
    }
    $custom = company_sms_template_custom($companyId, $kind);
    if (company_sms_template_body_valid($custom)) {
        return $custom;
    }
    return $defaults[$kind];
}

/**
 * @return array{ok:bool,error?:string,body?:string,is_default?:bool}
 */
function company_sms_template_save(int $companyId, string $kind, string $body): array
{
    $defaults = company_sms_default_templates();
    if ($companyId < 1 || !isset($defaults[$kind])) {
        return ['ok' => false, 'error' => 'Unknown SMS template.'];
    }
    if (!company_sms_templates_ready()) {
        return ['ok' => false, 'error' => 'SMS templates are not ready yet. Reload and try again.'];
    }
    $body = trim($body);
    // Empty or same as default → clear override (Reset / fall back).
    if ($body === '' || $body === $defaults[$kind]) {
        company_sms_template_reset($companyId, $kind);
        return ['ok' => true, 'body' => $defaults[$kind], 'is_default' => true];
    }
    if (company_sms_template_len($body) > SMS_MAX_LEN) {
        return [
            'ok' => false,
            'error' => 'Keep the template at ' . SMS_MAX_LEN . ' characters or fewer (placeholders count toward the limit).',
        ];
    }
    if (!company_sms_template_body_valid($body)) {
        return [
            'ok' => false,
            'error' => 'Use only these placeholders: {name} {amount} {brand} {company} {date} {ref}.',
        ];
    }
    $now = date('Y-m-d H:i:s');
    try {
        db_exec(
            'INSERT INTO company_sms_templates (company_id, kind, body, updated_at) VALUES (?,?,?,?)
             ON DUPLICATE KEY UPDATE body = VALUES(body), updated_at = VALUES(updated_at)',
            'isss',
            [$companyId, $kind, $body, $now]
        );
        return ['ok' => true, 'body' => $body, 'is_default' => false];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Could not save the SMS template.'];
    }
}

function company_sms_template_reset(int $companyId, string $kind): bool
{
    if ($companyId < 1 || !isset(company_sms_default_templates()[$kind]) || !company_sms_templates_ready()) {
        return false;
    }
    try {
        db_exec('DELETE FROM company_sms_templates WHERE company_id = ? AND kind = ?', 'is', [$companyId, $kind]);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * @return array<string,array{body:string,is_default:bool}>
 */
function company_sms_templates_for_company(int $companyId): array
{
    $out = [];
    foreach (company_sms_default_templates() as $kind => $default) {
        $custom = company_sms_template_custom($companyId, $kind);
        $useCustom = company_sms_template_body_valid($custom);
        $out[$kind] = [
            'body' => $useCustom ? $custom : $default,
            'is_default' => !$useCustom,
        ];
    }
    return $out;
}

/** Currency-prefixed money label; empty when amount is negligible. */
function company_sms_money_label(float $amount, ?string $currency = null): string
{
    if ($amount <= 0.009) {
        return '';
    }
    $currency = $currency
        ?: (function_exists('default_currency') ? default_currency() : 'UGX');
    if (function_exists('money')) {
        return money($amount, $currency);
    }
    return $currency . ' ' . number_format($amount, 0, '.', ',');
}

/**
 * Due / balance for payment-style SMS templates from one document.
 * Uses live due, then receipt list due (parent remain), then hydrated balance.
 */
function company_sms_doc_due_amount(?array $doc): float
{
    if (!$doc) {
        return 0.0;
    }
    $kind = (string) ($doc['kind'] ?? '');
    if (function_exists('document_due_amount')) {
        $due = (float) document_due_amount($doc);
        if ($due > 0.009) {
            return $due;
        }
    }
    // Allocation receipts: document_due_amount is 0; list due carries parent remain.
    if ($kind === 'receipt' && function_exists('receipt_list_due')) {
        $due = (float) receipt_list_due($doc);
        if ($due > 0.009) {
            return $due;
        }
    }
    $stored = (float) ($doc['balance'] ?? 0);
    if ($stored <= 0.009 && isset($doc['settlement']) && is_array($doc['settlement'])) {
        $stored = (float) ($doc['settlement']['invoice_balance'] ?? $doc['settlement']['balance'] ?? 0);
    }
    if ($stored > 0.009) {
        return $stored;
    }
    if (in_array($kind, ['invoice', 'expense'], true)) {
        $total = (float) (($doc['totals']['total'] ?? 0));
        if ($total <= 0.009 && function_exists('document_totals')) {
            $total = (float) (document_totals($doc)['total'] ?? 0);
        }
        $paid = (float) ($doc['paid'] ?? 0);
        return max(0.0, round($total - $paid, 2));
    }
    return 0.0;
}

/** Amount received / paid on a document (receipt cash or invoice paid). */
function company_sms_doc_received_amount(?array $doc): float
{
    if (!$doc) {
        return 0.0;
    }
    $kind = (string) ($doc['kind'] ?? '');
    if ($kind === 'receipt') {
        if (function_exists('receipt_received_amount')) {
            $got = (float) receipt_received_amount($doc);
            if ($got > 0.009) {
                return $got;
            }
        }
        if (isset($doc['settlement']) && is_array($doc['settlement'])) {
            $got = (float) ($doc['settlement']['received'] ?? 0);
            if ($got > 0.009) {
                return $got;
            }
        }
        $paid = (float) ($doc['paid'] ?? 0);
        if ($paid > 0.009) {
            return $paid;
        }
        return max(0.0, (float) ($doc['allocated_amount'] ?? 0));
    }
    if (in_array($kind, ['invoice', 'expense'], true)) {
        $paid = (float) ($doc['paid'] ?? 0);
        if ($paid > 0.009) {
            return $paid;
        }
        $total = (float) (($doc['totals']['total'] ?? 0));
        $bal = array_key_exists('balance', $doc) ? (float) $doc['balance'] : -1.0;
        if ($bal >= 0.0 && $bal <= 0.009 && $total > 0.009) {
            return $total;
        }
    }
    return 0.0;
}

/**
 * Open client outstanding (invoice balances + latest receipt due).
 *
 * @return array{amount:float,currency:string}
 */
function company_sms_party_outstanding(int $companyId, int $partyId): array
{
    $currency = function_exists('default_currency') ? default_currency() : 'UGX';
    if ($companyId < 1 || $partyId < 1 || !function_exists('db_all')) {
        return ['amount' => 0.0, 'currency' => $currency];
    }
    try {
        $inv = db_all(
            "SELECT d.* FROM documents d
             WHERE d.company_id = ? AND d.party_id = ? AND d.kind = 'invoice' AND d.status <> 'void'",
            'ii',
            [$companyId, $partyId]
        );
        if ($inv && function_exists('attach_document_totals')) {
            $inv = attach_document_totals($inv);
        }
        $owed = 0.0;
        foreach ($inv as $row) {
            $owed += company_sms_doc_due_amount($row);
            if (function_exists('doc_currency')) {
                $currency = doc_currency($row);
            }
        }
        if (function_exists('latest_receipt_due_among')) {
            $rcpts = db_all(
                "SELECT d.* FROM documents d
                 WHERE d.company_id = ? AND d.party_id = ? AND d.kind = 'receipt' AND d.status <> 'void'
                 ORDER BY d.date DESC, d.id DESC LIMIT 20",
                'ii',
                [$companyId, $partyId]
            );
            if ($rcpts && function_exists('attach_document_totals')) {
                $rcpts = attach_document_totals($rcpts);
            }
            $owed += (float) latest_receipt_due_among($rcpts);
            if ($rcpts && function_exists('doc_currency')) {
                $tip = function_exists('newest_receipt_among') ? newest_receipt_among($rcpts) : ($rcpts[0] ?? null);
                if ($tip) {
                    $currency = doc_currency($tip);
                }
            }
        }
        return ['amount' => max(0.0, round($owed, 2)), 'currency' => $currency];
    } catch (Throwable $e) {
        return ['amount' => 0.0, 'currency' => $currency];
    }
}

/**
 * Formatted amount (+ optional doc ref) for a company SMS template.
 *
 * @return array{amount:string,ref:string}
 */
function company_sms_resolve_amount(?array $doc, string $kind, int $companyId, int $partyId): array
{
    $currency = $doc && function_exists('doc_currency')
        ? doc_currency($doc)
        : (function_exists('default_currency') ? default_currency() : 'UGX');
    $amount = 0.0;
    $ref = '';

    if ($kind === 'received') {
        $amount = company_sms_doc_received_amount($doc);
        $num = $doc ? trim((string) ($doc['number'] ?? '')) : '';
        if ($num !== '') {
            $ref = ' for ' . $num;
        }
    } else {
        $amount = company_sms_doc_due_amount($doc);
        if ($amount <= 0.009) {
            $out = company_sms_party_outstanding($companyId, $partyId);
            $amount = (float) ($out['amount'] ?? 0);
            $currency = (string) ($out['currency'] ?? $currency);
        }
    }

    return [
        'amount' => company_sms_money_label($amount, $currency),
        'ref' => $ref,
    ];
}

/**
 * @param array<string,string> $vars brand, name, amount, optional ref/date
 */
function company_sms_render(string $kind, array $vars, int $companyId = 0): string
{
    $defaults = company_sms_default_templates();
    if (!isset($defaults[$kind])) {
        $kind = 'balance';
    }
    $tpl = $companyId > 0
        ? company_sms_template_body($companyId, $kind)
        : $defaults[$kind];
    if (!company_sms_template_body_valid($tpl)) {
        $tpl = $defaults[$kind];
    }
    $brand = trim((string) ($vars['brand'] ?? 'Vellisys'));
    $name = trim((string) ($vars['name'] ?? 'client'));
    $amount = trim((string) ($vars['amount'] ?? ''));
    $ref = trim((string) ($vars['ref'] ?? ''));
    $date = trim((string) ($vars['date'] ?? ''));
    if ($date === '') {
        $date = date('d M Y');
    }
    $cut = static function (string $s, int $n): string {
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            return mb_strlen($s) > $n ? (mb_substr($s, 0, max(1, $n - 1)) . '…') : $s;
        }
        return strlen($s) > $n ? (substr($s, 0, max(1, $n - 3)) . '...') : $s;
    };
    $brand = $cut($brand, 28);
    $name = $cut($name, 36);
    $date = $cut($date, 18);
    $amountText = $amount !== '' ? $amount : ($kind === 'received' ? 'your payment' : 'an amount');
    $len = static function (string $s): int {
        return function_exists('mb_strlen') ? mb_strlen($s) : strlen($s);
    };
    $build = static function (string $refPart) use ($tpl, $brand, $name, $amountText, $date): string {
        $msg = str_replace(
            ['{brand}', '{company}', '{name}', '{amount}', '{ref}', '{date}'],
            [$brand, $brand, $name, $amountText, $refPart, $date],
            $tpl
        );
        return trim(preg_replace('/\s+/', ' ', $msg) ?? $msg);
    };
    $msg = $build($ref);
    // Prefer dropping the doc ref over truncating mid-sentence when over 160.
    if ($ref !== '' && $len($msg) > SMS_MAX_LEN) {
        $msg = $build('');
    }
    // Empty after replace → hard fallback to product default.
    if ($msg === '') {
        $tpl = $defaults[$kind];
        $msg = $build($ref);
    }
    if ($len($msg) > SMS_MAX_LEN) {
        if (function_exists('mb_substr')) {
            $msg = mb_substr($msg, 0, SMS_MAX_LEN - 1) . '…';
        } else {
            $msg = substr($msg, 0, SMS_MAX_LEN - 3) . '...';
        }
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
 * Super-admin: enable/disable + optional credit delta (positive top-up or negative adjust).
 *
 * @return array{ok:bool,error?:string,credits?:int,enabled?:bool}
 */
function company_sms_admin_save(int $companyId, bool $enabled, int $delta): array
{
    if ($companyId < 1) {
        return ['ok' => false, 'error' => 'Company not found.'];
    }
    if (!function_exists('db_has_column')
        || !db_has_column(db(), 'companies', 'sms_enabled')
        || !db_has_column(db(), 'companies', 'sms_credits')) {
        return ['ok' => false, 'error' => 'SMS credit columns are not ready yet. Reload and try again.'];
    }
    if ($delta > 100000 || $delta < -100000) {
        return ['ok' => false, 'error' => 'Credit change is too large (max ±100,000).'];
    }
    try {
        if ($delta !== 0) {
            // Never let credits go below zero when adjusting down.
            db_exec(
                'UPDATE companies SET sms_enabled = ?, sms_credits = GREATEST(0, CAST(sms_credits AS SIGNED) + ?) WHERE id = ?',
                'iii',
                [$enabled ? 1 : 0, $delta, $companyId]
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
 * Enable SMS and add credits after a paid / confirmed order (idempotent for a given order).
 *
 * @return array{ok:bool,error?:string,credits?:int}
 */
function company_sms_credit_pack(int $companyId, int $qty, string $note = ''): array
{
    if ($companyId < 1 || $qty < 1) {
        return ['ok' => false, 'error' => 'Invalid SMS credit pack.'];
    }
    if (!function_exists('db_has_column')
        || !db_has_column(db(), 'companies', 'sms_enabled')
        || !db_has_column(db(), 'companies', 'sms_credits')) {
        return ['ok' => false, 'error' => 'SMS credit columns are not ready yet.'];
    }
    try {
        db_exec(
            'UPDATE companies SET sms_enabled = 1, sms_credits = sms_credits + ? WHERE id = ?',
            'ii',
            [$qty, $companyId]
        );
        $row = db_one('SELECT sms_credits FROM companies WHERE id = ?', 'i', [$companyId]);
        if ($note !== '' && function_exists('desk_notifications_cache_bust_company')) {
            desk_notifications_cache_bust_company($companyId);
        }
        return ['ok' => true, 'credits' => (int) ($row['sms_credits'] ?? 0)];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Could not credit SMS pack.'];
    }
}

/**
 * Normalize a typed/party SMS: collapse spaces, keep or add business-name prefix, enforce 160.
 *
 * @return array{ok:bool,error?:string,body?:string}
 */
function company_sms_prepare_party_message(string $message, string $brand): array
{
    $message = trim(preg_replace('/\s+/', ' ', $message) ?? $message);
    if ($message === '') {
        return ['ok' => false, 'error' => 'Write a message before sending.'];
    }
    $brand = trim($brand);
    if ($brand === '') {
        $brand = 'Desk';
    }
    $prefix = $brand . ': ';
    $startsWithBrand = function_exists('mb_stripos')
        ? (mb_stripos($message, $brand) === 0)
        : (stripos($message, $brand) === 0);
    if (!$startsWithBrand) {
        $message = $prefix . $message;
    }
    $len = function_exists('mb_strlen') ? mb_strlen($message) : strlen($message);
    if ($len > SMS_MAX_LEN) {
        return [
            'ok' => false,
            'error' => 'Message must be ' . SMS_MAX_LEN . ' characters or fewer (including the business name).',
        ];
    }
    return ['ok' => true, 'body' => $message];
}

/**
 * Manual company SMS to a client. Uses party phone only (no separate phone input).
 * Deducts 1 credit before EgoSMS; refunds if the gateway fails.
 * Pass $customBody to send the typed message exactly (after brand/length checks).
 *
 * @return array{ok:bool,error?:string,credits?:int,phone?:string,body?:string}
 */
function company_sms_send_manual(
    array $company,
    array $party,
    string $kind,
    string $amountLabel = '',
    int $documentId = 0,
    int $userId = 0,
    string $ref = '',
    string $logKind = '',
    string $customBody = ''
): array {
    $companyId = (int) ($company['id'] ?? 0);
    $partyId = (int) ($party['id'] ?? 0);
    if ($companyId < 1 || $partyId < 1) {
        return ['ok' => false, 'error' => 'Client or company is missing.'];
    }
    if (!company_sms_enabled($company)) {
        return ['ok' => false, 'error' => 'SMS is not enabled for this desk. Load SMS credits first.'];
    }
    $credits = company_sms_credits($company);
    if ($credits < 1) {
        return [
            'ok' => false,
            'error' => 'No SMS credits left. Load more on Load SMS.',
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
    if (function_exists('company_sms_brand_name') && $brand === '') {
        $brand = company_sms_brand_name($company);
    }
    $customBody = trim($customBody);
    if ($customBody !== '') {
        $prepared = company_sms_prepare_party_message($customBody, $brand);
        if (empty($prepared['ok'])) {
            return [
                'ok' => false,
                'error' => (string) ($prepared['error'] ?? 'Message is not valid.'),
                'credits' => $credits,
            ];
        }
        $body = (string) ($prepared['body'] ?? '');
    } else {
        $date = '';
        if ($documentId > 0 && function_exists('load_document')) {
            $docForDate = load_document($documentId);
            $due = trim((string) ($docForDate['due_date'] ?? ''));
            if ($due !== '' && preg_match('/^\d{4}-\d{2}-\d{2}/', $due)) {
                $ts = strtotime($due);
                $date = $ts ? date('d M Y', $ts) : $due;
            }
        }
        $body = company_sms_render($kind, [
            'brand' => $brand,
            'name' => (string) ($party['name'] ?? 'client'),
            'amount' => $amountLabel,
            'ref' => $ref,
            'date' => $date,
        ], $companyId);
    }

    if (!company_sms_spend_credit($companyId)) {
        return [
            'ok' => false,
            'error' => 'No SMS credits left. Load more on Load SMS.',
            'credits' => 0,
        ];
    }

    $sent = sms_egosms_send($phone, $body);
    $ok = !empty($sent['ok']);
    if (!$ok) {
        company_sms_refund_credit($companyId);
    }
    $logAs = trim($logKind) !== '' ? trim($logKind) : $kind;
    company_sms_log(
        $companyId,
        $partyId,
        $documentId,
        $userId,
        $logAs,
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
    if (function_exists('user_can_send_sms') && !user_can_send_sms()) {
        return;
    }
    $docId = (int) ($doc['id'] ?? 0);
    $partyId = (int) ($party['id'] ?? ($doc['party_id'] ?? 0));
    // Show on every document/party row when SMS is enabled; company_sms.php
    // surfaces a clear error if the party or phone is missing.
    if ($docId < 1 && $partyId < 1) {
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
    } elseif ($doc && company_sms_doc_received_amount($doc) > 0.009
        && company_sms_doc_due_amount($doc) <= 0.009) {
        // Paid receipt / cleared invoice → thank-you with amount received.
        $kind = 'received';
    }
    $href = company_sms_href($partyId > 0 ? $partyId : null, $docId > 0 ? $docId : null, $kind);
    $cls = $labeled ? 'btn ghost sm' : 'btn ghost sm icon-only';
    $credits = company_sms_credits();
    $title = $credits > 0
        ? ('Send SMS (' . $credits . ' left)')
        : 'Send SMS (no credits left)';
    ?>
      <a class="<?= h($cls) ?>" href="<?= h($href) ?>" title="<?= h($title) ?>" aria-label="<?= h($title) ?>"><?= icon('mail', 15) ?><?php if ($labeled): ?> SMS<?php endif; ?></a>
    <?php
}

function company_sms_brand_name(?array $company = null): string
{
    $company = $company ?? (function_exists('current_company') ? current_company() : null);
    $companyId = (int) ($company['id'] ?? 0);
    $brand = '';
    if ($companyId > 0 && function_exists('branding_for')) {
        $b = branding_for($companyId) ?: [];
        $brand = trim((string) ($b['name'] ?? ''));
    }
    if ($brand === '' && $company) {
        $brand = trim((string) ($company['name'] ?? ''));
    }
    return $brand !== '' ? $brand : 'Desk';
}

/**
 * Manual custom SMS (blank number + message). Prefixes business name so receivers know who sent.
 *
 * @return array{ok:bool,error?:string,credits?:int,phone?:string,body?:string}
 */
function company_sms_send_custom(
    array $company,
    string $phone,
    string $message,
    int $userId = 0
): array {
    $companyId = (int) ($company['id'] ?? 0);
    if ($companyId < 1) {
        return ['ok' => false, 'error' => 'Company is missing.'];
    }
    if (!company_sms_enabled($company)) {
        return ['ok' => false, 'error' => 'SMS is not enabled for this desk. Load SMS credits first.'];
    }
    $credits = company_sms_credits($company);
    if ($credits < 1) {
        return [
            'ok' => false,
            'error' => 'No SMS credits left. Load more on the SMS buy page.',
            'credits' => 0,
        ];
    }
    $phone = trim($phone);
    if ($phone === '' || sms_normalize_number($phone) === '' || strlen(sms_normalize_number($phone)) < 9) {
        return ['ok' => false, 'error' => 'Enter a valid phone number.'];
    }
    $brand = company_sms_brand_name($company);
    $prepared = company_sms_prepare_party_message($message, $brand);
    if (empty($prepared['ok'])) {
        return [
            'ok' => false,
            'error' => (string) ($prepared['error'] ?? 'Write a message.'),
            'credits' => $credits,
        ];
    }
    $message = (string) ($prepared['body'] ?? '');

    if (!company_sms_spend_credit($companyId)) {
        return [
            'ok' => false,
            'error' => 'No SMS credits left. Load more on the SMS buy page.',
            'credits' => 0,
        ];
    }

    $sent = sms_egosms_send($phone, $message);
    $ok = !empty($sent['ok']);
    if (!$ok) {
        company_sms_refund_credit($companyId);
    }
    company_sms_log(
        $companyId,
        0,
        0,
        $userId,
        'custom',
        $phone,
        $message,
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
            'body' => $message,
        ];
    }
    return [
        'ok' => true,
        'credits' => $left,
        'phone' => $phone,
        'body' => $message,
    ];
}

function company_sms_order_merchant_ref(): string
{
    return 'VSMS-' . strtoupper(bin2hex(random_bytes(5)));
}

function company_sms_order_public_id(): string
{
    return bin2hex(random_bytes(8));
}

function company_sms_order_by_id(int $id): ?array
{
    if ($id < 1) {
        return null;
    }
    try {
        return db_one('SELECT * FROM company_sms_orders WHERE id = ?', 'i', [$id]) ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

function company_sms_order_by_merchant(string $ref): ?array
{
    $ref = trim($ref);
    if ($ref === '') {
        return null;
    }
    try {
        return db_one('SELECT * FROM company_sms_orders WHERE merchant_ref = ?', 's', [$ref]) ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

function company_sms_order_by_tracking(string $tracking): ?array
{
    $tracking = trim($tracking);
    if ($tracking === '') {
        return null;
    }
    try {
        return db_one('SELECT * FROM company_sms_orders WHERE pesapal_tracking = ?', 's', [$tracking]) ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

function company_sms_order_by_public(string $publicId): ?array
{
    $publicId = trim($publicId);
    if ($publicId === '') {
        return null;
    }
    try {
        return db_one('SELECT * FROM company_sms_orders WHERE public_id = ?', 's', [$publicId]) ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Create a Load SMS order from a UGX amount. Credits are ceil(amount / unit);
 * Pesapal is charged the exact whole-shilling amount entered (never client qty).
 *
 * @return array{ok:bool,error?:string,order?:array}
 */
function company_sms_create_order(
    array $company,
    array $user,
    int $amountUgx,
    string $method
): array {
    if (function_exists('folio_ensure_company_sms_credits')) {
        folio_ensure_company_sms_credits(db());
    }
    $companyId = (int) ($company['id'] ?? 0);
    $userId = (int) ($user['id'] ?? 0);
    if ($companyId < 1) {
        return ['ok' => false, 'error' => 'Company not found.'];
    }
    $minAmount = company_sms_min_amount_ugx();
    $maxAmount = company_sms_max_amount_ugx();
    $amountUgx = (int) $amountUgx; // whole shillings only
    if ($amountUgx < $minAmount || $amountUgx > $maxAmount) {
        return [
            'ok' => false,
            'error' => 'Enter an amount between UGX ' . number_format($minAmount, 0, '.', ',')
                . ' and UGX ' . number_format($maxAmount, 0, '.', ',') . '.',
        ];
    }
    $method = strtolower(trim($method));
    if (!in_array($method, ['pesapal', 'phone'], true)) {
        return ['ok' => false, 'error' => 'Pick Pesapal or mobile money.'];
    }
    $unit = company_sms_unit_price();
    $qty = company_sms_credits_for_amount($amountUgx);
    if ($qty < 1) {
        return ['ok' => false, 'error' => 'Amount is too low to buy SMS credits.'];
    }
    $amount = (float) $amountUgx;
    $now = function_exists('desk_now') ? desk_now()->format('Y-m-d H:i:s') : date('Y-m-d H:i:s');
    $publicId = company_sms_order_public_id();
    $ref = company_sms_order_merchant_ref();
    try {
        $newId = db_exec(
            'INSERT INTO company_sms_orders
             (public_id, merchant_ref, company_id, user_id, qty, unit_price, amount_ugx, method, status, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            'ssiiiidssss',
            [
                $publicId,
                $ref,
                $companyId,
                $userId,
                $qty,
                $unit,
                $amount,
                $method,
                'pending',
                $now,
                $now,
            ]
        );
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Could not create the SMS order. Try again.'];
    }
    $order = company_sms_order_by_id((int) $newId);
    if (!$order) {
        return ['ok' => false, 'error' => 'Could not create the SMS order. Try again.'];
    }
    return ['ok' => true, 'order' => $order];
}

/**
 * Start Pesapal checkout for an SMS credit pack (FS Digital Innovations merchant).
 *
 * @return array{ok:bool,error?:string,redirect?:string,tracking?:string}
 */
function company_sms_start_pesapal(array $order, array $company, array $user): array
{
    if (!function_exists('pesapal_token') || !function_exists('pesapal_submit_order')) {
        return ['ok' => false, 'error' => 'Pesapal is unavailable right now.'];
    }
    $auth = pesapal_token();
    if (empty($auth['ok'])) {
        return ['ok' => false, 'error' => (string) ($auth['error'] ?? 'Could not sign in to Pesapal.')];
    }
    $ipn = pesapal_ipn_id($auth['token']);
    if (empty($ipn['ok'])) {
        return ['ok' => false, 'error' => (string) ($ipn['error'] ?? 'Could not register Pesapal notifications.')];
    }
    $qty = (int) ($order['qty'] ?? 0);
    $amount = (float) ($order['amount_ugx'] ?? 0);
    $name = trim((string) ($user['name'] ?? '')) ?: 'Accounts';
    $email = strtolower(trim((string) ($user['email'] ?? '')));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Your login email is missing. Contact support.'];
    }
    $phone = '';
    $cid = (int) ($company['id'] ?? 0);
    try {
        $brand = db_one('SELECT phone FROM branding WHERE company_id = ?', 'i', [$cid]);
        $phone = trim((string) ($brand['phone'] ?? ''));
    } catch (Throwable $e) {
        $phone = '';
    }
    if ($phone === '' && function_exists('company_subscribe_admin_phone')) {
        $phone = company_subscribe_admin_phone();
    }
    $payOrder = [
        'merchant_ref' => (string) ($order['merchant_ref'] ?? ''),
        'currency' => 'UGX',
        'amount' => $amount,
        'amount_ugx' => $amount,
        'name' => $name,
        'company' => trim((string) ($company['name'] ?? 'Company')),
        'email' => $email,
        'phone' => $phone,
        'city' => '',
        'country' => 'Uganda',
        'plan_name' => $qty . ' SMS credits',
    ];
    // Reuse SubmitOrderRequest shape via a thin local payload (description override).
    $names = preg_split('/\s+/', $name, 2) ?: [];
    $first = $names[0] ?? 'Accounts';
    $last = $names[1] ?? (string) $payOrder['company'];
    $merchant = function_exists('pesapal_merchant_display_name')
        ? pesapal_merchant_display_name()
        : 'FRONT STAR DIGITAL INNOVATIONS';
    $payload = [
        'id' => (string) $payOrder['merchant_ref'],
        'currency' => 'UGX',
        'amount' => $amount,
        'description' => mb_substr(
            'Vellisys SMS credits ×' . $qty . ' via ' . $merchant . ' · ' . $payOrder['company'],
            0,
            100
        ),
        'callback_url' => absolute_url('pesapal_callback.php'),
        'cancellation_url' => absolute_url('pesapal_callback.php?cancel=1'),
        'notification_id' => $ipn['id'],
        'redirect_mode' => 'TOP_WINDOW',
        'billing_address' => [
            'email_address' => $email,
            'phone_number' => $phone,
            'country_code' => function_exists('pesapal_country_code') ? pesapal_country_code('Uganda') : 'UG',
            'first_name' => $first,
            'middle_name' => '',
            'last_name' => $last,
            'line_1' => (string) $payOrder['company'],
            'city' => '',
        ],
    ];
    $res = pesapal_request('POST', '/Transactions/SubmitOrderRequest', $payload, $auth['token']);
    $redirect = (string) ($res['body']['redirect_url'] ?? '');
    $tracking = (string) ($res['body']['order_tracking_id'] ?? '');
    if ($redirect === '' || $tracking === '') {
        $err = trim((string) ($res['body']['message'] ?? ''));
        if ($err === '') {
            $err = trim((string) ($res['error'] ?? ''));
        }
        if ($err === '') {
            $err = 'Pesapal did not return a payment page.';
        }
        if (!empty($res['code']) && (int) $res['code'] >= 400) {
            $err .= ' (HTTP ' . (int) $res['code'] . ')';
        }
        try {
            $nowErr = function_exists('desk_now') ? desk_now()->format('Y-m-d H:i:s') : date('Y-m-d H:i:s');
            db_exec(
                'UPDATE company_sms_orders SET last_error=?, updated_at=? WHERE id=?',
                'ssi',
                [
                    function_exists('mb_substr') ? mb_substr($err, 0, 255) : substr($err, 0, 255),
                    $nowErr,
                    (int) ($order['id'] ?? 0),
                ]
            );
        } catch (Throwable $e) {
        }
        return ['ok' => false, 'error' => $err];
    }
    $now = function_exists('desk_now') ? desk_now()->format('Y-m-d H:i:s') : date('Y-m-d H:i:s');
    try {
        db_exec(
            'UPDATE company_sms_orders SET pesapal_tracking=?, pesapal_redirect=?, status=?, updated_at=? WHERE id=?',
            'ssssi',
            [$tracking, $redirect, 'pending', $now, (int) $order['id']]
        );
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Could not save Pesapal tracking.'];
    }
    return ['ok' => true, 'redirect' => $redirect, 'tracking' => $tracking];
}

/**
 * Notify Super Admin (in-app + SMS) about a pending mobile-money SMS top-up.
 * Does not invent deposit detection - admin confirms manually.
 */
function company_sms_notify_phone_pending(array $order, array $company): void
{
    $cid = (int) ($company['id'] ?? ($order['company_id'] ?? 0));
    $qty = (int) ($order['qty'] ?? 0);
    $amount = (float) ($order['amount_ugx'] ?? 0);
    $coName = trim((string) ($company['name'] ?? 'Company'));
    $ref = (string) ($order['merchant_ref'] ?? '');
    $mm = company_sms_mm_phone();
    $amountLabel = function_exists('money')
        ? money($amount, 'UGX')
        : ('UGX ' . number_format($amount, 0, '.', ','));
    $href = 'admin_company_sms.php?pending=1#order-' . (int) ($order['id'] ?? 0);
    if (function_exists('platform_alert_add')) {
        platform_alert_add(
            'sms_phone_pay',
            'SMS mobile money · ' . $coName,
            $qty . ' SMS · ' . $amountLabel . ' · pay ' . $mm . ($ref !== '' ? (' · ' . $ref) : ''),
            $href,
            '',
            'urgent',
            $cid
        );
    }
    // Platform EgoSMS to the MM number so Super Admin can confirm/top-up.
    $msg = 'Vellisys: ' . $coName . ' pending SMS pay ' . $amountLabel
        . ' for ' . $qty . ' credits to ' . $mm . '. Confirm in admin.';
    if (function_exists('mb_strlen') && mb_strlen($msg) > SMS_MAX_LEN) {
        $msg = mb_substr($msg, 0, SMS_MAX_LEN);
    } elseif (strlen($msg) > SMS_MAX_LEN) {
        $msg = substr($msg, 0, SMS_MAX_LEN);
    }
    if (function_exists('sms_egosms_ready') && sms_egosms_ready()) {
        $sent = sms_egosms_send($mm, $msg);
        sms_log($cid, 'sms_phone_pay', $mm, $msg, !empty($sent['ok']), (string) ($sent['error'] ?? ''));
    }
}

/**
 * Apply paid status and credit the company once (Pesapal or admin confirm).
 * Claim is atomic via schema_meta insert so IPN + callback cannot double-credit.
 *
 * @return array{ok:bool,error?:string,order?:array,credits?:int}
 */
function company_sms_apply_paid_order(array $order, int $confirmedBy = 0, string $note = ''): array
{
    $id = (int) ($order['id'] ?? 0);
    if ($id < 1) {
        return ['ok' => false, 'error' => 'Order not found.'];
    }
    $fresh = company_sms_order_by_id($id) ?: $order;
    if (($fresh['status'] ?? '') === 'paid') {
        return ['ok' => true, 'order' => $fresh];
    }
    $cid = (int) ($fresh['company_id'] ?? 0);
    $qty = (int) ($fresh['qty'] ?? 0);
    if ($cid < 1 || $qty < 1) {
        return ['ok' => false, 'error' => 'SMS order is incomplete.'];
    }
    $flag = 'sms_paid:' . $id;
    $claimed = false;
    try {
        $done = db_one('SELECT v FROM schema_meta WHERE k = ?', 's', [$flag]);
        if ($done) {
            if (($fresh['status'] ?? '') !== 'paid') {
                $nowFix = function_exists('desk_now') ? desk_now()->format('Y-m-d H:i:s') : date('Y-m-d H:i:s');
                db_exec(
                    'UPDATE company_sms_orders SET status=?, paid_at=COALESCE(paid_at,?), updated_at=? WHERE id=? AND status <> ?',
                    'sssis',
                    ['paid', $nowFix, $nowFix, $id, 'paid']
                );
                $fresh = company_sms_order_by_id($id) ?: $fresh;
            }
            return ['ok' => true, 'order' => $fresh];
        }
        // INSERT (not REPLACE) - duplicate key means another request already claimed credit.
        db_exec("INSERT INTO schema_meta (k, v) VALUES (?, '1')", 's', [$flag]);
        $claimed = true;
    } catch (Throwable $e) {
        if (!$claimed) {
            $fresh = company_sms_order_by_id($id) ?: $fresh;
            return ['ok' => true, 'order' => $fresh];
        }
    }
    $credited = company_sms_credit_pack($cid, $qty, $note !== '' ? $note : 'SMS pack');
    if (empty($credited['ok'])) {
        try {
            db_exec('DELETE FROM schema_meta WHERE k = ?', 's', [$flag]);
        } catch (Throwable $e) {
        }
        return ['ok' => false, 'error' => (string) ($credited['error'] ?? 'Could not credit SMS.')];
    }
    $now = function_exists('desk_now') ? desk_now()->format('Y-m-d H:i:s') : date('Y-m-d H:i:s');
    try {
        db_exec(
            'UPDATE company_sms_orders SET status=?, paid_at=?, confirmed_by=?, note=?, last_error=?, updated_at=? WHERE id=?',
            'ssisssi',
            [
                'paid',
                $now,
                max(0, $confirmedBy),
                function_exists('mb_substr') ? mb_substr($note, 0, 255) : substr($note, 0, 255),
                '',
                $now,
                $id,
            ]
        );
    } catch (Throwable $e) {
        try {
            db_exec(
                'UPDATE company_sms_orders SET status=?, paid_at=?, confirmed_by=?, updated_at=? WHERE id=?',
                'ssiis',
                ['paid', $now, max(0, $confirmedBy), $now, $id]
            );
        } catch (Throwable $e2) {
        }
    }
    company_sms_announce_dismiss((int) ($fresh['user_id'] ?? 0));
    if (function_exists('desk_notifications_cache_bust_company')) {
        desk_notifications_cache_bust_company($cid);
    }
    $fresh = company_sms_order_by_id($id) ?: $fresh;
    return [
        'ok' => true,
        'order' => $fresh,
        'credits' => (int) ($credited['credits'] ?? 0),
    ];
}

function company_sms_apply_order_status(array $order, string $status, string $error = ''): array
{
    $id = (int) ($order['id'] ?? 0);
    if ($id < 1) {
        return $order;
    }
    if (($order['status'] ?? '') === 'paid') {
        return $order;
    }
    $status = strtolower(trim($status));
    if ($status === 'paid') {
        $done = company_sms_apply_paid_order($order, 0, 'Pesapal');
        return $done['order'] ?? $order;
    }
    if (!in_array($status, ['failed', 'cancelled', 'pending'], true)) {
        return $order;
    }
    $now = function_exists('desk_now') ? desk_now()->format('Y-m-d H:i:s') : date('Y-m-d H:i:s');
    try {
        db_exec(
            'UPDATE company_sms_orders SET status=?, last_error=?, updated_at=? WHERE id=? AND status <> ?',
            'sssis',
            [$status, mb_substr($error, 0, 255), $now, $id, 'paid']
        );
    } catch (Throwable $e) {
    }
    return company_sms_order_by_id($id) ?: $order;
}

function company_sms_refresh_from_pesapal(array $order): array
{
    $tracking = trim((string) ($order['pesapal_tracking'] ?? ''));
    if ($tracking === '' || !function_exists('pesapal_token') || !function_exists('pesapal_transaction_status')) {
        return $order;
    }
    $auth = pesapal_token();
    if (empty($auth['ok'])) {
        return $order;
    }
    $st = pesapal_transaction_status($tracking, $auth['token']);
    if (empty($st['ok']) || ($st['status'] ?? '') === 'pending') {
        return $order;
    }
    return company_sms_apply_order_status($order, (string) $st['status']);
}

/**
 * Pending Pesapal SMS packs for a desk (for return-page / manual recheck).
 *
 * @return list<array<string,mixed>>
 */
function company_sms_pending_pesapal_orders(int $companyId, int $limit = 10): array
{
    if ($companyId < 1) {
        return [];
    }
    try {
        return db_all(
            "SELECT * FROM company_sms_orders
             WHERE company_id = ? AND method = 'pesapal' AND status = 'pending'
               AND pesapal_tracking <> ''
             ORDER BY id DESC
             LIMIT " . (int) max(1, min(50, $limit)),
            'i',
            [$companyId]
        );
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Recheck every pending Pesapal SMS order for this company (IPN may be delayed).
 *
 * @return array{checked:int,paid:int,orders:list<array>}
 */
function company_sms_recheck_pending_pesapal(int $companyId): array
{
    $stats = ['checked' => 0, 'paid' => 0, 'orders' => []];
    foreach (company_sms_pending_pesapal_orders($companyId) as $order) {
        $stats['checked']++;
        $fresh = company_sms_refresh_from_pesapal($order);
        if (($fresh['status'] ?? '') === 'paid') {
            $stats['paid']++;
        }
        $stats['orders'][] = $fresh;
    }
    return $stats;
}

/**
 * Super-admin: confirm a pending phone/MM SMS payment and credit the desk.
 *
 * @return array{ok:bool,error?:string,credits?:int,order?:array}
 */
function company_sms_confirm_phone_order(int $orderId, int $adminUserId, string $note = ''): array
{
    $order = company_sms_order_by_id($orderId);
    if (!$order) {
        return ['ok' => false, 'error' => 'Order not found.'];
    }
    if (($order['method'] ?? '') !== 'phone') {
        return ['ok' => false, 'error' => 'That order is not a mobile-money payment.'];
    }
    if (($order['status'] ?? '') === 'paid') {
        return ['ok' => true, 'order' => $order];
    }
    if (($order['status'] ?? '') !== 'pending') {
        return ['ok' => false, 'error' => 'Only pending phone payments can be confirmed.'];
    }
    return company_sms_apply_paid_order(
        $order,
        $adminUserId,
        $note !== '' ? $note : 'Mobile money confirmed'
    );
}

/**
 * @return list<array<string,mixed>>
 */
function company_sms_pending_phone_orders(int $limit = 50): array
{
    try {
        return db_all(
            "SELECT o.*, c.name AS company_name
             FROM company_sms_orders o
             LEFT JOIN companies c ON c.id = o.company_id
             WHERE o.method = 'phone' AND o.status = 'pending'
             ORDER BY o.id DESC
             LIMIT " . (int) max(1, min(200, $limit))
        );
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * @return list<array<string,mixed>>
 */
function company_sms_admin_company_rows(int $limit = 500): array
{
    try {
        $hasTesting = function_exists('db_has_column') && db_has_column(db(), 'companies', 'testing_mode');
        $cols = 'id, name, status, sms_enabled, sms_credits'
            . ($hasTesting ? ', testing_mode' : '');
        return db_all(
            "SELECT {$cols}
             FROM companies
             WHERE COALESCE(status,'') NOT IN ('deleted','archived')
             ORDER BY (sms_enabled = 1) DESC, sms_credits DESC, name ASC
             LIMIT " . (int) max(1, min(2000, $limit))
        );
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Date bounds for desk SMS sent-log chips (empty = all time).
 *
 * @return array{0:string,1:string} [from Y-m-d, to Y-m-d]
 */
function company_sms_log_period_bounds(string $preset): array
{
    $preset = strtolower(trim($preset));
    $today = function_exists('today') ? today() : date('Y-m-d');
    if ($preset === 'this_week') {
        return [date('Y-m-d', strtotime('monday this week')), $today];
    }
    if ($preset === 'last_week') {
        return [
            date('Y-m-d', strtotime('monday last week')),
            date('Y-m-d', strtotime('sunday last week')),
        ];
    }
    if ($preset === 'this_month') {
        return [date('Y-m-01'), $today];
    }
    if ($preset === 'last_month') {
        return [
            date('Y-m-01', strtotime('first day of last month')),
            date('Y-m-t', strtotime('last day of last month')),
        ];
    }
    return ['', ''];
}

/** Earliest DATE(created_at) on the desk SMS log, or '' when none. */
function company_sms_log_earliest_date(int $companyId): string
{
    if ($companyId < 1) {
        return '';
    }
    try {
        $row = db_one(
            'SELECT DATE(MIN(created_at)) AS d FROM company_sms_log WHERE company_id = ?',
            'i',
            [$companyId]
        );
        $d = trim((string) ($row['d'] ?? ''));
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : '';
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * Always-filled From/To for the sent-log date inputs (never blank boxes).
 * Query filtering still uses empty bounds for "all" (see company_sms_log_rows).
 *
 * @return array{0:string,1:string} [from Y-m-d, to Y-m-d]
 */
function company_sms_log_form_dates(string $period, string $from, string $to, int $companyId = 0): array
{
    $from = trim($from);
    $to = trim($to);
    $today = function_exists('today') ? today() : date('Y-m-d');
    if ($from !== '' && $to !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
        return [$from, $to];
    }
    $period = strtolower(trim($period));
    if ($period !== '' && $period !== 'all' && $period !== 'custom') {
        [$a, $b] = company_sms_log_period_bounds($period);
        if ($a !== '' && $b !== '') {
            return [$a, $b];
        }
    }
    // All / unknown: earliest log day (or 1st of this month) → today.
    $earliest = $companyId > 0 ? company_sms_log_earliest_date($companyId) : '';
    return [$earliest !== '' ? $earliest : date('Y-m-01'), $today];
}

/**
 * Counts on company_sms_log for the desk (not capped by the list limit).
 *
 * @return array{all:int,this_week:int,last_week:int,this_month:int,last_month:int}
 */
function company_sms_log_counts(int $companyId): array
{
    $out = [
        'all' => 0,
        'this_week' => 0,
        'last_week' => 0,
        'this_month' => 0,
        'last_month' => 0,
    ];
    if ($companyId < 1) {
        return $out;
    }
    try {
        $all = db_one(
            'SELECT COUNT(*) AS n FROM company_sms_log WHERE company_id = ?',
            'i',
            [$companyId]
        );
        $out['all'] = (int) ($all['n'] ?? 0);

        foreach (['this_week', 'last_week', 'this_month', 'last_month'] as $key) {
            [$from, $to] = company_sms_log_period_bounds($key);
            if ($from === '' || $to === '') {
                continue;
            }
            $row = db_one(
                'SELECT COUNT(*) AS n FROM company_sms_log
                 WHERE company_id = ? AND DATE(created_at) >= ? AND DATE(created_at) <= ?',
                'iss',
                [$companyId, $from, $to]
            );
            $out[$key] = (int) ($row['n'] ?? 0);
        }
    } catch (Throwable $e) {
        // Log table may be missing on a fresh install.
    }
    return $out;
}

/**
 * @return list<array<string,mixed>>
 */
function company_sms_log_rows(int $companyId, int $limit = 40, string $from = '', string $to = ''): array
{
    if ($companyId < 1) {
        return [];
    }
    $limit = (int) max(1, min(200, $limit));
    $from = trim($from);
    $to = trim($to);
    try {
        if ($from !== '' && $to !== '') {
            return db_all(
                'SELECT * FROM company_sms_log
                 WHERE company_id = ? AND DATE(created_at) >= ? AND DATE(created_at) <= ?
                 ORDER BY id DESC LIMIT ' . $limit,
                'iss',
                [$companyId, $from, $to]
            );
        }
        return db_all(
            'SELECT * FROM company_sms_log WHERE company_id = ? ORDER BY id DESC LIMIT ' . $limit,
            'i',
            [$companyId]
        );
    } catch (Throwable $e) {
        return [];
    }
}
