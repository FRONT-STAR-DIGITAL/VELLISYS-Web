<?php
declare(strict_types=1);

/**
 * Company-editable SMS templates: defaults, validation, render fallback, placeholders.
 * Run: php tests/company_sms_templates_test.php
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
$smsSrc = (string) file_get_contents($root . '/includes/sms.php');
$migrateSrc = (string) file_get_contents($root . '/includes/migrate.php');
$formSrc = (string) file_get_contents($root . '/company_sms.php');
$scheduleSrc = (string) file_get_contents($root . '/includes/sms_schedule.php');

$check(str_contains($migrateSrc, 'company_sms_templates'), 'migrate creates company_sms_templates');
$check(str_contains($migrateSrc, 'function folio_ensure_company_sms_templates'), 'ensure helper exists');
$check(preg_match("/folio_schema_stamp\\(\\): string\\s*\\{\\s*return '(9[789])';/", $migrateSrc) === 1, 'schema stamp 97 or later');

$check(str_contains($smsSrc, 'function company_sms_editable_kinds'), 'editable kinds helper');
$check(str_contains($smsSrc, 'function company_sms_template_save'), 'save helper');
$check(str_contains($smsSrc, 'function company_sms_template_reset'), 'reset helper');
$check(str_contains($smsSrc, 'function company_sms_template_body'), 'body resolver');
$check(str_contains($smsSrc, "{company}"), 'supports {company} alias');
$check(str_contains($smsSrc, "{date}"), 'supports {date}');
$check(
    str_contains($smsSrc, 'company_sms_render($kind,')
    && str_contains($smsSrc, '], $companyId)'),
    'manual send passes company id into render'
);
$check(!str_contains($smsSrc, 'company_sms_editable') || !preg_match('/editable_kinds\(\)[^\n]*expired/', $smsSrc),
    'editable list is separate from expiry');

// Platform expiry must stay non-editable by companies.
$check(str_contains($smsSrc, 'function sms_expired_templates'), 'platform expiry templates remain');
$check(
    !str_contains($formSrc, 'sms_expired') && !str_contains($formSrc, 'expired_testing'),
    'company SMS hub does not expose platform expiry templates'
);

$check(str_contains($formSrc, 'id="templates"'), 'hub has templates section');
$check(str_contains($formSrc, 'save_template'), 'hub can save templates');
$check(str_contains($formSrc, 'reset_template'), 'hub can reset templates');
$check(str_contains($formSrc, 'Reset to default'), 'Reset to default button copy');
$check(str_contains($formSrc, 'data-sms-tpl-count'), 'live character counter markup');
$check(str_contains($formSrc, '1 credit per send'), 'credit counter copy');
$check(
    str_contains($formSrc, 'company_sms_template_placeholders')
    && str_contains($formSrc, 'smsTemplatePlaceholders'),
    'placeholders shown in hub'
);
$check(str_contains($formSrc, 'Edit SMS templates'), 'Send SMS links to template editor');
$check(
    str_contains($scheduleSrc, 'company_sms_send_manual')
    && str_contains($scheduleSrc, "'auto_reminder'"),
    'scheduled auto reminders still go through send_manual (company templates)'
);

// Pure helpers (no DB) - stub ensure/ready away from real DB.
if (!function_exists('company_is_testing')) {
    function company_is_testing(?array $company = null): bool
    {
        return false;
    }
}

require_once $root . '/includes/sms.php';

$defaults = company_sms_default_templates();
$editable = company_sms_editable_kinds();
$check($editable === ['balance', 'overdue', 'payment', 'received'], 'editable kinds are the four desk templates');
$check(!in_array('auto_reminder', $editable, true), 'auto_reminder is log-only, not editable');
$check(!isset($defaults['expired_testing']) && !isset($defaults['expired_paid']), 'desk defaults exclude platform expiry');

$check(company_sms_template_body_valid($defaults['balance']) === true, 'default balance is valid');
$check(company_sms_template_body_valid('') === false, 'empty body invalid → fallback');
$check(company_sms_template_body_valid(str_repeat('x', SMS_MAX_LEN + 1)) === false, 'overlong body invalid');
$check(company_sms_template_body_valid('{brand}: Hi {name}, pay {amount} by {date}.') === true, 'allowed placeholders ok');
$check(company_sms_template_body_valid('Hello {foo}') === false, 'unknown placeholder rejected');
$check(company_sms_template_body_valid('{company}: Thanks {name}') === true, '{company} allowed');

$msg = company_sms_render('payment', [
    'brand' => 'Acme Traders',
    'name' => 'Jane',
    'amount' => 'UGX 12,000',
    'date' => '15 Dec 2026',
], 0);
$check(str_contains($msg, 'Acme Traders') && str_contains($msg, 'Jane') && str_contains($msg, 'UGX 12,000'),
    'render fills brand/name/amount from default');
$check((function_exists('mb_strlen') ? mb_strlen($msg) : strlen($msg)) <= SMS_MAX_LEN, 'rendered default ≤160');

$customish = company_sms_render('balance', [
    'brand' => 'Shop',
    'name' => 'Sam',
    'amount' => 'UGX 5,000',
], 0);
$check(str_contains($customish, 'balance due') || str_contains($customish, 'Shop'),
    'companyId 0 uses product default');

$ph = company_sms_template_placeholders();
foreach (['{name}', '{amount}', '{brand}', '{company}', '{date}', '{ref}'] as $token) {
    $check(isset($ph[$token]), "placeholder listed: $token");
}

// Dash style in default templates.
foreach ($defaults as $kind => $body) {
    $check(!str_contains($body, '—') && !str_contains($body, '–'), "$kind default uses hyphen not long dash");
}

echo $fail === 0 ? "PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
