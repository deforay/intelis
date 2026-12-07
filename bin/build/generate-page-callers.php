<?php

/**
 * Writes app/system/page-callers.php: for each page under app/, the files
 * whose source names it (see App\Utilities\PageCallerScanner).
 *
 * The ACL reads this map to decide who may call a helper that has no
 * privilege of its own. The pre-commit hook runs this on the staged files of
 * every commit that changes app/ or public/assets/js/, and adds the result to
 * the commit. With --check it changes nothing and exits 1 when the file is out
 * of date, so composer qc catches a commit made without the hook.
 *
 * Usage: php bin/build/generate-page-callers.php [--check] [--root=<dir>] [--output=<file>]
 *
 *   --root    the folder holding app/ and public/assets/js/ to scan (default: this repo)
 *   --output  the file to write or check (default: <repo>/app/system/page-callers.php)
 */

declare(strict_types=1);

require __DIR__ . '/../lib/help.php';
bin_help_if_requested(__FILE__);

require __DIR__ . '/../../vendor/autoload.php';

use App\Utilities\PageCallerScanner;

$options = getopt('', ['check', 'root:', 'output:']);
$root = rtrim((string) ($options['root'] ?? __DIR__ . '/../..'), '/');
$target = (string) ($options['output'] ?? __DIR__ . '/../../app/system/page-callers.php');

$appDir = realpath($root . '/app');
if ($appDir === false) {
    fwrite(STDERR, "No app/ folder under $root\n");
    exit(1);
}
$jsDir = realpath($root . '/public/assets/js');
$map = (new PageCallerScanner($appDir, $jsDir === false ? null : $jsDir))->scan();

$lines = [
    "<?php",
    "",
    "// SYSTEM GENERATED FILE. DO NOT EDIT.",
    "// Rebuild with: php bin/build/generate-page-callers.php",
    "",
    "return [",
];
foreach ($map as $page => $callers) {
    $lines[] = '    ' . var_export($page, true) . ' => [';
    foreach ($callers as $caller) {
        $lines[] = '        ' . var_export($caller, true) . ',';
    }
    $lines[] = '    ],';
}
$lines[] = '];';
$content = implode("\n", $lines) . "\n";

if (isset($options['check'])) {
    $current = is_file($target) ? (string) file_get_contents($target) : '';
    if ($current !== $content) {
        fwrite(STDERR, "app/system/page-callers.php is out of date. Run: php bin/build/generate-page-callers.php\n");
        exit(1);
    }
    echo "page-callers: up to date (" . count($map) . " pages)\n";
    exit(0);
}

file_put_contents($target, $content);
echo "page-callers: wrote " . count($map) . " pages\n";
