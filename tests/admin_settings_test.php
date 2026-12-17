<?php
declare(strict_types=1);

/**
 * Super admin Settings: grouped rows, per-section pages, per-section Save, Back.
 * Run: php tests/admin_settings_test.php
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
$page = $src('admin_settings.php');
$ui = $src('includes/admin_settings_ui.php');
$companyUi = $src('includes/settings_ui.php');
$boot = $src('includes/bootstrap.php');
$layout = $src('includes/layout.php');
$css = $src('assets/css/app.css');
$js = $src('assets/js/app.js');

require_once $root . '/includes/settings_ui.php';
require_once $root . '/includes/admin_settings_ui.php';
function url(string $p = ''): string { return '/' . $p; }

/* Sections */
$expected = ['currency', 'stock', 'logins', 'signups', 'alerts', 'otp', 'notifications', 'all'];
$check(admin_settings_section_keys() === $expected, 'section list: ' . implode(', ', $expected));
$rowKeys = [];
foreach (admin_settings_landing_groups() as $g) {
    foreach ($g['rows'] as $r) {
        $rowKeys[] = $r['key'];
        $check($r['label'] !== '' && $r['icon'] !== '' && $r['desc'] !== '', 'row ' . $r['key'] . ' has label, icon and copy');
    }
}
$check($rowKeys === array_values(array_diff($expected, ['all'])), 'every section (except All) is a landing row');
$check(admin_settings_normalize_section('stock') === 'stock' && admin_settings_normalize_section('bogus') === '' && admin_settings_normalize_section('') === '', 'section ids normalised');
$check(admin_settings_normalize_section('PASSWORD') === 'logins', 'alias resolves');
$check(admin_settings_section_url('') === '/admin_settings.php', 'landing URL has no ?section=');
$check(admin_settings_section_url('stock') === '/admin_settings.php?section=stock', 'section URL');

/* Every original setting is still owned by a section */
$owned = [];
foreach (admin_settings_section_fields() as $fields) {
    $owned = array_merge($owned, $fields);
}
sort($owned);
$original = ['admin_currency', 'alert_email', 'default_desk_password', 'signups_open', 'stock_addon_multi_ugx', 'stock_addon_solo_ugx'];
sort($original);
$check($owned === $original, 'no setting lost: all six saved fields are owned by a section');
foreach ($original as $f) {
    $check(str_contains($ui, 'name="' . $f . '"'), "field $f still has an input");
}
$check(count(array_unique($owned)) === count($owned), 'no field is owned by two sections');

/* Per-section Save only touches that section */
$current = [
    'admin_currency' => 'UGX', 'stock_addon_solo_ugx' => 50000, 'stock_addon_multi_ugx' => 100000,
    'default_desk_password' => 'Folio2026', 'signups_open' => true, 'alert_email' => 'me@example.com',
];
$ccy = ['USD', 'UGX', 'KES'];
$post = [
    'admin_currency' => 'kes', 'stock_addon_solo_ugx' => '1', 'stock_addon_multi_ugx' => '2',
    'default_desk_password' => 'x', 'alert_email' => 'bad', 'signups_open' => '',
];
$r = admin_settings_collect('currency', $post, $current, $ccy);
$check($r['error'] === '' && $r['save'] === ['admin_currency' => 'KES'], 'currency Save writes only currency (bad password and email in the post are ignored)');
$r = admin_settings_collect('stock', $post, $current, $ccy);
$check($r['error'] === '' && $r['save'] === ['stock_addon_solo_ugx' => '1', 'stock_addon_multi_ugx' => '2'], 'stock Save writes only the two prices');
$r = admin_settings_collect('stock', ['stock_addon_solo_ugx' => '-5', 'stock_addon_multi_ugx' => 'abc'], $current, $ccy);
$check($r['save'] === ['stock_addon_solo_ugx' => '0', 'stock_addon_multi_ugx' => '0'], 'prices floor at 0');
$r = admin_settings_collect('logins', $post, $current, $ccy);
$check($r['error'] !== '' && $r['save'] === [], 'short password rejected, nothing saved');
$r = admin_settings_collect('logins', ['default_desk_password' => ' LongEnough1 '], $current, $ccy);
$check($r['save'] === ['default_desk_password' => 'LongEnough1'], 'password trimmed and saved alone');
$r = admin_settings_collect('signups', [], $current, $ccy);
$check($r['save'] === ['signups_open' => '0'], 'unticked sign-ups pauses');
$r = admin_settings_collect('signups', ['signups_open' => '1'], $current, $ccy);
$check($r['save'] === ['signups_open' => '1'], 'ticked sign-ups opens');
$r = admin_settings_collect('alerts', $post, $current, $ccy);
$check($r['error'] !== '' && $r['save'] === [], 'bad alert email rejected');
$r = admin_settings_collect('alerts', ['alert_email' => ' Me@Example.COM '], $current, $ccy);
$check($r['save'] === ['alert_email' => 'me@example.com'], 'alert email lower-cased');
$r = admin_settings_collect('alerts', ['alert_email' => ''], $current, $ccy);
$check($r['error'] === '' && $r['save'] === ['alert_email' => ''], 'alert email can be cleared');
$r = admin_settings_collect('currency', ['admin_currency' => 'ZZZ'], $current, $ccy);
$check($r['save'] === ['admin_currency' => 'UGX'], 'unknown currency keeps the current one');
foreach (['otp', 'notifications'] as $none) {
    $r = admin_settings_collect($none, $post, $current, $ccy);
    $check($r['save'] === [] && $r['error'] === '', "$none has nothing to save");
}
$all = admin_settings_collect('all', [
    'admin_currency' => 'USD', 'stock_addon_solo_ugx' => '10', 'stock_addon_multi_ugx' => '20',
    'default_desk_password' => 'Password88', 'signups_open' => '1', 'alert_email' => '',
], $current, $ccy);
$check($all['error'] === '' && count($all['save']) === 6, 'All Settings writes all six settings together');

