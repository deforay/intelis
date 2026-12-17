<?php

declare(strict_types=1);

namespace App\ErrorHandlers;

use ErrorException;
use App\Utilities\LoggerUtility;

/**
 * PHP's warnings, notices and deprecations, as bootstrap.php routes them, written to
 * the application log in every mode.
 *
 * Warnings are logged at WARNING and notices at NOTICE, in production too: a warning
 * on a lab server is often the only trace of a problem nobody reported. Deprecations
 * are logged at INFO in debug mode and not at all otherwise: library deprecations
 * under a new PHP release would bury everything else.
 *
 * A warning inside a loop would write one line per pass, so each place (severity,
 * file and line) is logged once per request, and a request logs at most
 * MAX_PER_REQUEST of them. A call silenced with @ is not logged: the code handles
 * that failure itself. The trace names files and lines only, never argument values,
 * which can hold passwords and patient data.
 */
final class PhpErrorHandler
{
    private const array FATAL = [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE];

    public const int MAX_PER_REQUEST = 20;

    private const int TRACE_FRAMES = 15;

    /** @var array<string, true> places already logged in this request */
    private array $seen = [];

    private bool $capNoted = false;

    public function __construct(private readonly bool $verbose = false)
    {
    }

    public function __invoke(int $severity, string $message, string $file = '', int $line = 0): bool
    {
        // Silenced with @, or below the reporting level. Since PHP 8, @ leaves only
        // the fatal levels in error_reporting(), so a warning fails this test.
        if ((error_reporting() & $severity) === 0) {
            return true;
        }

        $exception = new ErrorException($message, 0, $severity, $file, $line);
        $fatal = in_array($severity, self::FATAL, true);

        $level = $this->level($severity);

        // A deprecation outside debug mode is not logged, and takes no place in the
        // request's allowance.
        if ($level === null) {
            return true;
        }
        if ($fatal || $this->firstTimeHere($severity, $file, $line)) {
            // file and line are given as values: the logger keeps only the type of
            // an exception, and the trace starts at the caller of the failing code.
            LoggerUtility::log($level, $message, [
                'exception' => $exception,
                'file' => $file,
                'line' => $line,
                'trace' => self::trace(),
            ]);
        }
        if ($fatal) {
            throw $exception;
        }

        // Handled: PHP's own handler would only print or log it a second time.
        return true;
    }

    private function firstTimeHere(int $severity, string $file, int $line): bool
    {
        $place = "$severity|$file|$line";
        if (isset($this->seen[$place])) {
            return false;
        }
        if (count($this->seen) >= self::MAX_PER_REQUEST) {
            if (!$this->capNoted) {
                $this->capNoted = true;
                LoggerUtility::log('warning', 'More PHP warnings in this request were not logged', [
                    'logged' => self::MAX_PER_REQUEST,
                ]);
            }
            return false;
        }
        $this->seen[$place] = true;
        return true;
    }

    private function level(int $severity): ?string
    {
        return match ($severity) {
            E_WARNING, E_CORE_WARNING, E_COMPILE_WARNING, E_USER_WARNING => 'warning',
            E_NOTICE, E_USER_NOTICE => 'notice',
            E_DEPRECATED, E_USER_DEPRECATED => $this->verbose ? 'info' : null,
            default => 'error',
        };
    }

    /** @return list<string> "file:line function" for each caller, without arguments */
    private static function trace(): array
    {
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, self::TRACE_FRAMES + 2);
        // Leave out this method and __invoke.
        $frames = array_slice($frames, 2);

        return array_map(static fn(array $frame): string => sprintf(
            '%s:%s %s%s%s',
            $frame['file'] ?? '[internal]',
            $frame['line'] ?? '?',
            $frame['class'] ?? '',
            $frame['type'] ?? '',
            $frame['function']
        ), $frames);
    }
}
