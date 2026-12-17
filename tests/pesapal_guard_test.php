<?php
declare(strict_types=1);

/**
 * Guard for a missing or empty Pesapal config. Works the same whether the keys come from the host env or from
 * the built-in values: with keys present nothing changes; with none, no payment link is offered or reused and
 * a cached token is never used.
 */
$root = dirname(__DIR__);
$fail = 0;
$check = static function (bool $ok, string $label) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $fail++;
    }
};

$probe = <<<'PHP'
<?php
$fake = $argv[1];
$keys = $argv[2] === 'keys';
define('ROOT_PATH', $fake);
function security_log(string $e, string $d = ''): void {}
function folio_cache_dir(): string { return ROOT_PATH . '/cache'; }
require $argv[3] . '/includes/pesapal.php';
$order = ['status' => 'pending', 'pesapal_redirect' => 'https://pay.pesapal.com/iframe/PesapalIframe3/Index?OrderTrackingId=abc'];
$token = pesapal_token();
echo json_encode([
    'configured' => pesapal_configured(),
    'url' => order_hosted_pay_url($order),
    'draft_url' => order_hosted_pay_url(['status' => 'draft'] + $order),
    'paid_url' => order_hosted_pay_url(['status' => 'paid'] + $order),
    'token_ok' => $token['ok'] ?? null,
    'token_error' => $token['error'] ?? '',
    'token_value' => $token['token'] ?? '',
]);
PHP;
$pf = tempnam(sys_get_temp_dir(), 'pg') . '.php';
file_put_contents($pf, $probe);

$scenario = static function (bool $keys, bool $cachedToken) use ($pf, $root): array {
    $fake = sys_get_temp_dir() . '/pesapal-guard-' . bin2hex(random_bytes(4));
    mkdir($fake . '/config', 0777, true);
    mkdir($fake . '/cache', 0777, true);
    $k = $keys ? "'test-key'" : "''";
    $s = $keys ? "'test-secret'" : "''";
    file_put_contents($fake . '/config/pesapal.php', "<?php return ['consumer_key' => $k, 'consumer_secret' => $s, 'base' => 'https://pay.pesapal.com/v3/api', 'ipn_url' => ''];");
    if ($cachedToken) {
        file_put_contents($fake . '/cache/pesapal_token.json', json_encode(['token' => 'cached-token-123', 'exp' => time() + 200]));
    }
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($pf) . ' ' . escapeshellarg($fake) . ' ' . ($keys ? 'keys' : 'none') . ' ' . escapeshellarg($root) . ' 2>&1');
    @unlink($fake . '/cache/pesapal_token.json');
    @unlink($fake . '/config/pesapal.php');
    @rmdir($fake . '/config');
    @rmdir($fake . '/cache');
    @rmdir($fake);
    $data = json_decode($out, true);
    return is_array($data) ? $data : ['error' => $out];
};

$with = $scenario(true, true);
$check(!isset($with['error']) && $with['configured'] === true, 'keys present: configured');
$check(str_contains((string) $with['url'], 'pay.pesapal.com'), 'keys present: a pending order keeps its payment link');
$check($with['draft_url'] !== '' && $with['paid_url'] === '', 'keys present: draft still has a link, paid order still has none');
$check($with['token_ok'] === true && $with['token_value'] === 'cached-token-123', 'keys present: cached token is used as before');

$without = $scenario(false, true);
$check(!isset($without['error']) && $without['configured'] === false, 'no keys: not configured, nothing fatal');
$check($without['url'] === '' && $without['draft_url'] === '', 'no keys: no payment link is offered');
$check($without['token_ok'] === false && $without['token_value'] === '' && str_contains((string) $without['token_error'], 'not switched on'), 'no keys: a valid cached token is not used, friendly message returned');

$cfg = require $root . '/config/pesapal.php';
$check(is_array($cfg) && array_key_exists('consumer_key', $cfg) && array_key_exists('consumer_secret', $cfg), 'real config still exposes both keys');

$ren = (string) file_get_contents($root . '/includes/renewal.php');
$check(str_contains($ren, "!function_exists('pesapal_configured') || pesapal_configured()"), 'renewal resume reuses an old link only when the keys are set');
@unlink($pf);

echo $fail === 0 ? "\nAll Pesapal guard checks passed.\n" : "\n{$fail} check(s) FAILED.\n";
exit($fail === 0 ? 0 : 1);
