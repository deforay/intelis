<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\SystemException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\TestRequestsService;
use App\Utilities\FileCacheUtility;
use App\Utilities\MemoUtility;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\REFERRED;

/**
 * A cloud-LIS operator with no testing lab assigned works as no lab. No lab's
 * samples, manifests or referrals are theirs: they save no request, verify and
 * activate no manifest, print no referral manifest and refer no sample. An
 * admin with no lab, and an operator with a lab, are not affected. An operator
 * of another lab activates no manifest of this one either.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class NoLabCloudOperatorTest extends TestCase
{
    private const DATABASE = 'intelis_no_lab_cloud_operator_test';

    private const LAB = 5;

    private const TABLES = [
        's_vlsm_instance', 'system_config', 'global_config', 'activity_log',
        'roles', 'user_details', 'facility_details', 'geographical_divisions',
        'batch_details', 'r_sample_status', 'r_funding_sources', 'r_implementation_partners',
        'form_vl', 'r_vl_sample_rejection_reasons', 'r_vl_sample_type', 'r_vl_test_reasons',
        'form_tb', 'tb_tests', 'r_tb_sample_type', 'specimen_manifests',
    ];

    private static function booted(): bool
    {
        return (string) getenv('INTELIS_TEST_DB_HOST') !== '' && (string) getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), self::TABLES);
        LegacyAppHarness::addMigrationColumns('5.7.80', ['specimen_manifests']);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        $statuses = [
            RECEIVED_AT_CLINIC => 'Received at Clinic', RECEIVED_AT_TESTING_LAB => 'Received', REFERRED => 'Referred',
        ];
        foreach ($statuses as $id => $name) {
            $db->insert('r_sample_status', ['status_id' => $id, 'status_name' => $name, 'status' => 'active']);
        }
        foreach ([self::LAB, 6] as $lab) {
            $db->insert('facility_details', [
                'facility_id' => $lab, 'facility_name' => "Lab $lab", 'facility_type' => 2, 'status' => 'active',
            ]);
        }
        $db->insert('facility_details', [
            'facility_id' => 11, 'facility_name' => 'Clinic', 'facility_type' => 1, 'status' => 'active',
        ]);
        $db->insert('specimen_manifests', [
            'manifest_code' => 'M-1', 'manifest_status' => TestRequestsService::MANIFEST_PENDING,
            'manifest_type' => 'collection', 'module' => 'vl', 'lab_id' => self::LAB, 'added_by' => '1',
        ]);
        $db->insert('form_vl', [
            'unique_id' => 'uid-1', 'sample_code' => 'S-1', 'remote_sample_code' => 'R-1', 'facility_id' => 11,
            'lab_id' => self::LAB,
            'sample_package_id' => (int) $db->getInsertId(), 'sample_package_code' => 'M-1',
            'result_status' => RECEIVED_AT_CLINIC, 'vlsm_instance_id' => 'sts',
            'sample_collection_date' => '2026-09-01 10:00:00',
        ]);
        MemoUtility::clear();
        ContainerRegistry::get(FileCacheUtility::class)->clear();
    }

    protected function tearDown(): void
    {
        $_POST = [];
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function signIn(?int $labId, int $roleId = 2): void
    {
        LegacyAppHarness::withSession([
            'userId' => 'u1', 'roleId' => $roleId, 'accessType' => 'testing-lab', 'labId' => $labId,
            'instance' => ['type' => 'remoteuser'], 'privileges' => ['/tb/results/tb-referral-list.php' => 'yes'],
        ]);
    }

    private static function requests(): TestRequestsService
    {
        return ContainerRegistry::get(TestRequestsService::class);
    }

    /** @return array<string, mixed> */
    private static function sample(): array
    {
        return LegacyAppHarness::db()->rawQueryOne("SELECT * FROM form_vl WHERE unique_id = 'uid-1'");
    }

    public function testTheOperatorSavesNoRequest(): void
    {
        self::signIn(null);

        $this->expectException(SystemException::class);
        $this->expectExceptionCode(403);
        ContainerRegistry::get(CommonService::class)->resolveRequestLabId(self::LAB);
    }

    public function testAnOperatorWithALabStillSavesTheirLabsRequest(): void
    {
        self::signIn(self::LAB);

        self::assertSame(self::LAB, ContainerRegistry::get(CommonService::class)->resolveRequestLabId(self::LAB));
    }

    public function testTheOperatorFindsNoManifestToVerify(): void
    {
        self::signIn(null);

        $result = self::requests()->verifyManifestHashWithRemote('M-1', 'vl');

        self::assertSame('not-found', $result['status'], 'answered as for a code that does not exist');
    }

    public function testAnOperatorOfTheManifestsLabStillVerifiesIt(): void
    {
        self::signIn(self::LAB);

        self::assertNotSame('not-found', self::requests()->verifyManifestHashWithRemote('M-1', 'vl')['status']);
    }

    public function testTheOperatorActivatesNoManifest(): void
    {
        self::signIn(null);

        self::requests()->activateSamplesFromManifest('vl', 'M-1');

        self::assertSame(RECEIVED_AT_CLINIC, (int) self::sample()['result_status'], 'the sample is not received');
    }

    public function testAnOperatorOfTheManifestsLabStillActivatesIt(): void
    {
        self::signIn(self::LAB);

        self::requests()->activateSamplesFromManifest('vl', 'M-1');

        self::assertSame(RECEIVED_AT_TESTING_LAB, (int) self::sample()['result_status'], 'the sample is received');
    }

    public function testAnOperatorOfAnotherLabActivatesNoManifestOfThisLab(): void
    {
        // The activate page posts any manifest code. Lab 6's operator posts lab 5's.
        self::signIn(6);

        self::requests()->activateSamplesFromManifest('vl', 'M-1');

        self::assertSame(RECEIVED_AT_CLINIC, (int) self::sample()['result_status'], 'the sample is not received');
    }

    public function testTheOperatorPrintsNoReferralManifest(): void
    {
        // A referral column of 0, as an unguarded save could write, must not match.
        LegacyAppHarness::db()->insert('form_tb', [
            'unique_id' => 'tb-ref', 'facility_id' => 11, 'lab_id' => self::LAB, 'vlsm_instance_id' => 'sts',
            'result_status' => REFERRED, 'referred_by_lab_id' => 0, 'referred_to_lab_id' => 6,
        ]);
        self::signIn(null);

        $scope = self::requests()->manifestPrintScope(true, 'tb');

        self::assertSame([], LegacyAppHarness::db()->rawQuery("SELECT tb_id FROM form_tb tb WHERE 1 $scope"));
    }

    public function testAnOperatorOfTheReferringLabStillPrintsItsReferral(): void
    {
        LegacyAppHarness::db()->insert('form_tb', [
            'unique_id' => 'tb-ref', 'facility_id' => 11, 'lab_id' => self::LAB, 'vlsm_instance_id' => 'sts',
            'result_status' => REFERRED, 'referred_by_lab_id' => self::LAB, 'referred_to_lab_id' => 6,
        ]);
        self::signIn(self::LAB);

        $scope = self::requests()->manifestPrintScope(true, 'tb');

        self::assertCount(1, LegacyAppHarness::db()->rawQuery("SELECT tb_id FROM form_tb tb WHERE 1 $scope"));
    }

    public function testAnAdminWithNoLabIsNotTreatedAsHavingNone(): void
    {
        self::signIn(null, 1);

        self::assertFalse(ContainerRegistry::get(CommonService::class)->hasNoAssignedLab());
        self::assertSame('', self::requests()->manifestPrintScope(true, 'vl'), 'an admin sees every lab');
    }

    #[RunInSeparateProcess]
    public function testTheOperatorRefersNoSample(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('form_tb', [
            'unique_id' => 'tb-1', 'facility_id' => 11, 'lab_id' => self::LAB, 'vlsm_instance_id' => 'sts',
            'result_status' => RECEIVED_AT_CLINIC,
        ]);
        $tbId = (int) $db->getInsertId();
        self::signIn(null);
        $request = LegacyAppHarness::withPost([
            'referralToLabId' => '6', 'referralLabId' => (string) self::LAB, 'referralSamples' => [(string) $tbId],
        ], '/tb/results/save-tb-referral-helper.php');
        $handler = new LegacyRequestHandler($db, ContainerRegistry::get(CommonService::class));

        try {
            $handler->handle($request);
        } catch (\Throwable) {
            // The page redirects back to the referral list.
        }

        $row = $db->rawQueryOne('SELECT result_status, referred_by_lab_id FROM form_tb WHERE tb_id = ?', [$tbId]);
        self::assertSame(RECEIVED_AT_CLINIC, (int) $row['result_status'], 'the sample is not referred');
        self::assertNull($row['referred_by_lab_id']);
        self::assertStringContainsString('No testing lab is assigned', (string) ($_SESSION['alertMsg'] ?? ''));
    }
}
