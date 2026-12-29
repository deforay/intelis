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
 * MAX_PER_REQUEST of them. Errors are outside that allowance: each different one
 * (severity, file, line and message) is logged once, however many warnings came
 * before it, up to MAX_ERRORS_PER_PLACE messages from one place. A call silenced with @
 * is not logged: the code handles that failure itself. The trace names files and lines
 * only, never argument values, which can hold passwords and patient data.
 */
final class PhpErrorHandler
{
    private const array FATAL = [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE];

    /** Errors after which the code carries on: logged outside the allowance, not thrown. */
    private const array NON_FATAL_ERRORS = [E_USER_ERROR, E_RECOVERABLE_ERROR];

    public const int MAX_PER_REQUEST = 20;

    /** Limits a loop whose message changes on each pass, as one naming a row does. */
    public const int MAX_ERRORS_PER_PLACE = 10;

    private const int TRACE_FRAMES = 15;

    /** @var array<string, true> places already logged in this request */
    private array $seen = [];

    /** @var array<string, array<string, true>> messages already logged, by place */
    private array $seenErrors = [];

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
        $log = match (true) {
            $fatal => true,
            in_array($severity, self::NON_FATAL_ERRORS, true) => $this->newError($severity, $message, $file, $line),
            default => $this->firstTimeHere($severity, $file, $line),
        };
        if ($log) {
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

    /**
     * The message counts too, so a second, different error at one place is not lost. The
     * limit is per place, so no number of errors at one place hides an error at another.
     */
    private function newError(int $severity, string $message, string $file, int $line): bool
    {
        $place = "$severity|$file|$line";
        $error = hash('sha256', $message);
        $logged = count($this->seenErrors[$place] ?? []);
        if (isset($this->seenErrors[$place][$error]) || $logged > self::MAX_ERRORS_PER_PLACE) {
            return false;
        }
        // The first message over the limit is kept too, so the note is written once.
        $this->seenErrors[$place][$error] = true;
        if ($logged === self::MAX_ERRORS_PER_PLACE) {
            LoggerUtility::log('warning', 'More PHP errors at this place were not logged', [
                'file' => $file,
                'line' => $line,
                'logged' => self::MAX_ERRORS_PER_PLACE,
            ]);
            return false;
        }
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
