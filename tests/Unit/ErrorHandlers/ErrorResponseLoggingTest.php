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
}
