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
 * hide a call. Text naming one of these methods, as in a callable such as
 * [Cell::class, 'fromValue'], 'Row::fromValues' or "{$class}::fromValue",
 * fails too. The check stops these calls from coming back by accident. A name
 * built on purpose, such as 'from' . 'Value', is for code review to refuse. No other class in the code base has methods with these
 * names. SpreadsheetUtility and this check are exempt. tests/ is not read: tests build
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

/** The files allowed to name OpenSpout's own cell builders: the helper and this check. */
const EXEMPT = ['app/classes/Utilities/SpreadsheetUtility.php', 'bin/build/check-spreadsheet-cells.php'];

/** Refused static methods, lower case: PHP method names are case-insensitive. */
const REFUSED = ['fromvalue', 'fromvalues', 'fromvalueswithstyle', 'fromvalueswithstyles'];

$root = dirname(__DIR__, 2);
$dirs = array_slice($argv, 1);
$named = $dirs !== [];
if (!$named) {
    $dirs = array_map(static fn(string $dir): string => "$root/$dir", SOURCE_DIRS);
}

/**
 * Whether text PHP gives as T_ENCAPSED_AND_WHITESPACE could name a callable.
 * The piece must end the text, and either be the whole text, as in a nowdoc
 * holding fromValue, or hold "::", as in "{$class}::fromValue". So
 * "fromValue{$index}" and "{$prefix}fromValue", field names, do not count.
 *
 * @param list<mixed> $tokens
 */
function endsCallableText(array $tokens, int $i): bool
{
    $next = $tokens[$i + 1] ?? null;
    $previous = $tokens[$i - 1] ?? null;
    $ends = $next === '"' || (is_array($next) && $next[0] === T_END_HEREDOC);
    $starts = $previous === '"' || (is_array($previous) && $previous[0] === T_START_HEREDOC);
    return $ends && ($starts || str_contains($tokens[$i][1], '::'));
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
    $last = count($tokens) - 1;
    for ($i = 1; $i <= $last; $i++) {
        // A callable held as text: [Cell::class, 'fromValue'] or 'Row::fromValues'.
        // Interpolated text ("{$class}::fromValue") and heredocs come as T_ENCAPSED_AND_WHITESPACE.
        $text = match (is_array($tokens[$i]) ? $tokens[$i][0] : null) {
            T_CONSTANT_ENCAPSED_STRING => substr($tokens[$i][1], 1, -1),
            T_ENCAPSED_AND_WHITESPACE => endsCallableText($tokens, $i) ? $tokens[$i][1] : null,
            default => null,
        };
        if ($text !== null) {
            $text = strtolower(trim($text));
            $name = str_contains($text, '::') ? substr($text, strrpos($text, '::') + 2) : $text;
            if (in_array($name, REFUSED, true)) {
                $found[] = "{$tokens[$i][2]}: " . trim($tokens[$i][1]) . ' as a callable';
            }
            continue;
        }
        // PHP also runs a static method called through an object: $row->fromValues().
        $operators = [T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR];
        if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], $operators, true)) {
            continue;
        }
        $method = $tokens[$i + 1] ?? null;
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
        $exempt = array_filter(EXEMPT, static fn(string $file): bool => str_ends_with($path, "/$file"));
        if ($file->getExtension() !== 'php' || $exempt !== []) {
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
