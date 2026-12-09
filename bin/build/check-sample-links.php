<?php

/**
 * Static check: new code does not read sample ids the old way.
 *
 * Sample pages get their sample from SampleAccessService. The old way was to
 * decode the id from the request by hand: base64_decode($_GET['id']) or
 * base64_decode($_POST['id']), or a call to desqid().
 *
 * The check looks for those two patterns in app/, using PHP's tokenizer, so a
 * match inside a comment or a string does not count. Reference pages, batches
 * and users read their own ids this way, so the files that match today are
 * listed in KNOWN_FILES. Any other file that matches fails the check. A file in
 * KNOWN_FILES that no longer matches also fails it, so the commit that moves a
 * file off the old way removes it from the list and it cannot quietly come back.
 *
 * Usage: php bin/build/check-sample-links.php          run the check
 *        php bin/build/check-sample-links.php --list   print the files that match now
 */

declare(strict_types=1);

require __DIR__ . '/../lib/help.php';
bin_help_if_requested(__FILE__);

/**
 * Files that read ids the old way today: reference pages, batches and users.
 * Do not add a sample page here. Use SampleAccessService.
 */
const KNOWN_FILES = [
    // Fill this from: php bin/build/check-sample-links.php --list
];

$root = dirname(__DIR__, 2);
chdir($root);

$ignored = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
$names = [T_STRING, T_NAME_FULLY_QUALIFIED];
// A call to a method or a static method with the same name, a definition or a
// `new` is not a call to the global function.
$notAFunctionCall = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW];

$found = [];
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator('app', FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    $path = str_replace('\\', '/', $file->getPathname());
    if ($file->getExtension() !== 'php') {
        continue;
    }

    $tokens = array_values(array_filter(
        token_get_all((string) file_get_contents($path)),
        static fn($token): bool => !is_array($token) || !in_array($token[0], $ignored, true)
    ));
    $last = count($tokens) - 1;
    for ($i = 0; $i < $last; $i++) {
        $token = $tokens[$i];
        if (!is_array($token) || !in_array($token[0], $names, true) || $tokens[$i + 1] !== '(') {
            continue;
        }
        $before = $tokens[$i - 1] ?? null;
        if (is_array($before) && in_array($before[0], $notAFunctionCall, true)) {
            continue;
        }

        $function = strtolower(ltrim($token[1], '\\'));
        if ($function === 'desqid') {
            $found[$path][] = [$token[2], 'desqid()'];
        } elseif ($function === 'base64_decode') {
            $variable = $tokens[$i + 2] ?? null;
            $key = $tokens[$i + 4] ?? null;
            if (
                is_array($variable) && in_array($variable[1], ['$_GET', '$_POST'], true)
                && ($tokens[$i + 3] ?? null) === '['
                && is_array($key) && $key[0] === T_CONSTANT_ENCAPSED_STRING && trim($key[1], '\'"') === 'id'
                && ($tokens[$i + 5] ?? null) === ']'
            ) {
                $found[$path][] = [$token[2], "base64_decode({$variable[1]}['id'])"];
            }
        }
    }
}
ksort($found);

if (in_array('--list', array_slice($argv, 1), true)) {
    foreach (array_keys($found) as $path) {
        echo "    '{$path}',\n";
    }
    exit(0);
}

$problems = [];
foreach ($found as $path => $hits) {
    if (in_array($path, KNOWN_FILES, true)) {
        continue;
    }
    foreach ($hits as [$line, $what]) {
        $problems[] = "{$path}:{$line}: {$what} reads a sample id the old way. "
            . 'Use SampleAccessService for sample pages.';
    }
}
foreach (KNOWN_FILES as $path) {
    if (!isset($found[$path])) {
        $problems[] = "{$path} no longer reads ids the old way. "
            . 'Remove it from KNOWN_FILES in bin/build/check-sample-links.php.';
    }
}

if ($problems !== []) {
    foreach ($problems as $problem) {
        fwrite(STDERR, "check-sample-links: {$problem}\n");
    }
    exit(1);
}

echo 'check-sample-links: ' . count(KNOWN_FILES) . " known file(s) left, none added.\n";
