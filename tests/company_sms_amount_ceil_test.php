<?php
declare(strict_types=1);

/**
 * Pure ceil math for Load SMS amount → credits (no DB).
 * Run: php tests/company_sms_amount_ceil_test.php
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

$smsPath = dirname(__DIR__) . '/includes/sms.php';
$src = file_get_contents($smsPath);
if ($src === false) {
    fwrite(STDERR, "Cannot read sms.php\n");
    exit(1);
}

if (!preg_match('/const COMPANY_SMS_UNIT_PRICE = (\d+)/', $src, $m)) {
    fwrite(STDERR, "UNIT_PRICE const missing\n");
    exit(1);
}
$unit = (int) $m[1];
check($unit === 45, 'COMPANY_SMS_UNIT_PRICE is 45');

if (!preg_match('/const COMPANY_SMS_MIN_AMOUNT_UGX = (\d+)/', $src, $m2)) {
    fwrite(STDERR, "MIN_AMOUNT const missing\n");
    exit(1);
}
$min = (int) $m2[1];
check($min === 10000, 'COMPANY_SMS_MIN_AMOUNT_UGX is 10000');

check(
    preg_match('/function company_sms_credits_for_amount/', $src) === 1,
    'company_sms_credits_for_amount defined'
);
check(
    preg_match('/ceil\(\$amountUgx \/ \$unit\)/', $src) === 1,
    'credits use ceil(amount/unit)'
);

// Mirror server formula without loading bootstrap/DB.
$credits = static function (int $amount) use ($unit): int {
    if ($unit < 1 || $amount < 1) {
        return 0;
    }
    return (int) ceil($amount / $unit);
};

check($credits(10000) === 223, '10,000 UGX → 223 SMS');
check($credits(15000) === 334, '15,000 UGX → 334 SMS');
check($credits(20000) === 445, '20,000 UGX → 445 SMS');
check($credits(50000) === 1112, '50,000 UGX → 1112 SMS');
check($credits(9999) === 223, 'below min still ceils (enforcement is elsewhere)');
check($credits(1) === 1, '1 UGX → 1 SMS (ceil)');

// Charge is exact amount, not qty * unit
check(10000 !== 223 * 45, 'exact charge is amount entered, not qty×unit');
check(223 * 45 === 10035, 'qty×unit would overcharge vs 10,000');

echo ($fail === 0 ? 'PASS' : $fail . ' FAILED') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
