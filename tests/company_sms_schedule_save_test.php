<?php
declare(strict_types=1);

/**
 * Schedule save: correct bind plans (stamp-96 bind bug), plain errors, form-flow save plan.
 * Run: php tests/company_sms_schedule_save_test.php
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
$migrateSrc = (string) file_get_contents($root . '/includes/migrate.php');
$formSrc = (string) file_get_contents($root . '/company_sms.php');
$cssSrc = (string) file_get_contents($root . '/assets/css/app.css');

$check(preg_match("/folio_schema_stamp\\(\\): string\\s*\\{\\s*return '(9[789])';/", $migrateSrc) === 1, 'schema stamp 97 or later');
$check(str_contains($migrateSrc, 'message_body VARCHAR(200)'), 'migrate still adds message_body');
$check(!str_contains($migrateSrc, 'AFTER pause_reason'), 'ALTER no longer depends on AFTER pause_reason');
$check(str_contains($scheduleSrc, 'function company_sms_schedule_write_plan'), 'write_plan helper exists');
$check(str_contains($scheduleSrc, 'function company_sms_schedule_ensure_message_body_column'), 'self-heal column helper');
$check(str_contains($scheduleSrc, 'function company_sms_schedule_plain_error'), 'plain error helper');
$check(str_contains($scheduleSrc, "'types' => 'iisiissssi'"), 'UPDATE bind types fixed (iisiissssi)');
$check(!str_contains($scheduleSrc, "'types' => 'iisiiisssi'"), 'old broken UPDATE types removed');
$check(str_contains($formSrc, 'id="sms-waiting"'), 'Waiting table on Send SMS');
$check(str_contains($formSrc, 'id="sms-sent"'), 'Sent / Failed table on Send SMS');
$check(str_contains($formSrc, 'Sent / Failed'), 'Sent / Failed heading');
$check(str_contains($formSrc, 'cancel_sms_schedule'), 'cancel still wired');
$check(str_contains($formSrc, 'sms-history-table'), 'Waiting/Sent real tables');
$check(str_contains($cssSrc, '.sms-history-table-wrap'), 'history table wrap styles');
$check(!str_contains($formSrc, '—') && !str_contains($formSrc, '–'), 'Send SMS page has no em/en dashes');

require_once $root . '/includes/sms_schedule.php';

$assertPlan = static function (array $plan, string $label) use ($check): void {
    $ph = substr_count((string) ($plan['sql'] ?? ''), '?');
    $types = (string) ($plan['types'] ?? '');
    $params = $plan['params'] ?? [];
    $check($ph > 0, "$label has placeholders");
    $check($ph === strlen($types), "$label types length matches placeholders ($ph)");
    $check($ph === count($params), "$label params count matches placeholders ($ph)");
};

// Form-flow: Send later with typed message → UPDATE existing schedule plan.
$updatePlan = company_sms_schedule_write_plan(
    true,
    42,
    7,
    100,
    55,
    3,
    'once',
    1,
    1,
    '2026-12-20 09:30:00',
    '2026-12-15 12:00:00',
    'Acme: Please pay UGX 12,000 by Friday.',
    true
);
$check(($updatePlan['types'] ?? '') === 'iisiissssi', 'update+message types are iisiissssi');
$assertPlan($updatePlan, 'update+message');
$check(
    ($updatePlan['params'][5] ?? null) === '2026-12-20 09:30:00',
    'update binds next_run_at as string datetime (not int)'
);
$check(
    ($updatePlan['params'][7] ?? null) === 'Acme: Please pay UGX 12,000 by Friday.',
    'update stores typed message_body'
);

// Form-flow: first-time INSERT with message.
$insertPlan = company_sms_schedule_write_plan(
    false,
    0,
    7,
    100,
    55,
    3,
    'every_7',
    3,
    3,
    '2026-12-22 08:00:00',
    '2026-12-15 12:00:00',
    'Acme: Reminder for Jane - please pay UGX 5,000.',
    true
);
$check(($insertPlan['types'] ?? '') === 'iiiisiisssss', 'insert+message types are iiiisiisssss');
$assertPlan($insertPlan, 'insert+message');
$check(
    ($insertPlan['params'][9] ?? null) === 'Acme: Reminder for Jane - please pay UGX 5,000.',
    'insert includes typed message at message_body position'
);

// Fallback without message_body column.
$legacyUpdate = company_sms_schedule_write_plan(
    true,
    9,
    1,
    2,
    3,
    4,
    'every_3',
    2,
    2,
    '2026-12-18 08:00:00',
    '2026-12-15 12:00:00',
    'ignored',
    false
);
$check(($legacyUpdate['types'] ?? '') === 'iisiiissi', 'legacy update types');
$assertPlan($legacyUpdate, 'legacy update');
$check(!str_contains((string) $legacyUpdate['sql'], 'message_body'), 'legacy update omits message_body');

$legacyInsert = company_sms_schedule_write_plan(
    false,
    0,
    1,
    2,
    3,
    4,
    'on_due',
    1,
    1,
    '2026-12-25 08:00:00',
    '2026-12-15 12:00:00',
    'ignored',
    false
);
$check(($legacyInsert['types'] ?? '') === 'iiiisiissss', 'legacy insert types');
$assertPlan($legacyInsert, 'legacy insert');

$plain = company_sms_schedule_plain_error(new RuntimeException('Unknown column \'message_body\' in \'field list\''));
$check(str_contains(strtolower($plain), 'database') || str_contains(strtolower($plain), 'reload'),
    'unknown message_body → plain reload hint');
$plain2 = company_sms_schedule_plain_error(new InvalidArgumentException('SQL parameter mismatch.'));
$check(str_contains(strtolower($plain2), 'reload') || str_contains(strtolower($plain2), 'form'),
    'parameter mismatch → plain form hint');
$check(!str_contains($plain, 'Unknown column'), 'plain error hides SQL wording');

$check(str_contains($scheduleSrc, 'function company_sms_schedules_waiting'), 'waiting list helper');
$check(str_contains($scheduleSrc, 'function company_sms_send_history'), 'send history helper');

echo $fail === 0 ? "PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
