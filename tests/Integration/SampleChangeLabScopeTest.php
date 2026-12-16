<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\RedirectException;
use App\Exceptions\SystemException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\SampleAccessService;
use App\Services\TestsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;
use Throwable;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\ON_HOLD;
use const SAMPLE_STATUS\TEST_FAILED;

/**
 * A cloud-LIS operator saves a request edit, a result or a status change only
 * for a sample of their own lab. The edit and result pages refused another lab's sample when
 * opened, but their save handlers checked only the facility. An operator with
 * every facility, posting another lab's sample id, saved over that lab's sample.
 *
 * The refusal reaches the user as a 403, not as a failed save to try again.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SampleChangeLabScopeTest extends TestCase
{
    private const DATABASE = 'intelis_sample_change_lab_scope_test';

    private const LAB = 5;

    private const OTHER_LAB = 6;

    private const CLINIC = 11;

    /** Test type => [table, primary key]. */
    private const MODULES = [
        'vl' => ['form_vl', 'vl_sample_id'],
        'eid' => ['form_eid', 'eid_id'],
        'covid19' => ['form_covid19', 'covid19_id'],
        'tb' => ['form_tb', 'tb_id'],
        'cd4' => ['form_cd4', 'cd4_id'],
        'hepatitis' => ['form_hepatitis', 'hepatitis_id'],
        'generic-tests' => ['form_generic', 'sample_id'],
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
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'activity_log', 'audit_log',
            'r_sample_status', 'facility_details', 'geographical_divisions', 'lab_storage',
            'log_result_updates', 'test_result_attempts', 'instruments',
            'form_vl', 'r_vl_test_reasons', 'r_vl_sample_rejection_reasons', 'r_vl_art_regimen',
            'form_eid', 'r_eid_sample_rejection_reasons',
            'form_tb', 'tb_tests',
            'form_covid19', 'covid19_tests', 'covid19_patient_symptoms', 'covid19_reasons_for_testing',
            'covid19_patient_comorbidities', 'form_cd4', 'form_hepatitis', 'hepatitis_patient_comorbidities',
            'hepatitis_risk_factors', 'form_generic', 'queue_sample_code_generation', 'batch_details',
        ]);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        $db->rawQuery(
            "INSERT INTO r_sample_status (status_id, status_name) VALUES
                (1, 'On hold'), (2, 'Lost'), (4, 'Rejected'), (5, 'Failed'), (6, 'Received at lab'),
                (7, 'Accepted'), (8, 'Awaiting Approval'), (9, 'Received at clinic')"
        );
        foreach ([self::LAB, self::OTHER_LAB] as $lab) {
            $db->insert('facility_details', [
                'facility_id' => $lab, 'facility_name' => "Lab $lab", 'facility_type' => 2, 'status' => 'active',
            ]);
        }
        $db->insert('facility_details', [
            'facility_id' => self::CLINIC, 'facility_name' => 'Clinic', 'facility_type' => 1, 'status' => 'active',
        ]);
    }

    protected function tearDown(): void
    {
        $_POST = [];
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** An operator of lab 5 with every facility: the facility check passes any sample. */
    private static function signIn(int $roleId = 2): void
    {
        LegacyAppHarness::withSession([
            'userId' => 'u1', 'roleId' => $roleId, 'accessType' => 'testing-lab', 'labId' => self::LAB,
            'instance' => ['type' => 'remoteuser'], 'instanceId' => 'test',
        ]);
    }

    /** @param array<string, mixed> $row */
    private static function seed(string $testType, int $labId, array $row = []): int
    {
        [$table] = self::MODULES[$testType];
        $db = LegacyAppHarness::db();
        $saved = $db->insert($table, $row + [
            'unique_id' => 'U-' . bin2hex(random_bytes(4)),
            'vlsm_instance_id' => 'test',
            'sample_code' => 'S-' . bin2hex(random_bytes(3)),
            'sample_collection_date' => '2026-09-25 09:00:00',
            'facility_id' => self::CLINIC,
            'lab_id' => $labId,
            'result_status' => 6,
        ]);
        self::assertNotFalse($saved, "a $table row is seeded: " . $db->getLastError());
        return (int) $db->getInsertId();
    }

    /** @return array<string, mixed> */
    private static function row(string $testType, int $id): array
    {
        [$table, $primaryKey] = self::MODULES[$testType];
        return LegacyAppHarness::db()->rawQueryOne("SELECT * FROM $table WHERE $primaryKey = ?", [$id]);
    }

    private static function access(): SampleAccessService
    {
        return ContainerRegistry::get(SampleAccessService::class);
    }

    /** Runs a handler. Returns the refusal it threw, or null when it ran to its redirect. */
    private static function drive(string $path, array $post): ?SystemException
    {
        $request = LegacyAppHarness::withPost($post, $path);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        try {
            $handler->handle($request);
        } catch (Throwable $e) {
            for ($cause = $e; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                if ($cause instanceof RedirectException) {
                    return null;
                }
            }
            if ($e instanceof SystemException) {
                return $e;
            }
            throw $e;
        }
        return null;
    }

    /** @return iterable<string, array{string}> */
    public static function modules(): iterable
    {
        foreach (array_keys(self::MODULES) as $testType) {
            yield $testType => [$testType];
        }
    }

    #[DataProvider('modules')]
    public function testAnotherLabsSampleCannotBeChanged(string $testType): void
    {
        $id = self::seed($testType, self::OTHER_LAB);
        self::signIn();

        $this->expectException(SystemException::class);
        $this->expectExceptionCode(403);
        self::access()->assertCanChange($testType, $id);
    }

    #[DataProvider('modules')]
    public function testTheOperatorsOwnLabsSampleCanBeChanged(string $testType): void
    {
        $id = self::seed($testType, self::LAB);
        self::signIn();

        self::access()->assertCanChange($testType, $id);
        $this->addToAssertionCount(1);
    }

    public function testASampleReferredToTheOperatorsLabCanBeChanged(): void
    {
        $id = self::seed('tb', self::OTHER_LAB, [
            'referred_by_lab_id' => self::OTHER_LAB, 'referred_to_lab_id' => self::LAB,
        ]);
        self::signIn();

        self::access()->assertCanChange('tb', $id);
        $this->addToAssertionCount(1);
    }

    public function testAnAdminChangesAnyLabsSample(): void
    {
        $id = self::seed('vl', self::OTHER_LAB);
        self::signIn(1);

        self::access()->assertCanChange('vl', $id);
        $this->addToAssertionCount(1);
    }

    public function testAFacilityOutsideTheOperatorsMapIsStillRefused(): void
    {
        $id = self::seed('vl', self::LAB);
        self::signIn();
        $_SESSION['facilityMap'] = (string) self::OTHER_LAB;

        $this->expectException(SystemException::class);
        $this->expectExceptionCode(403);
        self::access()->assertCanChange('vl', $id);
    }

    /** @return array<string, string> */
    private static function vlEditPost(int $id, string $artNo): array
    {
        return [
            'vlSampleId' => (string) $id,
            'sampleCode' => (string) self::row('vl', $id)['sample_code'],
            'sampleCollectionDate' => '2026-09-25 09:00:00',
            'province' => '',
            'facilityId' => (string) self::CLINIC,
            'facilityCode' => '',
            'labId' => (string) self::LAB,
            'artNo' => $artNo,
            'reasonForVLTesting' => '1',
            'sampleReceivedDate' => '2026-09-26 10:00:00',
        ];
    }

    #[RunInSeparateProcess]
    public function testTheVlEditSaveRefusesAnotherLabsSample(): void
    {
        $id = self::seed('vl', self::OTHER_LAB, ['patient_art_no' => 'ART-1']);
        self::signIn();

        $refusal = self::drive('/vl/requests/edit-vl-request-helper.php', self::vlEditPost($id, 'ART-CHANGED'));

        self::assertSame(403, $refusal?->getCode(), 'refused as forbidden, not as a failed save');
        self::assertSame('ART-1', self::row('vl', $id)['patient_art_no'], 'the sample is not changed');
        self::assertSame(self::OTHER_LAB, (int) self::row('vl', $id)['lab_id']);
    }

    #[RunInSeparateProcess]
    public function testTheVlEditSaveChangesTheOperatorsOwnSample(): void
    {
        $id = self::seed('vl', self::LAB, ['patient_art_no' => 'ART-1']);
        self::signIn();

        self::assertNull(self::drive('/vl/requests/edit-vl-request-helper.php', self::vlEditPost($id, 'ART-CHANGED')));

        self::assertSame('ART-CHANGED', self::row('vl', $id)['patient_art_no']);
    }

    /** @return array<string, string> */
    private static function vlResultPost(int $id, string $comment): array
    {
        return [
            'vlSampleId' => (string) $id,
            'sampleCode' => (string) self::row('vl', $id)['sample_code'],
            'labId' => (string) self::LAB,
            'artNo' => 'ART-1',
            'sampleReceivedDate' => '2026-09-26 10:00:00',
            'rejectionDate' => '',
            'labComments' => $comment,
        ];
    }

    #[RunInSeparateProcess]
    public function testTheVlResultSaveRefusesAnotherLabsSample(): void
    {
        $id = self::seed('vl', self::OTHER_LAB, ['lab_tech_comments' => 'theirs']);
        self::signIn();

        $refusal = self::drive('/vl/results/update-vl-test-result-helper.php', self::vlResultPost($id, 'overwritten'));

        self::assertSame(403, $refusal?->getCode(), 'refused as forbidden, not as a failed save');
        self::assertSame('theirs', self::row('vl', $id)['lab_tech_comments'], 'the sample is not changed');
    }

    #[RunInSeparateProcess]
    public function testTheVlResultSaveChangesTheOperatorsOwnSample(): void
    {
        $id = self::seed('vl', self::LAB, ['lab_tech_comments' => 'before']);
        self::signIn();

        self::assertNull(self::drive('/vl/results/update-vl-test-result-helper.php', self::vlResultPost($id, 'after')));

        self::assertSame('after', self::row('vl', $id)['lab_tech_comments']);
    }

    /** @return array<string, mixed> */
    private static function tbEditPost(int $id, string $comment): array
    {
        return [
            'tbSampleId' => (string) $id,
            'sampleCode' => (string) self::row('tb', $id)['sample_code'],
            'instanceId' => 'test',
            'facilityId' => (string) self::CLINIC,
            'labId' => (string) self::LAB,
            'sampleCollectionDate' => '25-Sep-2026 09:00',
            'typeOfPatient' => [],
            'formId' => '',
            'specimenType' => '',
            'isSampleRejected' => 'no',
            'labComments' => $comment,
        ];
    }

    #[RunInSeparateProcess]
    public function testTheTbEditSaveRefusesAnotherLabsSampleAsForbidden(): void
    {
        // This save used to turn every failure into "Unable to update this TB
        // sample. Please try again later", a refusal included.
        $id = self::seed('tb', self::OTHER_LAB, ['lab_tech_comments' => 'theirs']);
        self::signIn();

        $refusal = self::drive('/tb/requests/tb-edit-request-helper.php', self::tbEditPost($id, 'overwritten'));

        self::assertSame(403, $refusal?->getCode());
        self::assertSame('theirs', self::row('tb', $id)['lab_tech_comments'], 'the sample is not changed');
    }

    #[RunInSeparateProcess]
    public function testTheTbEditSaveChangesTheOperatorsOwnSample(): void
    {
        $id = self::seed('tb', self::LAB, ['lab_tech_comments' => 'before']);
        self::signIn();

        self::assertNull(self::drive('/tb/requests/tb-edit-request-helper.php', self::tbEditPost($id, 'after')));

        self::assertSame('after', self::row('tb', $id)['lab_tech_comments']);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function saveHandlers(): iterable
    {
        $handlers = [
            'vl' => [
                '/vl/requests/edit-vl-request-helper.php', '/vl/results/update-vl-test-result-helper.php', 'vlSampleId',
            ],
            'eid' => [
                '/eid/requests/eid-edit-request-helper.php', '/eid/results/eid-update-result-helper.php', 'eidSampleId',
            ],
            'covid19' => [
                '/covid-19/requests/covid-19-edit-request-helper.php',
                '/covid-19/results/covid-19-update-result-helper.php',
                'covid19SampleId',
            ],
            'tb' => [
                '/tb/requests/tb-edit-request-helper.php', '/tb/results/tb-update-result-helper.php', 'tbSampleId',
            ],
            'cd4' => [
                '/cd4/requests/cd4-edit-request-helper.php', '/cd4/results/cd4-update-result-helper.php', 'cd4SampleId',
            ],
            'hepatitis' => [
                '/hepatitis/requests/hepatitis-edit-request-helper.php',
                '/hepatitis/results/hepatitis-update-result-helper.php',
                'hepatitisSampleId',
            ],
            'generic-tests' => [
                '/generic-tests/requests/edit-request-helper.php',
                '/generic-tests/results/update-generic-test-result-helper.php',
                'requestSampleId',
            ],
        ];
        foreach ($handlers as $testType => [$edit, $result, $idKey]) {
            yield "$testType edit" => [$testType, $edit, $idKey];
            yield "$testType result" => [$testType, $result, $idKey];
        }
    }

    /** Every request edit and result save, posted another lab's sample id, refuses it. */
    #[RunInSeparateProcess]
    #[DataProvider('saveHandlers')]
    public function testEverySaveHandlerRefusesAnotherLabsSample(string $testType, string $path, string $idKey): void
    {
        $id = self::seed($testType, self::OTHER_LAB);
        $before = self::row($testType, $id);
        self::signIn();

        $refusal = self::drive($path, [
            $idKey => (string) $id,
            'sampleCode' => (string) $before['sample_code'],
            'labId' => (string) self::LAB,
            'facilityId' => (string) self::CLINIC,
            'sampleCollectionDate' => '2026-09-25 09:00:00',
            'isSampleRejected' => 'no',
            'labComments' => 'overwritten',
        ]);

        self::assertSame(403, $refusal?->getCode(), 'refused as forbidden, not as a failed save');
        self::assertEquals($before, self::row($testType, $id), 'the sample is not changed');
    }

    /**
     * Every request edit and result save, posted the id of a sample at a
     * facility the user is not mapped to, refuses it. A collection-site user
     * is not lab-scoped, so only the facility map can refuse the save. The form
     * posts the facility the user is mapped to, so only the stored sample's
     * facility can refuse it: the edit saves also check the posted facility.
     */
    #[RunInSeparateProcess]
    #[DataProvider('saveHandlers')]
    public function testEverySaveHandlerRefusesASampleOutsideTheUsersFacilities(
        string $testType,
        string $path,
        string $idKey
    ): void {
        $id = self::seed($testType, self::LAB);
        $before = self::row($testType, $id);
        self::signIn();
        $_SESSION['accessType'] = 'collection-site';
        $_SESSION['facilityMap'] = (string) (self::CLINIC + 1);

        $refusal = self::drive($path, [
            $idKey => (string) $id,
            'sampleCode' => (string) $before['sample_code'],
            'labId' => (string) self::LAB,
            'facilityId' => (string) (self::CLINIC + 1),
            'sampleCollectionDate' => '2026-09-25 09:00:00',
            'isSampleRejected' => 'no',
            'labComments' => 'overwritten',
        ]);

        self::assertSame(403, $refusal?->getCode(), 'refused as forbidden, not as a failed save');
        self::assertEquals($before, self::row($testType, $id), 'the sample is not changed');
    }

    /** @return iterable<string, array{string, string}> */
    public static function statusEndpoints(): iterable
    {
        yield 'vl' => ['vl', '/vl/results/update-test-status.php'];
        yield 'cd4 approval' => ['cd4', '/cd4/results/update-test-status.php'];
        yield 'cd4 status' => ['cd4', '/cd4/results/update-status.php'];
        yield 'eid' => ['eid', '/eid/results/update-status.php'];
        yield 'covid19' => ['covid19', '/covid-19/results/update-status.php'];
        yield 'hepatitis' => ['hepatitis', '/hepatitis/results/update-status.php'];
        yield 'tb' => ['tb', '/tb/results/update-status.php'];
        yield 'generic-tests' => ['generic-tests', '/generic-tests/results/update-test-status.php'];
    }

    /**
     * A selection with one sample of another lab is refused whole: the user's
     * own sample in it is not changed either, so nothing is half done.
     */
    #[RunInSeparateProcess]
    #[DataProvider('statusEndpoints')]
    public function testABulkStatusChangeWithAnotherLabsSampleChangesNothing(string $testType, string $path): void
    {
        $own = self::seed($testType, self::LAB);
        $theirs = self::seed($testType, self::OTHER_LAB);
        $ownBefore = self::row($testType, $own);
        $theirsBefore = self::row($testType, $theirs);
        self::signIn();

        $refusal = self::drive($path, ['id' => "$own,$theirs", 'status' => (string) ON_HOLD]);

        self::assertSame(403, $refusal?->getCode(), 'refused as forbidden');
        self::assertEquals($theirsBefore, self::row($testType, $theirs), "the other lab's sample is not changed");
        self::assertEquals($ownBefore, self::row($testType, $own), 'the own sample is not changed either');
    }

    #[RunInSeparateProcess]
    #[DataProvider('statusEndpoints')]
    public function testABulkStatusChangeOfTheOperatorsOwnSamplesGoesThrough(string $testType, string $path): void
    {
        // Both were already sent to the other side. The change must go there too.
        $first = self::seed($testType, self::LAB, ['data_sync' => 1]);
        $second = self::seed($testType, self::LAB, ['data_sync' => 1]);
        // In the lab too, but not ticked: the change leaves it alone.
        $notListed = self::seed($testType, self::LAB, ['data_sync' => 1]);
        $notListedBefore = self::row($testType, $notListed);
        self::signIn();

        self::assertNull(self::drive($path, ['id' => "$first,$second", 'status' => (string) ON_HOLD]));

        self::assertSame(ON_HOLD, (int) self::row($testType, $first)['result_status']);
        self::assertSame(ON_HOLD, (int) self::row($testType, $second)['result_status']);
        self::assertSame(0, (int) self::row($testType, $first)['data_sync'], 'the change is queued to sync');
        self::assertSame(0, (int) self::row($testType, $second)['data_sync'], 'the change is queued to sync');
        self::assertEquals($notListedBefore, self::row($testType, $notListed), 'a sample not listed is not changed');
    }

    /**
     * The COVID-19 bulk status page reads each listed sample's own row to decide
     * whether the tester is filled in, and writes only that row. A sample not
     * listed, seeded first and already with a tester, keeps its tester.
     */
    #[RunInSeparateProcess]
    public function testACovid19BulkTesterChangeFillsOnlyTheListedSample(): void
    {
        $notListed = self::seed('covid19', self::LAB, ['tested_by' => 'earlier-tester', 'result' => 'negative']);
        $notListedBefore = self::row('covid19', $notListed);
        $listed = self::seed('covid19', self::LAB, ['result' => 'negative']);
        self::signIn();

        self::assertNull(self::drive('/covid-19/results/update-status.php', [
            'id' => (string) $listed, 'status' => '', 'tester' => 'bulk-tester',
        ]));

        self::assertSame('bulk-tester', self::row('covid19', $listed)['tested_by'], 'the listed sample had no tester');
        self::assertEquals($notListedBefore, self::row('covid19', $notListed), 'a sample not listed is not changed');
    }

    /**
     * The check reads a posted id as MySQL does in the update: "12abc" is sample
     * 12. A check that skipped such an id would let it through to the update.
     */
    #[RunInSeparateProcess]
    public function testAnIdWithTrailingTextIsCheckedAsTheSampleItMatches(): void
    {
        $theirs = self::seed('vl', self::OTHER_LAB);
        $before = self::row('vl', $theirs);
        self::signIn();

        $refusal = self::drive('/vl/results/update-test-status.php', [
            'id' => "{$theirs}abc", 'status' => (string) ON_HOLD,
        ]);

        self::assertSame(403, $refusal?->getCode());
        self::assertEquals($before, self::row('vl', $theirs));
    }

    /** An STS user mapped to some facilities changes no sample of another facility. */
    #[RunInSeparateProcess]
    public function testABulkStatusChangeOutsideTheUsersFacilitiesIsRefused(): void
    {
        $outside = self::seed('vl', self::LAB);
        $before = self::row('vl', $outside);
        LegacyAppHarness::withSession([
            'userId' => 'u1', 'roleId' => 2, 'accessType' => 'collection-site',
            'instance' => ['type' => 'remoteuser'], 'facilityMap' => (string) self::OTHER_LAB,
        ]);

        $refusal = self::drive('/vl/results/update-test-status.php', [
            'id' => (string) $outside, 'status' => (string) ON_HOLD,
        ]);

        self::assertSame(403, $refusal?->getCode());
        self::assertEquals($before, self::row('vl', $outside));
    }

    #[RunInSeparateProcess]
    public function testAcceptingFailedResultsRefusesASelectionWithAnotherLabsSample(): void
    {
        $failed = ['result_status' => TEST_FAILED, 'result' => '1200'];
        $own = self::seed('vl', self::LAB, $failed);
        $theirs = self::seed('vl', self::OTHER_LAB, $failed);
        self::signIn();
        $_SESSION['privileges'] = ['/vl/requests/edit-vl-request.php' => 'yes'];

        $refusal = self::drive('/vl/results/accept-failed-result.php', [
            'bulkIds' => 'true', 'vlId' => [(string) $own, (string) $theirs],
        ]);

        self::assertSame(403, $refusal?->getCode());
        self::assertSame(TEST_FAILED, (int) self::row('vl', $theirs)['result_status']);
        self::assertSame(TEST_FAILED, (int) self::row('vl', $own)['result_status']);
    }

    #[RunInSeparateProcess]
    public function testAcceptingTheOperatorsOwnFailedResultGoesThrough(): void
    {
        $own = self::seed('vl', self::LAB, ['result_status' => TEST_FAILED, 'result' => '1200']);
        self::signIn();
        $_SESSION['privileges'] = ['/vl/requests/edit-vl-request.php' => 'yes'];

        $refusal = self::drive('/vl/results/accept-failed-result.php', [
            'bulkIds' => 'true', 'vlId' => [(string) $own],
        ]);

        self::assertNull($refusal);
        self::assertSame(ACCEPTED, (int) self::row('vl', $own)['result_status']);
    }

    #[RunInSeparateProcess]
    public function testTheContactStatusOfAnotherLabsSampleIsNotChanged(): void
    {
        $theirs = self::seed('vl', self::OTHER_LAB, ['contact_complete_status' => 'no']);
        self::signIn();

        $refusal = self::drive('/vl/program-management/update-contact-completed-status.php', [
            'id' => (string) $theirs, 'value' => 'yes',
        ]);

        self::assertSame(403, $refusal?->getCode());
        self::assertSame('no', self::row('vl', $theirs)['contact_complete_status']);
    }

    #[RunInSeparateProcess]
    public function testTheContactStatusOfTheOperatorsOwnSampleIsChanged(): void
    {
        $own = self::seed('vl', self::LAB, ['contact_complete_status' => 'no']);
        self::signIn();

        $refusal = self::drive('/vl/program-management/update-contact-completed-status.php', [
            'id' => (string) $own, 'value' => 'yes',
        ]);

        self::assertNull($refusal);
        self::assertSame('yes', self::row('vl', $own)['contact_complete_status']);
    }

    #[RunInSeparateProcess]
    public function testACovid19ConfirmatoryResultForAnotherLabsSampleIsRefused(): void
    {
        $theirs = self::seed('covid19', self::OTHER_LAB, ['result' => 'negative']);
        self::signIn();

        $refusal = self::drive('/covid-19/results/update-record-confirmatory-tests-helper.php', [
            'covid19SampleId' => (string) $theirs, 'labId' => (string) self::LAB, 'result' => 'positive',
            'isSampleRejected' => 'no',
        ]);

        self::assertSame(403, $refusal?->getCode());
        self::assertSame('negative', self::row('covid19', $theirs)['result']);
        self::assertSame(self::OTHER_LAB, (int) self::row('covid19', $theirs)['lab_id']);
    }

    /** @return array{int, int, int, int} sample A, its test, sample B, its test */
    private static function covid19SamplesWithTests(): array
    {
        $db = LegacyAppHarness::db();
        $tests = [];
        foreach (['A', 'B'] as $name) {
            $id = self::seed('covid19', self::LAB);
            $db->insert('covid19_tests', [
                'covid19_id' => $id, 'test_name' => "PCR $name", 'result' => 'negative', 'facility_id' => self::LAB,
            ]);
            $tests[] = $id;
            $tests[] = (int) $db->getInsertId();
        }
        return $tests;
    }

    /** @return array<string, mixed>|null */
    private static function covid19Test(int $testId): ?array
    {
        return LegacyAppHarness::db()->rawQueryOne('SELECT * FROM covid19_tests WHERE test_id = ?', [$testId]);
    }

    /** @return array<string, mixed> */
    private static function covid19ResultPost(int $sampleId, array $post): array
    {
        return $post + [
            'covid19SampleId' => (string) $sampleId,
            'sampleCode' => (string) self::row('covid19', $sampleId)['sample_code'],
            'labId' => (string) self::LAB,
            'patientId' => 'P-1',
            'isSampleRejected' => 'no',
        ];
    }

    /** Saving sample A with sample B's test id in the deleted rows leaves B's test. */
    #[RunInSeparateProcess]
    public function testACovid19ResultSaveDeletesNoTestOfAnotherSample(): void
    {
        [$a, $testOfA, , $testOfB] = self::covid19SamplesWithTests();
        self::signIn();

        $refusal = self::drive('/covid-19/results/covid-19-update-result-helper.php', self::covid19ResultPost($a, [
            'deletedRow' => base64_encode((string) $testOfB) . ',' . base64_encode((string) $testOfA),
        ]));

        self::assertNull($refusal);
        self::assertNotNull(self::covid19Test($testOfB), "sample B's test is not deleted");
        self::assertNull(self::covid19Test($testOfA), "sample A's own test is deleted");
    }

    #[RunInSeparateProcess]
    public function testACovid19ResultSaveChangesNoTestOfAnotherSample(): void
    {
        [$a, , , $testOfB] = self::covid19SamplesWithTests();
        $before = self::covid19Test($testOfB);
        self::signIn();

        $refusal = self::drive('/covid-19/results/covid-19-update-result-helper.php', self::covid19ResultPost($a, [
            'testName' => ['PCR'], 'testId' => [base64_encode((string) $testOfB)], 'testResult' => ['positive'],
            'testDate' => [''], 'testingPlatform' => [''],
        ]));

        self::assertNull($refusal);
        self::assertEquals($before, self::covid19Test($testOfB), "sample B's test is not changed");
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function addHandlers(): iterable
    {
        yield 'vl' => ['vl', '/vl/requests/add-vl-request-helper.php', 'vlSampleId'];
        yield 'eid' => ['eid', '/eid/requests/eid-add-request-helper.php', 'eidSampleId'];
        yield 'tb' => ['tb', '/tb/requests/tb-add-request-helper.php', 'tbSampleId'];
        yield 'generic-tests' => ['generic-tests', '/generic-tests/requests/add-request-helper.php', 'requestSampleId'];
        yield 'cd4' => ['cd4', '/cd4/requests/cd4-add-request-helper.php', 'cd4SampleId'];
        yield 'covid19' => ['covid19', '/covid-19/requests/covid-19-add-request-helper.php', 'covid19SampleId'];
        yield 'hepatitis' => ['hepatitis', '/hepatitis/requests/hepatitis-add-request-helper.php', 'hepatitisSampleId'];
    }

    /** @return array<string, string> */
    private static function addPost(string $testType, string $idKey, int $id): array
    {
        return [
            $idKey => (string) $id,
            'sampleCode' => (string) self::row($testType, $id)['sample_code'],
            'labId' => (string) self::LAB,
            'facilityId' => (string) self::CLINIC,
            'sampleCollectionDate' => '2026-09-25 09:00:00',
            'isSampleRejected' => 'no',
            // The fields every add form sends, empty.
            'instanceId' => 'test', 'formId' => '', 'province' => '', 'emailHf' => '',
            'patientId' => '', 'childId' => '', 'motherTreatment' => [], 'typeOfPatient' => [],
            'reasonForVLTesting' => '', 'reasonForCD4Testing' => '', 'testType' => '', 'dynamicFields' => [],
        ];
    }

    private static function reserve(string $testType, int $id): void
    {
        self::access()->recordReservation($testType, $id);
    }

    /**
     * The add page fills in only the row this session reserved. The user's own
     * request from before, approved since, is refused: the add save would
     * otherwise overwrite it with no Edit privilege, and clear its result.
     */
    #[RunInSeparateProcess]
    #[DataProvider('addHandlers')]
    public function testAnAddSaveRefusesARequestThisSessionDidNotReserve(
        string $testType,
        string $path,
        string $idKey
    ): void {
        $id = self::seed($testType, self::LAB, [
            'request_created_by' => 'u1', 'result_status' => ACCEPTED,
            TestsService::getTestTypes()[$testType]['resultColumn'] => 'Done',
        ]);
        $before = self::row($testType, $id);
        self::signIn();

        $refusal = self::drive($path, self::addPost($testType, $idKey, $id));

        self::assertSame(403, $refusal?->getCode(), 'refused as forbidden, not as a failed save');
        self::assertEquals($before, self::row($testType, $id), 'the request and its result are not overwritten');
    }

    /** A row this session reserved is still refused when it is another lab's. */
    #[RunInSeparateProcess]
    #[DataProvider('addHandlers')]
    public function testAnAddSaveRefusesARowOfAnotherLab(string $testType, string $path, string $idKey): void
    {
        $id = self::seed($testType, self::OTHER_LAB, ['request_created_by' => 'u1']);
        $before = self::row($testType, $id);
        self::signIn();
        self::reserve($testType, $id);

        $refusal = self::drive($path, self::addPost($testType, $idKey, $id));

        self::assertSame(403, $refusal?->getCode());
        self::assertEquals($before, self::row($testType, $id));
    }

    #[RunInSeparateProcess]
    #[DataProvider('addHandlers')]
    public function testAnAddSaveFillsInTheRowThisSessionReserved(string $testType, string $path, string $idKey): void
    {
        $id = self::seed($testType, self::LAB, ['request_created_by' => 'u1']);
        $before = self::row($testType, $id);
        self::signIn();
        self::reserve($testType, $id);

        $refusal = self::drive($path, self::addPost($testType, $idKey, $id));

        self::assertNull($refusal, (string) $refusal?->getMessage());
        self::assertNotEquals($before, self::row($testType, $id), 'the reserved row is saved');
        // Saved, so not given back: under the command line the success redirect
        // also passes through the save's failure handler.
        self::assertNotContains($id, $_SESSION['reservedSampleIds'][$testType] ?? [], 'the reservation stays used');
    }

    #[RunInSeparateProcess]
    public function testAnAddSaveRefusesAnIdThatIsNotASingleValue(): void
    {
        $id = self::seed('vl', self::LAB, ['request_created_by' => 'u1']);
        $before = self::row('vl', $id);
        self::signIn();
        self::reserve('vl', $id);

        $post = self::addPost('vl', 'vlSampleId', $id);
        $post['vlSampleId'] = [(string) $id];
        $refusal = self::drive('/vl/requests/add-vl-request-helper.php', $post);

        self::assertSame(400, $refusal?->getCode());
        self::assertEquals($before, self::row('vl', $id));
    }

    /**
     * A reservation is used up by its save. A second post of the same id, as
     * after the lab approved the request, is refused instead of clearing it.
     */
    public function testAReservationIsUsedUpByItsSave(): void
    {
        $id = self::seed('vl', self::LAB, ['request_created_by' => 'u1']);
        self::signIn();
        self::reserve('vl', $id);

        self::access()->assertCanComplete('vl', $id);

        $this->expectException(SystemException::class);
        $this->expectExceptionCode(403);
        self::access()->assertCanComplete('vl', $id);
    }

    public function testUsingUpOneReservationKeepsTheOthers(): void
    {
        $first = self::seed('vl', self::LAB);
        $second = self::seed('vl', self::LAB);
        self::signIn();
        self::reserve('vl', $first);
        self::reserve('vl', $second);

        self::access()->assertCanComplete('vl', $first);

        self::assertSame([$second], $_SESSION['reservedSampleIds']['vl']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function reserveEndpoints(): iterable
    {
        foreach (self::addHandlers() as $name => [$testType, $path]) {
            yield $name => [$testType, dirname($path) . '/insert-sample.php'];
        }
    }

    /**
     * Each module's insert-sample records the row it reserves, under the key its
     * add save checks. Without it, every add save of that module is refused.
     */
    #[RunInSeparateProcess]
    #[DataProvider('reserveEndpoints')]
    public function testInsertSampleRecordsTheRowItReserves(string $testType, string $path): void
    {
        [$table, $primaryKey] = self::MODULES[$testType];
        self::signIn();

        self::assertNull(self::drive($path, [
            'sampleCollectionDate' => '2026-09-25 09:00:00',
            'facilityId' => (string) self::CLINIC,
            'labId' => (string) self::LAB,
            'province' => '',
        ]));

        $newest = LegacyAppHarness::db()->rawQueryOne("SELECT MAX($primaryKey) AS id FROM $table");
        self::assertGreaterThan(0, (int) $newest['id'], 'a row is reserved');
        self::assertSame([(int) $newest['id']], $_SESSION['reservedSampleIds'][$testType] ?? null);
    }

    /**
     * A row reserved with another lab's id carries the operator's own lab. Kept
     * as posted, the add save then refused the row the operator had just reserved.
     */
    #[RunInSeparateProcess]
    #[DataProvider('reserveEndpoints')]
    public function testInsertSampleReservesTheRowForTheOperatorsOwnLab(string $testType, string $path): void
    {
        [$table, $primaryKey] = self::MODULES[$testType];
        self::signIn();

        self::assertNull(self::drive($path, [
            'sampleCollectionDate' => '2026-09-25 09:00:00',
            'facilityId' => (string) self::CLINIC,
            'labId' => (string) self::OTHER_LAB,
            'province' => '',
        ]));

        $newest = LegacyAppHarness::db()->rawQueryOne("SELECT MAX($primaryKey) AS id FROM $table");
        $id = (int) $newest['id'];
        self::assertGreaterThan(0, $id, 'a row is reserved');
        $row = self::row($testType, $id);
        self::assertSame(self::LAB, (int) $row['lab_id']);
        $queued = LegacyAppHarness::db()->rawQueryOne(
            "SELECT lab_id FROM queue_sample_code_generation WHERE unique_id = ?",
            [$row['unique_id']]
        );
        self::assertSame(self::LAB, (int) ($queued['lab_id'] ?? 0), 'the code is made for the own lab');
        self::access()->assertCanComplete($testType, $id);
    }

    /** An operator with no lab assigned reserves no row: no lab is theirs. */
    #[RunInSeparateProcess]
    public function testInsertSampleReservesNothingForAnOperatorWithNoLab(): void
    {
        LegacyAppHarness::withSession([
            'userId' => 'u1', 'roleId' => 2, 'accessType' => 'testing-lab', 'labId' => null,
            'instance' => ['type' => 'remoteuser'], 'instanceId' => 'test',
        ]);

        self::assertNull(self::drive('/vl/requests/insert-sample.php', [
            'sampleCollectionDate' => '2026-09-25 09:00:00',
            'facilityId' => (string) self::CLINIC,
            'labId' => (string) self::OTHER_LAB,
            'province' => '',
        ]));

        self::assertSame(0, (int) LegacyAppHarness::db()->rawQueryOne('SELECT COUNT(*) AS n FROM form_vl')['n']);
        self::assertArrayNotHasKey('reservedSampleIds', $_SESSION);
    }

    public function testAReservationTakenByAFailedSaveIsGivenBack(): void
    {
        $id = self::seed('vl', self::LAB);
        self::signIn();
        self::reserve('vl', $id);
        self::access()->assertCanComplete('vl', $id);

        self::access()->restoreReservation();

        self::assertSame([$id], $_SESSION['reservedSampleIds']['vl']);
    }

    /** Once the request row is saved, a later failure gives nothing back. */
    public function testASavedRequestKeepsItsReservationUsed(): void
    {
        $id = self::seed('vl', self::LAB);
        self::signIn();
        self::reserve('vl', $id);
        self::access()->assertCanComplete('vl', $id);
        self::access()->keepReservationUsed();

        self::access()->restoreReservation();

        self::assertSame([], $_SESSION['reservedSampleIds']['vl']);
    }

    public function testARefusalGivesNoReservationBack(): void
    {
        $id = self::seed('vl', self::LAB);
        self::signIn();
        try {
            self::access()->assertCanComplete('vl', $id);
            self::fail('an id this session did not reserve is refused');
        } catch (SystemException) {
        }

        self::access()->restoreReservation();

        self::assertArrayNotHasKey('reservedSampleIds', $_SESSION, 'the refused id is not made a reservation');
    }

    /** A save that fails writes nothing, so its reservation stays for a second try. */
    #[RunInSeparateProcess]
    public function testAFailedAddSaveKeepsItsReservation(): void
    {
        $id = self::seed('vl', self::LAB, ['request_created_by' => 'u1']);
        $before = self::row('vl', $id);
        // The save fails at the database, after the reservation check.
        LegacyAppHarness::db()->rawQuery(
            "ALTER TABLE form_vl ADD CONSTRAINT no_fail_art CHECK (patient_art_no IS NULL OR patient_art_no <> 'FAIL')"
        );
        self::signIn();
        self::reserve('vl', $id);

        $post = self::addPost('vl', 'vlSampleId', $id);
        $post['artNo'] = 'FAIL';
        $failure = self::drive('/vl/requests/add-vl-request-helper.php', $post);

        self::assertSame(500, $failure?->getCode(), 'the save failed');
        self::assertEquals($before, self::row('vl', $id), 'nothing was saved');
        self::assertSame([$id], $_SESSION['reservedSampleIds']['vl'], 'the reservation is given back');
    }

    public function testOnlyTheLatestReservationsAreKept(): void
    {
        self::signIn();
        for ($id = 1; $id <= 60; $id++) {
            self::reserve('vl', $id);
        }

        self::assertSame(range(11, 60), $_SESSION['reservedSampleIds']['vl']);
    }

    private static function batch(string $testType, int ...$sampleIds): int
    {
        [$table, $primaryKey] = self::MODULES[$testType];
        $db = LegacyAppHarness::db();
        $db->insert('batch_details', [
            'machine' => '1', 'batch_code' => 'B-' . bin2hex(random_bytes(3)), 'test_type' => $testType,
            'position_type' => 'numeric', 'request_created_datetime' => '2026-09-25 09:00:00',
        ]);
        $batchId = (int) $db->getInsertId();
        foreach ($sampleIds as $id) {
            $db->rawQuery("UPDATE $table SET sample_batch_id = ? WHERE $primaryKey = ?", [$batchId, $id]);
        }
        return $batchId;
    }

    /** @return array<string, string> */
    private static function batchPost(string $code, int ...$sampleIds): array
    {
        return [
            'type' => 'vl', 'batchCode' => $code, 'batchCodeKey' => '1', 'positions' => 'numeric',
            'platform' => '1', 'machine' => '1', 'labAssignedBatchCode' => '',
            'batchedSamples' => (new \Sqids\Sqids())->encode($sampleIds),
        ];
    }

    /** Editing a batch empties and refills it: another lab's batch is refused. */
    #[RunInSeparateProcess]
    public function testABatchSaveRefusesAnotherLabsBatch(): void
    {
        $theirs = self::seed('vl', self::OTHER_LAB);
        $batchId = self::batch('vl', $theirs);
        $own = self::seed('vl', self::LAB);
        self::signIn();

        $batchBefore = LegacyAppHarness::db()->rawQueryOne(
            'SELECT * FROM batch_details WHERE batch_id = ?',
            [$batchId]
        );
        $post = ['batchId' => (string) $batchId] + self::batchPost('B-1', $own);
        $refusal = self::drive('/batch/save-batch-helper.php', $post);

        self::assertSame(403, $refusal?->getCode());
        $batchAfter = LegacyAppHarness::db()->rawQueryOne('SELECT * FROM batch_details WHERE batch_id = ?', [$batchId]);
        self::assertEquals($batchBefore, $batchAfter, 'their batch is not renamed');
        $theirBatch = (int) self::row('vl', $theirs)['sample_batch_id'];
        self::assertSame($batchId, $theirBatch, 'their sample stays in their batch');
        self::assertNull(self::row('vl', $own)['sample_batch_id']);
    }

    #[RunInSeparateProcess]
    public function testANewBatchRefusesAnotherLabsSample(): void
    {
        $theirs = self::seed('vl', self::OTHER_LAB);
        $own = self::seed('vl', self::LAB);
        self::signIn();

        $refusal = self::drive('/batch/save-batch-helper.php', self::batchPost('B-NEW', $own, $theirs));

        self::assertSame(403, $refusal?->getCode());
        self::assertNull(self::row('vl', $theirs)['sample_batch_id']);
        self::assertNull(self::row('vl', $own)['sample_batch_id'], 'the own sample is not batched either');
        $batches = LegacyAppHarness::db()->rawQuery('SELECT batch_id FROM batch_details');
        self::assertSame([], $batches, 'no batch is made');
    }

    #[RunInSeparateProcess]
    public function testANewBatchOfTheOperatorsOwnSamplesIsSaved(): void
    {
        $first = self::seed('vl', self::LAB);
        $second = self::seed('vl', self::LAB);
        self::signIn();

        self::assertNull(self::drive('/batch/save-batch-helper.php', self::batchPost('B-OWN', $first, $second)));

        $batch = LegacyAppHarness::db()->rawQueryOne("SELECT batch_id FROM batch_details WHERE batch_code = 'B-OWN'");
        $batchId = (int) $batch['batch_id'];
        self::assertGreaterThan(0, $batchId);
        self::assertSame($batchId, (int) self::row('vl', $first)['sample_batch_id']);
        self::assertSame($batchId, (int) self::row('vl', $second)['sample_batch_id']);
    }

    #[RunInSeparateProcess]
    public function testEditingTheOperatorsOwnBatchRefillsIt(): void
    {
        $kept = self::seed('vl', self::LAB);
        $dropped = self::seed('vl', self::LAB);
        $added = self::seed('vl', self::LAB);
        $batchId = self::batch('vl', $kept, $dropped);
        self::signIn();

        $post = ['batchId' => (string) $batchId] + self::batchPost('B-1', $kept, $added);
        $refusal = self::drive('/batch/save-batch-helper.php', $post);

        self::assertNull($refusal);
        self::assertSame($batchId, (int) self::row('vl', $kept)['sample_batch_id']);
        self::assertSame($batchId, (int) self::row('vl', $added)['sample_batch_id']);
        self::assertNull(self::row('vl', $dropped)['sample_batch_id']);
    }

    /**
     * A batch can hold a sample a second lab may see: one referred to it, or one
     * with no lab yet. That lab still may not change the batch, or it could
     * rename it, move its positions and pools, and take the first lab's samples out.
     */
    #[RunInSeparateProcess]
    public function testEditingAMixedBatchIsRefused(): void
    {
        $theirs = self::seed('vl', self::OTHER_LAB);
        $own = self::seed('vl', self::LAB);
        $batchId = self::batch('vl', $theirs, $own);
        $batchBefore = LegacyAppHarness::db()->rawQueryOne(
            'SELECT * FROM batch_details WHERE batch_id = ?',
            [$batchId]
        );
        self::signIn();

        $post = ['batchId' => (string) $batchId] + self::batchPost('B-RENAMED');
        $refusal = self::drive('/batch/save-batch-helper.php', $post);

        self::assertSame(403, $refusal?->getCode());
        self::assertSame($batchId, (int) self::row('vl', $theirs)['sample_batch_id']);
        self::assertSame($batchId, (int) self::row('vl', $own)['sample_batch_id']);
        $batchAfter = LegacyAppHarness::db()->rawQueryOne('SELECT * FROM batch_details WHERE batch_id = ?', [$batchId]);
        self::assertEquals($batchBefore, $batchAfter, 'the batch is not renamed');
    }

    /** A posted sort order can name any sample id: the position page shows only the user's. */
    public function testTheLabelOrderShowsOnlyTheUsersSamples(): void
    {
        $own = self::seed('vl', self::LAB, ['patient_art_no' => 'OWN-ART']);
        $theirs = self::seed('vl', self::OTHER_LAB, ['patient_art_no' => 'THEIR-ART']);
        $batchService = ContainerRegistry::get(\App\Services\BatchService::class);
        // Both labs' rows are handed in: the user's ids alone decide what is shown.
        $db = LegacyAppHarness::db();
        $db->whereIn('vl_sample_id', [$own, $theirs]);
        $db->update('form_vl', ['sample_batch_id' => '4242']);
        $samples = $batchService->getSamplesByBatchId(
            'form_vl',
            'vl_sample_id',
            'patient_art_no',
            '4242',
            'sample_code asc'
        );
        self::assertCount(2, $samples);

        $content = $batchService->generateLabelOrderContent(
            ['label_order' => json_encode(["s_$own", "s_$theirs"])],
            [],
            $samples,
            count($samples),
            'vl_sample_id',
            'patient_art_no',
            'form_vl',
            'vl',
            [$own]
        );

        self::assertStringContainsString('OWN-ART', $content['content']);
        self::assertStringNotContainsString('THEIR-ART', $content['content'], "another lab's patient id stays unseen");
        self::assertSame(["s_$own"], $content['displayOrder']);
    }

    #[RunInSeparateProcess]
    public function testABatchSaveRefusesAnotherLabsSampleInTheUnbatchedList(): void
    {
        $theirs = self::seed('vl', self::OTHER_LAB);
        $own = self::seed('vl', self::LAB);
        self::signIn();

        $post = self::batchPost('B-NEW', $own) + ['unbatchedSamples' => [(string) $theirs]];
        $refusal = self::drive('/batch/save-batch-helper.php', $post);

        self::assertSame(403, $refusal?->getCode());
        self::assertNull(self::row('vl', $theirs)['sample_batch_id']);
    }

    /** Deleting takes every sample out of the batch: a batch with another lab's sample is refused. */
    #[RunInSeparateProcess]
    public function testDeletingAMixedBatchIsRefused(): void
    {
        $theirs = self::seed('vl', self::OTHER_LAB);
        $own = self::seed('vl', self::LAB);
        $batchId = self::batch('vl', $theirs, $own);
        self::signIn();

        $refusal = self::drive('/batch/delete-batch.php', ['type' => 'vl', 'id' => base64_encode((string) $batchId)]);

        self::assertSame(403, $refusal?->getCode());
        self::assertSame($batchId, (int) self::row('vl', $own)['sample_batch_id']);
        self::assertSame($batchId, (int) self::row('vl', $theirs)['sample_batch_id']);
    }

    #[RunInSeparateProcess]
    public function testDeletingTheOperatorsOwnBatchGoesThrough(): void
    {
        $own = self::seed('vl', self::LAB);
        $batchId = self::batch('vl', $own);
        self::signIn();

        $post = ['type' => 'vl', 'id' => base64_encode((string) $batchId)];
        self::assertNull(self::drive('/batch/delete-batch.php', $post));

        self::assertNull(self::row('vl', $own)['sample_batch_id']);
        $batch = LegacyAppHarness::db()->rawQueryOne(
            'SELECT 1 AS found FROM batch_details WHERE batch_id = ?',
            [$batchId]
        );
        self::assertNull($batch, 'the batch is deleted');
    }

    /** @return iterable<string, array{string}> */
    public static function batchPdfs(): iterable
    {
        yield 'worksheet' => ['/batch/generate-batch-pdf.php'];
        yield 'compact worksheet' => ['/batch/generate-compact-batch-pdf.php'];
    }

    /** Printing marks a batch, and a TB batch's pools, as printed: another lab's is refused. */
    #[RunInSeparateProcess]
    #[DataProvider('batchPdfs')]
    public function testABatchPdfRefusesAnotherLabsBatch(string $page): void
    {
        $batchId = self::batch('vl', self::seed('vl', self::OTHER_LAB));
        $before = LegacyAppHarness::db()->rawQueryOne('SELECT * FROM batch_details WHERE batch_id = ?', [$batchId]);
        self::signIn();
        $_GET = ['type' => 'vl', 'id' => (new \Sqids\Sqids())->encode([$batchId])];
        $request = (new ServerRequestFactory())->createServerRequest('GET', $page)->withQueryParams($_GET)
            ->withHeader('User-Agent', 'intelis-tests')->withHeader('X-Forwarded-For', '127.0.0.1');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));

        try {
            $handler->handle($request);
            self::fail('the worksheet printed another lab\'s batch');
        } catch (SystemException $e) {
            self::assertSame(403, $e->getCode(), $e->getMessage() . ' ' . $e->getPrevious()?->getMessage());
        }
        $after = LegacyAppHarness::db()->rawQueryOne('SELECT * FROM batch_details WHERE batch_id = ?', [$batchId]);
        self::assertEquals($before, $after, 'the batch is not marked printed');
    }

    #[RunInSeparateProcess]
    public function testDeletingAnotherLabsBatchIsRefused(): void
    {
        $theirs = self::seed('vl', self::OTHER_LAB);
        $batchId = self::batch('vl', $theirs);
        self::signIn();

        $refusal = self::drive('/batch/delete-batch.php', ['type' => 'vl', 'id' => base64_encode((string) $batchId)]);

        self::assertSame(403, $refusal?->getCode());
        $batch = LegacyAppHarness::db()->rawQueryOne(
            'SELECT 1 AS found FROM batch_details WHERE batch_id = ?',
            [$batchId]
        );
        self::assertNotNull($batch, 'the batch is not deleted');
        self::assertSame($batchId, (int) self::row('vl', $theirs)['sample_batch_id']);
    }

    #[RunInSeparateProcess]
    public function testSavingThePositionsOfAnotherLabsBatchIsRefused(): void
    {
        $theirs = self::seed('vl', self::OTHER_LAB);
        $batchId = self::batch('vl', $theirs);
        $before = LegacyAppHarness::db()->rawQueryOne('SELECT * FROM batch_details WHERE batch_id = ?', [$batchId]);
        self::signIn();

        $refusal = self::drive('/batch/save-batch-position-helper.php', [
            'type' => 'vl', 'batchId' => (string) $batchId, 'sortOrders' => "s_$theirs", 'positions' => 'numeric',
        ]);

        self::assertSame(403, $refusal?->getCode());
        $after = LegacyAppHarness::db()->rawQueryOne('SELECT * FROM batch_details WHERE batch_id = ?', [$batchId]);
        self::assertEquals($before, $after, 'the batch is not changed');
    }

    /** @return iterable<string, array{string}> */
    public static function batchPages(): iterable
    {
        yield 'edit' => ['/batch/edit-batch.php'];
        yield 'edit positions' => ['/batch/edit-batch-position.php'];
        yield 'add positions' => ['/batch/add-batch-position.php'];
    }

    /** The batch pages open a batch by the id in the link: another lab's is refused. */
    #[RunInSeparateProcess]
    #[DataProvider('batchPages')]
    public function testABatchPageRefusesAnotherLabsBatch(string $page): void
    {
        $batchId = self::batch('vl', self::seed('vl', self::OTHER_LAB));
        self::signIn();
        $_GET = ['type' => 'vl', 'id' => base64_encode((string) $batchId), 'position' => 'numeric'];
        $request = (new ServerRequestFactory())->createServerRequest('GET', $page)->withQueryParams($_GET)
            ->withHeader('User-Agent', 'intelis-tests')->withHeader('X-Forwarded-For', '127.0.0.1');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));

        try {
            $handler->handle($request);
            self::fail('the page opened another lab\'s batch');
        } catch (SystemException $e) {
            self::assertSame(403, $e->getCode(), $e->getMessage() . ' ' . $e->getPrevious()?->getMessage());
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function sessions(): iterable
    {
        yield 'cloud-LIS operator' => [[]];
        yield 'cloud-LIS operator with a facility map' => [['facilityMap' => (string) self::CLINIC]];
        yield 'STS user with a facility map' => [['accessType' => 'collection-site', 'facilityMap' => '12']];
        yield 'operator with no lab' => [['labId' => null]];
        yield 'admin' => [['roleId' => 1]];
        yield 'STS user with a map of 0' => [['accessType' => 'collection-site', 'facilityMap' => '0']];
        yield 'STS user with a blank map' => [['accessType' => 'collection-site', 'facilityMap' => ' ']];
    }

    /** The batch list's SQL and the batch pages' check agree on every sample. */
    #[DataProvider('sessions')]
    public function testTheListRuleMatchesTheCheck(array $session): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('facility_details', [
            'facility_id' => 12, 'facility_name' => 'Clinic 2', 'facility_type' => 1, 'status' => 'active',
        ]);
        $ids = [
            self::seed('tb', self::LAB),
            self::seed('tb', self::OTHER_LAB),
            self::seed('tb', self::LAB, ['lab_id' => null]),
            self::seed('tb', self::LAB, ['lab_id' => 0]),
            self::seed('tb', self::OTHER_LAB, ['referred_to_lab_id' => self::LAB]),
            self::seed('tb', self::OTHER_LAB, ['referred_by_lab_id' => self::LAB]),
            self::seed('tb', self::LAB, ['facility_id' => 12]),
            self::seed('tb', self::OTHER_LAB, ['facility_id' => 12]),
            self::seed('tb', self::LAB, ['facility_id' => null]),
            self::seed('tb', self::OTHER_LAB, ['facility_id' => 0]),
        ];
        self::signIn();
        $_SESSION = $session + $_SESSION;

        $cannotChange = self::access()->cannotChangeSampleSql('tb', 'o');
        foreach ($ids as $id) {
            $bySql = $cannotChange === '' ? false : (bool) $db->rawQueryOne(
                "SELECT ($cannotChange) AS refused FROM form_tb o WHERE o.tb_id = ?",
                [$id]
            )['refused'];
            try {
                self::access()->assertCanChange('tb', $id);
                $byCheck = false;
            } catch (SystemException) {
                $byCheck = true;
            }
            self::assertSame($byCheck, $bySql, "sample $id");
        }
    }

    #[RunInSeparateProcess]
    public function testTheBatchListLeavesOutABatchWithAnotherLabsSample(): void
    {
        $ownBatch = self::batch('vl', self::seed('vl', self::LAB));
        $mixedBatch = self::batch('vl', self::seed('vl', self::LAB), self::seed('vl', self::OTHER_LAB));
        self::signIn();
        $_SESSION['privileges'] = ['/batch/edit-batch.php?type=vl' => 'yes'];
        $post = ['type' => 'vl', 'sEcho' => '1', 'iDisplayStart' => '0', 'iDisplayLength' => '50'];
        $request = LegacyAppHarness::withPost($post, '/batch/get-batches.php');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));

        $reply = json_decode((string) $handler->handle($request)->getBody(), true);

        $batches = LegacyAppHarness::db()->rawQuery('SELECT batch_id, batch_code FROM batch_details');
        $codes = array_column($batches, 'batch_code', 'batch_id');
        $listed = json_encode($reply['aaData'] ?? []);
        self::assertStringContainsString($codes[$ownBatch], $listed, 'the own batch is listed');
        self::assertStringNotContainsString($codes[$mixedBatch], $listed, 'the mixed batch is left out');
    }

    /** A posted sort order naming a sample outside the batch is not saved: the worksheet would print it. */
    #[RunInSeparateProcess]
    public function testAPositionSaveKeepsOnlyTheBatchsOwnSamples(): void
    {
        $own = self::seed('vl', self::LAB);
        $outside = self::seed('vl', self::OTHER_LAB);
        $batchId = self::batch('vl', $own);
        self::signIn();

        self::assertNull(self::drive('/batch/save-batch-position-helper.php', [
            'type' => 'vl', 'batchId' => (string) $batchId, 'positions' => 'numeric',
            'sortOrders' => "s_$own,s_$outside,no_of_in_house_controls_1", 'controls' => [],
        ]));

        $order = LegacyAppHarness::db()->rawQueryOne(
            'SELECT label_order FROM batch_details WHERE batch_id = ?',
            [$batchId]
        );
        self::assertStringContainsString("s_$own", (string) $order['label_order']);
        self::assertStringNotContainsString("s_$outside", (string) $order['label_order']);
        self::assertStringContainsString('no_of_in_house_controls_1', (string) $order['label_order'], 'controls stay');
    }

    /**
     * The order is checked before it is saved, so nothing posted may rewrite it
     * after: a field named after a checked entry (s_<own>) used to replace it
     * with the field's value, another lab's sample.
     */
    #[RunInSeparateProcess]
    public function testAPostedFieldCannotRewriteACheckedPosition(): void
    {
        $own = self::seed('vl', self::LAB);
        $outside = self::seed('vl', self::OTHER_LAB);
        $batchId = self::batch('vl', $own);
        self::signIn();

        self::assertNull(self::drive('/batch/save-batch-position-helper.php', [
            'type' => 'vl', 'batchId' => (string) $batchId,
            'sortOrders' => "s_$own", 'controls' => [], "s_$own" => "s_$outside",
        ]));

        $order = LegacyAppHarness::db()->rawQueryOne(
            'SELECT label_order FROM batch_details WHERE batch_id = ?',
            [$batchId]
        );
        self::assertSame(["s_$own"], json_decode((string) $order['label_order'], true));
    }

    /**
     * A saved order keeps every entry in the order checked, past the 96 of a plate:
     * the positions forms post the list, and the worksheets number it.
     */
    #[RunInSeparateProcess]
    public function testAnOrderPastAPlateKeepsEveryEntry(): void
    {
        $own = self::seed('vl', self::LAB);
        $batchId = self::batch('vl', $own);
        LegacyAppHarness::db()->rawQuery(
            "UPDATE batch_details SET position_type = 'alpha-numeric' WHERE batch_id = ?",
            [$batchId]
        );
        self::signIn();
        $entries = array_merge(["s_$own"], array_map(static fn(int $n): string => "calibrators_$n", range(1, 97)));

        // What add-batch-position.php and edit-batch-position.php submit.
        self::assertNull(self::drive('/batch/save-batch-position-helper.php', [
            'type' => 'vl', 'batchId' => (string) $batchId, 'sortBy' => 'sampleCode', 'sortType' => 'asc',
            'sortOrders' => implode(',', $entries), 'controls' => [],
        ]));

        $order = json_decode((string) LegacyAppHarness::db()->rawQueryOne(
            'SELECT label_order FROM batch_details WHERE batch_id = ?',
            [$batchId]
        )['label_order'], true);
        self::assertSame($entries, $order);
    }

    public function testABatchOfAnotherTestTypeIsRefused(): void
    {
        $batchId = self::batch('eid');
        self::signIn();

        $this->expectException(SystemException::class);
        $this->expectExceptionCode(403);
        self::access()->assertCanChangeBatch('vl', $batchId);
    }

    public function testAnEmptyBatchHasNoLabAndPasses(): void
    {
        $batchId = self::batch('vl');
        self::signIn();

        self::access()->assertCanChangeBatch('vl', $batchId);
        $this->addToAssertionCount(1);
    }

    public function testASampleWithNoLabYetCanBeChanged(): void
    {
        // A request saved before any lab was chosen is not another lab's.
        $id = self::seed('vl', self::LAB, ['lab_id' => null]);
        self::signIn();

        self::access()->assertCanChange('vl', $id);
        $this->addToAssertionCount(1);
    }

    public function testAnOperatorWithNoLabChangesNoSample(): void
    {
        $id = self::seed('vl', self::LAB);
        self::signIn();
        $_SESSION['labId'] = null;

        $this->expectException(SystemException::class);
        $this->expectExceptionCode(403);
        self::access()->assertCanChange('vl', $id);
    }

    public function testACollectionSiteUserIsNotLabScoped(): void
    {
        $id = self::seed('vl', self::OTHER_LAB);
        self::signIn();
        $_SESSION['accessType'] = 'collection-site';

        self::access()->assertCanChange('vl', $id);
        $this->addToAssertionCount(1);
    }

    #[RunInSeparateProcess]
    public function testTheEidResultSaveRefusesAnotherLabsSampleAsForbidden(): void
    {
        // This save used to log every failure and redirect with no message.
        $id = self::seed('eid', self::OTHER_LAB, ['child_id' => 'C-1', 'lab_tech_comments' => 'theirs']);
        self::signIn();

        $refusal = self::drive('/eid/results/eid-update-result-helper.php', [
            'eidSampleId' => (string) $id,
            'sampleCode' => (string) self::row('eid', $id)['sample_code'],
            'labId' => (string) self::LAB,
            'childId' => 'C-1',
            'sampleReceivedDate' => '2026-09-26 10:00:00',
            'labComments' => 'overwritten',
        ]);

        self::assertSame(403, $refusal?->getCode());
        self::assertSame('theirs', self::row('eid', $id)['lab_tech_comments'], 'the sample is not changed');
    }

    /**
     * Uploads a storage sheet with one row for each sample code. Returns the
     * refusal the page threw, or null when it ran to its redirect. The page is
     * included once per process, so a test uploads one sheet.
     */
    private static function uploadStorage(string ...$sampleCodes): ?SystemException
    {
        $sheet = tempnam(sys_get_temp_dir(), 'storage') . '.xlsx';
        $writer = new Writer();
        $writer->openToFile($sheet);
        $writer->addRow(Row::fromValues(['Sample Code', 'Not used', 'Freezer', 'Rack', 'Box', 'Position', 'Volume']));
        foreach ($sampleCodes as $sampleCode) {
            $writer->addRow(Row::fromValues([$sampleCode, '', 'FRZ-1', 'R1', 'B1', 'P1', '2']));
        }
        $writer->close();
        // A row that is not saved goes back to the user on a copy of the page's template
        $template = WEB_ROOT . '/files/storage/storage-bulk-upload.xlsx';
        if (!is_file($template)) {
            @mkdir(dirname($template), 0777, true);
            copy(dirname(__DIR__, 2) . '/public/files/storage/storage-bulk-upload.xlsx', $template);
        }

        $request = LegacyAppHarness::withPost(['uploadOption' => 'default'], '/vl/requests/upload-storage-helper.php')
            ->withUploadedFiles(['storageInfo' => new UploadedFile(
                (new StreamFactory())->createStreamFromFile($sheet),
                'storage.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                (int) filesize($sheet),
                UPLOAD_ERR_OK
            )]);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        try {
            $handler->handle($request);
        } catch (SystemException $e) {
            return $e;
        } finally {
            @unlink($sheet);
        }
        return null;
    }

    /** @return array<string, mixed>|null */
    private static function storageOf(int $id): ?array
    {
        $attributes = json_decode((string) self::row('vl', $id)['form_attributes'], true);
        return is_array($attributes) ? ($attributes['storage'] ?? null) : null;
    }

    #[RunInSeparateProcess]
    public function testAStorageSheetFillsTheOperatorsOwnSampleNotAnotherLabsWithTheSameCode(): void
    {
        $theirs = self::seed('vl', self::OTHER_LAB, ['sample_code' => 'SHARED-1']);
        $own = self::seed('vl', self::LAB, ['sample_code' => 'SHARED-1']);
        self::signIn();

        self::assertNull(self::uploadStorage('SHARED-1'));

        self::assertSame('FRZ-1', self::storageOf($own)['storageCode'] ?? null, 'the own sample gets the storage');
        self::assertNull(self::storageOf($theirs), 'the other lab\'s sample is not changed');
    }

    #[RunInSeparateProcess]
    public function testAStorageSheetLeavesASampleOutsideTheUsersFacilitiesAlone(): void
    {
        $outside = self::seed('vl', self::LAB, ['sample_code' => 'ELSEWHERE-1', 'facility_id' => self::CLINIC + 1]);
        $inside = self::seed('vl', self::LAB, ['sample_code' => 'HERE-1']);
        self::signIn();
        $_SESSION['facilityMap'] = (string) self::CLINIC;

        self::assertNull(self::uploadStorage('ELSEWHERE-1', 'HERE-1'));

        self::assertNull(self::storageOf($outside), 'a sample at a facility the user does not have is not changed');
        self::assertSame('FRZ-1', self::storageOf($inside)['storageCode'] ?? null);
    }
}
