<?php
declare(strict_types=1);

/**
 * Partial Settings save: hydrating $_POST must not wipe other sections.
 * Run: php tests/settings_partial_save_test.php
 */

$fail = 0;
function check(bool $ok, string $label): void
{
    global $fail;
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . PHP_EOL;
    if (!$ok) {
        $fail++;
    }
}

require dirname(__DIR__) . '/includes/settings_ui.php';

$brand = [
    'name' => 'Acme Hardware',
    'tagline' => 'Tools',
    'tin' => 'TIN-9',
    'vat_no' => 'VAT-1',
    'address' => 'Kampala',
    'city' => 'Kampala',
    'phone' => '0700000000',
    'email' => 'desk@acme.test',
    'website' => 'https://acme.test',
    'bank_name' => 'Stanbic',
    'account_name' => 'Acme',
    'account_number' => '123456',
    'brand_color' => '#82B440',
    'brand_accent' => '#C6A15B',
    'prefix' => 'ACM',
    'payment_note' => 'Pay to Acme',
    'invoice_comments' => 'Thanks',
    'receipt_comments' => 'Paid',
    'thanks_message' => 'Asante',
    'currency' => 'UGX',
    'fx_ugx_per_usd' => '3700',
    'doc_template' => 'folio',
    'doc_template_quotation' => '',
    'doc_template_invoice' => 'thermal',
    'doc_template_receipt' => '',
    'number_format' => '{prefix}-{kind}-{seq:4}',
    'tax_name' => 'VAT',
    'tax_rate' => 0.18,
    'tax_default' => 1,
    'logo_bg' => 0,
    'thermal_width_mm' => 58,
];

// Simulate saving Company only: user posts a new name/phone.
$_POST = [
    'name' => 'Acme Hardware Ltd',
    'tagline' => 'Tools & timber',
    'phone' => '0777111222',
    'email' => 'desk@acme.test',
    'website' => 'https://acme.test',
    'city' => 'Kampala',
    'address' => 'Kampala',
    'timezone' => 'Africa/Kampala',
    'settings_section' => 'company',
    // Attacker/empty wipe attempt for another section:
    'tin' => '',
    'payment_note' => '',
    'brand_color' => '#000000',
];

settings_prepare_partial_brand_post($brand, 'company');

check($_POST['name'] === 'Acme Hardware Ltd', 'owned name kept from POST');
check($_POST['phone'] === '0777111222', 'owned phone kept from POST');
check($_POST['tin'] === 'TIN-9', 'tin restored from brand (not wiped)');
check($_POST['payment_note'] === 'Pay to Acme', 'payment_note restored from brand');
check($_POST['brand_color'] === '#82B440', 'brand_color restored from brand');
check((string) ($_POST['thanks_message'] ?? '') === 'Asante', 'thanks_message restored');
check((string) ($_POST['doc_template'] ?? '') === 'folio', 'doc_template restored');
check((string) ($_POST['tax_default'] ?? '') === '1', 'tax_default restored when not owned');

// Printing-only save must keep company name.
$_POST = [
    'thermal_width_mm' => '80',
    'thanks_message' => 'Thank you',
    'settings_section' => 'printing',
    'name' => 'HACKED',
];
settings_prepare_partial_brand_post($brand, 'printing');
check($_POST['thermal_width_mm'] === '80', 'printing owns thermal width');
check($_POST['thanks_message'] === 'Thank you', 'printing owns thanks message');
check($_POST['name'] === 'Acme Hardware', 'company name not overwritten by printing POST');

check(settings_normalize_section('people') === 'staff', 'people alias → staff');
check(settings_normalize_section('thermal') === 'printing', 'thermal alias → printing');
check(settings_normalize_section('all') === 'all', 'all section key');
check(settings_normalize_section('') === '', 'empty is home');
check(settings_is_brand_section('company'), 'company is brand section');
check(!settings_is_brand_section('staff'), 'staff is not brand section');
check(!settings_is_brand_section('finances'), 'finances is not brand section');

$keys = settings_section_keys();
foreach (['account', 'finances', 'sms', 'notifications', 'staff', 'appearance', 'company', 'tax', 'bank', 'documents', 'templates', 'printing', 'import', 'all'] as $need) {
    check(in_array($need, $keys, true), 'catalog includes ' . $need);
}

echo ($fail === 0 ? 'PASS' : $fail . ' FAILED') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
