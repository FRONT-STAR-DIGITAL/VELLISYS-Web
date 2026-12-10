<?php
declare(strict_types=1);

/**
 * Account-expired SMS: both variants fit one SMS, and each expiry is sent once.
 * Run: php tests/sms_expired_notice_test.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function company_is_testing(?array $company = null): bool
{
    return $company ? !empty($company['testing_mode']) : false;
}

require __DIR__ . '/../includes/sms.php';

$fail = 0;
$check = static function (bool $ok, string $label) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $fail++;
    }
};

$phone = COMPANY_SMS_MM_PHONE;

$names = ['Acme', 'Kampala Hardware & General Supplies Ltd', str_repeat('Very Long Company Name ', 8), ''];
foreach (['expired_testing', 'expired_paid'] as $kind) {
    foreach ($names as $name) {
        $msg = sms_expired_message($kind, $name, $phone);
        $len = mb_strlen($msg);
        $check($len <= 160, "$kind len=$len name=" . mb_substr($name, 0, 20));
        $check(str_contains($msg, '0779971024'), "$kind has contact line");
    }
}
$check(str_contains(sms_expired_message('expired_testing', 'Acme', $phone), 'testing account'), 'testing variant says testing');
$check(str_contains(sms_expired_message('expired_paid', 'Acme', $phone), 'subscription'), 'paid variant says subscription');
echo '  testing: ' . sms_expired_message('expired_testing', 'Acme Traders', $phone) . "\n";
echo '  paid:    ' . sms_expired_message('expired_paid', 'Acme Traders', $phone) . "\n";

$testing = ['testing_mode' => 1, 'testing_expires_at' => '2026-12-10 18:00:00'];
$paid = ['testing_mode' => 0, 'expires_at' => '2026-12-10'];
$check(sms_expired_kind($testing) === 'expired_testing', 'testing desk -> testing kind');
$check(sms_expired_kind($paid) === 'expired_paid', 'paid desk -> paid kind');

// Once-only: simulate the companies row through send, repeat checks, renewal and a failed send.
$now = strtotime('2026-12-11 09:00:00');
$row = ['for' => null, 'sent' => null, 'tried' => null];
$attempt = static function (array $company, bool $deliver) use (&$row, $now): bool {
    $key = sms_expired_key($company);
    if (!sms_expired_should_send($key, $row['for'], $row['sent'], $row['tried'], $now)) {
        return false;
    }
    $row = ['for' => $key, 'sent' => $deliver ? date('Y-m-d H:i:s', $now) : null, 'tried' => date('Y-m-d H:i:s', $now)];
    return true;
};
$check($attempt($paid, true) === true, 'first detection sends');
$check($attempt($paid, true) === false, 'second detection does not resend');
$check($attempt($paid, true) === false, 'cron after lazy check does not resend');
$renewed = ['testing_mode' => 0, 'expires_at' => '2027-01-10'];
$check($attempt($renewed, true) === true, 'renewed then expired again sends once more');
$check($attempt($renewed, true) === false, '... and only once');
$extended = ['testing_mode' => 1, 'testing_expires_at' => '2026-12-12 18:00:00'];
$row = ['for' => null, 'sent' => null, 'tried' => null];
$check($attempt($extended, false) === true, 'failed send is attempted');
$check(sms_expired_should_send(sms_expired_key($extended), $row['for'], $row['sent'], $row['tried'], $now + 600) === false, 'failed send waits before retry');
$check(sms_expired_should_send(sms_expired_key($extended), $row['for'], $row['sent'], $row['tried'], $now + SMS_EXPIRED_RETRY_SECONDS) === true, 'failed send retries after cool-down');
$check(sms_expired_key(['testing_mode' => 0, 'expires_at' => '']) === '', 'no expiry date -> no send');
$check(sms_expired_too_old(['testing_mode' => 0, 'expires_at' => '2026-09-01'], $now) === true, 'long-lapsed desk skipped');
$check(sms_expired_too_old($paid, $now) === false, 'fresh expiry not skipped');

echo $fail === 0 ? "PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
