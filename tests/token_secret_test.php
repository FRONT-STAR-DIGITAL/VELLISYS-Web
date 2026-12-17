<?php
declare(strict_types=1);

/** Share, verify and receipt links: stronger secret from the host env, old links keep working, nothing fatal when unset. */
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
define('ROOT_PATH', $argv[1]);
require ROOT_PATH . '/includes/helpers.php';
require ROOT_PATH . '/includes/documents.php';
require ROOT_PATH . '/includes/mailer.php';
$d = ['id' => 5, 'company_id' => 2, 'number' => 'INV-1'];
$c = ['id' => 2, 'paid_from' => '2026-01-01', 'fee_paid' => 0];
$cfg = require ROOT_PATH . '/config/database.php';
$oldDoc = hash_hmac('sha256', '5:2:INV-1', hash('sha256', ($cfg['name'] ?? 'folio') . '|' . ($cfg['user'] ?? 'root') . '|vellisys-doc-share'));
$newDoc = document_share_token($d);
$out = [
    'unset_same_as_old' => $newDoc === $oldDoc,
    'old_valid' => document_share_token_valid($d, $oldDoc),
    'new_valid' => document_share_token_valid($d, $newDoc),
    'new_differs' => $newDoc !== $oldDoc,
    'short_old' => document_share_token_matches($d, substr($oldDoc, 0, 16)),
    'short_new' => document_share_token_matches($d, substr($newDoc, 0, 16)),
    'junk' => document_share_token_valid($d, 'abc') || document_share_token_valid($d, '') || document_share_token_matches($d, 'abcdef'),
    'warn' => folio_security_env_warnings(),
];
echo json_encode($out);
PHP;
$file = tempnam(sys_get_temp_dir(), 'tk') . '.php';
file_put_contents($file, $probe);
$run = static function (array $env) use ($file, $root): array {
    $prefix = '';
    foreach (['FOLIO_APP_SECRET', 'FOLIO_SHARE_LEGACY', 'FOLIO_AUTH_SECRET', 'FOLIO_VAULT_KEY'] as $k) {
        $prefix .= 'unset ' . $k . '; ';
    }
    foreach ($env as $k => $v) {
        $prefix .= 'export ' . $k . '=' . escapeshellarg($v) . '; ';
    }
    $json = (string) shell_exec($prefix . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg($root) . ' 2>&1');
    $data = json_decode($json, true);
    return is_array($data) ? $data : ['error' => $json];
};

$a = $run([]);
$check(!isset($a['error']), 'no env: nothing fatal');
$check(($a['unset_same_as_old'] ?? false) === true, 'no env: tokens are unchanged, existing links stay valid');
$check(($a['old_valid'] ?? false) && ($a['short_old'] ?? false), 'no env: old full and short tokens work');
$check(($a['junk'] ?? true) === false, 'junk tokens are rejected');
$check(in_array('FOLIO_APP_SECRET', $a['warn'] ?? [], true) && in_array('FOLIO_AUTH_SECRET', $a['warn'] ?? [], true), 'no env: names of missing vars are listed');

$secret = 'unit-test-secret-not-real-0123456789';
$b = $run(['FOLIO_APP_SECRET' => $secret]);
$check(($b['new_differs'] ?? false) === true, 'with secret: new tokens differ from the guessable ones');
$check(($b['new_valid'] ?? false) && ($b['old_valid'] ?? false), 'with secret: new and previously issued links both work');
$check(($b['short_new'] ?? false) && ($b['short_old'] ?? false), 'with secret: short QR tokens work for both');
$check(!in_array('FOLIO_APP_SECRET', $b['warn'] ?? [], true), 'with secret: warning clears');

$c = $run(['FOLIO_APP_SECRET' => $secret, 'FOLIO_SHARE_LEGACY' => '0']);
$check(($c['new_valid'] ?? false) === true && ($c['old_valid'] ?? true) === false && ($c['short_old'] ?? true) === false, 'legacy switch off: only new tokens accepted');

$d = $run(['FOLIO_APP_SECRET' => 'short']);
$check(($d['unset_same_as_old'] ?? false) === true, 'too-short secret is ignored safely');
@unlink($file);


/* Vault: old entries keep opening after FOLIO_VAULT_KEY is set; new ones use the key. */
$sales = (string) file_get_contents($root . '/includes/sales.php');
$a = strpos($sales, 'function sales_vault_key');
$b = strpos($sales, 'function sales_vault_list');
$vaultSrc = substr($sales, (int) $a, (int) $b - (int) $a);
$vp = "<?php\ndefine('ROOT_PATH', '/srv/app');\n" . $vaultSrc . <<<'PHP'

