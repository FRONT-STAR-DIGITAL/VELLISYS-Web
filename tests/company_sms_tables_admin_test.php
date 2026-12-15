<?php
declare(strict_types=1);

/**
 * Waiting/Sent tables, edit waiting schedule helpers, admin SMS View + analytics page.
 * Run: php tests/company_sms_tables_admin_test.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$fail = 0;
$check = static function (bool $ok, string $label) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $fail++;
    }
};

$root = dirname(__DIR__);
$formSrc = (string) file_get_contents($root . '/company_sms.php');
$scheduleSrc = (string) file_get_contents($root . '/includes/sms_schedule.php');
$smsSrc = (string) file_get_contents($root . '/includes/sms.php');
$adminSrc = (string) file_get_contents($root . '/admin_sms.php');
$statsSrc = (string) file_get_contents($root . '/admin_sms_stats.php');
$cssSrc = (string) file_get_contents($root . '/assets/css/app.css');
$cronSrc = (string) file_get_contents($root . '/cron_sms.php');

// Company Send SMS: real tables + View / Edit / Cancel.
$check(str_contains($formSrc, 'class="grid sms-history-table"'), 'Waiting/Sent use sms-history-table');
$check(str_contains($formSrc, '<th>Send at</th>'), 'Waiting has Send at column');
$check(str_contains($formSrc, '<th>Actions</th>'), 'tables have Actions column');
$check(str_contains($formSrc, 'data-sms-sched-view'), 'Waiting View button');
$check(str_contains($formSrc, 'data-sms-sched-edit'), 'Waiting Edit button');
$check(str_contains($formSrc, 'edit_sms_schedule'), 'edit schedule POST action');
$check(str_contains($formSrc, 'cancel_sms_schedule'), 'Cancel still wired');
$check(str_contains($formSrc, 'data-sms-hist-view'), 'Sent/Failed View button');
$check(str_contains($formSrc, 'id="sms-edit-modal"'), 'Edit modal present');
$check(str_contains($formSrc, 'id="sms-detail-modal"'), 'Detail/View modal present');
$check(str_contains($formSrc, 'company_sms_schedule_lazy_run'), 'lazy run on Send SMS load');
$check(str_contains($formSrc, 'hourly check'), 'Waiting hint explains hourly check');
$check(!str_contains($formSrc, '—') && !str_contains($formSrc, '–'), 'Send SMS has no em/en dashes');
$check(str_contains($scheduleSrc, 'function company_sms_schedule_update_waiting'), 'update_waiting helper');
$check(str_contains($scheduleSrc, 'Send time must be in the future'), 'edit validates future send time');

// Admin SMS log View.
$check(str_contains($adminSrc, 'data-admin-sms-view'), 'admin log View button');
$check(str_contains($adminSrc, 'data-credits'), 'admin View includes credits field');
$check(str_contains($adminSrc, 'Provider response'), 'admin View shows provider response copy');
$check(str_contains($adminSrc, 'SMS analytics'), 'SMS analytics button near balance');
$check(str_contains($adminSrc, 'admin_sms_stats.php'), 'analytics link target');
$check(!str_contains($adminSrc, '—') && !str_contains($adminSrc, '–'), 'admin SMS has no em/en dashes');

// Analytics page.
$check(is_file($root . '/admin_sms_stats.php'), 'admin_sms_stats.php exists');
$check(str_contains($statsSrc, 'sms_admin_daily_stats'), 'stats page calls daily helper');
$check(str_contains($statsSrc, 'name="from"'), 'from date filter');
$check(str_contains($statsSrc, 'name="to"'), 'to date filter');
$check(str_contains($statsSrc, 'name="company_id"'), 'optional company filter');
$check(str_contains($statsSrc, 'Daily table'), 'daily table section');
$check(str_contains($statsSrc, 'sms-stats-chart'), 'simple chart markup');
$check(str_contains($smsSrc, 'function sms_admin_daily_stats'), 'sms_admin_daily_stats helper');
$check(str_contains($smsSrc, 'FROM company_sms_log'), 'analytics includes desk company_sms_log');
$check(str_contains($smsSrc, 'FROM sms_log'), 'analytics includes platform sms_log');
$check(!str_contains($statsSrc, '—') && !str_contains($statsSrc, '–'), 'analytics has no em/en dashes');

// Shared CSS for tables + modals (admin + desk).
$check(str_contains($cssSrc, '.sms-history-table-wrap'), 'history table wrap CSS');
$check(str_contains($cssSrc, '.sms-log-modal'), 'shared modal CSS in app.css');
$check(str_contains($cssSrc, '.sms-stats-chart'), 'stats chart CSS');

// Timing: hourly cron + lazy ~10 min.
$check(str_contains($cronSrc, 'hourly recommended'), 'cron docs recommend hourly');
$check(str_contains($cronSrc, 'company_sms_schedule_run'), 'cron runs debtor schedules');
$check(str_contains($scheduleSrc, '($now - $last) < 600'), 'lazy run throttled to ~10 minutes');
$check(str_contains($scheduleSrc, 'next_run_at <= ?'), 'due when next_run_at is past');

require_once $root . '/includes/sms.php';
$check(function_exists('sms_admin_daily_stats'), 'sms_admin_daily_stats loadable');
$empty = sms_admin_daily_stats('not-a-date', '2026-12-01');
$check(($empty['total'] ?? -1) === 0 && ($empty['days'] ?? null) === [], 'bad dates → empty stats');
$swapped = sms_admin_daily_stats('2026-12-10', '2026-12-01');
$check(($swapped['total'] ?? -1) === 0, 'swapped dates still return structure (DB may be empty)');
$check(isset($swapped['sent'], $swapped['failed'], $swapped['days']), 'stats keys present');

require_once $root . '/includes/sms_schedule.php';
$check(function_exists('company_sms_schedule_update_waiting'), 'update_waiting loadable');

echo $fail === 0 ? "PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
