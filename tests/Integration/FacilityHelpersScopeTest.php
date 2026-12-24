<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\RedirectException;
use App\Exceptions\SystemException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Utilities\MiscUtility;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;
use Throwable;

/**
 * The facility helpers change or read one facility, or one test type's
 * mapping. Each test keeps a neighbour that a missing condition would reach:
 * another facility, or another test type's mapping.
 *
 * Every test runs in its own process. Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to
 * run; skipped without them.
 */
final class FacilityHelpersScopeTest extends TestCase
{
    private const DATABASE = 'intelis_facility_helpers_scope_test';

    private const OLD = '2020-01-01 00:00:00';

    private static function booted(): bool
    {
        return (string) getenv('INTELIS_TEST_DB_HOST') !== '' && (string) getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        if (!defined('UPLOAD_PATH')) {
            define('UPLOAD_PATH', VAR_PATH . DIRECTORY_SEPARATOR . 'uploads-' . getmypid());
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'activity_log',
            'geographical_divisions', 'facility_details', 'testing_labs', 'health_facilities',
            'lab_report_signatories', 'r_vl_sample_type',
        ]);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        foreach ([1 => 'Lab One', 2 => 'Lab Two', 3 => 'Lab Three'] as $id => $name) {
            $db->insert('facility_details', [
                'facility_id' => $id, 'facility_name' => $name, 'facility_type' => 2, 'status' => 'active',
                'vlsm_instance_id' => 'test', 'updated_datetime' => self::OLD,
            ]);
        }
        self::signIn(1, []);
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @param array<string, bool> $privileges */
    private static function signIn(int $roleId, array $privileges): void
    {
        LegacyAppHarness::withSession([
            'userId' => 'u1', 'userName' => 'Admin', 'roleId' => $roleId, 'privileges' => $privileges,
            'instance' => ['type' => 'remoteuser'], 'instanceId' => 'test',
        ]);
    }

    /** Runs a helper and returns what it printed. */
    private static function drive(string $path, array $post): string
    {
        $request = LegacyAppHarness::withPost($post, $path);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        try {
            $response = $handler->handle($request);
        } catch (Throwable $e) {
            for ($cause = $e; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                if ($cause instanceof RedirectException) {
                    return '';
                }
            }
            throw $e;
        }
        return (string) $response->getBody();
    }

    private static function mapLab(string $testType, int $facilityId): void
    {
        LegacyAppHarness::db()->insert('testing_labs', [
            'test_type' => $testType, 'facility_id' => $facilityId, 'updated_datetime' => self::OLD,
        ]);
    }

    /** @return list<int> */
    private static function labsFor(string $testType): array
    {
        $rows = LegacyAppHarness::db()->rawQuery(
            'SELECT facility_id FROM testing_labs WHERE test_type = ? ORDER BY facility_id',
            [$testType]
        );
        return array_map(static fn(array $row): int => (int) $row['facility_id'], $rows);
    }

    private static function value(string $sql, array $params): mixed
    {
        $row = LegacyAppHarness::db()->rawQueryOne($sql, $params);
        return $row === null ? null : array_values($row)[0];
    }

    #[RunInSeparateProcess]
    public function testMappingATestTypeChangesOnlyThatTestTypeAndTheChosenLabs(): void
    {
        self::mapLab('vl', 1);
        self::mapLab('eid', 2);
        self::mapLab('eid', 3);

        self::drive('/facilities/map-test-type-helper.php', [
            'mappingType' => 'testing-labs',
            'testType' => 'vl',
            'selectedFacilities' => MiscUtility::sqid([2]),
        ]);

        self::assertSame([2], self::labsFor('vl'), (string) ($_SESSION['alertMsg'] ?? ''));
        self::assertSame([2, 3], self::labsFor('eid'));
        // Lab 2's other test types are marked changed, so they sync too
        $eidChanged = 'SELECT updated_datetime FROM testing_labs WHERE test_type = ? AND facility_id = ?';
        self::assertNotSame(self::OLD, self::value($eidChanged, ['eid', 2]));
        self::assertSame(self::OLD, self::value($eidChanged, ['eid', 3]));
        $facilityChanged = 'SELECT updated_datetime FROM facility_details WHERE facility_id = ?';
        self::assertNotSame(self::OLD, self::value($facilityChanged, [2]));
        self::assertSame(self::OLD, self::value($facilityChanged, [3]));
    }

