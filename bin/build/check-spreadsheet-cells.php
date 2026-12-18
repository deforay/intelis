<?php

/**
 * Static check: every spreadsheet cell and every CSV field an export writes
 * goes through SpreadsheetUtility, so text from a sample, such as
 * =HYPERLINK(...), is shown as text and never runs when a lab opens the file.
 *
 * Rule 1, spreadsheet cells. OpenSpout's Cell::fromValue() writes any text
 * that starts with "=" as a formula, and Row::fromValues(),
 * fromValuesWithStyle() and fromValuesWithStyles() call it for every value.
 * Use SpreadsheetUtility::cell(), row() or rowWithStyles() instead. The check
 * refuses any call to a method with one of these names, whatever the class is
 * called and however it is called: Row::, $class::, static:: or $row->. Going
 * by the method name alone means no import, alias or namespace can hide a
 * call. No other class in the code base has methods with these names. Text
 * naming one of them, as in a callable such as [Cell::class, 'fromValue'],
 * 'Row::fromValues' or "{$class}::fromValue", fails too.
 *
 * Rule 2, CSV fields. A CSV file has no cell types: Excel runs text starting
 * with = + - @, a tab or a carriage return. Write CSV rows with
 * SpreadsheetUtility::putCsv(), or with CsvExportWriter in place of OpenSpout's
 * CSV writer. The check refuses the name fputcsv, as a function, a method, an
 * import or text, and OpenSpout\Writer\CSV however it is named: in full,
 * through a namespace alias or in a grouped import. AuditArchiveService is
 * exempt: the app reads its CSV files back, so they keep their values as
 * stored.
 *
 * Rule 3, CSV made in the browser. public/assets/js/csv-cell.js holds the
 * same rule for scripts: it makes every DataTables CSV button safe, and its
 * csvDownload() saves a CSV file a page builds itself.
 * SpreadsheetUtility::buttonsWithCsvGuard() loads the Buttons HTML5 script,
 * then a hold that stops CSV buttons exporting, then csv-cell.js inline, which
 * lets them export safely. buttons.html5 may be named only in PHP code, as
 * the whole first argument of a call that names the class in full:
 * \App\Utilities\SpreadsheetUtility::buttonsWithCsvGuard(
 * _asset('/assets/js/buttons.html5.min.js'), ...). Any other mention fails,
 * a comment too. No script other than csv-cell.js may name
 * text/csv. In a page, the script is the page's markup; PHP code, such as a
 * Content-Type header, is not read for text/csv. Minified libraries are left
 * out.
 *
 * The check stops these calls from coming back by accident. A name built on
 * purpose, such as 'from' . 'Value', is for code review to refuse. The check
 * reads every PHP file in the folders it is given with PHP's tokenizer, so a
 * name in a comment does not count. tests/ is not read: tests build upload
 * fixtures, some with formula cells on purpose. A folder that does not exist
 * fails the check, so a mistyped folder cannot pass by reading nothing.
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

/** Files allowed to name OpenSpout's own cell builders (rule 1). */
const EXEMPT_CELLS = ['app/classes/Utilities/SpreadsheetUtility.php', 'bin/build/check-spreadsheet-cells.php'];

/** The page map generate-page-callers.php writes: it lists the script's file as data, and loads nothing. */
const PAGE_MAP = 'app/system/page-callers.php';

/** This check: its description names what it looks for. */
const SELF_PATH = 'bin/build/check-spreadsheet-cells.php';

/** The browser script that holds the CSV rule (rule 3): it names csvHtml5 and text/csv itself. */
const BROWSER_HELPER = 'public/assets/js/csv-cell.js';

/** Files allowed to write CSV without csvValue() (rule 2). */
const EXEMPT_CSV = [
    'app/classes/Utilities/SpreadsheetUtility.php',
    'app/classes/Utilities/CsvExportWriter.php',
    'app/classes/Services/AuditArchiveService.php',
    'bin/build/check-spreadsheet-cells.php',
];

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

/**
 * The CSV writing in one file's source that skips csvValue(), as
 * "line: what". See rule 2 in the description above.
 *
 * @return list<string>
 */
