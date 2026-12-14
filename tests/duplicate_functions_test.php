<?php
declare(strict_types=1);

/**
 * Fail if any top-level function is declared twice across includes/*.php
 * (the production outage class of bug: Cannot redeclare …).
 *
 * Run: php tests/duplicate_functions_test.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__) . '/includes';
$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
foreach ($it as $file) {
    if ($file->isFile() && str_ends_with($file->getFilename(), '.php')) {
        $files[] = $file->getPathname();
    }
}
sort($files);

/** @var array<string, list<string>> $decls */
$decls = [];
$fail = 0;

foreach ($files as $path) {
    $code = (string) file_get_contents($path);
    $tokens = token_get_all($code);
    $depth = 0; // brace depth: only depth 0 functions are top-level
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i];
        if (is_array($t)) {
            if ($t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
            }
            if ($t[0] !== T_FUNCTION) {
                continue;
            }
            // Skip anonymous / arrow-ish: next meaningful token must be a name.
            $j = $i + 1;
            while ($j < $n) {
                $u = $tokens[$j];
                if (is_array($u) && in_array($u[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    $j++;
                    continue;
                }
                break;
            }
            if ($j >= $n) {
                continue;
            }
            $u = $tokens[$j];
            // function (&$x) or function () - anonymous
            if (!is_array($u) || $u[0] !== T_STRING) {
                continue;
            }
            if ($depth !== 0) {
                continue; // class / trait method
            }
            $name = $u[1];
            $line = (int) $u[2];
            $rel = 'includes/' . substr($path, strlen($root) + 1);
            $decls[$name][] = $rel . ':' . $line;
            continue;
        }
        if ($t === '{') {
            $depth++;
        } elseif ($t === '}') {
            $depth = max(0, $depth - 1);
        }
    }
}

$dups = array_filter($decls, static fn (array $locs): bool => count($locs) > 1);
if ($dups) {
    foreach ($dups as $name => $locs) {
        echo "FAIL duplicate function {$name}\n";
        foreach ($locs as $loc) {
            echo "  {$loc}\n";
        }
        $fail++;
    }
} else {
    echo 'ok   no duplicate top-level functions in includes/ (' . count($decls) . " names)\n";
}

// Sanity: order_by_public must exist exactly once (renew.php depends on it).
$obp = $decls['order_by_public'] ?? [];
if (count($obp) === 1) {
    echo 'ok   order_by_public once at ' . $obp[0] . "\n";
} else {
    echo 'FAIL order_by_public count=' . count($obp) . "\n";
    $fail++;
}

echo $fail === 0 ? "PASS\n" : "{$fail} FAILED\n";
exit($fail === 0 ? 0 : 1);
