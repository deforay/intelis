<?php

/**
 * Static check: a page rethrows a failure without logging it.
 *
 * The error handler (ErrorResponseGenerator) logs every failure that reaches it
 * once, with the error ID the user sees, the line it came from, the failed SQL
 * without its values, and the trace. A page that logs the failure and then
 * rethrows it writes it twice, and its own copy has no error ID. A refused
 * request (4xx), which the handler logs as a warning, became an ERROR again.
 *
 * The check reads every .php file in app/, outside app/classes, and fails on a
 * catch block that calls LoggerUtility and then throws, both at the top level
 * of the block:
 *
 *     } catch (Throwable $e) {
 *         LoggerUtility::logError($e->getMessage());     fails
 *         throw $e;
 *     }
 *
 * It fails too on a catch that throws a new exception without the caught one
 * as its previous: the handler then logs the new message at the catch, and the
 * original message and line are lost.
 *
 * And on a catch that only rethrows the caught exception: the exception reaches
 * the handler the same way without it. Comments in the catch do not count. One
 * that another catch on the same try follows is kept: it keeps its exceptions
 * away from that catch.
 *
 *     } catch (Throwable $e) {
 *         throw $e;                                      fails
 *     }
 *
 * To add details to the handler's log entry, a page passes them with
 * SystemException::withLogContext(). Service code in app/classes is not read:
 * it also runs from the command line, where no error handler logs for it.
 *
 * It prints the file and line of each catch it finds and exits 1.
 *
 * Usage: php bin/build/check-page-rethrows.php [<dir>...]
 *   <dir>  folders to read in place of app/
 */

declare(strict_types=1);

require __DIR__ . '/../lib/help.php';
bin_help_if_requested(__FILE__);

// A command-line script that runs: PSR1's side-effects rule does not fit it.
// phpcs:disable PSR1.Files.SideEffects

$dirs = [];
foreach (array_slice($argv, 1) as $arg) {
    $dir = realpath($arg);
    if ($dir === false || !is_dir($dir)) {
        fwrite(STDERR, "check-page-rethrows: {$arg} is not a folder.\n");
        exit(2);
    }
    $dirs[] = $dir;
}
if ($dirs === []) {
    $dirs = [dirname(__DIR__, 2) . '/app'];
}

/**
 * The catch blocks in $source that log and rethrow, or rethrow without the
 * caught exception.
 *
 * @return list<array{int, string}> line of the catch, and what is wrong
 */
function pageRethrowProblems(string $source): array
{
    $tokens = token_get_all($source);
    $count = count($tokens);
    $problems = [];
    // use App\Utilities\LoggerUtility as Log;
    preg_match_all('/\bLoggerUtility\s+as\s+(\w+)/i', $source, $aliases);
    $aliases = array_map('strtolower', $aliases[1]);
    // use App\Exceptions\RedirectException as Redirect;
    preg_match_all('/(\w+)\s+as\s+(\w+)\s*[;,}]/', $source, $imports);
    $classes = array_combine(array_map('strtolower', $imports[2]), array_map('strtolower', $imports[1]));
    for ($i = 0; $i < $count; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_CATCH) {
            continue;
        }
        $line = $tokens[$i][2];
        $caught = null;
        $j = $i;
        for (; $j < $count && $tokens[$j] !== '{'; $j++) {
            if (is_array($tokens[$j]) && $tokens[$j][0] === T_VARIABLE) {
                $caught = $tokens[$j][1];
            }
        }
        if ($caught !== null && onlyRethrows($tokens, $j, $caught)) {
            $problems[] = [$line, 'it only rethrows the caught exception: remove the catch'];
            continue;
        }
        $depth = 0;
        $logged = false;
        for ($k = $j; $k < $count; $k++) {
            $token = $tokens[$k];
            $opens = $token === '{'
                || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true));
            if ($opens) {
                $depth++;
                continue;
            }
            if ($token === '}') {
                if (--$depth === 0) {
                    break;
                }
                continue;
            }
            if ($depth !== 1 || !is_array($token)) {
                continue;
            }
            // An arrow function's body runs only when it is called, like a
            // closure's, which the depth above already leaves out.
            if ($token[0] === T_FN) {
                $k = endOfArrowFunction($tokens, $k);
                continue;
            }
            // A body that runs only on its condition. A braced one is left out by
            // the depth above, an unbraced one is skipped here. An else body is
            // not: it runs whenever the condition before it fails.
            if (in_array($token[0], [T_IF, T_ELSEIF, T_WHILE, T_FOR, T_FOREACH], true)) {
                $k = pastUnbracedBody($tokens, $k);
                continue;
            }
            if (isLoggerName($token, $aliases) && isLogCall($tokens, $k + 1)) {
                $logged = true;
                continue;
            }
            // Only a throw that is a statement of its own always runs. One inside an
            // expression ($optional ? log() : throw $e) is one branch of a choice.
            if ($token[0] !== T_THROW || !startsStatement($tokens, $k)) {
                continue;
            }
            if ($logged) {
                $problems[] = [$line, 'it logs the failure and rethrows it, so it is logged twice'];
                break;
            }
            $arguments = newArguments($tokens, $k + 1);
            $class = thrownClass($tokens, $k + 1);
            if (
                ($arguments !== null && !passesCaught($arguments, $caught, $classes[$class] ?? $class))
                || isRefusal($tokens, $k + 1)
            ) {
                $problems[] = [$line, 'it throws a new exception without the caught one as its previous'];
                break;
            }
        }
    }
    return $problems;
}

