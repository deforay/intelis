<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\STS\RequestsService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Which requests the STS sends a lab, run as real queries over the rows of two labs.
 *
 * A lab receives its own requests and those of the clinics mapped to it, and nothing
 * of another lab's. StsSyncConditionTest checks how the WHERE clause is written; this
 * checks what it selects, on each branch: the sync interval, a sync-since date and a
 * manifest, with and without a facility map, and on the streamed path as well.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class StsSyncLabScopeTest extends TestCase
{
    private const DATABASE = 'intelis_sts_sync_lab_scope_test';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        require_once ROOT_PATH . '/app/system/version.php';

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'r_sample_status', 'form_vl', 'facility_details', 'global_config', 'system_config', 's_vlsm_instance',
        ]);
        $db->rawQuery("INSERT INTO r_sample_status (status_id, status_name) VALUES (6, 'Registered')");
        $db->insert('global_config', [
            'display_name' => 'Sync interval', 'name' => 'data_sync_interval', 'value' => '30',
        ]);

        $recent = date('Y-m-d H:i:s', strtotime('-1 day'));
        $rows = [
            // unique_id => lab, clinic
            'lab-7' => [7, 10],
            'lab-8' => [8, 11],
            // Not yet with any lab: sent by its clinic, which is mapped to lab 7.
            'mapped-clinic' => [null, 20],
            // Not yet with any lab, from a clinic mapped to no lab here.
            'other-clinic' => [null, 21],
        ];
        foreach ($rows as $uniqueId => [$labId, $facilityId]) {
            $db->insert('form_vl', [
                'unique_id' => $uniqueId, 'sample_code' => "S-$uniqueId", 'lab_id' => $labId,
                'facility_id' => $facilityId, 'data_sync' => 0, 'last_modified_datetime' => $recent,
                'sample_package_code' => 'MAN-SHARED', 'vlsm_instance_id' => 'sts', 'result_status' => 6,
            ]);
        }
        // Lab 7's own, but outside every window and on another manifest: the lab scope
        // narrows the window, it does not widen it.
        $db->insert('form_vl', [
            'unique_id' => 'lab-7-old', 'sample_code' => 'S-lab-7-old', 'lab_id' => 7, 'facility_id' => 10,
            'data_sync' => 0, 'last_modified_datetime' => date('Y-m-d H:i:s', strtotime('-60 days')),
            'sample_package_code' => 'MAN-OTHER', 'vlsm_instance_id' => 'sts', 'result_status' => 6,
        ]);
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return list<string> */
    private static function sent(array $requestsData): array
    {
        $ids = array_column($requestsData['requests'], 'unique_id');
        sort($ids);
        return $ids;
    }

    /** @return list<string> the requests getRequests() returns for lab 7 */
    private static function forLabSeven(mixed $facilityMap, ?string $manifest = null, ?string $since = null): array
    {
        return self::sent(
            ContainerRegistry::get(RequestsService::class)->getRequests('vl', 7, $facilityMap, $manifest, $since)
        );
    }

    #[RunInSeparateProcess]
    public function testALabWithNoMappedClinicGetsOnlyItsOwnRequests(): void
    {
        self::assertSame(['lab-7'], self::forLabSeven([]), 'the sync interval');
        self::assertSame(['lab-7'], self::forLabSeven('', null, date('Y-m-d', strtotime('-7 days'))), 'since a date');
        self::assertSame(['lab-7'], self::forLabSeven([], 'MAN-SHARED'), 'a manifest');
    }

    #[RunInSeparateProcess]
    public function testALabAlsoGetsTheRequestsOfItsMappedClinicsAndNoOtherLabs(): void
    {
        $expected = ['lab-7', 'mapped-clinic'];

        self::assertSame($expected, self::forLabSeven('20'), 'the sync interval');
        self::assertSame($expected, self::forLabSeven('20', null, date('Y-m-d', strtotime('-7 days'))), 'since a date');
        self::assertSame($expected, self::forLabSeven('20', 'MAN-SHARED'), 'a manifest');
    }

    #[RunInSeparateProcess]
    public function testTheStreamedPullIsScopedTheSameWay(): void
    {
        $out = fopen('php://memory', 'w+');
        $written = ContainerRegistry::get(RequestsService::class)->writeRequests($out, 'vl', 7, '20');
        rewind($out);
        $requests = json_decode((string) stream_get_contents($out), true, 512, JSON_THROW_ON_ERROR);
        fclose($out);

        $ids = array_column($requests, 'unique_id');
        sort($ids);
        self::assertSame(['lab-7', 'mapped-clinic'], $ids);
        self::assertSame(2, $written['count']);
    }
}
