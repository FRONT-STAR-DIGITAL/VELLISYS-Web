<?php
declare(strict_types=1);

/**
 * Daily EgoSMS expiry reminders (soon ≤2 days + expired once).
 *
 * Auth: ?key=… matching FOLIO_CRON_SMS_SECRET (or egosms_cron_secret in platform settings).
 * Example Dokploy cron (once daily, Kampala morning):
 *   curl -fsS "https://YOUR_HOST/cron_sms.php?key=$FOLIO_CRON_SMS_SECRET"
 */
require __DIR__ . '/includes/bootstrap.php';

header('Content-Type: text/plain; charset=utf-8');

$key = (string) ($_GET['key'] ?? $_POST['key'] ?? '');
if (!function_exists('sms_cron_authorized') || !sms_cron_authorized($key)) {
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
