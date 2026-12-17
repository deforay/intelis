<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Utilities\MiscUtility;
use App\Utilities\ApiTrackingStorageUtility;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * What addApiTracking() keeps for a call: the track_api_requests row, and the
 * request and response bodies under var/track-api.
 *
 * Every lab asks the STS for requests, commands, metadata and a token on every
 * sync run, whether or not there is anything to hand over. Writing a row and two
 * files for each of those filled an STS serving 41 labs with 14,000 files an hour
 * and kept its disks busy most of the time. These tests hold the rules that stop
 * that: an empty poll leaves nothing unless asked to keep its row, and a body
 * that is empty once encoded is never written.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ApiTrackingStorageTest extends TestCase
{
    private const DATABASE = 'intelis_api_tracking_test';

    private static function booted(): bool
    {
        return getenv('INTELIS_TEST_DB_HOST') !== false
            && getenv('INTELIS_TEST_DB_HOST') !== ''
            && getenv('INTELIS_TEST_DB_USER') !== false
            && getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        LegacyAppHarness::boot(TestRun::database(self::DATABASE), ['track_api_requests']);
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    public function testCallThatMovedDataKeepsRowAndBothBodies(): void
    {
        $txn = $this->track(['labId' => 7], ['requests' => [['sample_code' => 'S1']]]);

        self::assertSame(1, $this->rowCount($txn));
        self::assertTrue($this->bodyExists('requests', $txn));
        self::assertTrue($this->bodyExists('responses', $txn));
    }

    public function testEmptyPollLeavesNothing(): void
    {
        $txn = $this->track(['labId' => 7], ['requests' => []], emptyPoll: true);

        self::assertSame(0, $this->rowCount($txn));
        self::assertFalse($this->bodyExists('requests', $txn));
        self::assertFalse($this->bodyExists('responses', $txn));
    }

    public function testEmptyPollCanKeepItsRowWithoutBodies(): void
    {
        $txn = $this->track(['labId' => 7], ['requests' => []], emptyPoll: true, keepRow: true);

        self::assertSame(1, $this->rowCount($txn));
        self::assertFalse($this->bodyExists('requests', $txn));
        self::assertFalse($this->bodyExists('responses', $txn));
    }

    public function testEmptyBodiesAreNotWritten(): void
    {
        $txn = $this->track('{}', null);

        self::assertSame(1, $this->rowCount($txn));
        self::assertFalse($this->bodyExists('requests', $txn));
        self::assertFalse($this->bodyExists('responses', $txn));
    }

    #[RunInSeparateProcess]
    public function testAllCaptureRecordsEmptyPolls(): void
    {
        define('SYSTEM_CONFIG', ['system' => ['api_tracking_bodies' => 'all']]);

        $txn = $this->track(['labId' => 7], ['commands' => [], 'status' => 'success'], emptyPoll: true);

        self::assertSame(1, $this->rowCount($txn));
        self::assertTrue($this->bodyExists('requests', $txn));
        self::assertTrue($this->bodyExists('responses', $txn));
    }

    #[RunInSeparateProcess]
    public function testOffKeepsRowsButNoBodies(): void
    {
        define('SYSTEM_CONFIG', ['system' => ['api_tracking_bodies' => 'off']]);

        $txn = $this->track(['labId' => 7], ['requests' => [['sample_code' => 'S1']]]);

        self::assertSame(1, $this->rowCount($txn));
        self::assertFalse($this->bodyExists('requests', $txn));
        self::assertFalse($this->bodyExists('responses', $txn));
    }

    public function testUnwritableDayFolderStillKeepsTheRow(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Root writes through any folder mode.');
        }
        $dirs = [];
        foreach (ApiTrackingStorageUtility::KINDS as $kind) {
            $dir = ApiTrackingStorageUtility::dayDirectory($kind, date('Y-m-d H:i:s'));
            MiscUtility::makeDirectory($dir, 0775);
            chmod($dir, 0555);
            $dirs[] = $dir;
        }

        try {
            $txn = $this->track(['labId' => 7], ['requests' => [['sample_code' => 'S1']]]);
            // A root-owned day folder on an STS dropped the row of every web call.
            self::assertSame(1, $this->rowCount($txn));
            self::assertFalse($this->bodyExists('requests', $txn));
        } finally {
            foreach ($dirs as $dir) {
                chmod($dir, 0775);
            }
        }
    }

    /**
     * The caller's X-Request-ID names the body files. An id with dots and
     * slashes wrote them outside the tracking folder; it now gets a new id.
     */
    public function testARequestIdThatClimbsOutOfTheFolderGetsANewId(): void
    {
        $escape = 'escape-' . getmypid();
        $bad = "../../../$escape";
        $this->track(['labId' => 7], ['requests' => [['sample_code' => 'S1']]], txn: $bad);

        self::assertSame(0, $this->rowCount($bad), 'the row is not kept under the id sent');
        $row = LegacyAppHarness::db()->rawQueryOne('SELECT transaction_id FROM track_api_requests');
        self::assertNotNull($row, 'the call is still tracked');
        self::assertTrue($this->bodyExists('requests', (string) $row['transaction_id']));
        foreach (ApiTrackingStorageUtility::KINDS as $kind) {
            $outside = dirname(ApiTrackingStorageUtility::dayDirectory($kind, date('Y-m-d H:i:s')), 3);
            self::assertSame([], glob($outside . DIRECTORY_SEPARATOR . "$escape.json*"), "no $kind body outside");
        }
    }

    public function testAnOrdinaryRequestIdIsKept(): void
    {
        $this->track(['labId' => 7], ['requests' => [['sample_code' => 'S1']]], txn: 'req_01-ABC');

        self::assertSame(1, $this->rowCount('req_01-ABC'));
    }

    private function track(
        mixed $request,
        mixed $response,
        bool $emptyPoll = false,
        bool $keepRow = false,
        ?string $txn = null
    ): string {
        /** @var CommonService $general */
        $general = ContainerRegistry::get(CommonService::class);
        $txn ??= MiscUtility::generateULID();

        $general->addApiTracking(
            $txn,
            'intelis-system',
            0,
            'requests',
            'vl',
            '/remote/v2/requests.php',
            $request,
            $response,
            'json',
            7,
            emptyPoll: $emptyPoll,
            keepRow: $keepRow
        );

        return $txn;
    }

    private function rowCount(string $txn): int
    {
        return (int) LegacyAppHarness::db()->rawQueryOne(
            'SELECT COUNT(*) AS n FROM track_api_requests WHERE transaction_id = ?',
            [$txn]
        )['n'];
    }

    private function bodyExists(string $folder, string $txn): bool
    {
        $requestedOn = LegacyAppHarness::db()->rawQueryOne(
            'SELECT requested_on FROM track_api_requests WHERE transaction_id = ?',
            [$txn]
        )['requested_on'] ?? date('Y-m-d H:i:s');

        $pattern = ApiTrackingStorageUtility::dayDirectory($folder, (string) $requestedOn)
            . DIRECTORY_SEPARATOR . $txn . '.json*';
        return glob($pattern) !== [];
    }
}
