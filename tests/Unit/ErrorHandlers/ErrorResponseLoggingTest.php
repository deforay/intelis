<?php

declare(strict_types=1);

namespace Tests\Unit\ErrorHandlers;

use App\ErrorHandlers\ErrorResponseGenerator;
use App\Exceptions\SystemException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Utilities\ErrorIndexUtility;
use App\Utilities\LoggerUtility;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * A refused request (4xx) is logged once, as a warning, without the trace. A
 * failure (5xx) stays an error with the trace. Either way the error ID on the
 * answer finds its entry in the error index.
 */
#[RunTestsInSeparateProcesses]
final class ErrorResponseLoggingTest extends TestCase
{
    private TestHandler $logs;
    private string $dir;

    protected function setUp(): void
    {
        if (!defined('APPLICATION_ENV')) {
            define('APPLICATION_ENV', 'production');
        }
        $this->dir = sys_get_temp_dir() . '/error-response-logging-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        ErrorIndexUtility::usePath($this->dir . '/errors.sqlite');
        $this->logs = new TestHandler();
        LoggerUtility::getLogger()->pushHandler($this->logs);
    }

    protected function tearDown(): void
    {
        LoggerUtility::getLogger()->popHandler();
        ErrorIndexUtility::usePath(null);
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    /** Sends the exception through the error handler, as the API would. */
    private function answer(\Throwable $e): string
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'https://lab.test/api/v2/missing');
        $body = (string) (new ErrorResponseGenerator(false))($e, $request)->getBody();
        $errorId = json_decode($body, true)['error']['error_id'] ?? null;
        self::assertIsString($errorId);
        return $errorId;
    }

    /** @return list<LogRecord> */
    private function entriesWith(string $errorId): array
    {
        return array_values(array_filter(
            $this->logs->getRecords(),
            static fn(LogRecord $r): bool => ($r->context['error_id'] ?? null) === $errorId
        ));
    }

    /** @return array<string, array{int}> */
    public static function refusals(): array
    {
        return ['bad request' => [400], 'no token' => [401], 'no access' => [403], 'missing page' => [404]];
    }

    #[DataProvider('refusals')]
    public function testARefusedRequestIsAWarningWithoutTheTrace(int $code): void
    {
        $errorId = $this->answer(new SystemException('Refused', $code));

        $entries = $this->entriesWith($errorId);
        self::assertCount(1, $entries);
        self::assertSame(Level::Warning, $entries[0]->level);
        self::assertArrayNotHasKey('stacktrace', $entries[0]->context);
        self::assertArrayNotHasKey('sql', $entries[0]->context);
        self::assertStringContainsString('/api/v2/missing', $entries[0]->message);
    }

    /** A query string can carry search terms, tokens or patient details. */
    public function testTheMessageHoldsThePathWithoutTheQueryString(): void
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', 'https://lab.test/x?patient=Secret%20Name')
            ->withHeader('Accept', 'application/json');

        (new ErrorResponseGenerator(false))(new SystemException('Refused', 404), $request);

        $records = $this->logs->getRecords();
        self::assertCount(1, $records);
        self::assertStringContainsString('/x', $records[0]->message);
        self::assertStringNotContainsString('Secret', $records[0]->message);
    }

    public function testAFailureIsAnErrorWithTheTrace(): void
    {
        $errorId = $this->answer(new SystemException('Broke', 500, new RuntimeException('Disk full')));

        $entries = $this->entriesWith($errorId);
        self::assertCount(1, $entries);
        self::assertSame(Level::Error, $entries[0]->level);
        self::assertNotEmpty($entries[0]->context['stacktrace']);
        self::assertSame(RuntimeException::class, $entries[0]->context['exception_class']);
    }

    public function testTheErrorIdOfARefusedRequestFindsItsDay(): void
    {
        $errorId = $this->answer(new SystemException('Refused', 404));

        $row = ErrorIndexUtility::find($errorId);
        self::assertNotNull($row, 'the error page shows this ID, so the log viewer must find it');
        self::assertSame('WARNING', $row['level']);
    }

    public function testRefusedRequestsNeverCountAsRecurringErrors(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->answer(new SystemException('Refused', 404));
        }
        $failureId = $this->answer(new SystemException('Broke', 500));

        $recurring = ErrorIndexUtility::recurring();
        self::assertCount(1, $recurring);
        self::assertSame(1, (int) $recurring[0]['occurrences']);
        self::assertSame($failureId, $recurring[0]['latest_error_id']);
    }

    public function testAMissingPageIsLoggedOnceByTheErrorHandler(): void
    {
        $pages = new LegacyRequestHandler(
            (new ReflectionClass(DatabaseService::class))->newInstanceWithoutConstructor(),
            (new ReflectionClass(CommonService::class))->newInstanceWithoutConstructor()
        );
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', 'https://lab.test/no-such-folder/no-such-page.php');

        try {
            $pages->handle($request);
            self::fail('a missing page is refused');
        } catch (SystemException $e) {
            self::assertSame(404, (int) $e->getCode());
            // The page handler leaves the logging to the error handler.
            self::assertSame([], $this->logs->getRecords());
            (new ErrorResponseGenerator(false))($e, $request->withHeader('Accept', 'application/json'));
        }
        self::assertCount(1, $this->logs->getRecords());
        self::assertSame(Level::Warning, $this->logs->getRecords()[0]->level);
    }

    public function testDetailsAPageAttachesGoIntoTheOneEntry(): void
    {
        $inner = (new SystemException('Lab ID is missing', 400))->withLogContext(['lab' => 7, 'step' => 'inner']);
        $outer = (new SystemException('Lab ID is missing', 400, $inner))->withLogContext(['step' => 'outer']);

        $entries = $this->entriesWith($this->answer($outer));

        self::assertCount(1, $entries);
        self::assertSame(7, $entries[0]->context['lab']);
        self::assertSame('outer', $entries[0]->context['step'], 'the outermost detail wins');
    }

    public function testThePagesDetailsNeverReplaceTheHandlersOwn(): void
    {
        $e = (new SystemException('Broke', 500))->withLogContext([
            'error_id' => 'ERR-FAKE-FAKE', 'exception_class' => 'Fake', 'stacktrace' => 'fake', 'lab' => 7,
        ]);

        $errorId = $this->answer($e);

        $entries = $this->entriesWith($errorId);
        self::assertCount(1, $entries, 'the entry carries the ID the caller sees');
        self::assertSame(SystemException::class, $entries[0]->context['exception_class']);
        self::assertNotSame('fake', $entries[0]->context['stacktrace']);
        self::assertSame(7, $entries[0]->context['lab'] ?? null, 'a detail the handler has not got stays');
    }

    public function testLaterDetailsAddToEarlierOnesWithoutReplacingThem(): void
    {
        $e = (new SystemException('x', 500))
            ->withLogContext(['lab' => 1, 'step' => 'first'])
            ->withLogContext(['step' => 'second', 'test' => 'vl']);

        self::assertSame(['step' => 'second', 'test' => 'vl', 'lab' => 1], $e->logContext());
    }

    public function testAWrappersOwnMessageDoesNotHideTheReason(): void
    {
        $cause = new RuntimeException('Session store is down');
        $errorId = $this->answer(new SystemException('Access control error occurred', 500, $cause));

        $entries = $this->entriesWith($errorId);
        self::assertStringContainsString('Access control error occurred', $entries[0]->message);
        self::assertSame('Session store is down', $entries[0]->context['cause']);
    }

    public function testAWrapperThatKeepsTheMessageAddsNoCause(): void
    {
        $cause = new RuntimeException('Disk full');
        $errorId = $this->answer(new SystemException('Disk full', 500, $cause));

        self::assertArrayNotHasKey('cause', $this->entriesWith($errorId)[0]->context);
    }

    /** @return array<string, array{string, string}> */
    public static function statements(): array
    {
        $cut = ' ... (the rest is not shown: it can hold values)';
        return [
            'placeholders only' => ['SELECT * FROM t WHERE id = ? AND `name` = ?', 'SELECT * FROM t WHERE id = ? AND'
                . ' `name` = ?'],
            'numbers' => [
                'SELECT a FROM t1 WHERE id = 42 AND x IN (1, 2.5) LIMIT 10',
                'SELECT a FROM t1 WHERE id = ? AND x IN (?, ?) LIMIT ?',
            ],
            'a quoted value' => ["SELECT * FROM `t` WHERE id = 7 AND name = 'Jane Doe'", 'SELECT * FROM `t` WHERE id'
                . ' = ? AND name =' . $cut],
            'double quotes' => ['SELECT 1 WHERE n = "Jane"', 'SELECT ? WHERE n =' . $cut],
            'quotes that pair the wrong way' => ["SELECT * FROM t WHERE name = 'O'Jane Brien O'Neil'", 'SELECT *'
                . ' FROM t WHERE name =' . $cut],
            'a value apart from its quotes' => ["SELECT * FROM t WHERE name = 'Dr. ' Jane Doe ' Smith'", 'SELECT *'
                . ' FROM t WHERE name =' . $cut],
            'a value that never closes' => ["SELECT 1 WHERE name = 'Jane Doe", 'SELECT ? WHERE name =' . $cut],
            'a quote inside a comment' => ["SELECT broken /* patient's name */ WHERE x = ?", 'SELECT broken' . $cut],
            'a line comment' => ["SELECT 1 -- Jane's row\nWHERE n = ?", 'SELECT ?' . $cut],
            'a hash comment' => ["SELECT 1 # Jane\nWHERE n = ?", 'SELECT ?' . $cut],
            'other kinds of numbers' => [
                'SELECT * FROM t2 WHERE p = 1.2345e6 OR x=0x414243 OR y = .5 OR z = 0b101 OR w = 3E-2',
                'SELECT * FROM t2 WHERE p = ? OR x=? OR y = ? OR z = ? OR w = ?',
            ],
            'a number in a name stays' => ['SELECT c1, t2.c3 FROM t2 WHERE x = ?', 'SELECT c1, t2.c3 FROM t2 WHERE x'
                . ' = ?'],
        ];
    }

    #[DataProvider('statements')]
    public function testTheLoggedStatementKeepsNoValue(string $sql, string $logged): void
    {
        self::assertSame($logged, ErrorResponseGenerator::withoutValues($sql));
    }

    /** @return array<string, array{string, string}> */
    public static function databaseMessages(): array
    {
        return [
            'a duplicate' => [
                "Duplicate entry 'Patient Name 4711' for key 'patient_id'",
                "Duplicate entry '?' for key 'patient_id'",
            ],
            'a bad value' => [
                "Incorrect integer value: 'Jane' for column 'age' at row 1",
                "Incorrect integer value: '?' for column 'age' at row 1",
            ],
            'a bad string' => ["Incorrect string value: '\\xF0Jane' for column 'n'", "Incorrect string value: '?'"
                . " for column 'n'"],
            'names stay' => ["Data too long for column 'foo' at row 1", "Data too long for column 'foo' at row 1"],
            'a column could be a value' => ["Unknown column 'foo' in 'field list'", "Unknown column '?' in 'field"
                . " list'"],
            'a value with an apostrophe' => [
                "Duplicate entry 'O'Brien-4711' for key 'patient_id'",
                "Duplicate entry '?' for key 'patient_id'",
            ],
            'a bad value with an apostrophe' => [
                "Incorrect integer value: 'O'Neil' for column 'age' at row 1",
                "Incorrect integer value: '?' for column 'age' at row 1",
            ],
            'a key named with its table' => ["Duplicate entry 'a-1' for key 't.PRIMARY'", "Duplicate entry '?' for"
                . " key 't.PRIMARY'"],
            'a syntax error quoting the SQL' => [
                "You have an error in your SQL syntax; check the manual for the right syntax to use near 'Brien,"
                    . " Jane' at line 1",
                "You have an error in your SQL syntax; check the manual for the right syntax to use near '?' at line 1",
            ],
            'a syntax error quoting SQL with a quote in it' => [
                "syntax to use near 'O'Brien', 'Jane')' at line 3",
                "syntax to use near '?' at line 3",
            ],
            'a duplicate in another language' => [
                "Doppelter Eintrag 'Patient 4711' für Schlüssel 'PRIMARY'",
                "Doppelter Eintrag '?' ...",
            ],
            'names MySQL quotes stay' => [
                "Field 'patient_id' doesn't have a default value",
                "Field 'patient_id' doesn't have a default value",
            ],
            'a name of the wrong shape is cut' => [
                "Unknown column 'O'Brien' in 'field list'",
                "Unknown column '?' in 'field list'",
            ],
            'a value MySQL took for a column' => [
                "Unknown column 'ART12345' in 'where clause'",
                "Unknown column '?' in 'where clause'",
            ],
            'a column the schema has, missing here' => [
                "Unknown column 'patient_art_no' in 'field list'",
                "Unknown column 'patient_art_no' in 'field list'",
            ],
            'a schema column with its table' => [
                "Unknown column 'vl.patient_art_no' in 'where clause'",
                "Unknown column 'patient_art_no' in 'where clause'",
            ],
            'a value before a schema column' => [
                "Unknown column 'ART12345.patient_art_no' in 'where clause'",
                "Unknown column 'patient_art_no' in 'where clause'",
            ],
            'a value before a one-word column' => [
                "Unknown column 'ART12345.id' in 'where clause'",
                "Unknown column '?' in 'where clause'",
            ],
            'a surname that is also a one-word column' => [
                "Unknown column 'Ward' in 'where clause'",
                "Unknown column '?' in 'where clause'",
            ],
            'a value that looks like a placeholder' => [
                "Doppelter Eintrag '?.ART12345' für Schlüssel 'PRIMARY'",
                "Doppelter Eintrag '?' ...",
            ],
            'a value before a value' => [
                "Unknown column 'ART12345.art_4711' in 'where clause'",
                "Unknown column '?' in 'where clause'",
            ],
            'a schema column in capitals is not one we wrote' => [
                "Unknown column 'PATIENT_ART_NO' in 'field list'",
                "Unknown column '?' in 'field list'",
            ],
            'a value in capitals named like a column' => [
                "Unknown column 'FIRST_LINE' in 'where clause'",
                "Unknown column '?' in 'where clause'",
            ],
            'a value shaped like a column' => [
                "Unknown column 'art_4711' in 'where clause'",
                "Unknown column '?' in 'where clause'",
            ],
            'in, then something not a part of the statement' => [
                "Data truncated in 'Jane Doe'",
                "Data truncated in '?' ...",
            ],
            'an apostrophe in a word is no quote' => [
                "Table 'vlsm.form_vl' doesn't exist",
                "Table 'vlsm.form_vl' doesn't exist",
            ],
            'a user name' => [
                "Access denied for user 'bob'@'localhost'",
                "Access denied for user '?' ...",
            ],
            'a syntax error cut off before its line' => [
                "syntax to use near 'Brien, Jane",
                "syntax to use near '?' ...",
            ],
            'a value with no ending MySQL writes' => ["Duplicate entry 'Jane' Doe' in a new form", "Duplicate entry"
                . " '?' ..."],
        ];
    }

    #[DataProvider('databaseMessages')]
    public function testADatabaseMessageKeepsNoValue(string $message, string $logged): void
    {
        self::assertSame($logged, ErrorResponseGenerator::messageWithoutValues($message));
    }

    public function testTheValueInADatabaseErrorIsInNoPartOfTheEntry(): void
    {
        $cause = new \mysqli_sql_exception("Duplicate entry 'Patient Name 4711' for key 'patient_id'", 1062);
        $errorId = $this->answer(new SystemException('Could not save the request', 500, $cause));

        $entry = $this->entriesWith($errorId)[0];
        self::assertStringNotContainsString('Patient Name', $entry->message . json_encode($entry->context));
        self::assertSame("Duplicate entry '?' for key 'patient_id'", $entry->context['cause']);
    }

    public function testAMessageOfOursKeepsWhatItQuotes(): void
    {
        $failure = new SystemException(
            "Invalid token: the token for lab 'Central Lab' (id 7) expired on 2026-12-01; a fresh one has been issued",
            500
        );

        $entry = $this->entriesWith($this->answer($failure))[0];

        $kept = "lab 'Central Lab' (id 7) expired on 2026-12-01; a fresh one";
        self::assertStringContainsString($kept, $entry->message);
    }

    public function testAMessageOurDatabaseCodeWritesIsRedacted(): void
    {
        $failure = (new \ReflectionClass(\Exception::class))->newInstance("Failed to prepare statement: near 'Jane'"
            . " at line 1");
        $file = new \ReflectionProperty(\Exception::class, 'file');
        $file->setValue($failure, '/srv/vlsm/app/classes/Services/DatabaseService.php');

        $entry = $this->entriesWith($this->answer(new SystemException($failure->getMessage(), 500, $failure)))[0];

        self::assertStringNotContainsString('Jane', $entry->message . json_encode($entry->context));
    }

    /** @return array<string, array{int}> */
    public static function unreadableStatements(): array
    {
        return ['a word MySQL took for a column' => [1054], 'a statement MySQL could not read' => [1064]];
    }

    #[DataProvider('unreadableStatements')]
    public function testAStatementMySqlCouldNotReadShowsItsFirstWordOnly(int $code): void
    {
        $shown = ErrorResponseGenerator::withoutValues('SELECT * FROM form_vl WHERE patient_art_no = ART12345', $code);

        $expected = 'SELECT ... (not shown: MySQL could not read it, so a value in it can have no quotes)';
        self::assertSame($expected, $shown);
    }

    public function testTheValueInADatabaseErrorIsNotInTheMessageLine(): void
    {
        $errorId = $this->answer(new \mysqli_sql_exception("Duplicate entry 'Patient Name 4711' for key 'p'", 1062));

        self::assertStringNotContainsString('Patient Name', $this->entriesWith($errorId)[0]->message);
    }

    public function testATooManyRequestsAnswerSaysSo(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'https://lab.test/api/v2/get-token');
        $response = (new ErrorResponseGenerator(false))(SystemException::refusal('Retry in a moment.', 429), $request);

        self::assertSame(429, $response->getStatusCode());
        $message = json_decode((string) $response->getBody(), true)['error']['message'];
        self::assertSame('Too Many Requests | Too many requests. Wait a moment, then try again.', $message);
        self::assertStringNotContainsString('Internal Server Error', $message);
    }

    public function testTheTraceKeepsNoArgumentOfACall(): void
    {
        // PHP keeps the arguments, written out in full, whatever this machine sets.
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        $maxLength = ini_set('zend.exception_string_param_max_len', '100');
        $save = static function (string $patient): void {
            throw new RuntimeException('Could not save');
        };
        try {
            $save('Patient Name 4711');
        } catch (RuntimeException $cause) {
            // PHP writes the trace out when it is read: read it under these settings.
            $asPhpWritesIt = $cause->getTraceAsString();
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
            ini_set('zend.exception_string_param_max_len', (string) $maxLength);
        }
        self::assertStringContainsString('Patient Name', $asPhpWritesIt, 'PHP keeps the arguments here');

        $errorId = $this->answer(new SystemException('Could not save', 500, $cause));

        $trace = $this->entriesWith($errorId)[0]->context['stacktrace'];
        self::assertStringNotContainsString('Patient Name', $trace);
        self::assertStringStartsWith('#0 ' . __FILE__, $trace);
        self::assertStringContainsString('{closure', $trace, 'the calls are still named');
    }
}
