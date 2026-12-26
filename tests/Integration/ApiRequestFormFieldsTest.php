<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\PatientKeyService;
use App\Utilities\FileCacheUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\PENDING_APPROVAL;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\REJECTED;

/**
 * The country request forms' fields on api/v1.1/{vl,eid}/save-request.php.
 *
 * The web forms saved dozens of fields the API had no key for (Cameroon's CV
 * number and PCR history, PNG's test blocks, Burkina Faso's CD4...), so an EMR or
 * the app could not send them. They are written only when a record carries the
 * key: clients already in the field re-post whole records without them, and a
 * `?? null` would blank what the web form saved on every one of those posts.
 *
 * And only for a client that declares the request-form-fields capability. App
 * builds already in the field post many of these keys, some always empty, and
 * the server dropped them; an old build's re-post must go on doing what it did.
 *
 * LegacyRequestHandler requires a page with require_once, so a process can drive
 * it once: every test runs in its own process.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ApiRequestFormFieldsTest extends TestCase
{
    private const DATABASE = 'intelis_api_request_form_fields_test';
    private const TOKEN = 'emr-token';

    protected function setUp(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        // Global config is file-cached across processes: a vl_form another run left
        // there would stand in for the one seeded here.
        self::clearFileCache();
        require_once ROOT_PATH . '/app/system/version.php';
        $_SERVER['HTTP_HOST'] ??= 'localhost';
        $_SERVER['REQUEST_URI'] ??= '/api/v1.1/vl/save-request.php';

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'roles', 'user_details', 'facility_details',
            'geographical_divisions', 'r_sample_status', 'user_facility_map', 'r_vl_art_regimen',
            'batch_details', 'r_vl_test_reasons', 'r_vl_sample_type', 'r_vl_sample_rejection_reasons',
            'r_eid_test_reasons', 'r_eid_sample_type', 'r_eid_sample_rejection_reasons',
            'r_funding_sources', 'r_implementation_partners',
            'form_vl', 'form_eid', 'activity_log', 'audit_log', 'test_result_attempts', 'track_api_requests',
            'queue_sample_code_generation', 'sequence_counter',
        ]);
        // sql/init.sql predates the change; 5.7.81 makes it text.
        $db->rawQuery('ALTER TABLE `form_eid` MODIFY `infant_phone` VARCHAR(32) NULL DEFAULT NULL');
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'test-instance']);
        foreach (range(1, 12) as $statusId) {
            $db->insert('r_sample_status', [
                'status_id' => $statusId, 'status_name' => "Status $statusId", 'status' => 'active',
            ]);
        }
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        $db->insert('roles', [
            'role_id' => 2, 'role_name' => 'Clinic', 'role_code' => 'clinic', 'access_type' => 'collection-site',
        ]);
        $db->insert('facility_details', [
            'facility_id' => 5, 'facility_name' => 'Lab Five', 'facility_type' => 2, 'status' => 'active',
        ]);
        $db->insert('facility_details', [
            'facility_id' => 1, 'facility_name' => 'Clinic One', 'facility_type' => 1, 'status' => 'active',
        ]);
        $db->insert('user_details', [
            'user_id' => 'emr-user', 'user_name' => 'EMR', 'login_id' => 'emr',
            'api_token' => self::TOKEN, 'status' => 'active', 'role_id' => 2,
        ]);
        $db->insert('r_vl_art_regimen', [
            'art_code' => 'TDF-3TC-DTG', 'parent_art' => 0, 'art_status' => 'active',
        ]);
        // Saved through the web form, with fields of the country forms filled in.
        $db->insert('form_vl', [
            'vl_sample_id' => 40, 'unique_id' => 'vl-u-1', 'app_sample_code' => 'VL-APP-1',
            'lab_id' => 5, 'facility_id' => 1, 'sample_collection_date' => '2026-09-20 09:00:00',
            'result_status' => RECEIVED_AT_CLINIC, 'locked' => 'no', 'request_created_by' => 'emr-user',
            'cv_number' => 'CV-WEB', 'no_of_pregnancy_weeks' => 20, 'last_cd4_date' => '2026-06-01',
            'instrument_id' => 'web-instrument', 'recommended_corrective_action' => 2,
        ]);
        $db->insert('form_eid', [
            'eid_id' => 50, 'unique_id' => 'eid-u-1', 'app_sample_code' => 'EID-APP-1',
            'lab_id' => 5, 'facility_id' => 1, 'sample_collection_date' => '2026-09-20 09:00:00',
            'result_status' => RECEIVED_AT_CLINIC, 'locked' => 'no', 'request_created_by' => 'emr-user',
            'clinician_name' => 'Dr Web', 'pcr_1_test_date' => '2026-05-01', 'no_of_exposed_children' => 2,
            'test_1_result' => 'Detected', 'instrument_id' => 'lab-instrument',
        ]);
    }

    protected function tearDown(): void
    {
        if (getenv('INTELIS_TEST_DB_HOST') && getenv('INTELIS_TEST_DB_USER')) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @param array<string, mixed> $sample */
    private function post(string $module, array $sample, bool $declares = true): array
    {
        $payload = ['appVersion' => '1.0', 'data' => [$sample]];
        if ($declares) {
            $payload['capabilities'] = ['supports' => ['request-form-fields']];
        }
        return $this->call("/api/v1.1/$module/save-request.php", $payload);
    }

    /** @param array<string, mixed> $payload */
    private function call(string $path, array $payload): array
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', $path)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Authorization', 'Bearer ' . self::TOKEN)
            ->withBody((new StreamFactory())->createStream($body));
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $response = json_decode((string) $handler->handle($request)->getBody(), true);
        self::assertSame('success', $response['status'] ?? null, json_encode($response));
        return $response;
    }

    /** @return array<string, mixed> */
    private function row(string $sql): array
    {
        return LegacyAppHarness::db()->rawQueryOne($sql) ?: [];
    }

    /** @return array<string, mixed> */
    private static function vlSample(array $extra = []): array
    {
        return [
            'appSampleCode' => 'VL-APP-1', 'labId' => '5', 'facilityId' => '1',
            'sampleCollectionDate' => '2026-09-20 09:00:00', 'patientGender' => 'female',
        ] + $extra;
    }

    /** @return array<string, mixed> */
    private static function eidSample(array $extra = []): array
    {
        return [
            'appSampleCode' => 'EID-APP-1', 'labId' => '5', 'facilityId' => '1',
            'sampleCollectionDate' => '2026-09-20 09:00:00', 'childGender' => 'male',
        ] + $extra;
    }

    #[RunInSeparateProcess]
    public function testAVlPostWithoutTheFieldsKeepsWhatTheWebFormSaved(): void
    {
        $this->post('vl', self::vlSample());

        $row = $this->row('SELECT * FROM form_vl WHERE vl_sample_id = 40');
        self::assertSame('CV-WEB', $row['cv_number']);
        self::assertSame(20, (int) $row['no_of_pregnancy_weeks']);
        self::assertSame('2026-06-01', $row['last_cd4_date']);
        self::assertSame('web-instrument', $row['instrument_id']);
    }

    /** A colleague can send the samples that another user entered on the same phone. */
    #[RunInSeparateProcess]
    #[TestWith(['vl', 'form_vl'])]
    #[TestWith(['eid', 'form_eid'])]
    public function testANewSampleKeepsWhoEnteredItAndWhoSentIt(string $module, string $table): void
    {
        // Of the same clinic, of the same lab, of another clinic, with no clinic or lab, and an EMR.
        $users = [
            'colleague' => [], 'labmate' => ['testing_lab_id' => 5], 'elsewhere' => [], 'unmapped' => [],
            'other-emr' => ['api_integration_account' => 'yes'],
        ];
        $db = LegacyAppHarness::db();
        foreach ($users as $id => $more) {
            $db->insert('user_details', $more + [
                'user_id' => $id, 'user_name' => $id, 'login_id' => $id, 'status' => 'inactive', 'role_id' => 2,
            ]);
        }
        foreach (['colleague' => 1, 'elsewhere' => 9, 'other-emr' => 1] as $id => $clinic) {
            $db->insert('user_facility_map', ['user_id' => $id, 'facility_id' => $clinic]);
        }
        $sample = $module === 'vl' ? self::vlSample(...) : self::eidSample(...);
        $code = $sample()['appSampleCode'];
        $id = $module === 'vl' ? 'patientArtNo' : 'childId';
        $samples = [['createdBy' => 'colleague'] + $sample()];
        $creators = [
            'clinic' => 'colleague', 'lab' => 'labmate', 'elsewhere' => 'elsewhere', 'unmapped' => 'unmapped',
            'emr' => 'other-emr', 'unknown' => 'nobody', 'list' => ['colleague'], 'none' => null,
        ];
        foreach ($creators as $new => $by) {
            $samples[] = ['appSampleCode' => "NEW-$new", 'createdBy' => $by, $id => "P-$new"] + $sample();
        }
        $this->call("/api/v1.1/$module/save-request.php", ['appVersion' => '3.0.0', 'data' => $samples]);

        $rows = LegacyAppHarness::db()->rawQuery(
            "SELECT app_sample_code, request_created_by, last_modified_by FROM $table"
        );
        self::assertSame(['emr-user'], array_values(array_unique(array_column($rows, 'last_modified_by'))));
        self::assertEquals([
            $code => 'emr-user', 'NEW-clinic' => 'colleague', 'NEW-lab' => 'labmate', 'NEW-elsewhere' => 'emr-user',
            'NEW-unmapped' => 'emr-user', 'NEW-emr' => 'emr-user', 'NEW-unknown' => 'emr-user',
            'NEW-list' => 'emr-user', 'NEW-none' => 'emr-user',
        ], array_column($rows, 'request_created_by', 'app_sample_code'));
    }

    /** GeneXpert answers "not detected" without a number. The sample stayed at Registered at Testing Lab. */
    #[RunInSeparateProcess]
    public function testAVlSampleWithoutHivAwaitsApproval(): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE roles SET access_type = 'testing-lab' WHERE role_id = 2");
        $this->call('/api/v1.1/vl/save-request.php', ['appVersion' => '3.0.0', 'data' => [[
            'appSampleCode' => 'NEW-1', 'isSampleRejected' => 'no', 'testingPlatform' => 'GeneXpert',
            'hivDetection' => 'HIV-1 Not Detected', 'vlResult' => '', 'vlLog' => '',
        ] + self::vlSample()]]);

        $row = LegacyAppHarness::db()->rawQueryOne(
            "SELECT result, result_status, vl_result_category FROM form_vl WHERE app_sample_code = 'NEW-1'"
        );
        self::assertEquals(
            ['result' => 'HIV-1 Not Detected', 'result_status' => 8, 'vl_result_category' => 'suppressed'],
            $row
        );
    }

    /** EID saved the sender as the tester of a sample that nobody had tested yet. */
    #[RunInSeparateProcess]
    #[TestWith(['vl', 'form_vl'])]
    #[TestWith(['eid', 'form_eid'])]
    public function testTheSenderIsNotSavedAsTheTester(string $module, string $table): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE roles SET access_type = 'testing-lab' WHERE role_id = 2");
        $sample = $module === 'vl' ? self::vlSample(...) : self::eidSample(...);
        $id = $module === 'vl' ? 'patientArtNo' : 'childId';
        $samples = [];
        $testers = ['missing' => [], 'empty' => ['testedBy' => ''], 'named' => ['testedBy' => 'emr-user']];
        foreach ($testers as $new => $by) {
            $samples[] = ['appSampleCode' => "NEW-$new", $id => "P-$new"] + $by + $sample();
        }
        $this->call("/api/v1.1/$module/save-request.php", ['appVersion' => '3.0.0', 'data' => $samples]);

        $rows = LegacyAppHarness::db()->rawQuery(
            "SELECT app_sample_code, tested_by FROM $table WHERE app_sample_code LIKE 'NEW-%'"
        );
        self::assertEquals(
            ['NEW-missing' => null, 'NEW-empty' => null, 'NEW-named' => 'emr-user'],
            array_column($rows, 'tested_by', 'app_sample_code')
        );
    }

    /** The mobile app sent true and false, and the column kept "tru" and "fal". */
    #[RunInSeparateProcess]
    #[TestWith([true, 'yes'])]
    #[TestWith(['true', 'yes'])]
    #[TestWith([false, 'no'])]
    #[TestWith(['yes', 'yes'])]
    #[TestWith([null, 'no'])]
    public function testSampleReorderedIsStoredAsYesOrNo(mixed $posted, string $stored): void
    {
        $this->post('vl', self::vlSample(['sampleReordered' => $posted]));

        self::assertSame($stored, $this->row('SELECT * FROM form_vl WHERE vl_sample_id = 40')['sample_reordered']);
    }

    /** An app build from before the server took these fields posts them anyway. */
    #[RunInSeparateProcess]
    public function testAClientThatDoesNotDeclareTheCapabilityIsAnsweredAsBefore(): void
    {
        $response = $this->post('vl', self::vlSample([
            'cvNumber' => '', 'noOfPregnancyWeeks' => '', 'cd4Result' => '350', 'instrumentId' => '',
        ]), declares: false);

        $row = $this->row('SELECT * FROM form_vl WHERE vl_sample_id = 40');
        self::assertSame('CV-WEB', $row['cv_number']);
        self::assertSame(20, (int) $row['no_of_pregnancy_weeks']);
        self::assertNull($row['last_cd4_result']);
        self::assertSame('web-instrument', $row['instrument_id']);
        self::assertArrayNotHasKey('capabilities', $response);
    }

    #[RunInSeparateProcess]
    public function testAnEidClientThatDoesNotDeclareTheCapabilityIsAnsweredAsBefore(): void
    {
        $this->post('eid', self::eidSample(['clinicianName' => '', 'pcr1TestDate' => '']), declares: false);

        $row = $this->row('SELECT * FROM form_eid WHERE eid_id = 50');
        self::assertSame('Dr Web', $row['clinician_name']);
        self::assertSame('2026-05-01', $row['pcr_1_test_date']);
    }

    /**
     * The instrument, corrective action and EID test blocks are the lab's result
     * entry, which SavedResultGuard does not cover: a request post, stale or not,
     * does not reach them even when it declares the capability.
     */
    #[RunInSeparateProcess]
    public function testARequestPostDoesNotReachTheLabsResultEntry(): void
    {
        $this->post('vl', self::vlSample(['instrumentId' => '', 'correctiveAction' => '']));
        $this->post('eid', self::eidSample(['instrumentId' => '', 'test1Result' => '', 'correctiveAction' => '']));

        $vl = $this->row('SELECT * FROM form_vl WHERE vl_sample_id = 40');
        self::assertSame('web-instrument', $vl['instrument_id']);
        self::assertSame(2, (int) $vl['recommended_corrective_action']);
        $eid = $this->row('SELECT * FROM form_eid WHERE eid_id = 50');
        self::assertSame('Detected', $eid['test_1_result']);
        self::assertSame('lab-instrument', $eid['instrument_id']);
    }

    /** @return array<string, array{string, string, string, array<string, string>}> */
    public static function labEntries(): array
    {
        $signed = [
            'testedBy' => 'u', 'reviewedBy' => 'u', 'approvedBy' => 'u', 'sampleReceivedDate' => '2026-09-21 08:00:00',
        ];
        $vl = $signed + ['testingPlatform' => 'Other', 'sampleTestingDateAtLab' => '2026-09-22 09:00:00'];
        $eid = $signed + ['eidPlatform' => 'Other', 'sampleTestedDateTime' => '2026-09-22 09:00:00'];
        $rejected = ['isSampleRejected' => 'yes'];
        $tested = ['isSampleRejected' => 'no'];
        return [
            'VL result' => ['vl', 'form_vl', 'vl_test_platform', $vl + $tested + ['vlResult' => '500']],
            'VL rejection' => ['vl', 'form_vl', 'vl_test_platform', $vl + $rejected],
            'EID result' => ['eid', 'form_eid', 'eid_test_platform', $eid + $tested + ['result' => 'positive']],
            'EID rejection' => ['eid', 'form_eid', 'eid_test_platform', $eid + $rejected],
        ];
    }

    /** @param array<string, string> $entries */
    private function postLabEntries(string $module, string $table, array $entries): array
    {
        $sample = $entries + ($module === 'vl' ? self::vlSample() : self::eidSample());
        $this->post($module, ['facilityId' => '1', 'fundingSource' => '3'] + $sample);
        return $this->row("SELECT * FROM $table WHERE app_sample_code = '{$sample['appSampleCode']}'");
    }

    /** A collection-site user records requests. The web forms show such a user no lab section. */
    #[DataProvider('labEntries')]
    #[RunInSeparateProcess]
    public function testAClinicUserCannotSaveAResult(
        string $module,
        string $table,
        string $platform,
        array $entries
    ): void {
        LegacyAppHarness::db()->rawQuery("UPDATE $table SET $platform = 'Lab machine'");
        $row = $this->postLabEntries($module, $table, $entries);

        foreach (
            ['result', 'is_sample_rejected', 'tested_by', 'result_reviewed_by', 'result_approved_by',
            'sample_received_at_lab_datetime', 'sample_tested_datetime'] as $column
        ) {
            self::assertNull($row[$column], $column);
        }
        self::assertSame('Lab machine', $row[$platform]);
        self::assertSame(RECEIVED_AT_CLINIC, (int) $row['result_status']);
        // The request itself is saved.
        self::assertSame(3, (int) $row['funding_source']);
    }

    /** @param array<string, string> $entries */
    #[DataProvider('labEntries')]
    #[RunInSeparateProcess]
    public function testANewRequestOfAClinicUserKeepsItsLabAndHasNoDecision(
        string $module,
        string $table,
        string $platform,
        array $entries
    ): void {
        $row = $this->postLabEntries($module, $table, [
            'appSampleCode' => 'NEW-1',
            // A date of the lab that would refuse the sample of a lab user.
            'sampleReceivedDate' => date('Y-m-d H:i:s', strtotime('+3 days')),
        ] + $entries);
        self::assertSame([5, 3], [(int) $row['lab_id'], (int) $row['funding_source']]);
        self::assertNull($row['is_sample_rejected']);
        self::assertNull($row['result']);
        self::assertNull($row['tested_by']);
        self::assertSame(RECEIVED_AT_CLINIC, (int) $row['result_status']);
    }

    /** @param array<string, string> $entries */
    #[DataProvider('labEntries')]
    #[RunInSeparateProcess]
    public function testAClinicUserDoesNotMoveASampleBackFromTheLab(
        string $module,
        string $table,
        string $platform,
        array $entries
    ): void {
        LegacyAppHarness::db()->rawQuery(
            "UPDATE $table SET is_sample_rejected = 'no', result_status = " . RECEIVED_AT_TESTING_LAB
        );
        $row = $this->postLabEntries($module, $table, $entries);
        self::assertSame('no', $row['is_sample_rejected']);
        self::assertSame(RECEIVED_AT_TESTING_LAB, (int) $row['result_status']);
    }

    /** On an STS, a role without an access type is a role of a collection site. */
    #[RunInSeparateProcess]
    public function testARoleWithoutAnAccessTypeCannotSaveAResultOnTheSts(): void
    {
        LegacyAppHarness::db()->rawQuery('UPDATE roles SET access_type = NULL');
        $entries = ['isSampleRejected' => 'no', 'vlResult' => '1200', 'testedBy' => 'u'];
        $row = $this->postLabEntries('vl', 'form_vl', $entries);
        self::assertSame([null, null], [$row['result'], $row['is_sample_rejected']]);
        self::assertSame(RECEIVED_AT_CLINIC, (int) $row['result_status']);
    }

    /** @return array<string, array{string, string}> */
    public static function shippers(): array
    {
        return ['a form that asks for the shipper' => ['A Shipper', 'A Shipper'], 'one that does not' => ['', 'Saved']];
    }

    /** Some forms ask the clinic who ships the sample. Those that do not send no name. */
    #[DataProvider('shippers')]
    #[RunInSeparateProcess]
    public function testAClinicUserSavesTheShipperAndNeverClearsIt(string $posted, string $expected): void
    {
        LegacyAppHarness::db()->rawQuery(
            "UPDATE form_vl SET vl_focal_person = 'Saved', vl_focal_person_phone_number = 'Saved'"
        );
        $this->post('vl', self::vlSample(['vlFocalPerson' => $posted, 'vlFocalPersonPhoneNumber' => $posted]));

        $row = $this->row('SELECT vl_focal_person, vl_focal_person_phone_number FROM form_vl WHERE vl_sample_id = 40');
        self::assertSame([$expected, $expected], array_values($row));
    }

    /**
     * An integration account passes on results whatever its role is.
     *
     * @param array<string, string> $entries
     */
    #[DataProvider('labEntries')]
    #[RunInSeparateProcess]
    public function testAnIntegrationAccountStillSavesAResult(
        string $module,
        string $table,
        string $platform,
        array $entries
    ): void {
        LegacyAppHarness::db()->rawQuery("UPDATE user_details SET api_integration_account = 'yes'");
        $row = $this->postLabEntries($module, $table, $entries);
        self::assertSame($entries['isSampleRejected'], $row['is_sample_rejected']);
        self::assertSame('u', $row['tested_by']);
        self::assertSame($entries['vlResult'] ?? $entries['result'] ?? null, $row['result']);
        $status = $entries['isSampleRejected'] === 'yes' ? REJECTED : PENDING_APPROVAL;
        self::assertSame($status, (int) $row['result_status']);
    }

    /** @param array<string, string> $entries */
    #[DataProvider('labEntries')]
    #[RunInSeparateProcess]
    public function testALabUserStillSavesAResult(
        string $module,
        string $table,
        string $platform,
        array $entries
    ): void {
        LegacyAppHarness::db()->rawQuery("UPDATE roles SET access_type = 'testing-lab'");
        $row = $this->postLabEntries($module, $table, $entries);
        self::assertSame($entries['isSampleRejected'], $row['is_sample_rejected']);
        self::assertSame('u', $row['tested_by']);
        self::assertSame($entries['vlResult'] ?? $entries['result'] ?? null, $row['result']);
        $status = $entries['isSampleRejected'] === 'yes' ? REJECTED : PENDING_APPROVAL;
        self::assertSame($status, (int) $row['result_status']);
    }

    #[RunInSeparateProcess]
    public function testTheResponseConfirmsTheCapability(): void
    {
        $response = $this->post('vl', self::vlSample());

        self::assertSame(['supports' => ['request-form-fields']], $response['capabilities'] ?? null);
    }

    #[RunInSeparateProcess]
    public function testAVlPostSavesTheCountryFormFields(): void
    {
        $this->post('vl', self::vlSample([
            'cvNumber' => 'CV-77',
            'noOfPregnancyWeeks' => '14',
            'cd4Result' => '350',
            'cd4Date' => '2026-08-01',
            'activeTB' => 'no',
            'reasonForVLTestingOther' => 'Clinical suspicion',
            'confirmRecencyTestingLastVLDate' => '2026-07-15',
            'conservationTemperature' => '4',
        ]));

        $row = $this->row('SELECT * FROM form_vl WHERE vl_sample_id = 40');
        // The lab's CV number stands: a post only fills in a missing one.
        self::assertSame('CV-WEB', $row['cv_number']);
        self::assertSame(14, (int) $row['no_of_pregnancy_weeks']);
        self::assertSame('350', $row['last_cd4_result']);
        self::assertSame('2026-08-01', $row['last_cd4_date']);
        self::assertSame('no', $row['patient_has_active_tb']);
        self::assertSame('Clinical suspicion', $row['reason_for_vl_testing_other']);
        self::assertSame('2026-07-15', $row['last_vl_date_recency']);
        self::assertSame(4.0, (float) $row['plasma_conservation_temperature']);
    }

    #[RunInSeparateProcess]
    public function testAVlPostFillsInAMissingCvNumber(): void
    {
        LegacyAppHarness::db()->rawQuery('UPDATE form_vl SET cv_number = NULL WHERE vl_sample_id = 40');

        $this->post('vl', self::vlSample(['cvNumber' => 'CV-77']));

        self::assertSame('CV-77', $this->row('SELECT cv_number FROM form_vl WHERE vl_sample_id = 40')['cv_number']);
    }

    #[RunInSeparateProcess]
    public function testAVlFieldSentEmptyIsCleared(): void
    {
        $this->post('vl', self::vlSample([
            'cvNumber' => '', 'cd4Date' => '', 'noOfPregnancyWeeks' => 'twelve',
        ]));

        $row = $this->row('SELECT * FROM form_vl WHERE vl_sample_id = 40');
        self::assertNull($row['last_cd4_date']);
        // The CV number is the testing lab's code, kept like the lab assigned code.
        self::assertSame('CV-WEB', $row['cv_number']);
        // Neither 0, which is what MySQL makes of 'twelve' under an empty sql_mode,
        // nor cleared: the saved value stands.
        self::assertSame(20, (int) $row['no_of_pregnancy_weeks']);
    }

    /** @return array<string, array{string, array<string, string>, bool, ?string}> */
    public static function collectionLocations(): array
    {
        return [
            'corrected to no, location left out' => ['community', ['communitySample' => 'no'], true, null],
            'still a community sample' => ['community', ['communitySample' => 'yes'], true, 'community'],
            'no answer on the community sample' => ['community', [], true, 'community'],
            'another saved location stands' => ['facility', ['communitySample' => 'no'], true, 'facility'],
            'a sent location is saved as sent' => [
                'community',
                ['communitySample' => 'no', 'locationOfSampleCollection' => 'facility'],
                true,
                'facility',
            ],
            'a client that does not declare the fields' => [
                'community',
                ['communitySample' => 'no'],
                false,
                'community',
            ],
        ];
    }

    /** @param array<string, string> $posted */
    #[RunInSeparateProcess]
    #[DataProvider('collectionLocations')]
    public function testASampleCorrectedToNotCommunityLosesOnlyThatLocation(
        string $saved,
        array $posted,
        bool $declares,
        ?string $expected
    ): void {
        LegacyAppHarness::db()->rawQuery(
            'UPDATE form_vl SET location_of_sample_collection = ? WHERE vl_sample_id = 40',
            [$saved]
        );

        $this->post('vl', self::vlSample($posted), $declares);

        $row = $this->row('SELECT location_of_sample_collection FROM form_vl WHERE vl_sample_id = 40');
        self::assertSame($expected, $row['location_of_sample_collection']);
    }

    #[RunInSeparateProcess]
    public function testAnEidPostWithoutTheFieldsKeepsWhatTheWebFormSaved(): void
    {
        $this->post('eid', self::eidSample());

        $row = $this->row('SELECT * FROM form_eid WHERE eid_id = 50');
        self::assertSame('Dr Web', $row['clinician_name']);
        self::assertSame('2026-05-01', $row['pcr_1_test_date']);
        self::assertSame(2, (int) $row['no_of_exposed_children']);
    }

    #[RunInSeparateProcess]
    public function testAnEidPostSavesTheCountryFormFields(): void
    {
        $this->post('eid', self::eidSample([
            'clinicianName' => 'Dr Mbala',
            'labTestingPoint' => 'other',
            'labTestingPointOther' => 'Ward 4',
            'mothersSurname' => 'Ngono',
            'motherRegimen' => 'tdf-3tc-dtg',
            'modeOfDelivery' => 'vaginal',
            'pcr1TestDate' => '2026-06-10',
            'pcr1TestResult' => 'negative',
            'noOfExposedChildren' => '3',
            'infantOnPMTCTProphylaxis' => 'yes',
            'infantPhone' => '+237 0690 12 34 56',
            'motherArvProtocol' => 'TELE (TDF+TC+EFV)',
            'childWeight' => 3.5,
        ]));

        $row = $this->row('SELECT * FROM form_eid WHERE eid_id = 50');
        self::assertSame('Dr Mbala', $row['clinician_name']);
        self::assertSame('other', $row['lab_testing_point']);
        self::assertSame('Ward 4', $row['lab_testing_point_other']);
        self::assertSame('Ngono', $row['mother_surname']);
        // The stored spelling of a known regimen, as the web form resolves it.
        self::assertSame('TDF-3TC-DTG', $row['mother_regimen']);
        self::assertSame('vaginal', $row['mode_of_delivery']);
        self::assertSame('2026-06-10', $row['pcr_1_test_date']);
        self::assertSame('negative', $row['pcr_1_test_result']);
        self::assertSame(3, (int) $row['no_of_exposed_children']);
        self::assertSame('yes', $row['infant_on_pmtct_prophylaxis']);
        self::assertSame('+237 0690 12 34 56', $row['infant_phone']);
        self::assertSame('TELE (TDF+TC+EFV)', $row['mother_arv_protocol']);
        self::assertEqualsWithDelta(3.5, (float) $row['child_weight'], 0.0001);
    }

    #[RunInSeparateProcess]
    public function testAnUnknownMotherRegimenIsRegistered(): void
    {
        $this->post('eid', self::eidSample(['motherRegimen' => 'AZT-3TC-LPV/r']));

        $row = $this->row('SELECT mother_regimen FROM form_eid WHERE eid_id = 50');
        self::assertSame('AZT-3TC-LPV/r', $row['mother_regimen']);
        self::assertNotEmpty($this->row("SELECT art_id FROM r_vl_art_regimen WHERE art_code = 'AZT-3TC-LPV/r'"));
    }

    /** South Sudan's form holds the child's whole name in one field; the app posts two. */
    #[RunInSeparateProcess]
    public function testSouthSudanJoinsTheChildsNames(): void
    {
        LegacyAppHarness::db()->insert('global_config', ['name' => 'vl_form', 'value' => '1']);

        $this->post('eid', self::eidSample(['childName' => 'Deng', 'childSurName' => 'Garang']), declares: false);

        $row = $this->row('SELECT child_name, child_surname FROM form_eid WHERE eid_id = 50');
        self::assertSame('Deng Garang', $row['child_name']);
        self::assertNull($row['child_surname']);
    }

    /** Installs upgraded from before 5.2.2 hold child_name as VARCHAR(100). */
    #[RunInSeparateProcess]
    public function testAJoinedNameTooLongForTheColumnStaysInItsParts(): void
    {
        LegacyAppHarness::db()->insert('global_config', ['name' => 'vl_form', 'value' => '1']);
        LegacyAppHarness::db()->rawQuery('ALTER TABLE form_eid MODIFY child_name VARCHAR(20) NULL');

        $this->post('eid', self::eidSample([
            'childName' => 'Achol Nyibol', 'childSurName' => 'Deng Garang Mabior',
        ]), declares: false);

        $row = $this->row('SELECT child_name, child_surname FROM form_eid WHERE eid_id = 50');
        self::assertSame('Achol Nyibol', $row['child_name']);
        self::assertSame('Deng Garang Mabior', $row['child_surname']);
    }

    #[RunInSeparateProcess]
    public function testAnotherFormKeepsTheChildsSurnameApart(): void
    {
        $this->post('eid', self::eidSample(['childName' => 'Deng', 'childSurName' => 'Garang']), declares: false);

        $row = $this->row('SELECT child_name, child_surname FROM form_eid WHERE eid_id = 50');
        self::assertSame('Deng', $row['child_name']);
        self::assertSame('Garang', $row['child_surname']);
    }

    private static function clearFileCache(): void
    {
        $dir = CACHE_PATH . DIRECTORY_SEPARATOR . 'file_cache';
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
    }

    private const KEY = 'kkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkk';

    /** Saves the patient encrypted, as an edit page does. A null key leaves this instance without one. */
    private static function encryptSaved(string $table, string $idColumn, int $id, array $patient, ?string $key): array
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("DELETE FROM global_config WHERE name = 'key'");
        if ($key !== null) {
            $db->insert('global_config', ['display_name' => 'Key', 'name' => 'key', 'value' => base64_encode($key)]);
        }
        ContainerRegistry::get(FileCacheUtility::class)->clear();
        $saved = array_map(static fn(string $text): string => CommonService::encryptOrFail($text, self::KEY), $patient);
        $db->whereEq($idColumn, $id);
        $db->update($table, ['is_encrypted' => 'yes'] + $saved);
        return $saved;
    }

    /** Each sample has its own code, whoever the patient is: 'yes' is the value every server has. */
    #[RunInSeparateProcess]
    #[TestWith(['vl', 'form_vl', 'patientArtNo', 'patient_art_no'])]
    #[TestWith(['eid', 'form_eid', 'childId', 'child_id'])]
    public function testTwoSamplesOfOnePatientOnOneDayAreBothSaved(
        string $module,
        string $table,
        string $field,
        string $column
    ): void {
        $db = LegacyAppHarness::db();
        $db->insert('global_config', [
            'display_name' => 'Duplicates', 'name' => 'enable_duplicate_detection', 'value' => 'yes',
        ]);
        $sample = $module === 'vl' ? self::vlSample([$field => 'P-1']) : self::eidSample([$field => 'P-1']);

        $answer = $this->call("/api/v1.1/$module/save-request.php", ['appVersion' => '1.0', 'data' => [
            $sample, ['appSampleCode' => 'SECOND'] + $sample,
        ]]);

        self::assertSame(['success', 'success'], array_column($answer['data'], 'status'));
        self::assertCount(2, $db->rawQuery("SELECT 1 FROM $table WHERE $column = 'P-1'"));
        self::assertSame('no', $answer['summary']['isDuplicateCheckEnabled']);
    }

    #[RunInSeparateProcess]
    public function testAVlPostToAnEncryptedPatientIsSavedEncrypted(): void
    {
        self::encryptSaved('form_vl', 'vl_sample_id', 40, [
            'patient_art_no' => 'OLD-1', 'patient_first_name' => 'Old', 'patient_last_name' => 'Name',
        ], self::KEY);

        $this->post('vl', self::vlSample(['patientArtNo' => 'NEW-1', 'patientFirstName' => 'New Person']));

        $row = $this->row('SELECT * FROM form_vl WHERE vl_sample_id = 40');
        self::assertSame('yes', $row['is_encrypted']);
        self::assertStringNotContainsString('NEW-1', json_encode($row));
        self::assertStringNotContainsString('New Person', json_encode($row));
        self::assertSame('NEW-1', CommonService::decrypt($row['patient_art_no'], self::KEY));
        self::assertSame('New Person', CommonService::decrypt($row['patient_first_name'], self::KEY));
        self::assertNull($row['patient_last_name']);
    }

    /** The API sends the encrypted text out as saved, and joins the names of a post into one. */
    #[RunInSeparateProcess]
    public function testAVlPostOfTheEncryptedTextKeepsThePatient(): void
    {
        $saved = self::encryptSaved('form_vl', 'vl_sample_id', 40, [
            'patient_art_no' => 'OLD-1', 'patient_first_name' => 'Old', 'patient_last_name' => 'Name',
        ], self::KEY);

        $this->post('vl', self::vlSample([
            'patientArtNo' => $saved['patient_art_no'],
            'patientFirstName' => $saved['patient_first_name'],
            'patientLastName' => $saved['patient_last_name'],
            'patientPhoneNumber' => '555',
        ]));

        $row = $this->row('SELECT * FROM form_vl WHERE vl_sample_id = 40');
        self::assertSame($saved['patient_art_no'], $row['patient_art_no']);
        // The API keeps the whole name in one column.
        self::assertSame('Old Name', CommonService::decrypt($row['patient_first_name'], self::KEY));
        self::assertNull($row['patient_last_name']);
        self::assertSame('yes', $row['is_encrypted']);
        self::assertSame('555', $row['patient_mobile_number']);
    }

    #[RunInSeparateProcess]
    public function testAChangedNameIsSavedBesideAnEncryptedOne(): void
    {
        $saved = self::encryptSaved('form_vl', 'vl_sample_id', 40, [
            'patient_art_no' => 'OLD-1', 'patient_first_name' => 'Old', 'patient_last_name' => 'Name',
        ], self::KEY);

        $this->post('vl', self::vlSample([
            'patientArtNo' => $saved['patient_art_no'],
            'patientFirstName' => 'New', 'patientLastName' => $saved['patient_last_name'],
        ]));

        $row = $this->row('SELECT * FROM form_vl WHERE vl_sample_id = 40');
        self::assertSame('New Name', CommonService::decrypt($row['patient_first_name'], self::KEY));
    }

    /** The API blanks the last name of every VL post, because it joins the names. */
    #[RunInSeparateProcess]
    public function testWithoutAKeyAVlPostErasesNoEncryptedName(): void
    {
        $saved = self::encryptSaved('form_vl', 'vl_sample_id', 40, [
            'patient_art_no' => 'OLD-1', 'patient_first_name' => 'Old', 'patient_last_name' => 'Name',
        ], null);

        $this->post('vl', self::vlSample(['patientArtNo' => 'NEW-1', 'patientFirstName' => 'New']));

        $row = $this->row('SELECT * FROM form_vl WHERE vl_sample_id = 40');
        self::assertEquals($saved, array_intersect_key($row, $saved));
    }

    #[RunInSeparateProcess]
    public function testAnEidPostToAnEncryptedChildIsSavedEncrypted(): void
    {
        $saved = self::encryptSaved('form_eid', 'eid_id', 50, [
            'child_id' => 'C-1', 'mother_id' => 'M-1', 'mother_name' => 'Old Mother',
        ], self::KEY);

        $this->post('eid', self::eidSample([
            'childId' => $saved['child_id'], 'mothersId' => 'M-2', 'mothersName' => '',
        ]));

        $row = $this->row('SELECT * FROM form_eid WHERE eid_id = 50');
        self::assertSame($saved['child_id'], $row['child_id']);
        self::assertSame('M-2', CommonService::decrypt($row['mother_id'], self::KEY));
        self::assertNull($row['mother_name']);
    }

    #[RunInSeparateProcess]
    public function testAPatientSavedAsPlainTextIsUpdatedAsPlainText(): void
    {
        $this->post('vl', self::vlSample(['patientArtNo' => 'NEW-1', 'patientFirstName' => 'New Person']));

        $row = $this->row('SELECT * FROM form_vl WHERE vl_sample_id = 40');
        self::assertSame('NEW-1', $row['patient_art_no']);
        self::assertSame('New Person', $row['patient_first_name']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function savingEndpoints(): iterable
    {
        yield 'vl' => ['vl', 'form_vl'];
        yield 'eid' => ['eid', 'form_eid'];
        yield 'covid-19' => ['covid-19', 'form_covid19'];
        yield 'tb' => ['tb', 'form_tb'];
        yield 'custom tests' => ['generic-tests', 'form_generic'];
    }

    #[DataProvider('savingEndpoints')]
    #[RunInSeparateProcess]
    public function testEveryEndpointKeepsAnEncryptedPatientEncrypted(string $module, string $table): void
    {
        $code = (string) file_get_contents(ROOT_PATH . "/app/api/v1.1/$module/save-request.php");
        $call = strrpos($code, "->keepPatientEncrypted(");
        self::assertNotFalse($call);
        self::assertStringContainsString("\$storedSample, '$table')", substr($code, $call, 120));
        self::assertLessThan(strrpos($code, '$db->update('), $call);


        $general = ContainerRegistry::get(CommonService::class);
        $columns = PatientKeyService::ENCRYPTED[$table][1];
        $encrypted = CommonService::encryptOrFail('Saved', self::KEY);
        $saved = ['is_encrypted' => 'yes'] + array_fill_keys($columns, $encrypted);
        $posted = array_fill_keys($columns, 'Posted') + ['patient_gender' => 'male'];

        // Without a key nothing can be encrypted: the saved text stays, and the rest is saved.
        LegacyAppHarness::db()->rawQuery("DELETE FROM global_config WHERE name = 'key'");
        ContainerRegistry::get(FileCacheUtility::class)->clear();
        self::assertSame(['patient_gender' => 'male'], $general->keepPatientEncrypted($posted, $saved, $table));
        // A lab without a key keeps plain text under the mark: it goes on doing so.
        $plain = ['is_encrypted' => 'yes'] + array_fill_keys($columns, 'Saved');
        self::assertSame($posted, $general->keepPatientEncrypted($posted, $plain, $table));
    }
}
