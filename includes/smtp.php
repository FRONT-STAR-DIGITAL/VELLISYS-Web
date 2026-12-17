<?php
declare(strict_types=1);

function mail_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $cfg = require ROOT_PATH . '/config/mail.php';
    }
    return $cfg;
}

function mail_provider_presets(): array
{
    return [
        'hostinger' => [
            'label' => 'Hostinger',
            'smtp_host' => 'smtp.hostinger.com',
            'smtp_port' => 465,
            'smtp_secure' => 'ssl',
            'pop_host' => 'pop.hostinger.com',
            'pop_port' => 995,
            'imap_host' => 'imap.hostinger.com',
            'imap_port' => 993,
            'hint' => 'Hostinger is supported and sends over SSL (smtp.hostinger.com:465). Create the mailbox in hPanel, paste that exact mailbox password here, Save mailbox, then Send test. Passwords are encrypted at rest on Vellisys.',
        ],
        'titan' => [
            'label' => 'Titan',
            'smtp_host' => 'smtp.titan.email',
            'smtp_port' => 465,
            'smtp_secure' => 'ssl',
            'pop_host' => 'pop.titan.email',
            'pop_port' => 995,
            'imap_host' => 'imap.titan.email',
            'imap_port' => 993,
            'hint' => 'Titan is supported and sends over SSL (smtp.titan.email:465). Use the mailbox password from the Titan / Hostinger email panel, Save mailbox, then Send test. Passwords are encrypted at rest on Vellisys.',
        ],
        'gmail' => [
            'label' => 'Gmail',
            'smtp_host' => 'smtp.gmail.com',
            'smtp_port' => 587,
            'smtp_secure' => 'tls',
            'pop_host' => 'pop.gmail.com',
            'pop_port' => 995,
            'imap_host' => 'imap.gmail.com',
            'imap_port' => 993,
            'hint' => 'Gmail sends via smtp.gmail.com (587 STARTTLS, with automatic SSL 465 fallback). Use a 16-character App Password from Google Account - Security - App passwords - not your normal Gmail password. Passwords are encrypted at rest.',
        ],
        'yahoo' => [
            'label' => 'Yahoo',
            'smtp_host' => 'smtp.mail.yahoo.com',
            'smtp_port' => 465,
            'smtp_secure' => 'ssl',
            'pop_host' => 'pop.mail.yahoo.com',
            'pop_port' => 995,
            'imap_host' => 'imap.mail.yahoo.com',
            'imap_port' => 993,
            'hint' => 'Yahoo sends via smtp.mail.yahoo.com:465 SSL. Use a 16-character App Password from Yahoo Account Security - Generate app password - not your normal Yahoo login. Passwords are encrypted at rest on Vellisys.',
        ],
        'custom' => [
            'label' => 'Custom',
            'smtp_host' => '',
            'smtp_port' => 587,
            'smtp_secure' => 'tls',
            'pop_host' => '',
            'pop_port' => 995,
            'imap_host' => '',
            'imap_port' => 993,
            'hint' => 'Enter the SMTP host, port, security and password your provider gave you.',
        ],
    ];
}

function mail_provider_hint(string $provider): string
{
    $presets = mail_provider_presets();
    $hint = (string) ($presets[$provider]['hint'] ?? '');
    if ($hint !== '') {
        return $hint;
    }
    return (string) ($presets['hostinger']['hint'] ?? '');
}

/**
 * Normalize a mailbox secret for storage/sign-in.
 * Gmail / Yahoo App Passwords are often pasted with spaces - strip those only
 * for those providers. Hostinger and Titan keep the password exactly as set
 * in their panel (never strip spaces/hyphens from a Hostinger secret).
 */
function mail_normalize_secret(string $plain, ?string $provider = null): string
{
    $plain = trim($plain);
    // Zero-width / non-breaking spaces from mobile paste break App Password auth.
    $plain = preg_replace('/[\x{00A0}\x{2000}-\x{200D}\x{202F}\x{205F}\x{3000}\x{FEFF}]/u', '', $plain) ?? $plain;
    $plain = trim($plain);
    $provider = strtolower(trim((string) $provider));
    if (in_array($provider, ['gmail', 'yahoo'], true)) {
        return preg_replace('/[\s\-]+/', '', $plain) ?? '';
    }
    return $plain;
}

