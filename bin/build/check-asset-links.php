<?php

/**
 * Static check: every page loads its /assets/ scripts and stylesheets through _asset().
 *
 * _asset() adds ?v= and the file's modification time to an asset path, so the
 * browser downloads the file again when it changes. A link without ?v= can stay
 * in the browser cache after an upgrade, and the lab then runs old JavaScript or
 * CSS with new PHP pages.
 *
 * The check reads every .php file in app/ and public/ and looks for a src= or
 * href= that points at a .js or .css file under /assets/ with no query string:
 *
 *     <script src="/assets/js/example.js"></script>             fails
 *     <script src="<?= _asset('/assets/js/example.js') ?>"></script>   passes
 *
 * It prints the file and line of each link it finds and exits 1. No file is
 * allowed to keep such a link.
 *
 * Usage: php bin/build/check-asset-links.php
 */

declare(strict_types=1);

require __DIR__ . '/../lib/help.php';
bin_help_if_requested(__FILE__);

$root = dirname(__DIR__, 2);
chdir($root);

const PATTERN = '#(src|href)=(["\'])/assets/[^"\'?]+\.(js|css)\2#';

$problems = [];
foreach (['app', 'public'] as $dir) {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $path = str_replace('\\', '/', $file->getPathname());
        $lines = file($path) ?: [];
        foreach ($lines as $index => $line) {
            if (preg_match(PATTERN, $line, $match)) {
                $problems[] = sprintf('%s:%d', $path, $index + 1);
            }
        }
    }
}
sort($problems, SORT_NATURAL);

if ($problems !== []) {
    foreach ($problems as $problem) {
        fwrite(STDERR, "check-asset-links: {$problem}: an /assets/ link does not use _asset(). "
            . "Write it as <?= _asset('/assets/...') ?>.\n");
    }
    exit(1);
}

echo "check-asset-links: every /assets/ script and stylesheet link uses _asset().\n";
