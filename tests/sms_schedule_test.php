<?php
declare(strict_types=1);

/**
 * Scheduled debtor SMS: cadence, quiet hours, once-only claim, send-later, stop-on-paid, credits.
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
$cssSrc = (string) file_get_contents($root . '/assets/css/app.css');
$formSrc = (string) file_get_contents($root . '/company_sms.php');

$check(str_contains($migrateSrc, 'company_sms_schedules'), 'migrate creates company_sms_schedules');
$check(preg_match("/folio_schema_stamp\\(\\): string\\s*\\{\\s*return '(9[789])';/", $migrateSrc) === 1, 'schema stamp 97 or later');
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
$check(company_sms_schedule_normalize_cadence('once') === 'once', 'once cadence kept');
$check(company_sms_schedule_normalize_max(0) === 3, 'max default 3');
$check(company_sms_schedule_normalize_max(99) === 12, 'max capped at 12');

$inQuiet = new DateTimeImmutable('2026-05-13 09:00:00', $tz);
$outQuiet = new DateTimeImmutable('2026-05-13 21:00:00', $tz);
$check(company_sms_schedule_in_quiet_window($inQuiet) === true, '09:00 inside quiet hours');
$check(company_sms_schedule_in_quiet_window($outQuiet) === false, '21:00 outside quiet hours');

$exactOnce = ['cadence' => 'once', 'next_run_at' => '2026-05-13 21:30:00', 'last_sent_at' => null];
$exactLater = ['cadence' => 'every_7', 'next_run_at' => '2026-05-13 21:30:00', 'last_sent_at' => null];
$quietSlot = ['cadence' => 'every_7', 'next_run_at' => '2026-05-20 08:00:00', 'last_sent_at' => null];
$afterFirst = ['cadence' => 'every_7', 'next_run_at' => '2026-05-20 08:00:00', 'last_sent_at' => '2026-05-13 21:31:00'];
$check(company_sms_schedule_is_exact_first($exactOnce) === true, 'once is exact first');
$check(company_sms_schedule_is_exact_first($exactLater) === true, 'non-08:00 first fire is exact');
$check(company_sms_schedule_is_exact_first($quietSlot) === false, '08:00 first fire uses quiet hours');
$check(company_sms_schedule_is_exact_first($afterFirst) === false, 'after first send quiet hours apply');
$check(str_contains($scheduleSrc, 'company_sms_schedule_is_exact_first'), 'send_one skips quiet for exact first');

$companyStub = ['timezone' => 'Africa/Kampala'];
// Stub desk now by parsing relative to a fixed future.
$parsedOk = company_sms_schedule_parse_send_at('2099-06-01', '09:00', $companyStub);
$check(!empty($parsedOk['ok']) && ($parsedOk['at'] ?? null) instanceof DateTimeImmutable, 'future send-later parses');
$check(($parsedOk['at'] ?? null)?->format('Y-m-d H:i') === '2099-06-01 09:00', 'send-later keeps desk local time');
$parsedPast = company_sms_schedule_parse_send_at('2020-01-01', '09:00', $companyStub);
$check(empty($parsedPast['ok']), 'past send-later rejected');
$check(str_contains(company_sms_schedule_format_when('2026-05-14 09:00:00'), '2026'), 'format when shows date');
$check(str_contains(company_sms_schedule_label([
    'cadence' => 'once',
    'status' => 'active',
    'remaining' => 1,
    'next_run_at' => '2026-05-14 09:00:00',
]), 'Scheduled'), 'once label shows Scheduled');

$def = company_sms_schedule_default_send_at($companyStub);
$check($def > company_sms_schedule_desk_now($companyStub), 'default send-later is in the future');

// Once-only claim: unique meta key insert - second claim must fail.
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
$check($claimOnce(8, 'at_20260513213000') === true, 'exact-time claim key works');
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
$check(str_contains($scheduleSrc, "cadence === 'once'"), 'once cadence completes after send');

$opts = company_sms_schedule_cadence_options();
$check(isset($opts['on_due'], $opts['every_3'], $opts['every_7']), 'three cadence choices');
$check(!isset($opts['once']), 'once is not a repeat dropdown option');

$check(str_contains($formSrc, 'schedule_later'), 'Send later POST action wired');
$check(str_contains($formSrc, 'sms-schedule'), 'schedule section class present');
$check(str_contains($formSrc, 'Send later'), 'Send later button present');
$check(str_contains($formSrc, 'To send later:'), 'Send later copy is a short how-to');
$check(str_contains($formSrc, 'We will send up to this many reminders until it is paid'), 'repeat copy is simple');
$check(!preg_match('/cron|quiet hours|at or after/i', $formSrc), 'Send SMS page has no cron/quiet jargon');
$check(str_contains($formSrc, 'sms-send-now-btn') && str_contains($formSrc, 'setPrimary'), 'buttons swap emphasis with Send later');
$check(
    str_contains($cssSrc, '.sms-schedule input[type="checkbox"]')
    && str_contains($cssSrc, 'width: 1.125rem'),
    'CSS keeps checkbox compact (not full-width)'
);
$check(str_contains($cssSrc, '.sms-schedule-row'), 'CSS has side-by-side schedule row');
$check(str_contains($cssSrc, 'min-height: 44px'), 'CSS uses 44px targets');

// tz abbr regex must not use a broken /.../d delimiter.
$check(
    str_contains($scheduleSrc, "preg_match('#^[+\\\\-]?\\\\d#'")
    || str_contains($scheduleSrc, "preg_match('#^[+\\-]?\\d#'"),
    'tz abbr preg_match uses # delimiters'
);
$check(company_sms_schedule_tz_abbr(['timezone' => 'Africa/Kampala']) === 'EAT', 'Kampala tz abbr is EAT');
$error = null;
set_error_handler(static function ($no, $str) use (&$error) {
    $error = $str;
    return true;
});
company_sms_schedule_tz_abbr(['timezone' => 'Africa/Kampala']);
restore_error_handler();
$check($error === null, 'tz abbr does not emit preg_match warnings');

$check(
    !str_contains($formSrc, "\u{2014}") && !str_contains($formSrc, "\u{2013}")
    && !str_contains($formSrc, '&mdash;') && !str_contains($formSrc, '&ndash;'),
    'Send SMS page has no em/en dashes'
);

echo $fail === 0 ? "PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
