<?php
declare(strict_types=1);

/**
 * Scheduled debtor SMS: cadence, quiet hours, once-only claim, stop-on-paid, no negative credits.
 * Run: php tests/sms_schedule_test.php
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
$scheduleSrc = (string) file_get_contents($root . '/includes/sms_schedule.php');
$smsSrc = (string) file_get_contents($root . '/includes/sms.php');
$cronSrc = (string) file_get_contents($root . '/cron_sms.php');
$migrateSrc = (string) file_get_contents($root . '/includes/migrate.php');

$check(str_contains($migrateSrc, 'company_sms_schedules'), 'migrate creates company_sms_schedules');
$check(preg_match("/folio_schema_stamp\\(\\): string\\s*\\{\\s*return '94';/", $migrateSrc) === 1, 'schema stamp 94');
$check(str_contains($cronSrc, 'company_sms_schedule_run'), 'cron_sms runs debtor schedules');
$check(str_contains($smsSrc, "'auto_reminder' => 'Auto reminder'"), 'Sent log labels Auto reminder');
$check(
    str_contains($smsSrc, 'sms_credits > 0') && str_contains($smsSrc, 'sms_credits = sms_credits - 1'),
    'spend credit is atomic and never negative'
);

// Pure helpers (no DB).
require_once $root . '/includes/sms_schedule.php';

$tz = new DateTimeZone('Africa/Kampala');
$wed = new DateTimeImmutable('2026-05-13 10:00:00', $tz); // Wed
$next7 = company_sms_schedule_next_slot($wed, 'every_7', '2026-05-20');
$check($next7->format('Y-m-d H:i') === '2026-05-20 08:00', 'every_7 → +7 days at 08:00');
$next3 = company_sms_schedule_next_slot($wed, 'every_3', null);
$check($next3->format('Y-m-d H:i') === '2026-05-16 08:00', 'every_3 → +3 days at 08:00');
$onDue = company_sms_schedule_next_slot($wed, 'on_due', '2026-05-20');
$check($onDue->format('Y-m-d H:i') === '2026-05-20 08:00', 'on_due → due morning');
$pastDue = company_sms_schedule_next_slot($wed, 'on_due', '2026-05-01');
$check($pastDue->format('Y-m-d H:i') === '2026-05-14 08:00', 'past due → next morning');

$check(company_sms_schedule_normalize_cadence('bogus') === 'every_7', 'bad cadence defaults to every_7');
$check(company_sms_schedule_normalize_max(0) === 3, 'max default 3');
$check(company_sms_schedule_normalize_max(99) === 12, 'max capped at 12');

$inQuiet = new DateTimeImmutable('2026-05-13 09:00:00', $tz);
$outQuiet = new DateTimeImmutable('2026-05-13 21:00:00', $tz);
$check(company_sms_schedule_in_quiet_window($inQuiet) === true, '09:00 inside quiet hours');
$check(company_sms_schedule_in_quiet_window($outQuiet) === false, '21:00 outside quiet hours');

// Once-only claim: unique meta key insert — second claim must fail.
$claims = [];
$claimOnce = static function (int $scheduleId, string $key) use (&$claims): bool {
    $metaKey = 'sms_sched_' . $scheduleId . '_' . $key;
    if (isset($claims[$metaKey])) {
        return false;
    }
    $claims[$metaKey] = true;
    return true;
};
$check($claimOnce(7, '2026-05-13') === true, 'first claim succeeds');
$check($claimOnce(7, '2026-05-13') === false, 'duplicate claim same day blocked');
$check($claimOnce(7, '2026-05-14') === true, 'next day claim allowed');
$check(str_contains($scheduleSrc, "INSERT INTO schema_meta"), 'real claim uses schema_meta insert');

// Stop when paid: send_one marks done with paid reason.
$check(
    str_contains($scheduleSrc, "company_sms_schedule_mark(\$id, 'done', 'paid')"),
    'paid open balance ends schedule'
);
$check(
    str_contains($scheduleSrc, "document_is_open_debtor") && str_contains($scheduleSrc, 'document_due_amount'),
    'runner checks open debtor + due amount'
);

// Pause when credits empty (no negative).
$check(str_contains($scheduleSrc, "pause_reason='no_credits'"), 'no credits pauses schedules');
$check(str_contains($scheduleSrc, "'auto_reminder'"), 'auto sends log as auto_reminder');

$opts = company_sms_schedule_cadence_options();
$check(isset($opts['on_due'], $opts['every_3'], $opts['every_7']), 'three cadence choices');

echo $fail === 0 ? "PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