/**
 * The catch block opening at $open holds nothing but throw $caught;, comments
 * aside, and no other catch on the same try comes after it.
 *
 * @param array<int, mixed> $tokens
 */
function onlyRethrows(array $tokens, int $open, string $caught): bool
{
    $k = significantFrom($tokens, $open + 1);
    if (!is_array($tokens[$k] ?? null) || $tokens[$k][0] !== T_THROW) {
        return false;
    }
    $k = significantFrom($tokens, $k + 1);
    if (!is_array($tokens[$k] ?? null) || $tokens[$k][0] !== T_VARIABLE || $tokens[$k][1] !== $caught) {
        return false;
    }
    $k = significantFrom($tokens, $k + 1);
    if (($tokens[$k] ?? null) !== ';') {
        return false;
    }
    $close = significantFrom($tokens, $k + 1);
    if (($tokens[$close] ?? null) !== '}') {
        return false;
    }
    $next = significantFrom($tokens, $close + 1);
    return !(is_array($tokens[$next] ?? null) && $tokens[$next][0] === T_CATCH);
}

/**
 * LoggerUtility, imported, written with its namespace, or under an alias the
 * file gives it.
 *
 * @param list<string> $aliases lower case
 */
function isLoggerName(array $token, array $aliases = []): bool
{
    $names = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];
    if (!in_array($token[0], $names, true)) {
        return false;
    }
    return preg_match('/(?:^|\\\\)LoggerUtility$/i', $token[1]) === 1
        || ($token[0] === T_STRING && in_array(strtolower($token[1]), $aliases, true));
}

/**
 * The index to go on from after the control keyword at $from: past its
 * condition when a braced body follows, which the brace depth handles, or past
 * the whole body when it is a single unbraced statement.
 *
 * @param array<int, mixed> $tokens
 */
function pastUnbracedBody(array $tokens, int $from): int
{
    $count = count($tokens);
    $k = $from;
    while ($k < $count && $tokens[$k] !== '(') {
        $k++;
    }
    $k = closingBracket($tokens, $k);
    $next = $k + 1;
    $ignored = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
    while ($next < $count && is_array($tokens[$next]) && in_array($tokens[$next][0], $ignored, true)) {
        $next++;
    }
    if (($tokens[$next] ?? null) === ':') {
        return endOfAlternativeBody($tokens, $next);
    }
    if ($next >= $count || $tokens[$next] === '{' || $tokens[$next] === ';') {
        return $k;
    }
    // One statement: to its ; outside brackets. A nested unbraced if or loop
    // ends with the statement it guards, which is that same ;.
    $depth = 0;
    for ($q = $next; $q < $count; $q++) {
        $mark = punctuation($tokens[$q]);
        if (in_array($mark, ['(', '[', '{'], true)) {
            $depth++;
        } elseif (in_array($mark, [')', ']', '}'], true)) {
            $depth--;
        } elseif ($mark === ';' && $depth === 0) {
            return $q;
        }
    }
    return $count - 1;
}

/**
 * The bracket, comma or semicolon a token is, or null. Text inside a string
 * ("Failed $a,$b") is not punctuation; {$x} inside one opens a brace.
 */
function punctuation(mixed $token): ?string
{
    if (is_string($token)) {
        return $token;
    }
    return in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true) ? '{' : null;
}

/**
 * The first index from $from that is not whitespace or a comment.
 *
 * @param array<int, mixed> $tokens
 */
function significantFrom(array $tokens, int $from): int
{
    $count = count($tokens);
    $ignored = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
    while ($from < $count && is_array($tokens[$from]) && in_array($tokens[$from][0], $ignored, true)) {
        $from++;
    }
    return $from;
}

/**
 * The token at $at begins a statement: what comes before it ends one or opens
 * a block.
 *
 * @param array<int, mixed> $tokens
 */