/** True when the secret looks like a 16-character App Password (Gmail / Yahoo). */
function mail_app_password_ok(string $plain, string $provider = 'gmail'): bool
{
    $n = mail_normalize_secret($plain, $provider);
    return (bool) preg_match('/^[a-z0-9]{16}$/i', $n);
}

/** @deprecated Prefer mail_app_password_ok() */
function mail_gmail_app_password_ok(string $plain): bool
{
    return mail_app_password_ok($plain, 'gmail');
}

/**
 * SMTP/POP/IMAP values for a provider.
 * Known providers always use the preset (so picking Gmail cannot keep Hostinger hosts).
 * Custom keeps the posted/stored overrides.
 *
 * @return array{smtp_host:string,smtp_port:int,smtp_secure:string,pop_host:string,pop_port:int,imap_host:string,imap_port:int}
 */
function mail_provider_endpoints(string $provider, array $override = []): array
{
    $presets = mail_provider_presets();
    if (!isset($presets[$provider])) {
        $provider = 'hostinger';
    }
    $preset = $presets[$provider];
    if ($provider === 'custom') {
        $secure = (string) ($override['smtp_secure'] ?? $preset['smtp_secure']);
        if (!in_array($secure, ['ssl', 'tls', 'none'], true)) {
            $secure = (string) $preset['smtp_secure'];
        }
        return [
            'smtp_host' => trim((string) ($override['smtp_host'] ?? $preset['smtp_host'])),
            'smtp_port' => (int) ($override['smtp_port'] ?? $preset['smtp_port']) ?: (int) $preset['smtp_port'],
            'smtp_secure' => $secure,
            'pop_host' => trim((string) ($override['pop_host'] ?? $preset['pop_host'])),
            'pop_port' => (int) ($override['pop_port'] ?? $preset['pop_port']) ?: (int) $preset['pop_port'],
            'imap_host' => trim((string) ($override['imap_host'] ?? $preset['imap_host'])),
            'imap_port' => (int) ($override['imap_port'] ?? $preset['imap_port']) ?: (int) $preset['imap_port'],
        ];
    }
    return [
        'smtp_host' => (string) $preset['smtp_host'],
        'smtp_port' => (int) $preset['smtp_port'],
        'smtp_secure' => (string) $preset['smtp_secure'],
        'pop_host' => (string) $preset['pop_host'],
        'pop_port' => (int) $preset['pop_port'],
        'imap_host' => (string) $preset['imap_host'],
        'imap_port' => (int) $preset['imap_port'],
    ];
}

function render_password_toggle_field(string $id, string $name, string $placeholder = '', string $value = ''): void
{
    ?>
    <div class="pw-field">
      <input id="<?= h($id) ?>" name="<?= h($name) ?>" type="password" autocomplete="new-password" placeholder="<?= h($placeholder) ?>" value="<?= h($value) ?>">
      <button class="pw-toggle" type="button" data-toggle-password aria-label="Show password" title="Show password" aria-pressed="false">
        <span data-eye><?= icon('eye', 16) ?></span>
        <span data-eye-off hidden><?= icon('eye-off', 16) ?></span>
      </button>
    </div>
    <?php
}

/**
 * Key for company mailbox passwords stored in the database. New values use FOLIO_MAIL_SECRET (marked v2:).
 * Rows saved before that keep opening with the old built-in key, used for reading only, until they are re-saved.
 */
function mail_secret_key(bool $legacy = false): string
{
    $env = (string) (mail_config()['secret'] ?? '');
    if (!$legacy && strlen($env) >= 16) {
        return hash('sha256', $env, true);
    }
    return hash('sha256', 'vellisys-hostinger-mail-2026', true);
}

function mail_encrypt_secret(string $plain, ?string $provider = null): string
{
    $plain = mail_normalize_secret($plain, $provider);
    if ($plain === '') {
        return '';
    }
    $strong = mail_secret_key() !== mail_secret_key(true);
    $iv = random_bytes(16);
    $raw = openssl_encrypt($plain, 'AES-256-CBC', mail_secret_key(), OPENSSL_RAW_DATA, $iv);
    return $raw === false ? '' : ($strong ? 'v2:' : '') . base64_encode($iv . $raw);
}

