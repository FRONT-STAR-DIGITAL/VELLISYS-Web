<?php
declare(strict_types=1);

/**
 * Desk-ready and invite letters: sign-in and tutorials URLs render as clickable links.
 * Run: php tests/desk_ready_links_test.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$fail = 0;
$check = static function (bool $ok, string $label) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $fail++;
    }
};

$root = dirname(__DIR__);
require $root . '/includes/helpers.php';

$login = 'https://www.vellisys.com/login.php';
$tutorials = 'https://www.vellisys.com/tutorials.php';
$body = "The Vellisys desk for Example Co is ready.\n\n"
    . "Sign in: {$login}\n"
    . "Email: desk@example.test\n"
    . "Your temporary password is issued separately.\n\n"
    . "A short tour:\n"
    . "1. Add a client on Clients.\n"
    . "6. Open Tutorials on the desk for screenshots of every tab.\n\n"
    . "Tutorials: {$tutorials}\n";

$html = plain_text_links_html($body);
$check(str_contains($html, '<a href="' . $login . '">' . $login . '</a>'), 'sign-in URL is a real link');
$check(str_contains($html, '<a href="' . $tutorials . '">' . $tutorials . '</a>'), 'tutorials URL is a real link');
$check(str_contains($html, 'The Vellisys desk for Example Co is ready.'), 'welcome sentence stays as written');
$check(str_contains($html, 'A short tour:'), 'tour heading stays as written');
$check(substr_count($html, '<br') >= 4, 'letter line breaks are kept');
$check(!str_contains($html, '<script'), 'no raw script tags');

$xss = plain_text_links_html('See https://evil.test/"><script>alert(1)</script>');
$check(!str_contains($xss, '<script>'), 'URL text is escaped inside the link');
$check(str_contains($xss, '&quot;') || str_contains($xss, '&#039;') || !str_contains($xss, '"><script'), 'quote in a URL cannot break out of href');

$punct = plain_text_links_html('Open ' . $login . '.');
$check(str_contains($punct, '<a href="' . $login . '">' . $login . '</a>.'), 'trailing period stays outside the link');

$js = plain_text_links_html('javascript:alert(1) and https://www.vellisys.com/login.php');
$check(!str_contains($js, 'href="javascript:'), 'javascript URLs are not linked');

$query = 'https://www.vellisys.com/login.php?email=desk@example.test&next=tutorials.php';
$queryHtml = plain_text_links_html('Sign in: ' . $query);
$check(str_contains($queryHtml, 'href="https://www.vellisys.com/login.php?email=desk@example.test&amp;next=tutorials.php"'), 'query URLs keep their parameters in href');

$src = static fn (string $f): string => (string) file_get_contents($root . '/' . $f);
$mailPage = $src('admin_mail.php');
$mailer = $src('includes/mailer.php');
$css = $src('assets/css/app.css');
$helpers = $src('includes/helpers.php');

$check(str_contains($helpers, 'function plain_text_links_html'), 'link helper is defined');
$check(str_contains($mailPage, 'plain_text_links_html((string) ($view[\'body\'] ?? \'\'))'), 'Email letter card renders stored URLs as links');
$check(!str_contains($mailPage, 'nl2br(h((string) ($view[\'body\'] ?? \'\')))'), 'Email letter card no longer prints the body as escaped plain text only');
$check(str_contains($mailer, 'plain_text_links_html($text)'), 'queued letter retry wraps URLs as links');
$check(str_contains($mailer, 'Sign in at <a href="\' . h($login) . \'"'), 'welcome HTML already links the sign-in URL');
$check(str_contains($mailer, 'Open <a href="\' . h($tutorials) . \'"'), 'welcome HTML already links Tutorials');
$check(str_contains($mailer, 'open <a href="\' . h(absolute_url(\'tutorials.php\'))'), 'live letter HTML links Tutorials');
$check(str_contains($mailer, 'If the button does not open, use <a href="\' . h($setup)'), 'setup letter fallback URL is a link');
$check(str_contains($mailer, '$nextHtml = \'Thank you. Your Vellisys desk is live. Sign in at <a href="\' . h($login)'), 'payment receipt desk-ready line links the sign-in URL');
$check(str_contains($css, '.mail-body a') && str_contains($css, 'overflow-wrap: anywhere'), 'letter links wrap on a narrow screen');

echo $fail === 0 ? "\nAll desk-ready link checks passed.\n" : "\n{$fail} check(s) FAILED.\n";
exit($fail === 0 ? 0 : 1);
