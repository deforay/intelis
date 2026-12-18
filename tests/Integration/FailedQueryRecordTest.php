<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\ErrorHandlers\ErrorResponseGenerator;
use App\Exceptions\SystemException;
use App\Services\DatabaseService;
use App\Utilities\LoggerUtility;
use Monolog\Handler\TestHandler;
use mysqli_sql_exception;
use ReflectionClass;
use Slim\Psr7\Factory\ServerRequestFactory;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * A failed query is recorded for the error log, as written: the SQL with its
 * placeholders, never the values bound to them. The error handler logs it with
 * the error ID, so the pages need not log the failure themselves.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class FailedQueryRecordTest extends TestCase
{
    private const DATABASE = 'intelis_failed_query_record_test';
    private const SECRET = 'Patient Name 4711';

    private DatabaseService $db;

    protected function setUp(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $this->db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), ['facility_details']);
    }

    protected function tearDown(): void
    {
        LegacyAppHarness::shutdown();
    }

    /** Runs the query, which must fail, and gives back what was recorded. */
    private function failed(callable $query): ?string
    {
        try {
            $query();
            self::fail('the query fails');
        } catch (mysqli_sql_exception) {
            return $this->db->getLastFailedQuery();
        }
    }

    public function testABuilderQueryIsRecordedWithoutItsValues(): void
    {
        $sql = $this->failed(fn() => $this->db->whereEq('no_such_column', self::SECRET)->get('facility_details'));

        self::assertNotNull($sql);
        self::assertStringContainsString('no_such_column', $sql);
        self::assertStringNotContainsString(self::SECRET, $sql);
    }

    public function testARawQueryIsRecordedWithoutItsValues(): void
    {
        $sql = $this->failed(fn() => $this->db->rawQuery(
            'SELECT no_such_column FROM facility_details WHERE facility_name = ?',
            [self::SECRET]
        ));

        self::assertSame('SELECT no_such_column FROM facility_details WHERE facility_name = ?', $sql);
    }

    public function testARowByRowReadInATransactionIsRecorded(): void
    {
        // In a transaction the rows are read on the app's own connection.
        $this->db->beginTransaction();
        try {
            $sql = $this->failed(function (): void {
                foreach (
                    $this->db->rawQueryGenerator(
                        'SELECT no_such_column FROM facility_details WHERE facility_name = ?',
                        [self::SECRET]
                    ) as $row
                ) {
                    self::fail('no row comes back');
                }
            });
        } finally {
            $this->db->rollbackTransaction();
        }

        self::assertSame('SELECT no_such_column FROM facility_details WHERE facility_name = ?', $sql);
    }

    public function testARowByRowReadOnItsOwnConnectionIsRecorded(): void
    {
        // The streamed path itself, on a connection of its own: rawQueryGenerator()
        // falls back to the app's connection, covered above, when it cannot open one.
        $db = new ReflectionClass(DatabaseService::class);
        $current = $db->getMethod('currentConnection')->invoke($this->db);
        $stream = $db->getMethod('openStreamConnection')->invoke($this->db, $current);
        if ($stream === null) {
            self::markTestSkipped('No second database connection can be opened here.');
        }
        $streamed = $db->getMethod('streamedQueryGenerator');

        $sql = $this->failed(function () use ($streamed, $stream): void {
            foreach ($streamed->invoke($this->db, $stream, 'SELECT no_such_column FROM facility_details') as $row) {
                self::fail('no row comes back');
            }
        });

        self::assertSame('SELECT no_such_column FROM facility_details', $sql);
    }

    public function testTheLoggedStatementHasNoValueWrittenIntoIt(): void
    {
        // A page that writes the value into the SQL itself, escaped, not bound.
        if (!defined('APPLICATION_ENV')) {
            define('APPLICATION_ENV', 'production');
        }
        $logs = new TestHandler();
        LoggerUtility::getLogger()->pushHandler($logs);
        try {
            $this->db->rawQuery("SELECT no_such_column FROM facility_details WHERE facility_name = '"
                . $this->db->escape(self::SECRET) . "'");
            self::fail('the query fails');
        } catch (mysqli_sql_exception $e) {
            $request = (new ServerRequestFactory())->createServerRequest('GET', 'https://lab.test/api/v2/x');
            (new ErrorResponseGenerator(false))(new SystemException($e->getMessage(), 500, $e), $request);
        } finally {
            LoggerUtility::getLogger()->popHandler();
        }

        $entry = $logs->getRecords()[0];
        self::assertSame(
            // 1054: MySQL took a word for a column, so only the first word is shown.
            'SELECT ... (not shown: MySQL could not read it, so a value in it can have no quotes)',
            $entry->context['sql']
        );
        self::assertStringNotContainsString(self::SECRET, $entry->message . json_encode($entry->context));
    }
}