function mail_decrypt_secret(string $stored, ?string $provider = null): string
{
    if ($stored === '') {
        return '';
    }
    $legacyKey = true;
    if (str_starts_with($stored, 'v2:')) {
        $legacyKey = false;
        $stored = substr($stored, 3);
    }
    $bin = base64_decode($stored, true);
    if ($bin === false || strlen($bin) < 17) {
        // Legacy plaintext (should be rare).
        return mail_normalize_secret($stored, $provider);
    }
    $key = mail_secret_key($legacyKey);
    $iv = substr($bin, 0, 16);
    $raw = substr($bin, 16);
    $plain = openssl_decrypt($raw, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
    if ($plain === false) {
        return '';
    }
    return mail_normalize_secret($plain, $provider);
}

/**
 * System SMTP for Create Account OTPs.
 * Uses FOLIO_OTP_SMTP_* when set, otherwise the app system mailbox in
 * config/mail.php (FOLIO_SMTP_*). Delivers with deliver_mail only - not the
 * Vellisys letter queue, and not Google Gmail OTP.
 *
 * @return array{host:string,port:int,secure:string,username:string,password:string,from_email:string,from_name:string,provider?:string}|null
 */
function system_otp_mail_account(): ?array
{
    $otpUser = strtolower(trim((string) (getenv('FOLIO_OTP_SMTP_USER') ?: '')));
    $otpPass = (string) (getenv('FOLIO_OTP_SMTP_PASS') ?: '');
    if ($otpUser !== '' && $otpPass !== '' && filter_var($otpUser, FILTER_VALIDATE_EMAIL)) {
        $c = mail_config();
        $host = trim((string) (getenv('FOLIO_OTP_SMTP_HOST') ?: ''));
        $port = (int) (getenv('FOLIO_OTP_SMTP_PORT') ?: 0);
        $secure = strtolower(trim((string) (getenv('FOLIO_OTP_SMTP_SECURE') ?: '')));
        $from = strtolower(trim((string) (getenv('FOLIO_OTP_SMTP_FROM') ?: '')));
        $fromName = trim((string) (getenv('FOLIO_OTP_SMTP_FROM_NAME') ?: '')) ?: 'Vellisys';
        return [
            'host' => $host !== '' ? $host : (string) ($c['host'] ?? 'smtp.hostinger.com'),
            'port' => $port > 0 ? $port : (int) ($c['port'] ?? 465),
            'secure' => $secure !== '' ? $secure : (string) ($c['secure'] ?? 'ssl'),
            'username' => $otpUser,
            'password' => $otpPass,
            'from_email' => ($from !== '' && filter_var($from, FILTER_VALIDATE_EMAIL)) ? $from : $otpUser,
            'from_name' => $fromName,
            'provider' => 'system',
        ];
    }

    $account = platform_mail_account();
    $user = strtolower(trim((string) ($account['username'] ?? '')));
    $pass = trim((string) ($account['password'] ?? ''));
    $host = trim((string) ($account['host'] ?? ''));
    if ($user === '' || $pass === '' || $host === '' || !filter_var($user, FILTER_VALIDATE_EMAIL)) {
        return null;
    }
    $account['from_name'] = trim((string) ($account['from_name'] ?? '')) ?: 'Vellisys';
    $account['provider'] = 'system';
    return $account;
}

function system_otp_mail_configured(): bool
{
    return system_otp_mail_account() !== null;
}

/** @deprecated Use system_otp_mail_account() - OTP no longer uses Google. */
function google_otp_mail_account(): ?array
{
    return system_otp_mail_account();
}

/** @deprecated Use system_otp_mail_configured(). */
function google_otp_mail_configured(): bool
{
    return system_otp_mail_configured();
}

function platform_mail_account(): array
{
    $c = mail_config();
    $fromName = trim((string) ($c['from_name'] ?? ''));
    if ($fromName === '' || strcasecmp($fromName, 'Vellisys') === 0) {
        $fromName = product_from_name();
    }
    return [
        'host' => (string) $c['host'],
        'port' => (int) $c['port'],
        'secure' => (string) $c['secure'],
        'username' => (string) $c['username'],
        'password' => (string) $c['password'],
        'from_email' => (string) $c['from_email'],
        'from_name' => $fromName,
    ];
}

function company_mail_account(array $company): ?array
{
    $email = trim((string) ($company['mail_email'] ?? ''));
    $provider = (string) ($company['mail_provider'] ?? 'hostinger');
    $pass = mail_decrypt_secret((string) ($company['mail_password'] ?? ''), $provider);
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $pass === '') {
        return null;
    }
    $ends = mail_provider_endpoints($provider, [
        'smtp_host' => (string) ($company['smtp_host'] ?? ''),
        'smtp_port' => (int) ($company['smtp_port'] ?? 0),
        'smtp_secure' => (string) ($company['smtp_secure'] ?? ''),
        'pop_host' => (string) ($company['pop_host'] ?? ''),
        'pop_port' => (int) ($company['pop_port'] ?? 0),
        'imap_host' => (string) ($company['imap_host'] ?? ''),
        'imap_port' => (int) ($company['imap_port'] ?? 0),
    ]);
    $host = trim((string) $ends['smtp_host']);
    if ($host === '') {
        return null;
    }
    $name = trim((string) ($company['mail_from_name'] ?? '')) ?: (string) ($company['name'] ?? 'Vellisys desk');
    return [
        'host' => $host,
        'port' => (int) $ends['smtp_port'],
        'secure' => (string) $ends['smtp_secure'],
        'username' => $email,
        'password' => $pass,
        'from_email' => $email,
        'from_name' => $name,
        'provider' => $provider,
    ];
}

