<?php

/**
 * Static check: every spreadsheet cell an export writes goes through
 * SpreadsheetUtility::cell(), row() or rowWithStyles().
 *
 * OpenSpout's Cell::fromValue() writes any text that starts with "=" as a
 * formula, and Row::fromValues(), fromValuesWithStyle() and
 * fromValuesWithStyles() call it for every value. A patient name or an
 * analyzer reading such as =HYPERLINK(...) then runs as a formula when a lab
 * opens the export. The helpers write that text as text.
 *
 * The check reads every PHP file in the folders it is given with PHP's
 * tokenizer, so a call named in a comment or a string does not count. It fails
 * on any call to a method named fromValue(), fromValues(),
 * fromValuesWithStyle() or fromValuesWithStyles(), whatever the class is
 * called and however it is called: Row::, $class::, static:: or $row->.
 * Going by the method name alone means no import, alias or namespace can
 * hide a call. No other class in the code base has methods with these
 * names. SpreadsheetUtility itself is exempt. tests/ is not read: tests build
 * upload fixtures, some with formula cells on purpose. A folder that does not
 * exist fails the check, so a mistyped folder cannot pass by reading nothing.
 *
 * Usage:
 *   php bin/build/check-spreadsheet-cells.php              app, bin, sys, public, scripts, run-once, dev, configs
 *   php bin/build/check-spreadsheet-cells.php <folder>...  these folders instead
 */

declare(strict_types=1);

require __DIR__ . '/../lib/help.php';
bin_help_if_requested(__FILE__);

// A command-line script that runs: PSR1's side-effects rule does not fit it.
// phpcs:disable PSR1.Files.SideEffects

const SOURCE_DIRS = ['app', 'bin', 'sys', 'public', 'scripts', 'run-once', 'dev', 'configs'];

/** The one file allowed to call OpenSpout's own cell builders. */
const EXEMPT = 'app/classes/Utilities/SpreadsheetUtility.php';

/** Refused static methods, lower case: PHP method names are case-insensitive. */
const REFUSED = ['fromvalue', 'fromvalues', 'fromvalueswithstyle', 'fromvalueswithstyles'];

$root = dirname(__DIR__, 2);
$dirs = array_slice($argv, 1);
$named = $dirs !== [];
if (!$named) {
    $dirs = array_map(static fn(string $dir): string => "$root/$dir", SOURCE_DIRS);
}

/**
 * The refused calls in one file's source, as "line: Class::method()".
 *
 * @return list<string>
 */
function refusedCalls(string $source): array
{
    $ignored = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
    $tokens = array_values(array_filter(
        token_get_all($source),
        static fn($token): bool => !is_array($token) || !in_array($token[0], $ignored, true)
    ));
    $found = [];
    $last = count($tokens) - 2;
    for ($i = 1; $i <= $last; $i++) {
        // PHP also runs a static method called through an object: $row->fromValues().
        $operators = [T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR];
        if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], $operators, true)) {
            continue;
        }
        $method = $tokens[$i + 1];
        if (!is_array($method) || $method[0] !== T_STRING || ($tokens[$i + 2] ?? null) !== '(') {
            continue;
        }
        if (in_array(strtolower($method[1]), REFUSED, true)) {
            $class = is_array($tokens[$i - 1]) ? $tokens[$i - 1][1] : $tokens[$i - 1];
            $found[] = "{$method[2]}: {$class}{$tokens[$i][1]}{$method[1]}()";
        }
    }
    return $found;
}

$problems = [];
$missing = [];
$read = 0;
foreach ($dirs as $dir) {
    if (!is_dir($dir)) {
        if ($named) {
            $missing[] = $dir;
        }
        continue;
    }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $path = str_replace('\\', '/', (string) ($file->getRealPath() ?: $file->getPathname()));
        // Compared resolved, so a relative folder argument keeps the exemption.
        if ($file->getExtension() !== 'php' || str_ends_with($path, '/' . EXEMPT)) {
            continue;
        }
        $read++;
        foreach (refusedCalls((string) file_get_contents($path)) as $call) {
            $shown = str_starts_with($path, "$root/") ? substr($path, strlen("$root/")) : $path;
            $problems[] = "$shown:$call";
        }
    }
}

foreach ($missing as $dir) {
    fwrite(STDERR, "check-spreadsheet-cells: $dir: no such folder.\n");
}
foreach ($problems as $problem) {
    fwrite(STDERR, "check-spreadsheet-cells: $problem\n");
}
if ($problems !== []) {
    fwrite(STDERR, 'check-spreadsheet-cells: ' . count($problems)
        . ' call(s) can write text starting with "=" as a formula. '
        . "Use SpreadsheetUtility::cell(), row() or rowWithStyles() instead.\n");
    exit(1);
}

if ($missing !== []) {
    exit(1);
}
echo "check-spreadsheet-cells: read $read files, every spreadsheet cell goes through SpreadsheetUtility.\n";
