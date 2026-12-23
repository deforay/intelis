<?php

namespace App\ErrorHandlers;

use Throwable;
use App\Utilities\MiscUtility;
use App\Exceptions\SystemException;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use Slim\Psr7\Response;
use App\Utilities\LoggerUtility;
use App\Utilities\ErrorIndexUtility;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class ErrorResponseGenerator
{
    private array $errorReasons = [];
    private array $safeErrorMessages = [];

    public function __construct(private readonly bool $isDebug)
    {
        $this->errorReasons = [
            500 => _translate('Internal Server Error'),
            404 => _translate('Not Found'),
            403 => _translate('Forbidden'),
            401 => _translate('Unauthorized'),
            400 => _translate('Bad Request'),
            503 => _translate('Service Unavailable'),
            429 => _translate('Too Many Requests'),
            504 => _translate('Gateway Timeout'),
        ];

        // Safe, user-friendly messages for common error scenarios
        $this->safeErrorMessages = [
            500 => _translate('We encountered an unexpected problem while processing your request.'),
            404 => _translate('The page or resource you requested could not be found.'),
            403 => _translate('You do not have permission to access this page or resource.'),
            401 => _translate('Please log in to access this resource.'),
            400 => _translate('The request contains invalid or missing information.'),
            503 => _translate('The service is temporarily unavailable. Please try again later.'),
            429 => _translate('Too many requests. Wait a moment, then try again.'),
            504 => _translate('The request took too long to process. Please try again.'),
        ];
    }

    public function __invoke(Throwable $exception, ServerRequestInterface $request): ResponseInterface
    {
        $response = new Response();

        $httpCode = $this->determineHttpCode($exception);
        $errorId = $this->logError($exception, $request);

        if (
            str_starts_with($request->getUri()->getPath(), '/api/') ||
            str_starts_with($request->getUri()->getPath(), '/remote/') ||
            $this->wantsJsonResponse($request)
        ) {
            return $this->handleApiErrorResponse($exception, $response, $httpCode, $errorId);
        }

        return $this->handleGenericErrorResponse($exception, $response, $httpCode, $errorId, $request);
    }

    /**
     * Detect AJAX / JSON-expecting requests so that we never return the
     * styled HTML error page to a caller that cannot render it. Covers:
     *   - jQuery-style XHRs that set X-Requested-With
     *   - fetch() callers that send Accept: application/json
     *   - fetch() callers that announce themselves via Sec-Fetch-Mode: cors
     */
    private function wantsJsonResponse(ServerRequestInterface $request): bool
    {
        if (strcasecmp($request->getHeaderLine('X-Requested-With'), 'XMLHttpRequest') === 0) {
            return true;
        }

        $accept = $request->getHeaderLine('Accept');
        if ($accept !== '' && stripos($accept, 'application/json') !== false && stripos($accept, 'text/html') === false) {
            return true;
        }

        return false;
    }

    private function determineHttpCode(Throwable $exception): int
    {
        $originalExceptionCode = $exception->getCode();
        $httpCode = $originalExceptionCode ?: 500;

        if ($httpCode < 100 || $httpCode > 599) {
            $httpCode = 500;
        }

        return $httpCode;
    }

    private function logError(Throwable $exception, ServerRequestInterface $request): string
    {
        $httpCode = $this->determineHttpCode($exception);
        $errorReason = $this->errorReasons[$httpCode] ?? _translate('Internal Server Error');

        // Generate a unique error ID for tracking
        $errorId = MiscUtility::generateErrorId();

        // Pages run inside LegacyRequestHandler, which rethrows every failure as a
        // SystemException of its own, so $exception's file and line are always the
        // handler's. Log the original, and the line of our code it came from.
        $origin = ErrorIndexUtility::originOf($exception);
        $cause = $origin['exception'];
        // A database message quotes values. Any other message is ours, and its
        // quotes name things worth keeping ("the token for lab '...' expired").
        $fromDatabase = self::fromDatabase($exception);
        $text = static fn(string $m): string => $fromDatabase ? self::messageWithoutValues($m) : $m;

        // Path only: a query string can carry search terms, tokens or patient details.
        $message = $errorReason . ' : ' . $exception->getCode() . ' : '
            . $request->getUri()->getPath() . ': ' . $text($exception->getMessage());
        $context = [
            'error_id' => $errorId,
            'exception_class' => $cause::class,
            'file' => $origin['file'],
            'line' => $origin['line'],
            'thrown_at' => $cause->getFile() . ':' . $cause->getLine(),
            'user_agent' => $request->getHeaderLine('User-Agent'),
            'ip_address' => CommonService::getClientIpAddress($request),
            'session_id' => session_id() ?: 'no-session'
        ];
        // A wrapper with a message of its own ('Access control error occurred')
        // would otherwise hide the reason: the message above is the wrapper's.
        if ($cause !== $exception && $cause->getMessage() !== $exception->getMessage()) {
            $context['cause'] = $text($cause->getMessage());
        }
        if ($httpCode >= 400 && $httpCode < 500) {
            // The request was refused, not failed: a missing page, a bad token, a
            // bad request. A warning, with no trace: at ERROR they buried the faults.
            LoggerUtility::logWarning($message, $context + self::pageContext($exception));
        } else {
            $context += [
                'sql' => $cause instanceof \mysqli_sql_exception ? self::failedQuery($cause->getCode()) : null,
                'stacktrace' => self::traceWithoutArguments($cause),
            ];
            LoggerUtility::logError($message, $context + self::pageContext($exception));
        }

        return $errorId;
    }

    /**
     * The details pages attached to the exception (SystemException::withLogContext),
     * outermost first. The handler's own fields above win over them.
     *
     * @return array<string, mixed>
     */
    private static function pageContext(Throwable $exception): array
    {
        $context = [];
        for ($e = $exception; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof SystemException) {
                $context += $e->logContext();
            }
        }
        return $context;
    }

    /** The statement that failed, as prepared (placeholders, no values). */
    /**
     * The failure came from MySQL: a mysqli exception in the chain, or one our
     * database code threw with MySQL's message in it.
     */
    private static function fromDatabase(Throwable $e): bool
    {
        for (; $e !== null; $e = $e->getPrevious()) {
            $file = $e->getFile();
            if (
                $e instanceof \mysqli_sql_exception
                || str_contains($file, '/app/classes/Services/DatabaseService.php')
                || str_contains($file, '/app/classes/Services/Database/')
            ) {
                return true;
            }
        }
        return false;
    }

    private static function failedQuery(int $errorCode): ?string
    {
        try {
            return self::withoutValues(ContainerRegistry::get(DatabaseService::class)->getLastFailedQuery(), $errorCode);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The failed statement, as far as it can be shown without a value. A bound
     * value never reaches the statement, so a statement with placeholders is
     * shown whole, with any number in it replaced by '?'. A page that writes a
     * value into the SQL itself, escaped or not, could put a patient name in the
     * log, and badly quoted SQL cannot be told apart from good: such a statement
     * is shown only up to its first quote or comment.
     */
    public static function withoutValues(?string $sql, int $errorCode = 0): ?string
    {
        if ($sql === null) {
            return null;
        }
        // MySQL could not read the statement (1064) or took a word in it for a
        // column (1054): a value written without quotes looks like a name, so
        // only the first word is shown.
        if (in_array($errorCode, [1054, 1064], true)) {
            $verb = preg_match('/^\s*([a-z]+)/i', $sql, $first) === 1 ? strtoupper($first[1]) . ' ' : '';
            return $verb . '... (not shown: MySQL could not read it, so a value in it can have no quotes)';
        }
        $cut = strlen($sql);
        foreach (["'", '"', '#', '/*', '--'] as $start) {
            $at = strpos($sql, $start);
            if ($at !== false && $at < $cut) {
                $cut = $at;
            }
        }
        // Decimal, scientific, hexadecimal and binary numbers. (X'..' and b'..'
        // start with a quote, so they are past the cut.)
        $number = '/(?<![\w.$])(?:0x[0-9a-f]+|0b[01]+|(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?)(?![\w.])/i';
        $shown = preg_replace($number, '?', substr($sql, 0, $cut))
            ?? '';
        return $cut < strlen($sql) ? rtrim($shown) . ' ... (the rest is not shown: it can hold values)' : $shown;
    }

    /**
     * A database error message without the value it quotes: MySQL writes the
     * value into "Duplicate entry '...'" and "Incorrect ... value: '...'". The
     * names of tables, columns and keys stay.
     */
    public static function messageWithoutValues(string $message): string
    {
        // The value runs to the words MySQL writes after it, not to the next
        // quote: the value can hold one (O'Brien).
        // A word MySQL took for a column can be a value written without quotes
        // (WHERE art_no = ART12345). Only a column the code's own schema has is
        // shown: then this database is missing it.
        $message = preg_replace_callback(
            "/(\\bUnknown column )'(.*)'(?= in '[a-z ]+')/is",
            static fn(array $m): string => self::shownColumn($m[1], $m[2]),
            $message
        ) ?? '';
        $redacted = preg_replace(
            [
                "/(\\bentry )'.*'(?= for key '[^']*')/is",
                "/(\\bvalue:? )'.*'(?= for (?:column|function) )/is",
                // A syntax error quotes the SQL from where it went wrong.
                "/(\\bnear )'.*'(?= at line \\d+)/is",
            ],
            "$1'?'",
            $message
        );
        if ($redacted === null) {
            return '(not shown: the message could not be read safely)';
        }
        return self::cutAtUnknownQuote($redacted);
    }

    /**
     * The name MySQL could not find, as the log shows it: a column of the code's
     * schema, written as the code writes columns (lower case, with an underscore:
     * patient_art_no), else '?'. A one-word column (ward, status) can be a surname
     * or a place, and a value in capitals (FIRST_LINE) is no column we wrote.
     * What comes before a dot (vl.) is left out: a value can stand there too.
     */
    private static function shownColumn(string $before, string $name): string
    {
        $column = preg_match('/^(?:\w+\.)?([a-z0-9]+(?:_[a-z0-9]+)+)$/', $name, $parts) === 1 ? $parts[1] : '';
        return $column !== '' && self::isExpectedColumn($column) ? "{$before}'{$column}'" : "{$before}'?'";
    }

    /**
     * Whether $name is a column sql/init.sql defines: one the code may use. A
     * value is not one of them.
     */
    private static function isExpectedColumn(string $name): bool
    {
        static $columns = null;
        if ($columns === null) {
            // Read only when a query names a column this database lacks.
            $sql = @file_get_contents(dirname(__DIR__, 3) . '/sql/init.sql');
            preg_match_all('/^\\s+`(\\w+)`\\s/m', is_string($sql) ? $sql : '', $found);
            // Every column there is lower case. One that is not stays hidden.
            $columns = array_fill_keys($found[1], true);
        }
        return isset($columns[$name]);
    }

    /**
     * The message up to the first quoted text that is not a name: a quote after
     * "key", "column", "table" and the like holds a name, and '?' is a value
     * already taken out. Any other quote can hold a value, in any message and in
     * any language MySQL writes them in ("Doppelter Eintrag '...'"), so nothing
     * from it on is shown.
     */
    private static function cutAtUnknownQuote(string $message): string
    {
        $offset = 0;
        // A quote that opens: not one inside a word (can't, O'Brien).
        while (preg_match("/(?<!\\w)'/", $message, $found, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $at = $found[0][1];
            $rest = substr($message, $at);
            $before = substr($message, 0, $at);
            if (str_starts_with($rest, "'?'")) {
                $offset = $at + 3;
                continue;
            }
            $name = "/^'[\\w$ .-]{0,64}'(?!\\w)/";
            $namedBy = '/\\b(?:key|column|table|database|schema|function|procedure|field|index|constraint) $/i';
            // "Unknown column 'x' in 'field list'": after "in", only a part of the statement.
            $part = "/^'[a-z ]{1,20} (?:list|clause)'(?!\\w)/";
            if (
                (preg_match($namedBy, $before) === 1 && preg_match($name, $rest, $quoted) === 1)
                || (preg_match('/\\bin $/', $before) === 1 && preg_match($part, $rest, $quoted) === 1)
            ) {
                $offset = $at + strlen($quoted[0]);
                continue;
            }
            return $before . "'?' ...";
        }
        return $message;
    }

    /**
     * The trace as getTraceAsString() writes it, without the arguments of each
     * call: where PHP keeps them (zend.exception_ignore_args off), a call such as
     * save('Patient Name') would put the value in the log.
     */
    public static function traceWithoutArguments(Throwable $e): string
    {
        $lines = [];
        foreach ($e->getTrace() as $i => $frame) {
            $place = isset($frame['file']) ? $frame['file'] . '(' . ($frame['line'] ?? '?') . ')' : '[internal function]';
            $call = ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '');
            $lines[] = "#$i $place: $call()";
        }
        $lines[] = '#' . count($lines) . ' {main}';
        return implode("\n", $lines);
    }

    private function handleApiErrorResponse(Throwable $exception, ResponseInterface $response, int $httpCode, string $errorId): ResponseInterface
    {
        $errorReason = $this->errorReasons[$httpCode] ?? _translate('Internal Server Error');
        $safeMessage = $this->safeErrorMessages[$httpCode] ?? _translate('Sorry, something went wrong. Please try again later.');

        // For production, use safe message; for non-production, show actual exception message
        $errorMessage = (APPLICATION_ENV === 'production' && $this->isDebug === false)
            ? ($_SESSION['errorDisplayMessage'] ?? $safeMessage)
            : $exception->getMessage();

        unset($_SESSION['errorDisplayMessage']);

        $responseBody = json_encode([
            'error' => [
                'code' => $httpCode,
                'timestamp' => time(),
                'message' => "$errorReason | $errorMessage",
                'error_id' => $errorId,
                'support_info' => [
                    'contact' => _translate('Please contact support with the error ID above.'),
                    'retry' => $httpCode >= 500 ? _translate('This appears to be a temporary issue. Please try again.') : null
                ]
            ],
        ], JSON_UNESCAPED_UNICODE);

        $response->getBody()->write($responseBody);
        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withStatus($httpCode);
    }

    private function handleGenericErrorResponse(Throwable $exception, ResponseInterface $response, int $httpCode, string $errorId, ServerRequestInterface $request): ResponseInterface
    {
        ob_start();

        // Variables used in error.php
        $errorReason = $this->errorReasons[$httpCode] ?? _translate('Internal Server Error');
        $safeMessage = $this->safeErrorMessages[$httpCode] ?? _translate('Sorry, something went wrong. Please try again later.');

        // In production, a message the code set for display, or the safe one
        $errorMessage = (APPLICATION_ENV === 'production')
            ? ($_SESSION['errorDisplayMessage'] ?? $safeMessage)
            : $exception->getMessage();
        unset($_SESSION['errorDisplayMessage']);

        // For access-denied, spell out *whose* access is the problem so the user
        // knows it is a role/permission issue, not a broken page. roleName is set
        // at login; fall back to roleCode for sessions created before that, and to
        // a role-agnostic line if we have neither (e.g. not signed in).
        if ($httpCode === 403) {
            $role = $_SESSION['roleName'] ?? $_SESSION['roleCode'] ?? null;
            $errorMessage = ($role !== null && $role !== '')
                ? sprintf(
                    _translate('Your role "%s" does not have access to the page or resource you are trying to open.'),
                    $role
                )
                : _translate('Your account does not have access to the page or resource you are trying to open.');
        }

        // Additional safe information for the error page
        $errorInfo = [
            'error_id' => $errorId,
            'timestamp' => date('Y-m-d H:i:s'),
            'can_retry' => $httpCode >= 500, // Server errors might be temporary
            'suggested_actions' => $this->getSuggestedActions($httpCode),
            'is_api_request' => str_starts_with($request->getUri()->getPath(), '/api/'),
        ];

        require_once APPLICATION_PATH . '/error/error.php';
        $responseBody = ob_get_clean();

        $response->getBody()->write($responseBody);
        return $response->withStatus($httpCode);
    }

    private function getSuggestedActions(int $httpCode): array
    {
        $actions = [];

        switch ($httpCode) {
            case 401:
                $actions[] = _translate('Try logging in again');
                $actions[] = _translate('Check if your session has expired');
                break;
            case 403:
                $actions[] = _translate('Contact your administrator for access');
                $actions[] = _translate('Verify you have the required permissions');
                break;
            case 404:
                $actions[] = _translate('Check the URL for typos');
                $actions[] = _translate('Use the navigation menu to find what you need');
                break;
            case 500:
            case 502:
            case 503:
            case 504:
                $actions[] = _translate('Wait a few minutes and try again');
                $actions[] = _translate('Contact support if the problem persists');
                break;
            default:
                $actions[] = _translate('Please check your request and try again.');
                break;
        }

        return $actions;
    }
}
