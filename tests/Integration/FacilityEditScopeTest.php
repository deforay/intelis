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

/**
 * Saving the facility edit form (facilities/edit-facility-helper.php) changes only
 * the facility being edited: its details, its report templates and its test
 * type rows. Another facility's rows stay as they were.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class FacilityEditScopeTest extends TestCase
{
    private const DATABASE = 'intelis_facility_edit_scope_test';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        if (!defined('UPLOAD_PATH')) {
            define('UPLOAD_PATH', VAR_PATH . DIRECTORY_SEPARATOR . 'uploads-' . getmypid());
        }

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'user_details', 'system_config', 'global_config', 'geographical_divisions',
            'facility_details', 'testing_labs', 'health_facilities', 'lab_report_signatories', 'activity_log',
        ]);
        foreach ([5 => 2, 6 => 2, 7 => 1, 8 => 1] as $id => $type) {
            $db->insert('facility_details', [
                'facility_id' => $id, 'facility_name' => "Facility $id", 'facility_code' => "F$id",
                'facility_type' => $type, 'status' => 'active', 'sts_token' => "token-$id",
            ]);
        }
        foreach ([5, 6] as $id) {
            $db->insert('testing_labs', ['test_type' => 'vl', 'facility_id' => $id]);
        }
        foreach ([7, 8] as $id) {
            $db->insert('health_facilities', ['test_type' => 'vl', 'facility_id' => $id]);
        }
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    #[RunInSeparateProcess]
    public function testEditingALabChangesOnlyThatLab(): void
    {
        $this->save(6, 2, ['eid'], [
            'testTypeFile' => ['vl'],
            'oldTemplate' => ['kept.pdf'],
            'headerMargin' => ['15'],
        ]);

        self::assertSame(['eid'], $this->testTypes('testing_labs', 6));
        self::assertSame(['vl'], $this->testTypes('testing_labs', 5));

        $edited = $this->facility(6);
        self::assertSame('Facility 6 renamed', $edited['facility_name']);
        self::assertSame(
            ['vl' => ['file' => 'kept.pdf', 'mtop' => '15']],
            json_decode((string) $edited['report_format'], true)
        );

        $other = $this->facility(5);
        self::assertSame('Facility 5', $other['facility_name']);
        self::assertNull($other['report_format']);
    }

    #[RunInSeparateProcess]
    public function testEditingAHealthFacilityChangesOnlyThatFacility(): void
    {
        $this->save(8, 1, ['eid']);

        self::assertSame(['eid'], $this->testTypes('health_facilities', 8));
        self::assertSame(['vl'], $this->testTypes('health_facilities', 7));
        self::assertSame('Facility 8 renamed', $this->facility(8)['facility_name']);
        self::assertSame('Facility 7', $this->facility(7)['facility_name']);
    }

    /**
     * @param list<string> $testTypes
     * @param array<string, mixed> $extra
     */
    private function save(int $facilityId, int $type, array $testTypes, array $extra = []): void
    {
        LegacyAppHarness::withSession([
            'userId' => 'admin', 'userName' => 'Admin', 'roleId' => 1, 'instance' => ['type' => 'vluser'],
        ]);
        $request = LegacyAppHarness::withPost($extra + [
            'facilityId' => base64_encode((string) $facilityId),
            'facilityName' => "Facility $facilityId renamed",
            'facilityCode' => "F$facilityId",
            'facilityType' => (string) $type,
            'testType' => $testTypes,
            'state' => '', 'district' => '', 'contactPerson' => '', 'testingPoints' => '',
            'headerText' => '', 'status' => 'active',
        ], '/facilities/edit-facility-helper.php');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $handler->handle($request);

        self::assertSame('Facility details updated successfully', $_SESSION['alertMsg'] ?? null);
    }

    /** @return list<string> */
    private function testTypes(string $table, int $facilityId): array
    {
        $rows = LegacyAppHarness::db()->rawQuery(
            "SELECT test_type FROM $table WHERE facility_id = ? ORDER BY test_type",
            [$facilityId]
        );
        return array_column($rows, 'test_type');
    }

    /** @return array<string, mixed> */
    private function facility(int $facilityId): array
    {
        $row = LegacyAppHarness::db()->rawQueryOne(
            'SELECT facility_name, report_format FROM facility_details WHERE facility_id = ?',
            [$facilityId]
        );
        self::assertIsArray($row);
        return $row;
    }
}