    #[RunInSeparateProcess]
    public function testADamagedListKeepsTheOldMapping(): void
    {
        self::mapLab('vl', 1);
        try {
            self::drive('/facilities/map-test-type-helper.php', [
                'mappingType' => 'testing-labs', 'testType' => 'vl', 'selectedFacilities' => '["2"',
            ]);
            self::fail('The save took a damaged list.');
        } catch (SystemException $e) {
            self::assertSame(400, $e->getCode());
        }

        self::assertSame([1], self::labsFor('vl'));
    }

    #[RunInSeparateProcess]
    public function testTheMappingListSelectsOnlyThatTestTypesLabsAndEscapesNames(): void
    {
        LegacyAppHarness::db()->rawQuery(
            "UPDATE facility_details SET facility_name = 'Lab <b>One</b>' WHERE facility_id = 1"
        );
        // Saved names hold the entities _sanitizeInput() wrote; those are not encoded twice
        LegacyAppHarness::db()->rawQuery(
            "UPDATE facility_details SET facility_name = 'Research &amp; Lab' WHERE facility_id = 3"
        );
        self::mapLab('vl', 1);
        self::mapLab('eid', 2);

        $body = self::drive('/facilities/get-test-type-facilities-helper.php', [
            'mappingType' => 'testing-labs',
            'testType' => 'vl',
        ]);

        self::assertStringContainsString(
            "<option value='1' selected='selected'>Lab &lt;b&gt;One&lt;/b&gt;</option>",
            $body
        );
        self::assertStringContainsString("<option value='2' >Lab Two</option>", $body);
        self::assertStringContainsString("<option value='3' >Research &amp; Lab</option>", $body);
    }

    #[RunInSeparateProcess]
    public function testTheMappingListNeedsTheAddFacilityPrivilege(): void
    {
        self::signIn(2, ['/facilities/facilities.php' => true]);

        $this->expectException(SystemException::class);
        $this->expectExceptionCode(403);
        self::drive('/facilities/get-test-type-facilities-helper.php', [
            'mappingType' => 'testing-labs',
            'testType' => 'vl',
        ]);
    }

    #[RunInSeparateProcess]
    public function testTheSampleTypeListSelectsThePostedFacilitysSampleTypes(): void
    {
        $db = LegacyAppHarness::db();
        foreach ([1 => 'Plasma', 2 => 'Whole blood'] as $id => $name) {
            $db->insert('r_vl_sample_type', ['sample_id' => $id, 'sample_name' => $name, 'status' => 'active']);
        }
        $db->rawQuery(
            "UPDATE facility_details SET facility_attributes = ? WHERE facility_id = 1",
            [json_encode(['sampleType' => ['vl' => '1']])]
        );
        $db->rawQuery(
            "UPDATE facility_details SET facility_attributes = ? WHERE facility_id = 2",
            [json_encode(['sampleType' => ['vl' => '2']])]
        );

        ob_start();
        try {
            $body = self::drive('/facilities/get-sample-type.php', [
                'facilityId' => base64_encode('2'),
                'testType' => ['vl'],
            ]);
        } finally {
            $body = ($body ?? '') . ob_get_clean();
        }

        self::assertMatchesRegularExpression("/value=\"2\"\\s+selected='selected'/", $body);
        self::assertDoesNotMatchRegularExpression("/value=\"1\"\\s+selected='selected'/", $body);
    }

    #[RunInSeparateProcess]
    public function testAddingAFacilityLeavesTheOtherFacilities(): void
    {
        self::drive('/facilities/add-facility-helper.php', [
            'facilityName' => 'New Clinic',
            'facilityType' => '1',
            'contactPerson' => 'Nurse',
            'testingPoints' => '',
            'headerText' => '',
            'testType' => ['vl'],
        ]);

        self::assertSame('1', (string) self::value(
            "SELECT COUNT(*) FROM facility_details WHERE facility_name = 'New Clinic'",
            []
        ), (string) ($_SESSION['alertMsg'] ?? ''));
        self::assertSame('Lab One', self::value(
            'SELECT facility_name FROM facility_details WHERE facility_id = 1',
            []
        ));
    }

    #[RunInSeparateProcess]
    public function testAddingALabSavesItsReportFormatOnItsOwnRow(): void
    {
        self::drive('/facilities/add-facility-helper.php', [
            'facilityName' => 'New Lab',
            'facilityType' => '2',
            'contactPerson' => 'Head',
            'testingPoints' => '',
            'headerText' => '',
            'testTypeFile' => ['vl'],
        ]);

        self::assertSame('[]', self::value(
            "SELECT report_format FROM facility_details WHERE facility_name = 'New Lab'",
            []
        ), (string) ($_SESSION['alertMsg'] ?? ''));
        self::assertNull(self::value('SELECT report_format FROM facility_details WHERE facility_id = 1', []));
    }
}
