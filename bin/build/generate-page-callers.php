<?php

/**
 * Writes app/system/page-callers.php: for each page under app/, the files
 * whose source names it (see App\Utilities\PageCallerScanner).
 *
 * The ACL reads this map to decide who may call a helper that has no
 * privilege of its own. Run it after adding or moving a helper, and commit
 * the result. With --check it changes nothing and exits 1 when the committed
 * file is out of date, so composer qc catches a helper added without it.
 *
 * Usage: php bin/build/generate-page-callers.php [--check]
 */

declare(strict_types=1);

require __DIR__ . '/../lib/help.php';
bin_help_if_requested(__FILE__);

require __DIR__ . '/../../vendor/autoload.php';

use App\Utilities\PageCallerScanner;

const ROOT = __DIR__ . '/../..';
const TARGET = ROOT . '/app/system/page-callers.php';

$map = (new PageCallerScanner(realpath(ROOT . '/app'), realpath(ROOT . '/public/assets/js')))->scan();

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

if (in_array('--check', $argv, true)) {
    $current = is_file(TARGET) ? (string) file_get_contents(TARGET) : '';
    if ($current !== $content) {
        fwrite(STDERR, "app/system/page-callers.php is out of date. Run: php bin/build/generate-page-callers.php\n");
        exit(1);
    }
    echo "page-callers: up to date (" . count($map) . " pages)\n";
    exit(0);
}

file_put_contents(TARGET, $content);
echo "page-callers: wrote " . count($map) . " pages\n";