/* Page wiring: Overview first, then rows; same partials as company Settings */
$check(str_contains($page, 'admin_settings_render_overview') && strpos($page, 'admin_settings_render_overview') < strpos($page, 'settings_render_landing('), 'Overview renders above the settings rows');
$check(str_contains($page, 'settings_render_landing(admin_settings_landing_groups()'), 'landing reuses the company settings_render_landing');
$check(str_contains($page, 'settings_render_section_head(') && str_contains($page, 'settings_render_save_row('), 'section head and Save row are the shared partials');
$check(str_contains($companyUi, 'function settings_render_save_row') && str_contains($src('settings.php'), 'settings_render_save_row('), 'company Settings uses the same Save row partial');
$check(str_contains($page, "(\$_GET['section']") && str_contains($page, 'admin_settings_normalize_section'), '?section= selects the section');
$check(str_contains($page, 'csrf_check()') && str_contains($page, 'require_platform()'), 'super admin only, CSRF on save');
$check(str_contains($page, "name=\"settings_section\"") || str_contains($companyUi, 'name="settings_section"'), 'Save posts settings_section');
$check(str_contains($page, "'admin_settings.php?section=' . \$saveSection"), 'Save returns to the same section');
$check(str_contains($page, "=== ''") && str_contains($page, "\$saveSection = 'all'"), 'old un-sectioned form posts still save everything');
$check(str_contains($page, 'admin_settings_render_notifications') && str_contains($ui, 'render_push_settings_card'), 'portal notifications and device push kept');
$check(str_contains($ui, 'FOLIO_SMTP_*') && str_contains($ui, 'System OTP mail is ready'), 'System OTP status kept');
$check(str_contains($boot, 'includes/admin_settings_ui.php'), 'bootstrap loads admin settings helpers');

/* Back */
$check(str_contains($page, 'data-settings-home="<?= h(admin_settings_section_url(\'\')) ?>"') && substr_count($companyUi, 'data-settings-home=') >= 1, 'Back links carry a clean landing href');
$check(!str_contains(admin_settings_section_url(''), 'section'), 'Back href never carries ?section=');
$check(str_contains($js, '(admin_)?settings\\.php'), 'Back JS treats admin_settings.php as a landing');
require_once $root . '/includes/helpers.php';
$check(!in_array('section', list_nav_keys(), true), 'list-nav never copies section onto Back');

/* Layout and CSS */
$check(str_contains($layout, "\$here === 'admin_settings.php' ? ' settings-page'"), 'admin body gets the settings-page class (2 columns on tablet and desktop)');
$check(str_contains($css, '.desk-body.settings-page .settings-home') && str_contains($css, 'repeat(2, minmax(0, 1fr))'), 'company 2-column CSS is reused');
$check(str_contains($css, '.settings-overview'), 'overview styles exist');

/* No long dashes */
foreach (['admin_settings.php', 'includes/admin_settings_ui.php', 'tests/admin_settings_test.php'] as $file) {
    $check(preg_match('/\x{2013}|\x{2014}/u', $src($file)) !== 1, "$file has no long dashes");
}

echo $fail === 0 ? "\nAll admin settings checks passed.\n" : "\n$fail check(s) FAILED.\n";
exit($fail === 0 ? 0 : 1);
