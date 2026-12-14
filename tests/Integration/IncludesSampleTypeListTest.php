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
 * The request forms ask /includes/get-sample-type.php for one facility's
 * sample types. The facility form saves that facility's choice as a
 * comma-separated list in facility_attributes. The list is data, so it must
 * never become SQL.
 *
 * Every test runs in its own process. Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to
 * run; skipped without them.
 */
final class IncludesSampleTypeListTest extends TestCase
{
    private const DATABASE = 'intelis_includes_sample_type_list_test';

    private static function booted(): bool
    {
        return (string) getenv('INTELIS_TEST_DB_HOST') !== '' && (string) getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'activity_log',
            'facility_details', 'r_vl_sample_type',
        ]);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'vluser',
        ]);
        $types = [1 => 'active', 2 => 'active', 3 => 'active', 4 => 'inactive'];
        foreach ($types as $id => $status) {
            $db->insert('r_vl_sample_type', [
                'sample_id' => $id, 'sample_name' => "Sample type $id", 'status' => $status,
            ]);
        }
        LegacyAppHarness::withSession([
            'userId' => 'u1', 'userName' => 'Tester', 'roleId' => 2, 'privileges' => [],
            'instance' => ['type' => 'vluser'], 'instanceId' => 'test',
        ]);
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @param array<string, string> $lists */
    private static function addFacility(int $id, array $lists): void
    {
        LegacyAppHarness::db()->insert('facility_details', [
            'facility_id' => $id, 'facility_name' => "Facility $id", 'facility_type' => 1,
            'status' => 'active', 'vlsm_instance_id' => 'test',
            'facility_attributes' => json_encode(['sampleType' => $lists]),
        ]);
    }

    /** @return list<int> the sample ids the page offers for the facility */
    private static function offered(int $facilityId): array
    {
        $request = LegacyAppHarness::withPost(
            ['facilityId' => (string) $facilityId, 'testType' => 'vl'],
            '/includes/get-sample-type.php'
        );
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        ob_start();
        try {
            $body = (string) $handler->handle($request)->getBody();
        } finally {
            $body = ($body ?? '') . ob_get_clean();
        }
        preg_match_all('/<option value="(\d+)"/', $body, $matches);
        $ids = array_map('intval', $matches[1]);
        sort($ids);
        return $ids;
    }

    #[RunInSeparateProcess]
    public function testItOffersOnlyTheFacilitysActiveSampleTypes(): void
    {
        self::addFacility(1, ['vl' => '1,3,4']);
        self::addFacility(2, ['vl' => '2']);

        self::assertSame([1, 3], self::offered(1));
    }

    #[RunInSeparateProcess]
    public function testASavedListCarryingSqlOffersNothing(): void
    {
        self::addFacility(1, ['vl' => '1) OR (1=1']);

        self::assertSame([], self::offered(1));
    }

    #[RunInSeparateProcess]
    public function testAFacilityWithNoListForTheTestTypeOffersEveryActiveSampleType(): void
    {
        self::addFacility(1, ['eid' => '7']);

        self::assertSame([1, 2, 3], self::offered(1));
    }
}
