<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\InterfacingService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\PENDING_APPROVAL;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;

/**
 * What an analyzer result does to a hepatitis sample, through importResult() as
 * bin/interface.php and the Interface API call it.
 *
 * An order the Interface Tool flags ready can carry no result. With auto-approval
 * on, the hepatitis branch used to stamp Accepted on such a sample. A sample with
 * no result keeps the status the lab recorded. A real result is accepted with
 * auto-approval on, and waits for approval with it off.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class InterfacingHepatitisImportTest extends TestCase
{
    private const DATABASE = 'intelis_interfacing_hepatitis_test';

    private const LAB = 3;

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'r_sample_status', 'global_config', 'system_config', 'form_hepatitis', 'roles', 'user_details',
            'instruments', 'instrument_machines', 'test_result_attempts', 'facility_details',
        ]);
        $db->rawQuery("INSERT INTO roles (role_id, role_name, status) VALUES (4, 'Lab Technician', 'active')");
        $db->rawQuery(
            'INSERT INTO r_sample_status (status_id, status_name) VALUES (?, ?), (?, ?), (?, ?)',
            [ACCEPTED, 'Accepted', PENDING_APPROVAL, 'Awaiting approval', RECEIVED_AT_TESTING_LAB, 'Received']
        );
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    private function sample(string $code, string $testType): int
    {
        LegacyAppHarness::db()->insert('form_hepatitis', [
            'vlsm_instance_id' => 'test',
            'unique_id' => uniqid('h', true),
            'sample_code' => $code,
            'facility_id' => 10,
            'lab_id' => self::LAB,
            'hepatitis_test_type' => $testType,
            'result_status' => RECEIVED_AT_TESTING_LAB,
            'sample_collection_date' => '2026-10-01 09:00:00',
        ]);
        return (int) LegacyAppHarness::db()->getInsertId();
    }

    /** @return array<string, mixed> */
    private function saved(int $id): array
    {
        return LegacyAppHarness::db()->rawQueryOne(
            'SELECT result_status, hbv_vl_count, hcv_vl_count FROM form_hepatitis WHERE hepatitis_id = ?',
            [$id]
        );
    }

    /** @return array{synced: bool, updated: bool, table: ?string, reason: string} */
    private function import(string $code, string $result, bool $autoApprove): array
    {
        $service = ContainerRegistry::get(InterfacingService::class);
        $reflection = new ReflectionClass(InterfacingService::class);
        // Active modules and the setting come from the instance config; pinned to what is seeded.
        $reflection->getProperty('activeModules')->setValue($service, ['hepatitis_id' => 'form_hepatitis']);
        $reflection->getProperty('autoApprove')->setValue($service, $autoApprove);

        return $service->importResult([
            'id' => 1,
            'order_id' => $code,
            'test_id' => '',
            'results' => $result,
            'test_unit' => 'IU/mL',
            'machine_used' => 'Abbott m2000',
            'tested_by' => 'Example Operator',
            'authorised_date_time' => null,
            'result_accepted_date_time' => '2026-10-02 10:00:00',
        ], self::LAB);
    }

    #[RunInSeparateProcess]
    public function testAnOrderWithNoResultLeavesTheStatusTheLabRecorded(): void
    {
        $id = $this->sample('HBV-EMPTY', 'HBV');

        $this->import('HBV-EMPTY', '', true);

        $row = $this->saved($id);
        self::assertSame(RECEIVED_AT_TESTING_LAB, (int) $row['result_status'], 'not accepted with nothing to accept');
        self::assertNull($row['hbv_vl_count']);
    }

    #[RunInSeparateProcess]
    public function testAnOrderWithOnlyWhitespaceIsTreatedAsHavingNoResult(): void
    {
        $id = $this->sample('HCV-BLANK', 'HCV');

        $this->import('HCV-BLANK', '   ', true);

        self::assertSame(RECEIVED_AT_TESTING_LAB, (int) $this->saved($id)['result_status']);
    }

    /** The control for the two above: a result with auto-approval on is accepted. */
    #[RunInSeparateProcess]
    public function testAResultIsAcceptedWhenAutoApprovalIsOn(): void
    {
        $id = $this->sample('HBV-1', 'HBV');

        $outcome = $this->import('HBV-1', '1250', true);

        $row = $this->saved($id);
        self::assertSame('updated', $outcome['reason']);
        self::assertSame(ACCEPTED, (int) $row['result_status']);
        self::assertStringStartsWith('1250', (string) $row['hbv_vl_count']);
        self::assertNull($row['hcv_vl_count'], 'an HBV result goes to the HBV column only');
    }

    #[RunInSeparateProcess]
    public function testAResultAwaitsApprovalWhenAutoApprovalIsOff(): void
    {
        $id = $this->sample('HCV-1', 'HCV');

        $this->import('HCV-1', '830', false);

        $row = $this->saved($id);
        self::assertSame(PENDING_APPROVAL, (int) $row['result_status']);
        self::assertStringStartsWith('830', (string) $row['hcv_vl_count']);
    }
}