$mode = $argv[1];
if ($mode === 'make') {
    echo sales_vault_encrypt('hunter2-test');
} else {
    echo json_encode(['plain' => sales_vault_decrypt($argv[2]), 'prefix' => substr($argv[2], 0, 3)]);
}
PHP;
$vf = tempnam(sys_get_temp_dir(), 'vt') . '.php';
file_put_contents($vf, $vp);
$vrun = static function (array $env, string ...$args) use ($vf): string {
    $prefix = 'unset FOLIO_VAULT_KEY; ';
    foreach ($env as $k => $v) {
        $prefix .= 'export ' . $k . '=' . escapeshellarg($v) . '; ';
    }
    return (string) shell_exec($prefix . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($vf) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1');
};
$oldBlob = $vrun([], 'make');
$check(!str_starts_with($oldBlob, 'v2:') && $oldBlob !== '', 'vault without key keeps the old format');
$withKey = ['FOLIO_VAULT_KEY' => 'unit-test-vault-key-0123456789'];
$opened = json_decode($vrun($withKey, 'open', $oldBlob), true);
$check(($opened['plain'] ?? '') === 'hunter2-test', 'old vault entry still opens after the key is set');
$newBlob = $vrun($withKey, 'make');
$check(str_starts_with($newBlob, 'v2:'), 'new vault entry is written with the key');
$opened = json_decode($vrun($withKey, 'open', $newBlob), true);
$check(($opened['plain'] ?? '') === 'hunter2-test', 'new vault entry opens with the key');
$check(json_decode($vrun([], 'open', $newBlob), true)['plain'] === '', 'new entry does not open without the key (and does not crash)');
@unlink($vf);


/* Sign-in cookie: set FOLIO_AUTH_SECRET without signing anyone out. */
$ap = <<<'PHP'
<?php
define('ROOT_PATH', $argv[1]);
require ROOT_PATH . '/includes/helpers.php';
require ROOT_PATH . '/includes/session_store.php';
if ($argv[2] === 'issue') {
    echo folio_auth_token_issue(7);
} else {
    $p = folio_auth_token_parse($argv[3]);
    echo $p ? 'valid:' . $p['user_id'] : 'rejected';
}
PHP;
$af = tempnam(sys_get_temp_dir(), 'au') . '.php';
file_put_contents($af, $ap);
$arun = static function (array $env, string ...$args) use ($af, $root): string {
    $prefix = 'unset FOLIO_AUTH_SECRET; unset FOLIO_AUTH_LEGACY; ';
    foreach ($env as $k => $v) {
        $prefix .= 'export ' . $k . '=' . escapeshellarg($v) . '; ';
    }
    return trim((string) shell_exec($prefix . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($af) . ' ' . escapeshellarg($root) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1'));
};
$oldCookie = $arun([], 'issue');
$strong = ['FOLIO_AUTH_SECRET' => 'unit-test-auth-secret-0123456789'];
$check($arun([], 'parse', $oldCookie) === 'valid:7', 'auth cookie works with no env');
$check($arun($strong, 'parse', $oldCookie) === 'valid:7', 'existing cookie still works after the secret is set (nobody signed out)');
$newCookie = $arun($strong, 'issue');
$check($arun($strong, 'parse', $newCookie) === 'valid:7', 'cookie signed with the new secret works');
$check($arun([], 'parse', $newCookie) === 'rejected', 'new cookie does not verify with the guessable secret');
$check($arun($strong + ['FOLIO_AUTH_LEGACY' => '0'], 'parse', $oldCookie) === 'rejected', 'legacy switch off: old cookie is rejected');
$check($arun($strong, 'parse', 'garbage|1|' . str_repeat('a', 64)) === 'rejected', 'forged cookie is rejected');
@unlink($af);

$share = (string) file_get_contents($root . '/share.php');
$check(str_contains($share, 'document_share_token_valid('), 'share page uses the validator');
$pay = (string) file_get_contents($root . '/payment_receipt.php');
$check(str_contains($pay, 'payment_receipt_token_valid('), 'payment receipt page uses the validator');
$layout = (string) file_get_contents($root . '/includes/layout.php');
$check(str_contains($layout, 'folio_security_env_warnings()') && str_contains($layout, 'folio_is_live_host()'), 'platform admin sees the setup warning on live only');

echo $fail === 0 ? "\nAll token secret checks passed.\n" : "\n{$fail} check(s) FAILED.\n";
exit($fail === 0 ? 0 : 1);
