<?php
declare(strict_types=1);

/** Default credentials: a deploy must never reset the super admin password, and demo keys stay local. */
$root = dirname(__DIR__);
$fail = 0;
$check = static function (bool $ok, string $label) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $fail++;
    }
};
$src = static fn (string $f): string => (string) file_get_contents($GLOBALS['root'] . '/' . $f);

$migrate = $src('includes/migrate.php');
$a = strpos($migrate, 'function folio_ensure_platform_admin');
$b = strpos($migrate, 'function folio_migrate_website_orders');
$body = substr($migrate, (int) $a, (int) $b - (int) $a);
$check($a !== false && $b > $a, 'platform admin ensure function found');
$check(!preg_match('/UPDATE users SET[^;]*password_hash/', $body), 'existing platform admin password is never overwritten');
$check(str_contains($body, 'INSERT INTO users'), 'platform admin is still created when missing');
$check(str_contains($body, 'FOLIO_PLATFORM_ADMIN_PASSWORD'), 'first-run password can come from the environment');
$check(!str_contains($body, "password_hash('vellisys-admin-2026'"), 'no inline default hash in the ensure function');

/* Demo keys panel is local only. */
require_once $root . '/config/env.php';
$old = $_SERVER['HTTP_HOST'] ?? null;
foreach ([
    ['localhost:8080', false, true],
    ['127.0.0.1', false, true],
    ['www.vellisys.com', false, false],
    ['preview.example.org', false, false],
    ['203.0.113.5', false, false],
] as [$host, $live, $local]) {
    $_SERVER['HTTP_HOST'] = $host;
    $check(folio_is_local_dev_host() === $local, "demo keys on host {$host}: " . ($local ? 'shown' : 'hidden'));
}
putenv('FOLIO_LIVE=1');
$_SERVER['HTTP_HOST'] = 'localhost';
$check(folio_is_local_dev_host() === false, 'FOLIO_LIVE=1 hides demo keys even for a localhost Host header');
putenv('FOLIO_LIVE');
$_SERVER['HTTP_HOST'] = 'preview.example.org';
putenv('FOLIO_SHOW_DEMO_KEYS=1');
$check(folio_is_local_dev_host() === true, 'FOLIO_SHOW_DEMO_KEYS=1 opts in explicitly');
putenv('FOLIO_SHOW_DEMO_KEYS');
if ($old === null) {
    unset($_SERVER['HTTP_HOST']);
} else {
    $_SERVER['HTTP_HOST'] = $old;
}

$login = $src('login.php');
$check(str_contains($login, '$showDemoKeys = folio_is_local_dev_host();'), 'login page uses the local-only gate');
$install = $src('install.php');
$check(str_contains($install, 'already has users'), 'installer refuses a database that already has users');
$check(strpos($install, 'already has users') < strpos($install, "file_get_contents(ROOT_PATH . '/sql/schema.sql')"), 'installer guard runs before the schema is applied');

$sql = $src('sql/vellisys-hostinger-import.sql');
$check(!str_contains(substr($sql, 0, 600), 'vellisys-admin-2026') && !str_contains(substr($sql, 0, 600), 'folio2026'), 'SQL dump header no longer lists logins');
$readme = $src('README.md');
$check(!str_contains($readme, 'Password: `vellisys-admin-2026`'), 'README no longer prints the super admin password');

echo $fail === 0 ? "\nAll security default checks passed.\n" : "\n{$fail} check(s) FAILED.\n";
exit($fail === 0 ? 0 : 1);