function startsStatement(array $tokens, int $at): bool
{
    $ignored = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
    for ($k = $at - 1; $k >= 0; $k--) {
        if (is_array($tokens[$k]) && in_array($tokens[$k][0], $ignored, true)) {
            continue;
        }
        return in_array($tokens[$k], [';', '{', '}'], true)
            || (is_array($tokens[$k]) && in_array($tokens[$k][0], [T_OPEN_TAG, T_ELSE], true));
    }
    return true;
}

/**
 * The ; after the endif, endwhile, endfor or endforeach that closes the
 * alternative-syntax body whose : is at $colon (if (...): ... endif;).
 *
 * @param array<int, mixed> $tokens
 */
function endOfAlternativeBody(array $tokens, int $colon): int
{
    $count = count($tokens);
    $ends = [T_ENDIF, T_ENDWHILE, T_ENDFOR, T_ENDFOREACH];
    $depth = 0;
    for ($k = $colon + 1; $k < $count; $k++) {
        $token = $tokens[$k];
        if (!is_array($token)) {
            continue;
        }
        if (in_array($token[0], [T_IF, T_WHILE, T_FOR, T_FOREACH], true)) {
            $open = $k;
            while ($open < $count && $tokens[$open] !== '(') {
                $open++;
            }
            $after = significantFrom($tokens, closingBracket($tokens, $open) + 1);
            if (($tokens[$after] ?? null) === ':') {
                $depth++;
                $k = $after;
            }
        } elseif (in_array($token[0], $ends, true)) {
            if ($depth-- === 0) {
                $end = $k;
                while ($end < $count && $tokens[$end] !== ';') {
                    $end++;
                }
                return $end;
            }
        }
    }
    return $count - 1;
}

/**
 * The index of the bracket closing the one at $open.
 *
 * @param array<int, mixed> $tokens
 */
function closingBracket(array $tokens, int $open): int
{
    $count = count($tokens);
    $depth = 0;
    for ($k = $open; $k < $count; $k++) {
        if ($tokens[$k] === '(') {
            $depth++;
        } elseif ($tokens[$k] === ')' && --$depth === 0) {
            return $k;
        }
    }
    return $count - 1;
}

/**
 * The last token of the arrow function starting at $from: its body ends at the
 * first ; or , outside brackets, or at a bracket it did not open.
 *
 * @param array<int, mixed> $tokens
 */
function endOfArrowFunction(array $tokens, int $from): int
{
    $count = count($tokens);
    $depth = 0;
    $arrowSeen = false;
    for ($k = $from + 1; $k < $count; $k++) {
        $token = $tokens[$k];
        if (is_array($token) && $token[0] === T_DOUBLE_ARROW && $depth === 0) {
            $arrowSeen = true;
            continue;
        }
        $mark = punctuation($token);
        if (in_array($mark, ['(', '[', '{'], true)) {
            $depth++;
        } elseif (in_array($mark, [')', ']', '}'], true)) {
            if ($depth === 0) {
                return $k - 1;
            }
            $depth--;
        } elseif ($arrowSeen && $depth === 0 && ($mark === ';' || $mark === ',')) {
            return $k - 1;
        }
    }
    return $count - 1;
}

/**
 * What follows LoggerUtility is a call that writes to the log (log, logError,
 * logToChannel...), not getLogger() or another method.
 *
 * @param array<int, mixed> $tokens
 */
function isLogCall(array $tokens, int $from): bool
{
    $count = count($tokens);
    $k = significantFrom($tokens, $from);
    if ($k >= $count || !is_array($tokens[$k]) || $tokens[$k][0] !== T_DOUBLE_COLON) {
        return false;
    }
    $k = significantFrom($tokens, $k + 1);
    if (
        $k >= $count || !is_array($tokens[$k]) || $tokens[$k][0] !== T_STRING
        || preg_match('/^log/i', $tokens[$k][1]) !== 1
    ) {
        return false;
    }
    // LoggerUtility::logError(...) only makes a callable: nothing is logged.
    $open = significantFrom($tokens, $k + 1);
    if (($tokens[$open] ?? null) !== '(') {
        return false;
    }
    $inside = significantFrom($tokens, $open + 1);
    return !(is_array($tokens[$inside] ?? null) && $tokens[$inside][0] === T_ELLIPSIS
        && ($tokens[significantFrom($tokens, $inside + 1)] ?? null) === ')');
}

/**
 * The arguments of the exception a throw creates, each as written, or null when
 * the throw does not create one (throw $e). Only the constructor's own
 * arguments, not those of calls nested in them.
 *
 * @param array<int, mixed> $tokens
 * @return list<string>|null
 */
