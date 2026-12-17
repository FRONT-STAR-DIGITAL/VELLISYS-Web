<?php
declare(strict_types=1);

/**
 * Send SMS: editable message, brand/length validation, schedule uses typed first body.
 * Run: php tests/company_sms_message_edit_test.php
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
$smsSrc = (string) file_get_contents($root . '/includes/sms.php');
$scheduleSrc = (string) file_get_contents($root . '/includes/sms_schedule.php');
$migrateSrc = (string) file_get_contents($root . '/includes/migrate.php');

$check(!preg_match('/id="preview"[^>]*readonly/', $formSrc), 'message box is not readonly');
$check(str_contains($formSrc, 'name="message"'), 'message posts as message');
$check(str_contains($formSrc, 'data-sms-message'), 'live counter hooks the message box');
$check(str_contains($formSrc, 'sms-message-count'), 'character counter element present');
$check(str_contains($formSrc, 'Change template? Your edits will be replaced'), 'template change confirms before losing edits');
$check(str_contains($formSrc, 'data-template-text'), 'baseline template text stored for dirty check');
$check(str_contains($formSrc, '>Message<') || str_contains($formSrc, '>Message</label>'), 'label is Message not preview-only');
$check(str_contains($formSrc, 'Repeat reminders later use your SMS template')
    || str_contains($formSrc, 'later repeats use your SMS template'),
    'copy explains repeats use the template');
$check(str_contains($formSrc, 'Send later uses this text for the first send')
    || str_contains($formSrc, 'first send uses the message above'),
    'copy explains Send later uses typed text first');
$check(!str_contains($formSrc, '—') && !str_contains($formSrc, '–'), 'Send SMS form has no em/en dashes');

$check(str_contains($smsSrc, 'function company_sms_prepare_party_message'), 'prepare helper exists');
$check(str_contains($smsSrc, 'string $customBody = \'\''), 'send_manual accepts custom body');
$check(str_contains($scheduleSrc, 'message_body'), 'schedules can store typed message');
$check(str_contains($migrateSrc, "message_body VARCHAR(200)"), 'migrate adds message_body column');
$check(preg_match("/folio_schema_stamp\\(\\): string\\s*\\{\\s*return '(9[789])';/", $migrateSrc) === 1, 'schema stamp 97 or later');
$check(
    str_contains($scheduleSrc, 'SET message_body=')
    && str_contains($scheduleSrc, 'One-shot typed body'),
    'stored body cleared after first auto send'
);

if (!function_exists('company_is_testing')) {
    function company_is_testing(?array $company = null): bool
    {
        return false;
    }
}
require_once $root . '/includes/sms.php';

$ok = company_sms_prepare_party_message('Please pay soon.', 'Acme');
$check(!empty($ok['ok']) && ($ok['body'] ?? '') === 'Acme: Please pay soon.', 'adds business-name prefix');
$already = company_sms_prepare_party_message('Acme: Balance due is UGX 1,000.', 'Acme');
$check(!empty($already['ok']) && ($already['body'] ?? '') === 'Acme: Balance due is UGX 1,000.', 'keeps existing brand prefix');
$empty = company_sms_prepare_party_message('   ', 'Acme');
$check(empty($empty['ok']), 'empty message rejected');
$long = company_sms_prepare_party_message(str_repeat('x', SMS_MAX_LEN), 'Acme');
$check(empty($long['ok']), 'overlong after prefix rejected');
$exact = company_sms_prepare_party_message(str_repeat('a', SMS_MAX_LEN - strlen('Acme: ')), 'Acme');
$check(!empty($exact['ok']) && (strlen((string) ($exact['body'] ?? '')) <= SMS_MAX_LEN), 'max-length message accepted');

echo $fail === 0 ? "PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
