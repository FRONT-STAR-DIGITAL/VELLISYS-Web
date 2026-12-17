<?php
declare(strict_types=1);

/** Download, PDF, sheet, JSON and export endpoints enforce the same permissions as the HTML pages. */
$root = dirname(__DIR__);
$fail = 0;
$check = static function (bool $ok, string $label) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $fail++;
    }
};
$src = static fn (string $f): string => (string) file_get_contents($GLOBALS['root'] . '/' . $f);

foreach ([
    'document_download.php' => "require_endpoint_access('document_download.php'",
    'document_pdf.php' => "require_endpoint_access('document_pdf.php'",
    'document_sheet.php' => "require_endpoint_access('document_sheet.php'",
    'document_api.php' => "require_endpoint_access('document_api.php'",
    'export.php' => 'require_endpoint_access(',
] as $file => $needle) {
    $code = $src($file);
    $check(str_contains($code, $needle), "{$file} checks permission");
    $check(strpos($code, $needle) > strpos($code, 'require_member()'), "{$file} checks after sign-in");
}
$export = $src('export.php');
foreach (['clients', 'party', 'debtors', 'creditors', 'reports'] as $t) {
    $check(preg_match("/'{$t}' => '[a-z]+\.php'/", $export) === 1, "export type {$t} is mapped to its page permission");
}
$check(substr_count($export, 'require_endpoint_access(') >= 3, 'plain list export and single document export are gated');

/* Behaviour of the helper itself, run in a child process so exit() can be observed. */
$auth = $src('includes/auth.php');
preg_match('/function require_endpoint_access\(.*?\n\}\n/s', $auth, $fn);
$check(!empty($fn[0]), 'helper source found');
$script = <<<'PHP'
<?php
$allowed = ($argv[1] ?? '') === 'allow';
$mode = $argv[2] ?? 'page';
function user_can_open(string $s, string $k = ''): bool { global $allowed; return $allowed; }
function flash($m, $t = 'ok') { echo "FLASH:$m\n"; }
function redirect($to) { echo "REDIRECT:$to\n"; exit; }
function security_log($e, $d = '') { echo "LOG:$e $d\n"; }
FN
require_endpoint_access('x.php', 'invoice', $mode);
echo "CONTINUED\n";
PHP;
$script = str_replace('FN', $fn[0] ?? '', $script);
$tmp = tempnam(sys_get_temp_dir(), 'ea') . '.php';
file_put_contents($tmp, $script);
$run = static fn (string $a, string $m): string => (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp) . " $a $m 2>&1");
$check(trim($run('allow', 'page')) === 'CONTINUED', 'allowed user continues');
$out = $run('deny', 'page');
$check(str_contains($out, 'REDIRECT:dashboard.php') && !str_contains($out, 'CONTINUED') && str_contains($out, 'LOG:access_denied'), 'denied page request goes back to the desk and is logged');
$out = $run('deny', 'json');
$check(str_contains($out, '"ok":false') && !str_contains($out, 'CONTINUED'), 'denied JSON request gets an error, no data');
$out = $run('deny', 'text');
$check(str_contains($out, 'cannot open') && !str_contains($out, 'CONTINUED'), 'denied plain request stops');
@unlink($tmp);

echo $fail === 0 ? "\nAll endpoint access checks passed.\n" : "\n{$fail} check(s) FAILED.\n";
exit($fail === 0 ? 0 : 1);
