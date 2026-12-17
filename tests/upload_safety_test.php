<?php
declare(strict_types=1);

/** Logo and photo uploads: unsafe SVG and fake pictures are refused on every path, real logos still pass. */
define('ROOT_PATH', dirname(__DIR__));
require ROOT_PATH . '/includes/helpers.php';

$fail = 0;
$check = static function (bool $ok, string $label) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $fail++;
    }
};

$good = [
    'plain logo' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10" fill="#123"/></svg>',
    'xml header with version' => '<?xml version="1.0" encoding="UTF-8"?><svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="20" height="20"><defs><linearGradient id="g"><stop offset="0" stop-color="#fff"/></linearGradient></defs><text x="1" y="9">Position = 1, Promotion</text><image xlink:href="data:image/png;base64,iVBORw0KGgo="/></svg>',
    'inline style' => '<svg xmlns="http://www.w3.org/2000/svg"><style>.a{fill:#c00}</style><path class="a" d="M0 0h5v5z"/></svg>',
];
foreach ($good as $name => $svg) {
    $check(svg_markup_is_safe($svg), "safe svg accepted: {$name}");
}
$bad = [
    'script tag' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
    'onload' => '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>',
    'slash onload' => '<svg/onload=alert(1)>',
    'single quote handler' => "<svg xmlns='http://www.w3.org/2000/svg'><rect onclick='x()'/></svg>",
    'foreignObject' => '<svg><foreignObject><body xmlns="http://www.w3.org/1999/xhtml"></body></foreignObject></svg>',
    'javascript href' => '<svg><a href="javascript:alert(1)"><text>x</text></a></svg>',
    'entity' => '<!DOCTYPE svg [<!ENTITY x "y">]><svg>&x;</svg>',
    'html data uri' => '<svg><image href="data:text/html;base64,PHNjcmlwdD4="/></svg>',
    'iframe' => '<svg><iframe src="x"></iframe></svg>',
    'not an svg' => '<html><body>hi</body></html>',
    'empty' => '',
];
foreach ($bad as $name => $svg) {
    $check(!svg_markup_is_safe($svg), "unsafe svg refused: {$name}");
}

$tmp = tempnam(sys_get_temp_dir(), 'up');
file_put_contents($tmp, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
$check(uploaded_logo_problem($tmp, 'png') === null, 'real PNG passes');
file_put_contents($tmp, '<?php system($_GET["c"]); ?>');
$check(uploaded_logo_problem($tmp, 'png') !== null, 'script saved as .png is refused');
$check(uploaded_logo_problem($tmp, 'jpg') !== null, 'script saved as .jpg is refused');
file_put_contents($tmp, $good['plain logo']);
$check(uploaded_logo_problem($tmp, 'svg') === null, 'safe svg file passes');
file_put_contents($tmp, $bad['onload']);
$check(uploaded_logo_problem($tmp, 'SVG') !== null, 'unsafe svg file refused regardless of extension case');
@unlink($tmp);

foreach ([
    'includes/helpers.php' => ['store_company_logo_upload', 'create_company', 'save_branding_image'],
    'includes/branches.php' => ['store_branch_logo_upload'],
    'includes/sales.php' => ['sales_save_avatar'],
] as $file => $fns) {
    $src = (string) file_get_contents(ROOT_PATH . '/' . $file);
    $check(substr_count($src, 'uploaded_logo_problem(') + substr_count($src, 'svg_markup_is_safe(') >= 1, "{$file} validates uploads");
}
$h = (string) file_get_contents(ROOT_PATH . '/includes/helpers.php');
$check(substr_count($h, 'uploaded_logo_problem(') >= 3, 'company logo, new-company logo and shared image paths all validate');
$check(!str_contains($h, 'preg_match(\'/<script|javascript:|on\\w+'), 'old weaker svg check replaced');

echo $fail === 0 ? "\nAll upload safety checks passed.\n" : "\n{$fail} check(s) FAILED.\n";
exit($fail === 0 ? 0 : 1);