function smtp_tls_crypto_method(): int
{
    $method = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
    if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
        $method |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
    }
    return $method;
}

function smtp_is_gmail_account(array $account): bool
{
    $provider = strtolower((string) ($account['provider'] ?? ''));
    $host = strtolower(trim((string) ($account['host'] ?? '')));
    $user = strtolower(trim((string) ($account['username'] ?? $account['from_email'] ?? '')));
    return $provider === 'gmail'
        || str_contains($host, 'gmail')
        || str_ends_with($user, '@gmail.com')
        || str_ends_with($user, '@googlemail.com');
}

/** Transport errors that often mean port 587 is blocked - try Gmail SSL 465. */
function smtp_error_looks_like_transport(string $error): bool
{
    $e = strtolower($error);
    return str_contains($e, 'could not reach')
        || str_contains($e, 'starttls failed')
        || str_contains($e, 'connection')
        || str_contains($e, 'timed out')
        || str_contains($e, 'ssl')
        || str_contains($e, 'tls');
}

/**
 * Send via SMTP. Gmail retries on smtp.gmail.com:465 SSL when STARTTLS/587 fails
 * (common on locked-down hosts).
 */
function smtp_send(array $account, string $to, string $subject, string $html, string $text, string $replyTo = '', array $inlines = []): array
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && empty($GLOBALS['folio_mail_after'])) {
        return ['ok' => false, 'error' => 'Mail is not sent during page load.'];
    }
    static $sent = 0;
    $budget = max(2, (int) ($GLOBALS['folio_mail_budget'] ?? 8));
    if ($sent >= $budget) {
        return ['ok' => false, 'error' => 'Mail deferred so the site stays fast.'];
    }
    $sent++;

    $result = smtp_send_once($account, $to, $subject, $html, $text, $replyTo, $inlines);
    if (!empty($result['ok'])) {
        return $result;
    }
    if (!smtp_is_gmail_account($account)) {
        return $result;
    }
    $port = (int) ($account['port'] ?? 587);
    $secure = strtolower((string) ($account['secure'] ?? 'tls'));
    $err = (string) ($result['error'] ?? '');
    // Already on 465, or auth failed (password problem) - do not retry.
    if ($port === 465 && $secure === 'ssl') {
        return $result;
    }
    if (str_contains(strtolower($err), 'sign-in') || str_contains(strtolower($err), 'app password')) {
        return $result;
    }
    if (!smtp_error_looks_like_transport($err) && $err !== '') {
        // Still try 465 once for opaque transport failures on 587.
        if (!str_contains(strtolower($err), 'could not') && !str_contains(strtolower($err), 'starttls')) {
            // Auth and RCPT errors should not flip ports.
            if (preg_match('/\b(550|551|552|553|554|535|534)\b/', $err)) {
                return $result;
            }
        }
    }
    $fallback = $account;
    $fallback['host'] = 'smtp.gmail.com';
    $fallback['port'] = 465;
    $fallback['secure'] = 'ssl';
    $retry = smtp_send_once($fallback, $to, $subject, $html, $text, $replyTo, $inlines);
    if (!empty($retry['ok'])) {
        $retry['via'] = 'smtp.gmail.com:465';
        return $retry;
    }
    // Prefer the more specific auth error if the fallback also failed auth.
    return $retry;
}

