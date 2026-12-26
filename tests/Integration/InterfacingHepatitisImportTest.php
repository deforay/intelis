<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\InterfacingService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\PENDING_APPROVAL;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\TEST_FAILED;

/**
 * What an analyzer result does to a hepatitis sample, through importResult() as
 * bin/interface.php and the Interface API call it.
 *
 * An order the Interface Tool flags ready can carry no result. With auto-approval
 * on, the hepatitis branch used to stamp Accepted on such a sample. A sample with
 * no result keeps the status the lab recorded. A real result is accepted with
 * auto-approval on, and waits for approval with it off. A failed run (Invalid,
 * Failed, Error) is Test Failed, and a bare 0 is no count to accept, as in the
 * VL branch.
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
            'INSERT INTO r_sample_status (status_id, status_name) VALUES (?, ?), (?, ?), (?, ?), (?, ?)',
            [
                ACCEPTED, 'Accepted', PENDING_APPROVAL, 'Awaiting approval',
                RECEIVED_AT_TESTING_LAB, 'Received', TEST_FAILED, 'Test failed',
            ]
        );
        // Stored as reported: the setting is pinned, not left to the seeded default.
        $this->convertResults('no');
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
    private function import(string $code, string $result, bool $autoApprove, string $unit = 'IU/mL'): array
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
            'test_unit' => $unit,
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
        self::assertSame('1250', $row['hbv_vl_count']);
        self::assertNull($row['hcv_vl_count'], 'an HBV result goes to the HBV column only');
    }

    #[RunInSeparateProcess]
    #[TestWith(['HBV', null, '1250', 'no'])]
    #[TestWith(['HCV', 'yes', '1250', 'no'])]
    #[TestWith(['HCV', 'yes', '0', 'yes'])]
    public function testOnlyACountUndoesARejection(string $type, ?string $answer, string $count, string $after): void
    {
        $id = $this->sample('TESTED', $type);
        $db = LegacyAppHarness::db();
        $db->whereEq('hepatitis_id', $id);
        $db->update('form_hepatitis', [
            'is_sample_rejected' => $answer,
            'reason_for_sample_rejection' => $answer === null ? null : 1,
            'rejection_on' => $answer === null ? null : '2026-10-01',
        ]);

        $this->import('TESTED', $count, true);

        $kept = $after === 'yes';
        self::assertEquals(
            [
                'is_sample_rejected' => $after,
                'reason_for_sample_rejection' => $kept ? 1 : null,
                'rejection_on' => $kept ? '2026-10-01' : null,
            ],
            $db->rawQueryOne(
                'SELECT is_sample_rejected, reason_for_sample_rejection, rejection_on
                   FROM form_hepatitis WHERE hepatitis_id = ?',
                [$id]
            )
        );
    }

    #[RunInSeparateProcess]
    public function testAResultAwaitsApprovalWhenAutoApprovalIsOff(): void
    {
        $id = $this->sample('HCV-1', 'HCV');

        $this->import('HCV-1', '830', false);

        $row = $this->saved($id);
        self::assertSame(PENDING_APPROVAL, (int) $row['result_status']);
        self::assertSame('830', $row['hcv_vl_count']);
    }

    /** A failed run was stored and Accepted with auto-approval on. */
    #[RunInSeparateProcess]
    public function testAnInvalidResultIsTestFailedWithAutoApprovalOn(): void
    {
        $id = $this->sample('HBV-INV', 'HBV');

        $this->import('HBV-INV', 'Invalid', true);

        $row = $this->saved($id);
        self::assertSame(TEST_FAILED, (int) $row['result_status']);
        self::assertSame('Invalid', $row['hbv_vl_count']);
    }

    /** A bare 0 was Accepted with auto-approval on; the 0 is still stored. */
    #[RunInSeparateProcess]
    public function testAZeroCountKeepsTheStatusTheLabRecorded(): void
    {
        $id = $this->sample('HBV-ZERO', 'HBV');

        $this->import('HBV-ZERO', '0 IU/mL', true);

        $row = $this->saved($id);
        self::assertSame(RECEIVED_AT_TESTING_LAB, (int) $row['result_status'], 'a 0 is not accepted');
        self::assertSame('0', $row['hbv_vl_count']);
    }

    /** The control for the two above: a count with its unit is still accepted. */
    #[RunInSeparateProcess]
    public function testACountWithItsUnitIsStillAcceptedWithAutoApprovalOn(): void
    {
        $id = $this->sample('HCV-1500', 'HCV');

        $this->import('HCV-1500', '1500 IU/mL', true);

        $row = $this->saved($id);
        self::assertSame(ACCEPTED, (int) $row['result_status']);
        self::assertSame('1500', $row['hcv_vl_count']);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function reportedCounts(): iterable
    {
        yield 'a count with its unit' => ['1500 IU/mL', 'IU/mL', '1500'];
        yield 'a count with the French unit' => ['1500 UI/mL', 'UI/mL', '1500'];
        yield 'a count below the limit' => ['< 15 IU/mL', 'IU/mL', '< 15'];
        yield 'a count above the limit' => ['>1.7E+08 IU/mL', 'IU/mL', '>1.7E+08'];
        yield 'a count of zero' => ['0 IU/mL', 'IU/mL', '0'];
        yield 'a prefixed unit left whole' => ['1.5 kIU/mL', 'kIU/mL', '1.5 kIU/mL'];
        yield 'a text result' => ['Target Not Detected', 'IU/mL', 'Target Not Detected'];
    }

    /**
     * The count is stored without its unit, as the result-file import stores it.
     * Kept as "1500 IU/mL", it read as not detected where the count is compared.
     */
    #[RunInSeparateProcess]
    #[DataProvider('reportedCounts')]
    public function testTheCountIsStoredWithoutItsUnit(string $reported, string $unit, string $stored): void
    {
        $id = $this->sample('HBV-UNIT', 'HBV');

        $this->import('HBV-UNIT', $reported, true, $unit);

        self::assertSame($stored, $this->saved($id)['hbv_vl_count']);
    }

    /** With results converted, a count is still stored without its unit. */
    #[RunInSeparateProcess]
    public function testAConvertedCountIsStoredWithoutItsUnit(): void
    {
        $this->convertResults('yes');
        $id = $this->sample('HCV-CONV', 'HCV');

        $this->import('HCV-CONV', '1500 IU/mL', true);

        self::assertSame('1500', $this->saved($id)['hcv_vl_count']);
    }

    private function convertResults(string $setting): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("DELETE FROM global_config WHERE name = 'vl_interpret_and_convert_results'");
        $db->insert('global_config', [
            'display_name' => 'Interpret and Convert VL Results',
            'name' => 'vl_interpret_and_convert_results',
            'value' => $setting,
        ]);
    }
}
