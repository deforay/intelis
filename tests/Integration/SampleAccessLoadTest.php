<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\SystemException;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\SampleAccessService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * SampleAccessService::load(): the sample a link opens, and who may open it.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SampleAccessLoadTest extends TestCase
{
    private bool $booted = false;

    protected function tearDown(): void
    {
        if ($this->booted) {
            LegacyAppHarness::shutdown();
        }
    }

    /** An STS with samples 123 and 15948, at facilities 1 and 2. */
    private function boot(array $session): SampleAccessService
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $database = TestRun::database('intelis_sample_access_load_test');
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', ['database' => ['db' => $database], 'modules' => ['eid' => true, 'tb' => true]]);
        }
        $db = LegacyAppHarness::boot($database, ['system_config', 'global_config', 'form_eid', 'form_tb']);
        $this->booted = true;
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        foreach ([123 => 1, 15948 => 2] as $eidId => $facilityId) {
            $db->insert('form_eid', [
                'eid_id' => $eidId, 'unique_id' => "eid-$eidId", 'facility_id' => $facilityId,
                'sample_code' => "EID-$eidId",
            ]);
        }
        // Facility 1 samples at lab 10, at lab 20 and not yet at a lab.
        foreach ([201 => 10, 202 => 20, 203 => null] as $eidId => $labId) {
            $db->insert('form_eid', [
                'eid_id' => $eidId, 'unique_id' => "eid-$eidId", 'facility_id' => 1,
                'lab_id' => $labId, 'sample_code' => "EID-$eidId",
            ]);
        }
        // TB 301: lab 20 referred it to lab 10. A referral keeps the sending lab in lab_id.
        $db->insert('form_tb', [
            'tb_id' => 301, 'unique_id' => 'tb-301', 'facility_id' => 1, 'lab_id' => 20,
            'referred_by_lab_id' => 20, 'referred_to_lab_id' => 10, 'sample_code' => 'TB-301',
        ]);
        $_SESSION = $session + ['instance' => ['type' => 'remoteuser'], 'roleId' => 2];
        return ContainerRegistry::get(SampleAccessService::class);
    }

    #[RunInSeparateProcess]
    public function testTheLinkOpensItsOwnSample(): void
    {
        $access = $this->boot([]);
        $sample = $access->load('eid', $access->encode(123));
        self::assertSame(123, (int) $sample['eid_id']);
        self::assertSame('EID-123', $sample['sample_code']);
    }

    #[RunInSeparateProcess]
    public function testTheOldLinkFor123DoesNotOpenSample15948(): void
    {
        $access = $this->boot([]);
        // desqid(base64_encode('123')) is 15948, and that sample exists here.
        try {
            $access->load('eid', base64_encode('123'));
            self::fail('an old-format link must not open any sample');
        } catch (SystemException $e) {
            self::assertSame(404, $e->getCode());
        }
    }

    #[RunInSeparateProcess]
    public function testASampleThatDoesNotExistIsNotFound(): void
    {
        $access = $this->boot([]);
        try {
            $access->load('eid', $access->encode(999));
            self::fail('a missing sample must stop the page');
        } catch (SystemException $e) {
            self::assertSame(404, $e->getCode());
        }
    }

    #[RunInSeparateProcess]
    public function testAMappedUserCannotOpenAnotherFacilitysSample(): void
    {
        $access = $this->boot(['facilityMap' => '1']);
        self::assertSame(123, (int) $access->load('eid', $access->encode(123))['eid_id']);
        try {
            $access->load('eid', $access->encode(15948));
            self::fail('a sample outside the facility map must stop the page');
        } catch (SystemException $e) {
            self::assertSame(403, $e->getCode());
        }
    }

    #[RunInSeparateProcess]
    public function testAnUnmappedUserOpensEverySample(): void
    {
        $access = $this->boot(['facilityMap' => '']);
        self::assertSame(15948, (int) $access->load('eid', $access->encode(15948))['eid_id']);
    }

    /** A testing-lab user of lab 10 on the STS: cloud-LIS. */
    private const array LAB_10_OPERATOR = ['accessType' => 'testing-lab', 'labId' => 10, 'facilityMap' => '1,2'];

    #[RunInSeparateProcess]
    public function testACloudLisOperatorCannotOpenAnotherLabsSample(): void
    {
        $access = $this->boot(self::LAB_10_OPERATOR);
        self::assertSame(201, (int) $access->load('eid', $access->encode(201))['eid_id']);
        self::assertSame(203, (int) $access->load('eid', $access->encode(203))['eid_id']);
        try {
            $access->load('eid', $access->encode(202));
            self::fail("another lab's sample must stop the page");
        } catch (SystemException $e) {
            self::assertSame(403, $e->getCode());
        }
    }

    #[RunInSeparateProcess]
    public function testACloudLisOperatorOpensEverySampleTheListShows(): void
    {
        $access = $this->boot(self::LAB_10_OPERATOR);
        $general = ContainerRegistry::get(CommonService::class);
        $listed = ContainerRegistry::get(DatabaseService::class)->rawQuery(
            'SELECT * FROM form_eid e WHERE e.facility_id IN (1,2) AND ' . $general->labScopeWhere('e')
        );
        self::assertNotEmpty($listed);
        foreach ($listed as $sample) {
            $access->assertCanOpen($sample);
        }
        self::assertNotContains(202, array_map(intval(...), array_column($listed, 'eid_id')));
    }

    #[RunInSeparateProcess]
    public function testTheLabASampleWasReferredToOpensIt(): void
    {
        $access = $this->boot(self::LAB_10_OPERATOR);
        self::assertSame(301, (int) $access->load('tb', $access->encode(301))['tb_id']);
    }

    #[RunInSeparateProcess]
    public function testTheReferringLabStillOpensItsSample(): void
    {
        $access = $this->boot(['labId' => 20] + self::LAB_10_OPERATOR);
        self::assertSame(301, (int) $access->load('tb', $access->encode(301))['tb_id']);
    }

    #[RunInSeparateProcess]
    public function testAnAdminOpensEveryLabsSample(): void
    {
        $access = $this->boot(['roleId' => 1] + self::LAB_10_OPERATOR);
        self::assertSame(202, (int) $access->load('eid', $access->encode(202))['eid_id']);
    }

    #[RunInSeparateProcess]
    public function testACollectionSiteUserOpensEveryLabsSample(): void
    {
        $access = $this->boot(['accessType' => 'collection-site'] + self::LAB_10_OPERATOR);
        self::assertSame(202, (int) $access->load('eid', $access->encode(202))['eid_id']);
    }

    #[RunInSeparateProcess]
    public function testACloudLisOperatorWithoutALabListsNoSample(): void
    {
        $this->boot(['labId' => null] + self::LAB_10_OPERATOR);
        $general = ContainerRegistry::get(CommonService::class);

        $scope = $general->labScopeWhere('e');
        $listed = ContainerRegistry::get(DatabaseService::class)->rawQuery(
            'SELECT eid_id FROM form_eid e WHERE e.facility_id IN (1,2)' . ($scope !== '' ? " AND $scope" : '')
        );

        self::assertSame([], $listed, 'not even a sample that is not yet at a lab');
    }

    #[RunInSeparateProcess]
    public function testAnAdminWithoutALabStillListsEverySample(): void
    {
        $this->boot(['labId' => null, 'roleId' => 1] + self::LAB_10_OPERATOR);
        $general = ContainerRegistry::get(CommonService::class);

        self::assertSame('', $general->labScopeWhere('e'));
    }

    #[RunInSeparateProcess]
    public function testACloudLisOperatorWithoutALabOpensNoSample(): void
    {
        // An operator with no lab assigned works as no lab: no sample is theirs.
        $access = $this->boot(['labId' => null] + self::LAB_10_OPERATOR);
        $this->expectException(SystemException::class);
        $this->expectExceptionCode(403);
        $access->load('eid', $access->encode(202));
    }
}
