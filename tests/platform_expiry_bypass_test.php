<?php
declare(strict_types=1);

/**
 * Super admin can open expired desks; company users and agents still hit the gate.
 * Also covers the login help block. Run: php tests/platform_expiry_bypass_test.php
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
$authSrc = (string) file_get_contents($root . '/includes/auth.php');
$salesSrc = (string) file_get_contents($root . '/includes/sales.php');
$helpersSrc = (string) file_get_contents($root . '/includes/helpers.php');
$deskSrc = (string) file_get_contents($root . '/sales_desk.php');
$loginSrc = (string) file_get_contents($root . '/login.php');
$landingCss = (string) file_get_contents($root . '/assets/css/landing.css');

// Source wiring.
$check(str_contains($authSrc, 'function platform_expiry_bypass'), 'bypass helper exists');
$check(
    str_contains($authSrc, 'company_access_expired($co) && !platform_expiry_bypass()'),
    'require_member skips expired kick-out for super admin'
);
$check(
    str_contains($salesSrc, "\$role !== 'platform' && company_testing_expired(\$company)"),
    'testing desk enter only blocked for non-platform'
);
$check(str_contains($deskSrc, "company_testing_expired(\$company) && \$role !== 'platform'"), 'sales_desk shows Open desk for platform');
$check(str_contains($helpersSrc, "platform_expiry_bypass()"), 'expired gate popup respects bypass');
$check(!str_contains($helpersSrc, "if (!\$user || (\$user['role'] ?? '') === 'platform' || (function_exists('is_acting_admin')"), 'expired actions use shared bypass');

// Behaviour of the bypass helper.
if (!function_exists('is_platform')) {
    function is_platform(?array $user = null): bool
    {
        return (($_SESSION['role'] ?? '') === 'platform');
    }
}
if (!function_exists('sales_demo_active')) {
    function sales_demo_active(): bool
    {
        return !empty($_SESSION['sales_demo_return']) && is_array($_SESSION['sales_demo_return']);
    }
}
require_once $root . '/includes/auth.php';

$_SESSION = [];
$check(platform_expiry_bypass() === false, 'anonymous / company user: no bypass');

$_SESSION = ['role' => 'admin', 'company_id' => 5];
$check(platform_expiry_bypass() === false, 'company admin on own desk: no bypass (still gated)');

$_SESSION = ['role' => 'platform', 'acting_company_id' => 0];
$check(platform_expiry_bypass() === false, 'super admin not inside a desk: no bypass needed');

$_SESSION = ['role' => 'platform', 'acting_company_id' => 9, 'company_id' => 9];
$check(platform_expiry_bypass() === true, 'super admin acting on a desk: bypass');

$_SESSION = ['role' => 'admin', 'company_id' => 9, 'sales_demo_return' => ['role' => 'platform', 'user_id' => 1]];
$check(platform_expiry_bypass() === true, 'super admin inside testing desk: bypass');

$_SESSION = ['role' => 'admin', 'company_id' => 9, 'sales_demo_return' => ['role' => 'sales_agent', 'user_id' => 3]];
$check(platform_expiry_bypass() === false, 'sales agent inside testing desk: still gated');
$_SESSION = [];

// Login help block.
$check(str_contains($loginSrc, 'Trouble logging in?'), 'login help heading');
$check(str_contains($loginSrc, 'Call or WhatsApp us'), 'login help copy');
$check(str_contains($loginSrc, "'+256779971024'"), 'tel number');
$check(str_contains($loginSrc, "'https://wa.me/256779971024'"), 'wa.me link');
$check(str_contains($loginSrc, 'href="tel:<?= h($loginHelpTel) ?>"'), 'Call uses tel: link');
$check(str_contains($loginSrc, 'class="gate-help"'), 'help block markup');
$check(
    strpos($loginSrc, 'class="gate-help"') > strpos($loginSrc, '</form>')
    && strpos($loginSrc, 'class="gate-help"') < strpos($loginSrc, 'class="gate-install"'),
    'help block sits after the form and before Install (no overlap)'
);
$check(str_contains($landingCss, '.gate-help {'), 'gate-help CSS');
$check(str_contains($landingCss, '.gate-help-actions { width: 100%; }'), 'mobile full-width buttons');
$check(!str_contains($landingCss, 'html.is-pwa .gate-help') && !str_contains($landingCss, '.gate-help { display: none'), 'help stays visible in installed app');
$check(str_contains($landingCss, 'html.is-pwa body.gate .gate-panel'), 'gate scroll lock rules still present');
$check(str_contains($landingCss, 'html.is-pwa:has(body.lp)'), 'home scroll fix still present');
$check(!str_contains($loginSrc, '—') && !str_contains($loginSrc, '–'), 'login has no em/en dashes');

echo $fail === 0 ? "PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