function refusedCsvWriting(string $source): array
{
    $ignored = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
    $tokens = array_values(array_filter(
        token_get_all($source),
        static fn($token): bool => !is_array($token) || !in_array($token[0], $ignored, true)
    ));
    $names = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];
    // OpenSpout\Writer\CSV however it is reached: in full, as W\CSV\Writer
    // after `use OpenSpout\Writer as W`, or as CSV\Writer in a grouped import.
    $namesCsvWriter = static fn(string $name): bool
        => preg_match('/(^|\\\\)(writer\\\\csv|csv\\\\writer)(\\\\|$)/', $name) === 1;

    $found = [];
    $groupPrefix = null;
    foreach ($tokens as $i => $token) {
        if ($token === '{' && is_array($tokens[$i - 1] ?? null) && $tokens[$i - 1][0] === T_NS_SEPARATOR) {
            $prefix = $tokens[$i - 2] ?? null;
            $groupPrefix = is_array($prefix) ? strtolower(ltrim($prefix[1], '\\')) : null;
            continue;
        }
        if ($token === '}') {
            $groupPrefix = null;
        }
        if (!is_array($token)) {
            continue;
        }
        if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
            $text = ltrim(strtolower(str_replace('\\\\', '\\', substr($token[1], 1, -1))), '\\');
            if ($text === 'fputcsv' || $namesCsvWriter($text)) {
                $found[] = "{$token[2]}: {$token[1]} names a CSV writer that skips csvValue()";
            }
            continue;
        }
        if (!in_array($token[0], $names, true)) {
            continue;
        }
        $name = strtolower(ltrim($token[1], '\\'));
        $previous = $tokens[$i - 1] ?? null;
        // Csv::FPUTCSV is a constant. parent::fputcsv() is a call.
        $isConstant = is_array($previous) && $previous[0] === T_DOUBLE_COLON && ($tokens[$i + 1] ?? null) !== '(';
        if ($groupPrefix !== null) {
            // Inside `use OpenSpout\Writer\{CSV as C}`, CSV means OpenSpout\Writer\CSV.
            $name = "$groupPrefix\\$name";
        }
        // Any use of the name, not only a call: `use function fputcsv as emit;` imports it.
        if ($name === 'fputcsv' && !$isConstant) {
            $found[] = "{$token[2]}: {$token[1]}";
        } elseif ($namesCsvWriter($name)) {
            $found[] = "{$token[2]}: {$token[1]}";
        }
    }
    return $found;
}

/**
 * The offsets of "buttons.html5" in PHP code that calls
 * \App\Utilities\SpreadsheetUtility::buttonsWithCsvGuard(_asset('/assets/js/buttons.html5.min.js'), ...),
 * with the class named in full and the path, in single quotes, as the whole
 * first argument. The tokenizer reads the call, so a comment, markup or a
 * method of the same name on another class does not count.
 *
 * @return list<int>
 */
function loaderArguments(string $source): array
{
    $code = [];
    $offset = 0;
    foreach (token_get_all($source) as $token) {
        $text = is_array($token) ? $token[1] : $token;
        if (!is_array($token) || $token[0] !== T_WHITESPACE) {
            $code[] = [is_array($token) ? $token[0] : null, $text, $offset];
        }
        $offset += strlen($text);
    }
    $allowed = [];
    foreach (array_keys($code) as $i) {
        $call = array_slice($code, $i, 9);
        if (count($call) < 9) {
            continue;
        }
        // PHP names ignore case. The path is a URL, so it must match exactly.
        $texts = array_map(static fn(array $part): string => strtolower($part[1]), $call);
        $texts[6] = $call[6][1];
        $path = "'/assets/js/buttons.html5.min.js'";
        $expected = ['\\app\\utilities\\spreadsheetutility', '::', 'buttonswithcsvguard', '(', '_asset', '(', $path, ')'];
        if (
            array_slice($texts, 0, 8) === $expected
            && in_array($texts[8], [',', ')'], true)
        ) {
            $allowed[] = $call[6][2] + 1 + strlen('/assets/js/');
        }
    }
    return $allowed;
}