function smtp_send_once(array $account, string $to, string $subject, string $html, string $text, string $replyTo = '', array $inlines = []): array
{
    $host = trim((string) ($account['host'] ?? ''));
    $port = (int) ($account['port'] ?? 465);
    $secure = (string) ($account['secure'] ?? 'ssl');
    $user = (string) ($account['username'] ?? '');
    $pass = (string) ($account['password'] ?? '');
    $from = (string) ($account['from_email'] ?? $user);
    $fromName = (string) ($account['from_name'] ?? product_from_name());
    if ($host === '' || $user === '' || $pass === '' || !filter_var($to, FILTER_VALIDATE_EMAIL) || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Mailbox is not fully configured.'];
    }

    $timeout = 18;
    $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $ctx = stream_context_create([
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'SNI_enabled' => true,
            'peer_name' => $host,
            'crypto_method' => smtp_tls_crypto_method(),
        ],
    ]);
    $fp = @stream_socket_client($remote, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        return ['ok' => false, 'error' => 'Could not reach ' . $host . ':' . $port . ($errstr ? ' (' . $errstr . ')' : '') . '.'];
    }
    stream_set_timeout($fp, $timeout);

    $read = static function () use ($fp): string {
        $data = '';
        while (!feof($fp)) {
            $line = fgets($fp, 8192);
            if ($line === false) {
                break;
            }
            $data .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }
        return $data;
    };
    $cmd = static function (string $line) use ($fp, $read): string {
        fwrite($fp, $line . "\r\n");
        return $read();
    };
    $expect = static function (string $resp, array $ok) use ($fp): ?string {
        $code = (int) substr($resp, 0, 3);
        if (!in_array($code, $ok, true)) {
            fclose($fp);
            $msg = trim(preg_replace('/^\d{3}[\s-]+/m', '', $resp) ?? $resp);
            $msg = $msg !== '' ? $msg : 'SMTP rejected the command.';
            return $msg;
        }
        return null;
    };

    $fromDomain = strtolower((string) substr(strrchr($from, '@') ?: '@vellisys.com', 1));
    $hello = preg_replace('/[^A-Za-z0-9.-]/', '', $fromDomain) ?: 'vellisys.com';
    if ($hello === 'localhost' || str_starts_with($hello, '127.') || str_contains($hello, ':')) {
        $hello = 'vellisys.com';
    }
    $err = $expect($read(), [220]);
    if ($err) {
        return ['ok' => false, 'error' => $err];
    }
    $ehlo = $cmd('EHLO ' . $hello);
    $err = $expect($ehlo, [250]);
    if ($err) {
        return ['ok' => false, 'error' => $err];
    }
    if ($secure === 'tls') {
        $err = $expect($cmd('STARTTLS'), [220]);
        if ($err) {
            return ['ok' => false, 'error' => $err];
        }
        $crypto = stream_socket_enable_crypto($fp, true, smtp_tls_crypto_method());
        if ($crypto !== true) {
            fclose($fp);
            return ['ok' => false, 'error' => 'STARTTLS failed on ' . $host . '.'];
        }
        $err = $expect($cmd('EHLO ' . $hello), [250]);
        if ($err) {
            return ['ok' => false, 'error' => $err];
        }
    }

    $err = $expect($cmd('AUTH LOGIN'), [334]);
    if ($err) {
        return ['ok' => false, 'error' => $err];
    }
    $err = $expect($cmd(base64_encode($user)), [334]);
    if ($err) {
        return ['ok' => false, 'error' => $err];
    }
    $err = $expect($cmd(base64_encode($pass)), [235]);
    if ($err) {
        $provider = strtolower((string) ($account['provider'] ?? ''));
        if ($provider === 'gmail' || str_contains(strtolower($host), 'gmail') || smtp_is_gmail_account($account)) {
            return ['ok' => false, 'error' => 'Gmail sign-in failed. Use a 16-character App Password (Google Account → Security → 2-Step Verification → App passwords), not the normal Gmail password. Workspace admins must allow App Passwords.'];
        }
        if ($provider === 'yahoo' || str_contains(strtolower($host), 'yahoo') || str_ends_with(strtolower($user), '@yahoo.com') || str_ends_with(strtolower($user), '@ymail.com') || str_ends_with(strtolower($user), '@yahoo.co.uk')) {
            return ['ok' => false, 'error' => 'Yahoo sign-in failed. Use a 16-character App Password from Yahoo Account Security → Generate app password, not the normal Yahoo login password.'];
        }
        if ($provider === 'titan' || str_contains(strtolower($host), 'titan')) {
            return ['ok' => false, 'error' => 'Titan sign-in failed. Use the exact mailbox password from the Titan / email panel for this address.'];
        }
        if ($provider === 'hostinger' || str_contains(strtolower($host), 'hostinger')) {
            return ['ok' => false, 'error' => 'Hostinger sign-in failed. Use the exact mailbox password from hPanel for this address.'];
        }
        return ['ok' => false, 'error' => 'Sign-in to the mailbox failed. Check the email and password.'];
    }

    $err = $expect($cmd('MAIL FROM:<' . $from . '>'), [250]);
    if ($err) {
        return ['ok' => false, 'error' => $err];
    }
    $err = $expect($cmd('RCPT TO:<' . $to . '>'), [250, 251]);
    if ($err) {
        return ['ok' => false, 'error' => $err];
    }
    $err = $expect($cmd('DATA'), [354]);
    if ($err) {
        return ['ok' => false, 'error' => $err];
    }

    $payload = smtp_build_message($from, $fromName, $to, $subject, $html, $text, $replyTo, $inlines);
    $wired = preg_replace('/^\./m', '..', $payload) ?? $payload;
    fwrite($fp, $wired . "\r\n.\r\n");
    $err = $expect($read(), [250]);
    if ($err) {
        return ['ok' => false, 'error' => $err];
    }
    $cmd('QUIT');
    fclose($fp);
    return ['ok' => true, 'error' => '', 'from' => $from];
}

