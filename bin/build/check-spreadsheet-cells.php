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
 * on any static call to Cell::fromValue() or Row::fromValues*(), whether the
 * class is named short, qualified, fully qualified or through an alias in a
 * simple, comma-separated or grouped use statement. SpreadsheetUtility itself is exempt. tests/ is not read: tests build
 * upload fixtures, some with formula cells on purpose.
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

/** Refused calls, lower case: class => methods. PHP names are case-insensitive. */
const REFUSED = [
    'cell' => ['fromvalue'],
    'row' => ['fromvalues', 'fromvalueswithstyle', 'fromvalueswithstyles'],
];

$root = dirname(__DIR__, 2);
$dirs = array_slice($argv, 1);
if ($dirs === []) {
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
    $names = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];

    $aliases = importedNames($source);

    $found = [];
    $last = count($tokens) - 3;
    for ($i = 0; $i <= $last; $i++) {
        if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], $names, true)) {
            continue;
        }
        if (!is_array($tokens[$i + 1]) || $tokens[$i + 1][0] !== T_DOUBLE_COLON) {
            continue;
        }
        $method = $tokens[$i + 2];
        if (!is_array($method) || $method[0] !== T_STRING || ($tokens[$i + 3] ?? null) !== '(') {
            continue;
        }
        $parts = explode('\\', strtolower($tokens[$i][1]));
        $class = end($parts);
        $class = count($parts) === 1 ? ($aliases[$class] ?? $class) : $class;
        if (in_array(strtolower($method[1]), REFUSED[$class] ?? [], true)) {
            $found[] = "{$tokens[$i][2]}: {$tokens[$i][1]}::{$method[1]}()";
        }
    }
    return $found;
}

/**
 * The names a file's use statements give Row and Cell, lower case: name => class.
 * Reads simple, comma-separated and grouped imports:
 * `use OpenSpout\Common\Entity\Row as R;`, `use A\B, OpenSpout\Common\Entity\Cell;`
 * and `use OpenSpout\Common\Entity\{Row as R, Cell};`.
 *
 * @return array<string, string>
 */
function importedNames(string $source): array
{
    $aliases = [];
    preg_match_all('/\buse\s+([\\\\\w\s,]*?)(?:\{([^}]*)\})?\s*;/i', $source, $statements, PREG_SET_ORDER);
    foreach ($statements as $statement) {
        $prefix = '';
        $items = explode(',', $statement[1]);
        if (($statement[2] ?? '') !== '') {
            $prefix = trim($statement[1]);
            $items = explode(',', $statement[2]);
        }
        foreach ($items as $item) {
            if (!preg_match('/^\s*([\\\\\w]+)(?:\s+as\s+(\w+))?\s*$/i', $item, $parts)) {
                continue;
            }
            $name = strtolower(ltrim($prefix . $parts[1], '\\'));
            if (preg_match('/^openspout\\\\common\\\\entity\\\\(row|cell)$/', $name, $class)) {
                $alias = strtolower($parts[2] ?? '') ?: $class[1];
                $aliases[$alias] = $class[1];
            }
        }
    }
    return $aliases;
}

$problems = [];
$read = 0;
$exempt = realpath("$root/" . EXEMPT);
foreach ($dirs as $dir) {
    if (!is_dir($dir)) {
        continue;
    }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $path = str_replace('\\', '/', (string) ($file->getRealPath() ?: $file->getPathname()));
        // Compared resolved, so a relative folder argument keeps the exemption.
        if ($file->getExtension() !== 'php' || $path === $exempt || str_ends_with($path, '/' . EXEMPT)) {
            continue;
        }
        $read++;
        foreach (refusedCalls((string) file_get_contents($path)) as $call) {
            $shown = str_starts_with($path, "$root/") ? substr($path, strlen("$root/")) : $path;
            $problems[] = "$shown:$call";
        }
    }
}

if ($problems !== []) {
    foreach ($problems as $problem) {
        fwrite(STDERR, "check-spreadsheet-cells: $problem\n");
    }
    fwrite(STDERR, 'check-spreadsheet-cells: ' . count($problems)
        . ' call(s) can write text starting with "=" as a formula. '
        . "Use SpreadsheetUtility::cell(), row() or rowWithStyles() instead.\n");
    exit(1);
}

echo "check-spreadsheet-cells: read $read files, every spreadsheet cell goes through SpreadsheetUtility.\n";
