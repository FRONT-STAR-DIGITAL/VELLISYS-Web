<?php
declare(strict_types=1);

/**
 * Receives Content-Security-Policy-Report-Only reports from browsers and writes one security-log line each.
 * Public on purpose (browsers send no cookies or CSRF token), so it is size-limited, rate-limited per visitor,
 * stores nothing in the database and strips query strings from URLs before logging.
 */
require __DIR__ . '/includes/bootstrap.php';

http_response_code(204);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    exit;
}
if (folio_ip_rate_count('csp-report', 600) >= 60) {
    exit;
}
folio_ip_rate_hit('csp-report', 600);

$raw = (string) file_get_contents('php://input', false, null, 0, 8192);
$summary = csp_report_summary($raw);
if ($summary !== null) {
    security_log('csp_report', $summary);
}
exit;
