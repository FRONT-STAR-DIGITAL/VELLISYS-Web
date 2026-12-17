<?php
declare(strict_types=1);

/**
 * Daily EgoSMS expiry reminders + debtor auto SMS schedules.
 *
 * Auth: ?key=… matching FOLIO_CRON_SMS_SECRET (or egosms_cron_secret in platform settings).
 * Host cron (hourly recommended for auto reminders; quiet hours 08:00-20:00 desk TZ):
 *   curl -fsS "https://YOUR_HOST/cron_sms.php?key=$FOLIO_CRON_SMS_SECRET"
 * Secret stays in the host env / Dokploy - do not paste it into chat.
 */
require __DIR__ . '/includes/bootstrap.php';

header('Content-Type: text/plain; charset=utf-8');

$key = (string) ($_SERVER['HTTP_X_CRON_KEY'] ?? $_GET['key'] ?? $_POST['key'] ?? '');
if (!function_exists('sms_cron_authorized') || !sms_cron_authorized($key)) {
    security_log('cron_bad_key', 'script=cron_sms');
    http_response_code(403);
    echo "forbidden\n";
    exit;
}

if (!function_exists('sms_run_expiry_cron')) {
    http_response_code(500);
    echo "sms module missing\n";
    exit;
}

$stats = sms_run_expiry_cron();
echo 'ok checked=' . (int) $stats['checked']
    . ' soon=' . (int) $stats['soon']
    . ' expired=' . (int) $stats['expired']
    . ' skipped=' . (int) $stats['skipped']
    . ' failed=' . (int) $stats['failed']
    . "\n";

if (function_exists('company_sms_schedule_run')) {
    $sched = company_sms_schedule_run();
    echo 'debtor_sms checked=' . (int) $sched['checked']
        . ' sent=' . (int) $sched['sent']
        . ' skipped=' . (int) $sched['skipped']
        . ' paused=' . (int) $sched['paused']
        . ' done=' . (int) $sched['done']
        . "\n";
}
