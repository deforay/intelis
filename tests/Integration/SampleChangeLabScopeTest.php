<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\RedirectException;
use App\Exceptions\SystemException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\SampleAccessService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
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
            'form_covid19', 'covid19_tests', 'form_cd4', 'form_hepatitis', 'form_generic',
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
            'instance' => ['type' => 'remoteuser'],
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

        $refusal = self::drive('/vl/requests/editVlRequestHelper.php', self::vlEditPost($id, 'ART-CHANGED'));

        self::assertSame(403, $refusal?->getCode(), 'refused as forbidden, not as a failed save');
        self::assertSame('ART-1', self::row('vl', $id)['patient_art_no'], 'the sample is not changed');
        self::assertSame(self::OTHER_LAB, (int) self::row('vl', $id)['lab_id']);
    }

    #[RunInSeparateProcess]
    public function testTheVlEditSaveChangesTheOperatorsOwnSample(): void
    {
        $id = self::seed('vl', self::LAB, ['patient_art_no' => 'ART-1']);
        self::signIn();

        self::assertNull(self::drive('/vl/requests/editVlRequestHelper.php', self::vlEditPost($id, 'ART-CHANGED')));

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

        $refusal = self::drive('/vl/results/updateVlTestResultHelper.php', self::vlResultPost($id, 'overwritten'));

        self::assertSame(403, $refusal?->getCode(), 'refused as forbidden, not as a failed save');
        self::assertSame('theirs', self::row('vl', $id)['lab_tech_comments'], 'the sample is not changed');
    }

    #[RunInSeparateProcess]
    public function testTheVlResultSaveChangesTheOperatorsOwnSample(): void
    {
        $id = self::seed('vl', self::LAB, ['lab_tech_comments' => 'before']);
        self::signIn();

        self::assertNull(self::drive('/vl/results/updateVlTestResultHelper.php', self::vlResultPost($id, 'after')));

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
            'vl' => ['/vl/requests/editVlRequestHelper.php', '/vl/results/updateVlTestResultHelper.php', 'vlSampleId'],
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

    /** @return iterable<string, array{string, string}> */
    public static function statusEndpoints(): iterable
    {
        yield 'vl' => ['vl', '/vl/results/updateTestStatus.php'];
        yield 'cd4 approval' => ['cd4', '/cd4/results/updateTestStatus.php'];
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
        $first = self::seed($testType, self::LAB);
        $second = self::seed($testType, self::LAB);
        self::signIn();

        self::assertNull(self::drive($path, ['id' => "$first,$second", 'status' => (string) ON_HOLD]));

        self::assertSame(ON_HOLD, (int) self::row($testType, $first)['result_status']);
        self::assertSame(ON_HOLD, (int) self::row($testType, $second)['result_status']);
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

        $refusal = self::drive('/vl/results/updateTestStatus.php', [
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

        $refusal = self::drive('/vl/results/updateTestStatus.php', [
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
        $_SESSION['privileges'] = ['/vl/requests/editVlRequest.php' => 'yes'];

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
        $_SESSION['privileges'] = ['/vl/requests/editVlRequest.php' => 'yes'];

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

        $refusal = self::drive('/vl/program-management/updateContactCompletedStatus.php', [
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

        $refusal = self::drive('/vl/program-management/updateContactCompletedStatus.php', [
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
}
