<?php
declare(strict_types=1);

/** Security headers: modest HSTS, enforced frame/base rules, full CSP in Report-Only mode, report endpoint. */
define('ROOT_PATH', dirname(__DIR__));
require ROOT_PATH . '/config/env.php';
require ROOT_PATH . '/includes/helpers.php';

$fail = 0;
$check = static function (bool $ok, string $label) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $fail++;
    }
};
$find = static function (array $headers, string $name): ?string {
    foreach ($headers as $h) {
        if (stripos($h, $name . ':') === 0) {
            return $h;
        }
    }
    return null;
};
foreach (['FOLIO_HSTS_SUBDOMAINS', 'FOLIO_CSP_REPORT'] as $k) {
    putenv($k);
}

$https = folio_security_headers(true, 'dashboard.php');
$http = folio_security_headers(false, 'dashboard.php');
$check($find($https, 'Strict-Transport-Security') === 'Strict-Transport-Security: max-age=15552000', 'HSTS is 180 days with no subdomain pinning');
$check($find($http, 'Strict-Transport-Security') === null, 'no HSTS on plain http');
putenv('FOLIO_HSTS_SUBDOMAINS=1');
$check(str_contains((string) $find(folio_security_headers(true), 'Strict-Transport-Security'), 'includeSubDomains'), 'subdomains only when asked for');
putenv('FOLIO_HSTS_SUBDOMAINS');

foreach (['X-Content-Type-Options: nosniff', 'X-Frame-Options: SAMEORIGIN', 'Referrer-Policy: strict-origin-when-cross-origin'] as $line) {
    $check(in_array($line, $http, true), "keeps {$line}");
}
$check(in_array("Content-Security-Policy: frame-ancestors 'self'; base-uri 'self'", $http, true), 'enforced CSP holds only frame-ancestors and base-uri');
$enforced = (string) $find($http, 'Content-Security-Policy');
$check(!str_contains($enforced, 'script-src') && !str_contains($enforced, 'default-src') && !str_contains($enforced, 'object-src'), 'nothing that could break inline scripts, styles or the PDF viewer is enforced');

$ro = (string) $find($http, 'Content-Security-Policy-Report-Only');
$check($ro !== '', 'full policy is sent as Report-Only');
$check(str_contains($ro, "script-src 'self' 'unsafe-inline'") && str_contains($ro, "style-src 'self' 'unsafe-inline'"), 'report-only policy allows the inline scripts and styles the app uses');
$check(str_contains($ro, 'report-uri csp_report.php') && str_contains($ro, 'https://api.qrserver.com'), 'reports go to csp_report.php and the QR image host is allowed');
$check($find(folio_security_headers(true, 'csp_report.php'), 'Content-Security-Policy-Report-Only') === null, 'the report endpoint does not report on itself');
putenv('FOLIO_CSP_REPORT=0');
$check($find(folio_security_headers(true), 'Content-Security-Policy-Report-Only') === null, 'FOLIO_CSP_REPORT=0 switches reporting off');
putenv('FOLIO_CSP_REPORT');

/* Every inline script and style the pages ship must be allowed by the policy that ends up enforced later: record what is used. */
$inline = 0;
foreach (glob(ROOT_PATH . '/*.php') ?: [] as $f) {
    $inline += preg_match('/<script(?![^>]*\bsrc=)[^>]*>/i', (string) file_get_contents($f)) ? 1 : 0;
}
$check($inline > 0, 'pages do use inline scripts, which is why script-src is not enforced yet');

/* Report endpoint. */
$one = csp_report_summary(json_encode(['csp-report' => [
    'violated-directive' => "script-src 'self' 'unsafe-inline'",
    'blocked-uri' => 'https://evil.example/x.js?token=SECRET',
    'document-uri' => 'https://app.vellisys.com/share.php?id=1&t=SECRET',
]]));
$check($one !== null && str_contains($one, 'directive=script-src') && str_contains($one, 'blocked=https://evil.example/x.js'), 'report summary names the directive and blocked host');
$check(!str_contains((string) $one, 'SECRET') && !str_contains((string) $one, '?'), 'query strings (tokens) are stripped from the log line');
$newer = csp_report_summary(json_encode([['type' => 'csp-violation', 'body' => ['effectiveDirective' => 'img-src', 'blockedURL' => 'https://x.test/a.png', 'documentURL' => 'https://app.vellisys.com/dashboard.php']]]));
$check($newer !== null && str_contains($newer, 'directive=img-src'), 'Reporting API format is understood');
$check(csp_report_summary('not json') === null && csp_report_summary('{"a":1}') === null && csp_report_summary('') === null, 'junk bodies are ignored');
$long = csp_report_summary(json_encode(['csp-report' => ['blocked-uri' => str_repeat('a', 5000), 'violated-directive' => 'x']]));
$check(strlen((string) $long) < 400, 'log line length is capped');
$src = (string) file_get_contents(ROOT_PATH . '/csp_report.php');
$check(str_contains($src, '204') && str_contains($src, "folio_ip_rate_count('csp-report'") && !str_contains($src, 'db_exec'), 'endpoint answers 204, is rate limited and stores nothing');
$boot = (string) file_get_contents(ROOT_PATH . '/includes/bootstrap.php');
$check(str_contains($boot, 'folio_security_headers('), 'bootstrap sends the headers');

echo $fail === 0 ? "\nAll security header checks passed.\n" : "\n{$fail} check(s) FAILED.\n";
exit($fail === 0 ? 0 : 1);
