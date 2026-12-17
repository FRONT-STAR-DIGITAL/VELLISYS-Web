<?php
declare(strict_types=1);

function folio_http_host(): string
{
    return strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
}

function folio_is_live_host(): bool
{
    $flag = strtolower((string) (getenv('FOLIO_LIVE') ?: ''));
    if (in_array($flag, ['1', 'true', 'yes'], true)) {
        return true;
    }
    $host = folio_http_host();
    return $host === 'www.vellisys.com'
        || $host === 'vellisys.com'
        || str_ends_with($host, '.vellisys.com');
}

/** True only for a developer machine (or when FOLIO_SHOW_DEMO_KEYS=1). Never trusts a live host. */
function folio_is_local_dev_host(): bool
{
    if (folio_is_live_host()) {
        return false;
    }
    if (in_array(strtolower((string) (getenv('FOLIO_SHOW_DEMO_KEYS') ?: '')), ['1', 'true', 'yes'], true)) {
        return true;
    }
    $host = folio_http_host();
    return $host === 'localhost' || $host === '127.0.0.1' || $host === '[::1]'
        || str_ends_with($host, '.localhost') || str_ends_with($host, '.test') || str_ends_with($host, '.local');
}

/**
 * Response headers sent on every page. The enforced CSP only holds directives the app already obeys
 * (nothing may frame it from another site, no <base> hijack). The full policy runs in Report-Only mode:
 * the browser reports what it would block to csp_report.php and blocks nothing, so inline scripts and
 * styles keep working. HSTS is 180 days and does not cover subdomains unless FOLIO_HSTS_SUBDOMAINS=1.
 *
 * @return list<string>
 */
function folio_security_headers(bool $https, string $script = ''): array
{
    $headers = [
        'X-Content-Type-Options: nosniff',
        'X-Frame-Options: SAMEORIGIN',
        'Referrer-Policy: strict-origin-when-cross-origin',
        'Permissions-Policy: camera=(), microphone=(), geolocation=()',
        "Content-Security-Policy: frame-ancestors 'self'; base-uri 'self'",
    ];
    if ($https) {
        $sub = in_array(strtolower(trim((string) getenv('FOLIO_HSTS_SUBDOMAINS'))), ['1', 'true', 'yes'], true) ? '; includeSubDomains' : '';
        $headers[] = 'Strict-Transport-Security: max-age=15552000' . $sub;
    }
    $reportOff = in_array(strtolower(trim((string) getenv('FOLIO_CSP_REPORT'))), ['0', 'off', 'false', 'no'], true);
    if (!$reportOff && $script !== 'csp_report.php') {
        $headers[] = "Content-Security-Policy-Report-Only: default-src 'self'; script-src 'self' 'unsafe-inline'; "
            . "style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https://api.qrserver.com; font-src 'self' data:; "
            . "connect-src 'self'; frame-src 'self' blob: data:; worker-src 'self' blob:; object-src 'none'; "
            . "base-uri 'self'; form-action 'self'; frame-ancestors 'self'; report-uri csp_report.php";
    }
    return $headers;
}

function folio_request_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    $scheme = strtolower((string) ($_SERVER['REQUEST_SCHEME'] ?? ''));
    if ($scheme === 'https') {
        return true;
    }
    if (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '')) === 'on') {
        return true;
    }
    $fwd = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
    if ($fwd === '') {
        return false;
    }
    // Traefik may send "https" or "https,http".
    foreach (explode(',', $fwd) as $part) {
        if (trim($part) === 'https') {
            return true;
        }
    }
    return false;
}
