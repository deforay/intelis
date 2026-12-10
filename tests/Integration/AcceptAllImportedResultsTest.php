<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\PENDING_APPROVAL;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\TEST_FAILED;

/**
 * Accept All on the imported-results page (import-result/update-all-sample-status.php).
 *
 * It sets the status of the user's own staged rows: Failed where the result
 * says the test failed, Accepted where a result was read and the row waits for
 * one. A row with no result is left, and named in the reply. Another user's
 * import is not touched.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class AcceptAllImportedResultsTest extends TestCase
{
    private const DATABASE = 'intelis_accept_all_imported_test';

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
        LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'facility_details', 'roles', 'user_details',
            'temp_sample_import',
        ]);
        LegacyAppHarness::addMigrationColumns('5.7.86', ['temp_sample_import']);
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    #[RunInSeparateProcess]
    public function testAcceptAllSetsOnlyTheUsersRowsThatHoldAResult(): void
    {
        $failed = $this->staged('importer', 'S-FAILED', 'Failed', RECEIVED_AT_TESTING_LAB);
        $error = $this->staged('importer', 'S-ERROR', 'Error 42', RECEIVED_AT_TESTING_LAB);
        $result = $this->staged('importer', 'S-RESULT', '500', RECEIVED_AT_TESTING_LAB);
        $awaiting = $this->staged('importer', 'S-AWAITING', '600', PENDING_APPROVAL);
        $noStatus = $this->staged('importer', 'S-NO-STATUS', '700', null);
        $empty = $this->staged('importer', 'S-EMPTY', '', RECEIVED_AT_TESTING_LAB);
        $rejected = $this->staged('importer', 'S-REJECTED', '800', REJECTED);
        $othersResult = $this->staged('someone-else', 'S-OTHER', '500', RECEIVED_AT_TESTING_LAB);
        $othersFailed = $this->staged('someone-else', 'S-OTHER-FAILED', 'Failed', RECEIVED_AT_TESTING_LAB);

        LegacyAppHarness::withSession(['userId' => 'importer', 'userName' => 'Importer']);
        $request = LegacyAppHarness::withPost([], '/import-result/update-all-sample-status.php');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $reply = json_decode((string) $handler->handle($request)->getBody(), true);

        self::assertSame('ok', $reply['status'] ?? null, json_encode($reply));
        self::assertSame(1, $reply['skipped']);
        self::assertStringContainsString('S-EMPTY', $reply['message']);

        self::assertSame((string) TEST_FAILED, $this->statusOf($failed));
        self::assertSame((string) TEST_FAILED, $this->statusOf($error));
        self::assertSame((string) ACCEPTED, $this->statusOf($result));
        self::assertSame((string) ACCEPTED, $this->statusOf($awaiting));
        self::assertSame((string) ACCEPTED, $this->statusOf($noStatus));
        self::assertSame((string) RECEIVED_AT_TESTING_LAB, $this->statusOf($empty));
        self::assertSame((string) REJECTED, $this->statusOf($rejected));
        self::assertSame((string) RECEIVED_AT_TESTING_LAB, $this->statusOf($othersResult));
        self::assertSame((string) RECEIVED_AT_TESTING_LAB, $this->statusOf($othersFailed));
    }

    private function staged(string $importedBy, string $code, string $result, ?int $status): int
    {
        LegacyAppHarness::db()->insert('temp_sample_import', [
            'imported_by' => $importedBy,
            'sample_code' => $code,
            'result' => $result,
            'result_status' => $status,
        ]);
        return (int) LegacyAppHarness::db()->getInsertId();
    }

    private function statusOf(int $id): ?string
    {
        $row = LegacyAppHarness::db()->rawQueryOne(
            'SELECT result_status FROM temp_sample_import WHERE temp_sample_id = ?',
            [$id]
        );
        return $row['result_status'] === null ? null : (string) $row['result_status'];
    }
}
