<?php
declare(strict_types=1);

/** Root .htaccess rules and error display settings. Apache itself is not available here, so the patterns are exercised with PCRE. */
$root = dirname(__DIR__);
$fail = 0;
$check = static function (bool $ok, string $label) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $fail++;
    }
};
$ht = (string) file_get_contents($root . '/.htaccess');

preg_match_all('/^\s*RewriteRule\s+(\S+)\s+-\s+\[([^\]]*F[^\]]*)\]\s*$/m', $ht, $m, PREG_SET_ORDER);
$check(count($m) === 3, 'three forbidden-path rules present');
$matches = static function (string $path) use ($m): bool {
    foreach ($m as $rule) {
        $flags = $rule[2];
        $re = '~' . $rule[1] . '~' . (str_contains($flags, 'NC') ? 'i' : '');
        if (preg_match($re, $path) === 1) {
            return true;
        }
    }
    return false;
};
foreach ([
    'tests/records_test.php', 'tests', 'scripts/dev-server.sh', 'src/lib/x.ts', 'storage/cache/a.ser', 'storage/sessions/sess_1',
    'sql/schema.sql', 'config/pesapal.php', 'includes/auth.php', 'node_modules/x/y.js',
    'Dockerfile', 'docker-compose.yml', 'DOKPLOY.md', 'README.md', 'package.json', 'package-lock.json', 'tsconfig.json', 'vite.pdf.config.ts', '.dockerignore',
    'uploads/logos/evil.php', 'uploads/logos/evil.PHP', 'uploads/logos/evil.phtml', 'uploads/x/y/evil.php5', 'uploads/logos/evil.php/x.png',
] as $blocked) {
    $check($matches($blocked), "blocked: {$blocked}");
}
foreach ([
    'index.php', 'login.php', 'records.php', 'document_view.php', 'sw.js', 'manifest.php', 'offline.html',
    'assets/css/app.css', 'assets/js/app.js', 'assets/img/logo.png', 'assets/fonts/a.woff2',
    'uploads/logos/Vs-1234.png', 'uploads/landing/photo.jpg', 'uploads/logos/mark.svg', 'uploads/branches/c1-b2-ab.webp',
    'testsuite.php', 'sources.php', 'scripts.php', 'sql_help.php', 'storage_help.php', 'config.php',
] as $allowed) {
    $check(!$matches($allowed), "allowed: {$allowed}");
}
$check(str_contains($ht, 'Options -Indexes'), 'directory listing is off');
$check(preg_match('/<FilesMatch "\\\\\.svg\$">\s*Header set Content-Security-Policy "[^"]*sandbox"/', $ht) === 1, 'uploaded SVGs are served sandboxed');
$check(strpos($ht, 'RewriteEngine On') < strpos($ht, 'tests|scripts'), 'deny rules sit inside the rewrite block');

$boot = (string) file_get_contents($root . '/includes/bootstrap.php');
$check(str_contains($boot, "@ini_set('display_errors', '0')") && str_contains($boot, 'FOLIO_DEBUG'), 'bootstrap hides PHP errors unless FOLIO_DEBUG=1');
$check(strpos($boot, 'display_errors') < strpos($boot, 'session_start()'), 'error display is switched off before the session starts');
$docker = (string) file_get_contents($root . '/Dockerfile');
foreach (["display_errors=Off", "log_errors=On", "expose_php=Off", 'ServerTokens Prod'] as $needle) {
    $check(str_contains($docker, $needle), "Dockerfile sets {$needle}");
}
$check(str_contains($docker, 'php:8.3.36-apache'), 'PHP base image stays pinned');

echo $fail === 0 ? "\nAll web hardening checks passed.\n" : "\n{$fail} check(s) FAILED.\n";
exit($fail === 0 ? 0 : 1);