function smtp_build_message(string $from, string $fromName, string $to, string $subject, string $html, string $text, string $replyTo = '', array $inlines = []): string
{
    $altBoundary = 'vellisys-alt-' . bin2hex(random_bytes(6));
    $relBoundary = 'vellisys-rel-' . bin2hex(random_bytes(6));
    $enc = static function (string $s): string {
        $s = str_replace(["\r", "\n"], ['', ''], $s);
        if (preg_match('/[^\x20-\x7E]/', $s)) {
            return '=?UTF-8?B?' . base64_encode($s) . '?=';
        }
        return $s;
    };
    $fromHeader = sprintf('%s <%s>', $enc($fromName), $from);
    $reply = $replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL) ? $replyTo : $from;
    $plain = $text !== '' ? $text : trim(html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8'));
    $fromDomain = strtolower((string) substr(strrchr($from, '@') ?: '@vellisys.com', 1)) ?: 'vellisys.com';
    $messageId = '<vellisys.' . bin2hex(random_bytes(8)) . '.' . time() . '@' . $fromDomain . '>';
    $alt = '--' . $altBoundary . "\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($plain))
        . '--' . $altBoundary . "\r\n"
        . "Content-Type: text/html; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($html))
        . '--' . $altBoundary . "--\r\n";

    $usable = [];
    foreach ($inlines as $img) {
        $path = (string) ($img['path'] ?? '');
        $cid = (string) ($img['cid'] ?? '');
        if ($cid === '' || $path === '' || !is_file($path)) {
            continue;
        }
        $usable[] = $img + ['path' => $path, 'cid' => $cid];
    }

    $headers = [
        'Date: ' . date('r'),
        'From: ' . $fromHeader,
        'To: ' . $to,
        'Reply-To: ' . $reply,
        'Message-ID: ' . $messageId,
        'Subject: ' . $enc($subject),
        'MIME-Version: 1.0',
        'Content-Language: en',
    ];
    if (!$usable) {
        $headers[] = 'Content-Type: multipart/alternative; boundary="' . $altBoundary . '"';
        $raw = implode("\r\n", $headers) . "\r\n\r\n" . $alt;
    } else {
        $headers[] = 'Content-Type: multipart/related; type="multipart/alternative"; boundary="' . $relBoundary . '"';
        $body = '--' . $relBoundary . "\r\n"
            . 'Content-Type: multipart/alternative; boundary="' . $altBoundary . '"' . "\r\n\r\n"
            . $alt;
        foreach ($usable as $img) {
            $bin = (string) file_get_contents((string) $img['path']);
            $name = preg_replace('/[^A-Za-z0-9._-]/', '', (string) ($img['name'] ?? 'logo.png')) ?: 'logo.png';
            $ext = strtolower(pathinfo((string) $img['path'], PATHINFO_EXTENSION));
            $mime = match ($ext) {
                'jpg', 'jpeg' => 'image/jpeg',
                'gif' => 'image/gif',
                'webp' => 'image/webp',
                default => 'image/png',
            };
            $body .= '--' . $relBoundary . "\r\n"
                . 'Content-Type: ' . $mime . '; name="' . $name . '"' . "\r\n"
                . "Content-Transfer-Encoding: base64\r\n"
                . 'Content-ID: <' . $img['cid'] . '>' . "\r\n"
                . 'Content-Disposition: inline; filename="' . $name . '"' . "\r\n\r\n"
                . chunk_split(base64_encode($bin));
        }
        $body .= '--' . $relBoundary . "--\r\n";
        $raw = implode("\r\n", $headers) . "\r\n\r\n" . $body;
    }
    return str_replace("\n", "\r\n", str_replace("\r\n", "\n", $raw));
}

