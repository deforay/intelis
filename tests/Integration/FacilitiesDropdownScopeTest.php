<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\FacilitiesService;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The facility dropdown lists the facilities set up for the requested test
 * type, and only those in the user's facility map when the user has one. The
 * list is cached across requests, so the cache must not hand one user's list
 * to a user mapped to other facilities.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class FacilitiesDropdownScopeTest extends TestCase
{
    private const DATABASE = 'intelis_facilities_dropdown_scope_test';

    private FacilitiesService $facilities;

    protected function setUp(): void
    {
        if ((string) getenv('INTELIS_TEST_DB_HOST') === '' || (string) getenv('INTELIS_TEST_DB_USER') === '') {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'facility_details', 'health_facilities', 'testing_labs', 'roles', 'user_details', 'system_config',
        ]);
        LegacyAppHarness::withSession(['instanceId' => 'test-instance']);
        AppRegistry::set('request', LegacyAppHarness::withPost([]));

        $db->rawQuery(
            "INSERT INTO facility_details
                (facility_id, facility_name, facility_type, vlsm_instance_id, status)
             VALUES
                (11, 'Clinic One', 1, 'test-instance', 'active'),
                (12, 'Clinic Two', 1, 'test-instance', 'active'),
                (13, 'Clinic Three', 1, 'test-instance', 'active')"
        );
        $db->rawQuery(
            "INSERT INTO health_facilities (test_type, facility_id) VALUES
                ('vl', 11), ('vl', 12), ('eid', 13)"
        );

        $this->facilities = ContainerRegistry::get(FacilitiesService::class);
    }

    protected function tearDown(): void
    {
        LegacyAppHarness::shutdown();
    }

    public function testListsOnlyFacilitiesSetUpForTheTestType(): void
    {
        self::assertSame([11, 12], $this->listedIds($this->facilities->getFacilitiesDropdown('vl', 1)));
        self::assertSame([13], $this->listedIds($this->facilities->getFacilitiesDropdown('eid', 1)));
    }

    public function testListsOnlyFacilitiesInTheUsersMap(): void
    {
        $_SESSION['facilityMap'] = '12,13';

        self::assertSame([12], $this->listedIds($this->facilities->getFacilitiesDropdown('vl', 1)));
    }

    public function testUsersWithDifferentMapsDoNotShareTheCachedList(): void
    {
        $_SESSION['facilityMap'] = '11';
        self::assertSame([11], $this->listedIds($this->facilities->getFacilitiesDropdown('vl', 1)));

        $_SESSION['facilityMap'] = '12';
        self::assertSame([12], $this->listedIds($this->facilities->getFacilitiesDropdown('vl', 1)));

        $_SESSION['facilityMap'] = null;
        self::assertSame([11, 12], $this->listedIds($this->facilities->getFacilitiesDropdown('vl', 1)));
    }

    public function testAMapWithNoValidIdListsNoFacility(): void
    {
        $_SESSION['facilityMap'] = '11) OR (1=1';
        self::assertSame([], $this->listedIds($this->facilities->getFacilitiesDropdown('vl', 1)));

        $_SESSION['facilityMap'] = 'abc';
        self::assertSame([], $this->listedIds($this->facilities->getFacilitiesDropdown('vl', 1)));
    }

    /**
     * @return list<int>
     */
    private function listedIds(string $html): array
    {
        preg_match_all("/value='(\\d+)'/", $html, $matches);
        $ids = array_map('intval', $matches[1]);
        sort($ids);
        return $ids;
    }
}
