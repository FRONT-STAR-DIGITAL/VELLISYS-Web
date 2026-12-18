<?php
declare(strict_types=1);

/**
 * Desk presence logging + Reports graphs (people on desk / active hours).
 * Run: php tests/desk_presence_report_test.php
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
$src = static fn (string $f): string => (string) file_get_contents($root . '/' . $f);
$migrate = $src('includes/migrate.php');
$platform = $src('includes/platform.php');
$helpers = $src('includes/helpers.php');
$reports = $src('admin_reports.php');

$check(preg_match("/folio_schema_stamp\\(\\): string\\s*\\{\\s*return '99';/", $migrate) === 1, 'schema stamp is 99 for desk presence log');
$check(str_contains($migrate, 'function folio_ensure_desk_presence_log'), 'migrate has desk presence ensure');
$check(str_contains($migrate, 'folio_ensure_desk_presence_log($db);'), 'desk presence ensure runs in the main list');
$check(str_contains($migrate, 'desk_presence_log'), 'migrate creates desk_presence_log');
$check(str_contains($migrate, "event VARCHAR(12) NOT NULL DEFAULT 'active'"), 'desk_presence_log stores open/active events');

$check(str_contains($platform, 'function record_desk_presence_event'), 'platform records desk presence events');
$check(str_contains($platform, 'function desk_presence_report'), 'platform builds desk presence report');
$check(str_contains($platform, "record_desk_presence_event(\$userId, 'open')"), 'first daily presence logs an open event');
$check(str_contains($platform, "record_desk_presence_event(\$userId, 'active')"), 'later presence logs an active event');
$check(str_contains($platform, "\$role !== 'platform' && \$role !== 'sales_agent'"), 'platform and sales agents are not counted as desk people');

$check(str_contains($helpers, 'DELETE FROM desk_presence_log'), 'housekeep prunes old desk presence rows');

$check(str_contains($reports, 'desk_presence_report'), 'Reports page loads desk presence data');
$check(str_contains($reports, 'chart-desk-people'), 'Reports has people-on-desk graph');
$check(str_contains($reports, 'chart-desk-hours'), 'Reports has most-active-hours graph');
$check(str_contains($reports, 'People on desk each day'), 'plain copy for daily people graph');
$check(str_contains($reports, 'Most active hours'), 'plain copy for active hours graph');

$peoplePos = strpos($reports, 'chart-desk-people');
$hoursPos = strpos($reports, 'chart-desk-hours');
$visitsPos = strpos($reports, 'chart-visits');
$check($peoplePos !== false && $hoursPos !== false && $visitsPos !== false, 'desk and visit chart ids are present');
$check($peoplePos < $hoursPos && $hoursPos < $visitsPos, 'desk graphs appear before site visit graphs');

$check(!str_contains($reports, '—') && !str_contains($reports, '–'), 'Reports copy uses hyphen not long dashes');

echo $fail === 0 ? "\nAll desk presence report checks passed.\n" : "\n{$fail} check(s) FAILED.\n";
exit($fail === 0 ? 0 : 1);
