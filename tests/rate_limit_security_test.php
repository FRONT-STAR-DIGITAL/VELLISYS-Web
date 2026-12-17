<?php
declare(strict_types=1);

/** Sign-in throttling, real client address behind the proxy, and security log lines. */
define('ROOT_PATH', dirname(__DIR__));
require ROOT_PATH . '/includes/helpers.php';

$fail = 0;
$check = static function (bool $ok, string $label) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $fail++;
    }
};
$ip = static function (string $remote, ?string $xff = null, ?string $real = null): string {
    $_SERVER['REMOTE_ADDR'] = $remote;
    unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_X_REAL_IP']);
    if ($xff !== null) {
        $_SERVER['HTTP_X_FORWARDED_FOR'] = $xff;
    }
    if ($real !== null) {
        $_SERVER['HTTP_X_REAL_IP'] = $real;
    }
    return folio_client_ip();
};

$check($ip('172.18.0.2', '41.210.1.5') === '41.210.1.5', 'behind proxy: forwarded address is used');
$check($ip('172.18.0.2', '6.6.6.6, 41.210.1.5') === '41.210.1.5', 'spoofed leading entry is ignored, proxy-appended entry wins');
$check($ip('172.18.0.2', '41.210.1.5, 10.0.0.4') === '41.210.1.5', 'private hops on the right are skipped');
$check($ip('172.18.0.2', null, '41.210.9.9') === '41.210.9.9', 'X-Real-IP used when there is no forwarded header');
$check($ip('172.18.0.2') === '172.18.0.2', 'no headers: falls back to the peer');
$check($ip('41.210.1.5', '6.6.6.6') === '41.210.1.5', 'direct public peer cannot spoof its address');
$check($ip('127.0.0.1', 'not-an-ip') === '127.0.0.1', 'garbage header is ignored');

/* Throttle behaviour with a temp rate directory. */
$_SERVER['REMOTE_ADDR'] = '41.210.1.5';
unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_X_REAL_IP']);
$a = 'rate-test-' . bin2hex(random_bytes(3)) . '@example.com';
$b = 'rate-test-' . bin2hex(random_bytes(3)) . '@example.com';
$check(!login_rate_blocked($a), 'fresh account is not blocked');
for ($i = 0; $i < 9; $i++) {
    login_rate_fail($a);
}
$check(!login_rate_blocked($a), 'nine wrong passwords are still allowed');
login_rate_fail($a);
$check(login_rate_blocked($a), 'tenth failure blocks that account from this address');
$check(!login_rate_blocked($b), 'a colleague on the same address is not locked out');
$_SERVER['REMOTE_ADDR'] = '41.210.7.7';
$check(!login_rate_blocked($a), 'the same account from another address is not blocked');
$_SERVER['REMOTE_ADDR'] = '41.210.1.5';
login_rate_clear($a);
$check(!login_rate_blocked($a), 'a successful sign-in clears the account counter');
$check(stripos(login_rate_message(), 'wait') !== false && !str_contains(login_rate_message(), '--'), 'message is friendly');
folio_ip_rate_clear('login-ip');
for ($i = 0; $i < 79; $i++) {
    login_rate_fail('someone' . $i . '@example.com');
}
$check(!login_rate_blocked($b), 'shared-office ceiling is generous (79 failures across accounts)');
login_rate_fail('x@example.com');
$check(login_rate_blocked($b), 'address-wide ceiling still stops floods');
folio_ip_rate_clear('login-ip');
foreach ([$a, $b] as $e) {
    folio_ip_rate_clear(folio_rate_bucket('login-a', $e));
}

/* security_log writes one clean line to the error log. */
$logFile = tempnam(sys_get_temp_dir(), 'sl');
ini_set('error_log', $logFile);
security_log('login_fail', "email=a@b.com\nINJECTED line");
$line = trim((string) file_get_contents($logFile));
$check(str_contains($line, 'VELLISYS_SECURITY event=login_fail') && !str_contains($line, "\nINJECTED"), 'security log line is single-line');
@unlink($logFile);

/* Wiring. */
$login = (string) file_get_contents(ROOT_PATH . '/login.php');
$check(str_contains($login, 'login_rate_blocked(') && str_contains($login, 'login_rate_fail(') && str_contains($login, 'login_rate_clear('), 'login uses the account+address throttle');
$check(!str_contains($login, "form_rate_blocked('login'"), 'old shared login bucket removed');
$account = (string) file_get_contents(ROOT_PATH . '/account.php');
$check(str_contains($account, "folio_rate_bucket('pw-user'"), 'password change is throttled');
$cron = (string) file_get_contents(ROOT_PATH . '/cron_sms.php');
$check(str_contains($cron, 'cron_bad_key') && str_contains($cron, 'HTTP_X_CRON_KEY'), 'cron logs bad keys and accepts a header key');
$ipn = (string) file_get_contents(ROOT_PATH . '/pesapal_ipn.php');
$check(!str_contains($ipn, 'login_rate') && !str_contains($ipn, 'form_rate_blocked'), 'IPN is not behind the sign-in throttle');

echo $fail === 0 ? "\nAll rate limit checks passed.\n" : "\n{$fail} check(s) FAILED.\n";
exit($fail === 0 ? 0 : 1);
