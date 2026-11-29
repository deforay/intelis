<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\FacilitiesService;
use App\Utilities\FileCacheUtility;
use App\Utilities\MemoUtility;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The facility and testing lab lists on the request, result and report forms
 * (FacilitiesService::getHealthFacilities(), getTestingLabs()). For a test they
 * hold the active facilities set up for that test.
 * A condition the caller adds narrows the list and cannot widen it.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class FacilityListFilterTest extends TestCase
{
    private const DATABASE = 'intelis_facility_list_filter_test';

    private FacilitiesService $facilities;

    protected function setUp(): void
    {
        if ((string) getenv('INTELIS_TEST_DB_HOST') === '' || (string) getenv('INTELIS_TEST_DB_USER') === '') {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'facility_details', 'health_facilities', 'testing_labs', 'roles', 'user_details',
        ]);
        LegacyAppHarness::withSession(['instanceId' => 'test-instance']);
        AppRegistry::set('request', LegacyAppHarness::withPost([]));

        // For each facility type: id suffix => [name, status, test set up for]
        $facilities = [
            1 => ['VL site', 'active', 'vl'],
            2 => ['EID site', 'active', 'eid'],
            3 => ['Another VL site', 'active', 'vl'],
            4 => ['Closed VL site', 'inactive', 'vl'],
        ];
        foreach ([1 => 'health_facilities', 2 => 'testing_labs'] as $type => $table) {
            foreach ($facilities as $n => [$name, $status, $testType]) {
                $db->insert('facility_details', [
                    'facility_id' => $type * 10 + $n, 'facility_name' => $name, 'facility_type' => $type,
                    'vlsm_instance_id' => 'test-instance', 'status' => $status,
                ]);
                $db->insert($table, ['facility_id' => $type * 10 + $n, 'test_type' => $testType]);
            }
        }
        MemoUtility::clear();
        ContainerRegistry::get(FileCacheUtility::class)->clear();
        $this->facilities = ContainerRegistry::get(FacilitiesService::class);
    }

    protected function tearDown(): void
    {
        if ((string) getenv('INTELIS_TEST_DB_HOST') !== '') {
            LegacyAppHarness::shutdown();
        }
    }

    public function testAFacilityListHoldsTheActiveFacilitiesForTheTest(): void
    {
        $list = $this->facilities->getHealthFacilities('vl', true, false, ['facility_type = 1']);

        self::assertSame([13, 11], array_keys($list), 'sorted by name: Another VL site, VL site');
    }

    public function testALabListHoldsTheActiveLabsForTheTest(): void
    {
        self::assertSame([23, 21], array_keys($this->facilities->getTestingLabs('vl')));
    }

    public function testAConditionWithAnOrCannotBringBackAnInactiveFacility(): void
    {
        $list = $this->facilities->getTestingLabs('vl', true, false, 'facility_id = 21 OR facility_id = 24');

        self::assertSame([21], array_keys($list));
    }
}