function newArguments(array $tokens, int $from): ?array
{
    $count = count($tokens);
    $k = $from;
    // Past whitespace, comments and an opening parenthesis: throw (new X(...))->with...
    $skipped = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
    while (
        $k < $count
        && ($tokens[$k] === '(' || (is_array($tokens[$k]) && in_array($tokens[$k][0], $skipped, true)))
    ) {
        $k++;
    }
    if ($k >= $count || !is_array($tokens[$k]) || $tokens[$k][0] !== T_NEW) {
        return null;
    }
    while ($k < $count && $tokens[$k] !== '(' && $tokens[$k] !== ';') {
        $k++;
    }
    if ($k >= $count || $tokens[$k] !== '(') {
        return [];
    }
    $arguments = [];
    $current = '';
    $depth = 0;
    for ($k++; $k < $count; $k++) {
        $token = $tokens[$k];
        $text = is_array($token) ? $token[1] : $token;
        if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $mark = punctuation($token);
        if (in_array($mark, ['(', '[', '{'], true)) {
            $depth++;
        } elseif (in_array($mark, [')', ']', '}'], true)) {
            if ($depth-- === 0) {
                break;
            }
        } elseif ($mark === ',' && $depth === 0) {
            $arguments[] = $current;
            $current = '';
            continue;
        }
        $current .= $text;
    }
    if ($current !== '') {
        $arguments[] = $current;
    }
    return $arguments;
}

/**
 * The throw creates its exception with SystemException::refusal(), which takes
 * no previous: in a catch it drops the caught exception.
 *
 * @param array<int, mixed> $tokens
 */
function isRefusal(array $tokens, int $from): bool
{
    $k = significantFrom($tokens, $from);
    // throw (SystemException::refusal(...))->withLogContext(...)
    while (($tokens[$k] ?? null) === '(') {
        $k = significantFrom($tokens, $k + 1);
    }
    $names = [T_STRING, T_STATIC, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE];
    if (!isset($tokens[$k]) || !is_array($tokens[$k]) || !in_array($tokens[$k][0], $names, true)) {
        return false;
    }
    $k = significantFrom($tokens, $k + 1);
    if (!isset($tokens[$k]) || !is_array($tokens[$k]) || $tokens[$k][0] !== T_DOUBLE_COLON) {
        return false;
    }
    $k = significantFrom($tokens, $k + 1);
    return isset($tokens[$k]) && is_array($tokens[$k]) && strtolower($tokens[$k][1]) === 'refusal';
}

/**
 * Where an exception class takes the previous exception, counted from 0, when
 * not third as Exception takes it.
 */
const PREVIOUS_POSITION = ['redirectexception' => 1];

/**
 * The class a throw creates, without its namespace, in lower case, or '' when
 * it creates none.
 *
 * @param array<int, mixed> $tokens
 */
function thrownClass(array $tokens, int $from): string
{
    $count = count($tokens);
    $k = significantFrom($tokens, $from);
    while (($tokens[$k] ?? null) === '(') {
        $k = significantFrom($tokens, $k + 1);
    }
    if (!is_array($tokens[$k] ?? null) || $tokens[$k][0] !== T_NEW) {
        return '';
    }
    $k = significantFrom($tokens, $k + 1);
    if ($k >= $count || !is_array($tokens[$k])) {
        return '';
    }
    $parts = explode('\\', $tokens[$k][1]);
    return strtolower((string) end($parts));
}

/**
 * The caught exception is passed on as the previous one: in the place the
 * class takes it (third for Exception and SystemException, second for
 * RedirectException), or as previous: $e. As the message
 * (new SystemException($e)), the code, in $e->getMessage() or in describe($e),
 * it is not.
 *
 * @param list<string> $arguments
 */
function passesCaught(array $arguments, ?string $caught, string $class = ''): bool
{
    if ($caught === null) {
        return false;
    }
    if (($arguments[PREVIOUS_POSITION[$class] ?? 2] ?? null) === $caught) {
        return true;
    }
    return in_array("previous:$caught", $arguments, true);
}

$problems = [];
foreach ($dirs as $dir) {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $path = str_replace('\\', '/', $file->getPathname());
        if ($file->getExtension() !== 'php' || str_contains($path, '/app/classes/')) {
            continue;
        }
        $source = file_get_contents($path);
        if ($source === false) {
            fwrite(STDERR, "check-page-rethrows: {$path} could not be read.\n");
            exit(2);
        }
        foreach (pageRethrowProblems($source) as [$line, $why]) {
            $problems[] = "{$path}:{$line}: {$why}.";
        }
    }
}
sort($problems, SORT_NATURAL);

if ($problems !== []) {
    foreach ($problems as $problem) {
        fwrite(STDERR, "check-page-rethrows: {$problem}\n");
    }
    fwrite(STDERR, "check-page-rethrows: rethrow without logging, the caught exception as the previous of any new one,"
        . " and leave out a catch that only rethrows. The error handler logs it once, with the error ID.\n");
    exit(1);
}

echo "check-page-rethrows: no page logs a failure it rethrows, or drops the original.\n";