/**
 * The CSV a page or script makes in the browser without csv-cell.js, as
 * "line: what". See rule 3 in the description above.
 *
 * @return list<string>
 */
function refusedBrowserCsv(string $source, bool $isScript): array
{
    $lineOf = static fn(int $offset): int => substr_count($source, "\n", 0, $offset) + 1;
    $found = [];

    // (a) The Buttons HTML5 script, which defines csvHtml5, is named only as
    // the first argument of SpreadsheetUtility::buttonsWithCsvGuard(), which
    // prints it with the CSV hold and guard. Any other mention, a comment too,
    // fails, so nothing here needs reading closely.
    $allowed = $isScript ? [] : loaderArguments($source);
    preg_match_all('/buttons\.html5/i', $source, $mentions, PREG_OFFSET_CAPTURE);
    foreach ($mentions[0] as [, $offset]) {
        if (!in_array($offset, $allowed, true)) {
            $found[] = $lineOf($offset) . ': names the Buttons HTML5 script: load it with '
                . 'SpreadsheetUtility::buttonsWithCsvGuard()';
            break;
        }
    }

    // (b) No other script makes a text/csv file. In a page, the script is
    // the page's own markup: PHP code, such as a Content-Type header, is not.
    $scripts = $isScript ? [[$source, 0]] : [];
    if (!$isScript) {
        $offset = 0;
        foreach (token_get_all($source) as $token) {
            $text = is_array($token) ? $token[1] : $token;
            if (is_array($token) && $token[0] === T_INLINE_HTML) {
                $scripts[] = [$text, $offset];
            }
            $offset += strlen($text);
        }
    }
    foreach ($scripts as [$text, $start]) {
        if (preg_match('/text\/csv/i', $text, $m, PREG_OFFSET_CAPTURE) === 1) {
            $found[] = $lineOf($start + $m[0][1]) . ': makes a text/csv file without csvDownload()';
        }
    }
    return $found;
}

$problems = [];
$csvProblems = [];
$missing = [];
$read = 0;
$isBrowserHelper = static fn(string $path): bool => str_ends_with($path, '/' . BROWSER_HELPER);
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
        $isScript = $file->getExtension() === 'js'
            && !str_ends_with($path, '.min.js') && !$isBrowserHelper($path);
        if ($file->getExtension() !== 'php' && !$isScript) {
            continue;
        }
        // Compared resolved, so a relative folder argument keeps the exemption.
        $isOneOf = static fn(array $files): bool => array_filter(
            $files,
            static fn(string $file): bool => str_ends_with($path, "/$file")
        ) !== [];
        $read++;
        $source = (string) file_get_contents($path);
        $shown = str_starts_with($path, "$root/") ? substr($path, strlen("$root/")) : $path;
        $browserCsv = str_ends_with($path, '/' . SELF_PATH) || str_ends_with($path, '/' . PAGE_MAP)
            ? []
            : refusedBrowserCsv($source, $isScript);
        foreach ($browserCsv as $call) {
            $csvProblems[] = "$shown:$call";
        }
        if ($isScript) {
            continue;
        }
        foreach ($isOneOf(EXEMPT_CELLS) ? [] : refusedCalls($source) as $call) {
            $problems[] = "$shown:$call";
        }
        foreach ($isOneOf(EXEMPT_CSV) ? [] : refusedCsvWriting($source) as $call) {
            $csvProblems[] = "$shown:$call";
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
}
foreach ($csvProblems as $problem) {
    fwrite(STDERR, "check-spreadsheet-cells: $problem\n");
}
if ($csvProblems !== []) {
    fwrite(STDERR, 'check-spreadsheet-cells: ' . count($csvProblems)
        . ' CSV writer(s) can write text that a spreadsheet program runs as a formula. '
        . 'Use SpreadsheetUtility::putCsv() or CsvExportWriter in PHP, and csvSafeData or csvLine() '
        . "from csv-cell.js in the browser.\n");
}
if ($problems !== [] || $csvProblems !== [] || $missing !== []) {
    exit(1);
}
echo "check-spreadsheet-cells: read $read files, every spreadsheet cell and CSV field goes through SpreadsheetUtility.\n";
