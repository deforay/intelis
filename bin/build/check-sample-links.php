<?php

/**
 * Static check: legacy sample ID-reading patterns are allowed only in known files.
 *
 * The check scans every PHP file under app/ recursively. It detects:
 * - desqid() calls;
 * - base64_decode() calls whose first argument reads $_GET['id'] or $_POST['id'].
 *
 * Add the existing reference, batch and user pages to KNOWN_FILES. Any matching
 * file not in that list fails the check and must use SampleAccessService.
 *
 * Usage: php bin/build/check-sample-links.php
 */

declare(strict_types=1);

require __DIR__ . '/../lib/help.php';
bin_help_if_requested(__FILE__);

/**
 * Existing files allowed to read their own IDs using the legacy patterns.
 *
 * Populate this list with the paths reported by the check for the existing
 * reference, batch and user pages. Keep this list fixed in source control.
 */
const KNOWN_FILES = [
    // 'app/path/to/existing-reference-page.php',
    // 'app/path/to/existing-batch-page.php',
    // 'app/path/to/existing-user-page.php',
];

$root = dirname(__DIR__, 2);
chdir($root);

$knownFiles = array_fill_keys(KNOWN_FILES, true);
$matches = [];

$ignored = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
$files = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator('app', FilesystemIterator::SKIP_DOTS)
);

foreach ($files as $file) {
    if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
        continue;
    }

    $path = str_replace('\\', '/', $file->getPathname());
    $tokens = array_values(array_filter(
        token_get_all((string) file_get_contents($path)),
        static fn($token): bool => !is_array($token) || !in_array($token[0], $ignored, true)
    ));

    $tokenCount = count($tokens);

    for ($i = 0; $i < $tokenCount; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_STRING) {
            continue;
        }

        $functionName = strtolower($tokens[$i][1]);
        if (!in_array($functionName, ['base64_decode', 'desqid'], true)) {
            continue;
        }

        if (($tokens[$i + 1] ?? null) !== '(') {
            continue;
        }

        // Ignore function declarations; only actual calls are relevant.
        $previous = $tokens[$i - 1] ?? null;
        if (is_array($previous) && $previous[0] === T_FUNCTION) {
            continue;
        }

        if ($functionName === 'desqid') {
            $matches[$path] = true;
            continue;
        }

        // Check only the first argument passed to base64_decode().
        $depth = 0;
        for ($j = $i + 2; $j < $tokenCount; $j++) {
            $token = $tokens[$j];

            if ($token === '(' || $token === '[') {
                $depth++;
            } elseif ($token === ')' || $token === ']') {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($token === ',' && $depth === 0) {
                break;
            }

            if (
                is_array($token)
                && $token[0] === T_VARIABLE
                && in_array($token[1], ['$_GET', '$_POST'], true)
                && ($tokens[$j + 1] ?? null) === '['
                && is_array($tokens[$j + 2] ?? null)
                && $tokens[$j + 2][0] === T_CONSTANT_ENCAPSED_STRING
                && trim($tokens[$j + 2][1], "'\"") === 'id'
                && ($tokens[$j + 3] ?? null) === ']'
            ) {
                $matches[$path] = true;
                break;
            }
        }
    }
}

$matchedFiles = array_keys($matches);
sort($matchedFiles);

$unexpectedFiles = array_values(array_diff($matchedFiles, array_keys($knownFiles)));

if ($unexpectedFiles !== []) {
    fwrite(STDERR, "check-sample-links: unexpected legacy ID pattern(s) found:\n");

    foreach ($unexpectedFiles as $path) {
        fwrite(STDERR, "  - {$path}\n");
    }

    fwrite(STDERR, "Use SampleAccessService for sample pages.\n");
    fwrite(STDERR, "\nAdd only approved existing reference, batch and user pages to KNOWN_FILES.\n");
    exit(1);
}

echo 'check-sample-links: ' . count($matchedFiles)
    . ' matching file(s) found; all are in KNOWN_FILES.' . "\n";
