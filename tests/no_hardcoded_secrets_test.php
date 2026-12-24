<?php
declare(strict_types=1);

/** Config files read secrets from the host env only; nothing fatal when they are missing; old stored data still opens. */
$root = dirname(__DIR__);
$fail = 0;
$check = static function (bool $ok, string $label) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $fail++;
    }
};

$envNames = ['FOLIO_LIVE', 'FOLIO_DB_PASS', 'FOLIO_DB_HOST', 'FOLIO_DB_NAME', 'FOLIO_DB_USER', 'FOLIO_SMTP_PASS', 'FOLIO_MAIL_SECRET', 'PESAPAL_CONSUMER_KEY', 'PESAPAL_CONSUMER_SECRET', 'FOLIO_REDIS_PASS'];
$runCfg = static function (string $file, array $env) use ($root, $envNames): array {
    $prefix = '';
    foreach ($envNames as $k) {
        $prefix .= 'unset ' . $k . '; ';
    }
    foreach ($env as $k => $v) {
        $prefix .= 'export ' . $k . '=' . escapeshellarg($v) . '; ';
    }
    $code = 'echo json_encode(require ' . var_export($root . '/' . $file, true) . ');';
    $out = (string) shell_exec($prefix . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1');
    $data = json_decode($out, true);
    return is_array($data) ? $data : ['error' => $out];
};

$db = $runCfg('config/database.php', ['FOLIO_LIVE' => '1']);
$check(!isset($db['error']) && ($db['pass'] ?? 'x') === '', 'live host with no FOLIO_DB_PASS: empty password, no fatal error');
$check(($runCfg('config/database.php', ['FOLIO_LIVE' => '1', 'FOLIO_DB_PASS' => 'from-env'])['pass'] ?? '') === 'from-env', 'FOLIO_DB_PASS is used when set');

$mail = $runCfg('config/mail.php', []);
$check(!isset($mail['error']) && $mail['password'] === '' && $mail['secret'] === '', 'mail config without env: empty, no fatal error');
$mail = $runCfg('config/mail.php', ['FOLIO_SMTP_PASS' => 'smtp-from-env', 'FOLIO_MAIL_SECRET' => 'mail-secret-from-env-0123']);
$check($mail['password'] === 'smtp-from-env' && $mail['secret'] === 'mail-secret-from-env-0123', 'mail config reads env first');

$pp = $runCfg('config/pesapal.php', []);
$check(!isset($pp['error']) && $pp['consumer_key'] === '' && $pp['consumer_secret'] === '', 'pesapal config without env: empty, no fatal error');
$pp = $runCfg('config/pesapal.php', ['PESAPAL_CONSUMER_KEY' => ' k-env ', 'PESAPAL_CONSUMER_SECRET' => 's-env']);
$check($pp['consumer_key'] === 'k-env' && $pp['consumer_secret'] === 's-env', 'pesapal config reads env (trimmed)');

/* Nothing sensitive is left in tracked source. The patterns are shape checks, not the values. */
$files = array_filter(explode("\n", (string) shell_exec('cd ' . escapeshellarg($root) . ' && git ls-files -- config includes "*.php" docker-compose.yml')));
$hits = [];
foreach ($files as $f) {
    $src = (string) @file_get_contents($root . '/' . $f);
    if (preg_match('/getenv\(\'(PESAPAL_CONSUMER_(KEY|SECRET)|FOLIO_SMTP_PASS)\'\)\s*\?:\s*\'[^\']+\'/', $src)) {
        $hits[] = $f;
    }
    if ($f === 'config/database.php' && preg_match("/FOLIO_DB_PASS', '[^']+'/", $src)) {
        $hits[] = $f;
    }
}
$check($hits === [], 'no non-empty fallback for DB, SMTP or Pesapal secrets in config');

/* Pesapal fails politely when unset. */
$pe = (string) file_get_contents($root . '/includes/pesapal.php');
$check(str_contains($pe, '!pesapal_configured()') && str_contains($pe, 'not switched on yet'), 'missing Pesapal keys give a friendly message, not an API call');

$check(str_contains($pe, 'function pesapal_configured') && preg_match('/function order_hosted_pay_url.*?pesapal_configured\(\)/s', $pe) === 1, 'no hosted payment link is offered while keys are missing');
$check(str_contains((string) file_get_contents($root . '/includes/renewal.php'), 'pesapal_configured()'), 'renewal resume does not reuse an old payment link while keys are missing');

$tokFn = substr($pe, (int) strpos($pe, 'function pesapal_token'), 600);
$check(strpos($tokFn, 'pesapal_configured()') !== false && strpos($tokFn, 'pesapal_configured()') < strpos($tokFn, 'pesapal_token.json'), 'a cached token is never used while keys are missing');

/* Warnings list. */
define('ROOT_PATH', $root);
require_once $root . '/includes/helpers.php';
foreach ($envNames as $k) {
    putenv($k);
}
$warn = folio_security_env_warnings();
foreach (['FOLIO_DB_PASS', 'FOLIO_SMTP_PASS', 'PESAPAL_CONSUMER_KEY', 'PESAPAL_CONSUMER_SECRET', 'FOLIO_MAIL_SECRET', 'FOLIO_APP_SECRET'] as $name) {
    $check(in_array($name, $warn, true), "admin warning lists {$name} when unset");
}
putenv('FOLIO_DB_PASS=x');
putenv('PESAPAL_CONSUMER_KEY=x');
$warn = folio_security_env_warnings();
$check(!in_array('FOLIO_DB_PASS', $warn, true) && !in_array('PESAPAL_CONSUMER_KEY', $warn, true), 'warning clears per variable once set');
putenv('FOLIO_REDIS_PASS=vellisys-redis-change-me');
$check(count(array_filter(folio_security_env_warnings(), static fn ($w) => str_starts_with($w, 'FOLIO_REDIS_PASS'))) === 1, 'published Redis default password is flagged');
foreach ($envNames as $k) {
    putenv($k);
}
$check(implode(' ', folio_security_env_warnings()) !== '' && !preg_match('/[=:]\s*\S{20,}/', implode(' ', folio_security_env_warnings())), 'warnings contain names only');

/* Company mailbox passwords saved before the change still decrypt. */
$smtp = (string) file_get_contents($root . '/includes/smtp.php');
$a = strpos($smtp, 'function mail_secret_key');
$b = strpos($smtp, 'function mail_normalize_secret');
$b = $b === false ? strpos($smtp, 'function mail_decrypt_secret') : $b;
$c = strpos($smtp, 'function mail_decrypt_secret');
$end = strpos($smtp, "\n}\n", (int) $c) + 3;
$mailFns = substr($smtp, (int) $a, $end - (int) $a);
$probe = "<?php\nfunction mail_config(): array { return ['secret' => getenv('FOLIO_MAIL_SECRET') ?: '']; }\n"
    . "function mail_normalize_secret(string \$s, ?string \$p = null): string { return \$s; }\n"
    . $mailFns . "\n"
    . "if (\$argv[1] === 'make') { echo mail_encrypt_secret('box-pass-1'); } else { echo mail_decrypt_secret(\$argv[2]); }\n";
$pf = tempnam(sys_get_temp_dir(), 'mp') . '.php';
file_put_contents($pf, $probe);
$mrun = static function (array $env, string ...$args) use ($pf): string {
    $prefix = 'unset FOLIO_MAIL_SECRET; ';
    foreach ($env as $k => $v) {
        $prefix .= 'export ' . $k . '=' . escapeshellarg($v) . '; ';
    }
    return trim((string) shell_exec($prefix . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($pf) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1'));
};
$old = $mrun([], 'make');
$check($old !== '' && !str_starts_with($old, 'v2:'), 'without FOLIO_MAIL_SECRET new mailbox passwords use the old format');
$withEnv = ['FOLIO_MAIL_SECRET' => 'mail-secret-from-env-0123'];
$check($mrun($withEnv, 'open', $old) === 'box-pass-1', 'mailbox password saved before the change still opens once the env secret is set');
$new = $mrun($withEnv, 'make');
$check(str_starts_with($new, 'v2:') && $mrun($withEnv, 'open', $new) === 'box-pass-1', 'new mailbox passwords are written under the env secret and open');
@unlink($pf);

echo $fail === 0 ? "\nAll hardcoded-secret checks passed.\n" : "\n{$fail} check(s) FAILED.\n";
exit($fail === 0 ? 0 : 1);
