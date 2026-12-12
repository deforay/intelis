<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\BatchService;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\GeoLocationsService;
use App\Services\TestResultImportService;
use App\Utilities\MemoUtility;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Shared service methods read and delete only the rows their conditions name.
 *
 * Each test has rows the condition must leave out, so a condition that is lost
 * or that binds loosely changes the answer.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ServiceQueryConditionTest extends TestCase
{
    private const DATABASE = 'intelis_service_query_condition_test';

    private DatabaseService $db;

    protected function setUp(): void
    {
        if ((string) getenv('INTELIS_TEST_DB_HOST') === '' || (string) getenv('INTELIS_TEST_DB_USER') === '') {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        $this->db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'geographical_divisions', 'batch_details', 'temp_sample_import',
        ]);
        LegacyAppHarness::withSession(['userId' => 'user-1']);
        AppRegistry::set('request', LegacyAppHarness::withPost([]));
        MemoUtility::clear();

        $this->db->rawQuery(
            "INSERT INTO geographical_divisions (geo_id, geo_name, geo_parent, geo_status) VALUES
                (1, 'North', 0, 'active'), (2, 'Capital', 1, 'inactive'),
                (3, 'South', 0, 'inactive'), (4, 'Coast', 3, 'active')"
        );
    }

    protected function tearDown(): void
    {
        LegacyAppHarness::shutdown();
    }

    public function testEachConditionOfATableReadIsKeptWhole(): void
    {
        // Joined without brackets, the OR in the first condition would also
        // take South, which is not active.
        $rows = ContainerRegistry::get(CommonService::class)->fetchDataFromTable(
            'geographical_divisions',
            ['geo_parent = 0 OR geo_parent = 1', "geo_status = 'active'"]
        );

        self::assertSame(['North'], array_column($rows, 'geo_name'));
    }

    public function testATableReadWithNoConditionReadsTheWholeTable(): void
    {
        $rows = ContainerRegistry::get(CommonService::class)->fetchDataFromTable('geographical_divisions', '');

        self::assertCount(4, $rows);
    }

    public function testTheDistrictsOfAProvinceNamedByTextAreOnlyThatProvincesDistricts(): void
    {
        $html = ContainerRegistry::get(GeoLocationsService::class)->getDistrictDropdown('North');

        self::assertStringContainsString('Capital', $html);
        self::assertStringNotContainsString('Coast', $html);
        self::assertStringNotContainsString('South', $html);
    }

    public function testABatchCodeIsFoundOnlyWhenThatBatchExists(): void
    {
        $this->db->insert('batch_details', ['machine' => '1', 'batch_code' => 'B-1', 'test_type' => 'vl']);
        $batches = ContainerRegistry::get(BatchService::class);

        self::assertSame('B-1', $batches->doesBatchCodeExist('B-1')['batch_code'] ?? null);
        self::assertEmpty($batches->doesBatchCodeExist('B-2'));
    }

    public function testStartingAnImportClearsOnlyTheUsersOwnRowsOfThatTest(): void
    {
        foreach ([['user-1', 'vl'], ['user-1', 'eid'], ['user-2', 'vl']] as [$user, $module]) {
            $this->db->insert('temp_sample_import', [
                'imported_by' => $user, 'module' => $module, 'sample_code' => "$user-$module",
            ]);
        }

        (new TestResultImportService('vl'))->initializeImport();

        $left = $this->db->rawQuery('SELECT sample_code FROM temp_sample_import ORDER BY sample_code');
        self::assertSame(['user-1-eid', 'user-2-vl'], array_column($left, 'sample_code'));
    }
}