function platform_imap_account(): ?array
{
    $c = mail_config();
    $user = trim((string) ($c['username'] ?? ''));
    $pass = (string) ($c['password'] ?? '');
    $host = trim((string) ($c['imap_host'] ?? 'imap.hostinger.com'));
    $port = (int) ($c['imap_port'] ?? 993);
    if ($user === '' || $pass === '' || $host === '') {
        return null;
    }
    return [
        'host' => $host,
        'port' => $port > 0 ? $port : 993,
        'username' => $user,
        'password' => $pass,
    ];
}

function mail_imap_append_inbox(array $account, string $rfc822): bool
{
    $host = trim((string) ($account['host'] ?? ''));
    $port = (int) ($account['port'] ?? 993);
    $user = (string) ($account['username'] ?? '');
    $pass = (string) ($account['password'] ?? '');
    $rfc822 = str_replace("\n", "\r\n", str_replace("\r\n", "\n", $rfc822));
    if ($host === '' || $user === '' || $pass === '' || $rfc822 === '') {
        return false;
    }
    $timeout = 12;
    $remote = 'ssl://' . $host . ':' . $port;
    $ctx = stream_context_create([
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'SNI_enabled' => true,
            'peer_name' => $host,
        ],
    ]);
    $fp = @stream_socket_client($remote, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        return false;
    }
    stream_set_timeout($fp, $timeout);
    $readLine = static function () use ($fp): ?string {
        $line = fgets($fp, 8192);
        return $line === false ? null : $line;
    };
    $readUntilTag = static function (string $tag) use ($fp, $readLine): string {
        $data = '';
        while (!feof($fp)) {
            $line = $readLine();
            if ($line === null) {
                break;
            }
            $data .= $line;
            if (str_starts_with($line, $tag . ' ') || str_starts_with($line, '+')) {
                break;
            }
        }
        return $data;
    };
    $greet = $readLine();
    if ($greet === null || !str_contains(strtoupper($greet), 'OK')) {
        fclose($fp);
        return false;
    }
    fwrite($fp, 'A1 LOGIN "' . str_replace(['\\', '"'], ['\\\\', '\\"'], $user) . '" "' . str_replace(['\\', '"'], ['\\\\', '\\"'], $pass) . "\"\r\n");
    $login = $readUntilTag('A1');
    if (!preg_match('/^A1 OK/im', $login)) {
        fclose($fp);
        return false;
    }
    $size = strlen($rfc822);
    fwrite($fp, 'A2 APPEND INBOX (\\Seen) {' . $size . "}\r\n");
    $cont = $readUntilTag('A2');
    if (!str_contains($cont, '+')) {
        fclose($fp);
        return false;
    }
    fwrite($fp, $rfc822);
    $done = $readUntilTag('A2');
    fwrite($fp, "A3 LOGOUT\r\n");
    fclose($fp);
    return (bool) preg_match('/^A2 OK/im', $done);
}

function mail_deliver_to_platform_inbox(string $from, string $fromName, string $to, string $subject, string $html, string $text, string $replyTo = '', array $inlines = []): bool
{
    $imap = platform_imap_account();
    if (!$imap) {
        return false;
    }
    try {
        $rfc822 = smtp_build_message($from, $fromName, $to, $subject, $html, $text, $replyTo, $inlines);
        return mail_imap_append_inbox($imap, $rfc822);
    } catch (Throwable $e) {
        error_log('Vellisys IMAP inbox: ' . $e->getMessage());
        return false;
    }
}
