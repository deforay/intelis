<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\PENDING_APPROVAL;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;

/**
 * The COVID-19, TB and Custom Tests save-request endpoints keep results in rows of
 * their own beside the sample. A user of a collection-site role records requests
 * only, so a post from one changes neither those rows nor the lab's columns.
 * ApiRequestFormFieldsTest covers VL and EID.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ApiClinicUserSavesNoTestsTest extends TestCase
{
    private const DATABASE = 'intelis_api_clinic_saves_no_tests';
    private const TOKEN = 'clinic-app-token';

    /** @var array<string, mixed> what the endpoint answered for the sample */
    private array $answer = [];

    protected function setUp(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        require_once ROOT_PATH . '/app/system/version.php';
        $_SERVER['HTTP_HOST'] ??= 'localhost';
        $_SERVER['REQUEST_URI'] ??= '/api/v1.1/tb/save-request.php';

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'roles', 'user_details', 'facility_details',
            'user_facility_map', 'form_covid19', 'covid19_tests', 'covid19_patient_symptoms',
            'covid19_reasons_for_testing', 'covid19_patient_comorbidities', 'form_tb', 'tb_tests',
            'form_generic', 'generic_test_results', 'activity_log', 'audit_log', 'test_result_attempts',
            'r_sample_status', 'track_api_requests', 'geographical_divisions', 'batch_details',
            'r_funding_sources', 'r_implementation_partners', 'r_countries', 'queue_sample_code_generation',
            'sequence_counter',
        ]);
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'test-instance']);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        $db->insert('roles', [
            'role_id' => 2, 'role_name' => 'Clinic', 'role_code' => 'clinic', 'access_type' => 'collection-site',
        ]);
        foreach ([5 => 2, 1 => 1] as $facilityId => $type) {
            $db->insert('facility_details', [
                'facility_id' => $facilityId, 'facility_name' => "Facility $facilityId",
                'facility_type' => $type, 'status' => 'active',
            ]);
        }
        $db->insert('user_details', [
            'user_id' => 'clinic-user', 'user_name' => 'Clinic User', 'login_id' => 'clinic',
            'api_token' => self::TOKEN, 'status' => 'active', 'role_id' => 2,
        ]);
        $keys = ['form_covid19' => 'covid19_id', 'form_tb' => 'tb_id', 'form_generic' => 'sample_id'];
        foreach ($keys as $table => $id) {
            $db->insert($table, [
                $id => 40, 'unique_id' => "u-$table", 'app_sample_code' => 'APP-1', 'sample_code' => 'S-1',
                'vlsm_instance_id' => 'test-instance', 'lab_id' => 5, 'facility_id' => 1,
                'sample_collection_date' => '2026-09-20 09:00:00', 'result_status' => RECEIVED_AT_TESTING_LAB,
                'patient_id' => 'P-1', 'locked' => 'no', 'request_created_by' => 'clinic-user',
                'sample_tested_datetime' => '2026-09-22 10:00:00',
            ]);
        }
        $db->insert('covid19_tests', [
            'covid19_id' => 40, 'test_name' => 'PCR', 'result' => 'lab', 'sample_tested_datetime' => '2026-09-22',
        ]);
        $db->insert('tb_tests', ['tb_id' => 40, 'actual_no' => '1', 'test_result' => 'lab']);
        $db->insert('generic_test_results', ['generic_id' => 40, 'test_name' => 'PCR', 'result' => 'lab']);
    }

    protected function tearDown(): void
    {
        if (getenv('INTELIS_TEST_DB_HOST') && getenv('INTELIS_TEST_DB_USER')) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return iterable<string, array{string, string, string, string, array<string, mixed>}> */
    public static function labEntries(): iterable
    {
        $covid = ['c19Tests' => [[
            'testName' => 'PCR', 'testResult' => 'clinic', 'testDate' => '2026-09-23', 'testingPlatform' => 'X',
        ]]];
        $tb = ['testResults' => [['actualNo' => '1', 'testResult' => 'clinic']], 'xpertMtbResult' => 'clinic'];
        $custom = [
            'testName' => ['t' => ['PCR']], 'testResult' => ['t' => ['clinic']], 'finalResult' => ['t' => 'clinic'],
        ];
        $tables = [
            'covid-19' => ['form_covid19', 'covid19_tests', 'result', $covid],
            'tb' => ['form_tb', 'tb_tests', 'test_result', $tb],
            'generic-tests' => ['form_generic', 'generic_test_results', 'result', $custom],
        ];
        foreach ($tables as $module => $case) {
            yield "$module result" => [$module, ...array_slice($case, 0, 3), $case[3] + [
                'isSampleRejected' => 'no', 'result' => 'clinic',
            ]];
            yield "$module rejection" => [$module, ...array_slice($case, 0, 3), ['isSampleRejected' => 'yes']];
        }
    }

    /**
     * @param array<string, mixed> $entries
     * @return array<string, mixed> the saved sample
     */
    private function post(string $module, string $table, array $entries): array
    {
        $payload = ['appVersion' => '3.0.0', 'capabilities' => ['supports' => ['result-version']]];
        $sample = $entries + [
            'appSampleCode' => 'APP-1', 'labId' => '5', 'facilityId' => '1', 'patientId' => 'P-2',
            'sampleCollectionDate' => '2026-09-20 09:00:00', 'specimenType' => '3',
            'testedBy' => 'u', 'approvedBy' => 'u', 'rejectionDate' => '2026-09-22', 'sampleRejectionReason' => 1,
            // A date of the lab that would refuse the sample of a lab user.
            'sampleReceivedDate' => date('Y-m-d H:i:s', strtotime('+3 days')),
        ];
        $body = json_encode($payload + ['data' => [$sample]], JSON_THROW_ON_ERROR);
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', "/api/v1.1/$module/save-request.php")
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Authorization', 'Bearer ' . self::TOKEN)
            ->withBody((new StreamFactory())->createStream($body));
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $response = json_decode((string) $handler->handle($request)->getBody(), true);
        self::assertSame('success', $response['data'][0]['status'] ?? null, (string) json_encode($response));
        $this->answer = $response['data'][0];

        return LegacyAppHarness::db()->rawQueryOne(
            "SELECT * FROM $table WHERE app_sample_code = ?",
            [$sample['appSampleCode']]
        );
    }

    /** @return list<string> */
    private static function results(string $testTable, string $column): array
    {
        return array_column(LegacyAppHarness::db()->rawQuery("SELECT $column FROM $testTable") ?: [], $column);
    }

    /** @param array<string, mixed> $entries */
    #[DataProvider('labEntries')]
    #[RunInSeparateProcess]
    public function testAClinicUserLeavesTheLabsTestsAndDecisionAlone(
        string $module,
        string $table,
        string $testTable,
        string $column,
        array $entries
    ): void {
        $row = $this->post($module, $table, $entries);

        self::assertSame(['lab'], self::results($testTable, $column));
        foreach (['result', 'is_sample_rejected', 'tested_by', 'result_approved_by', 'rejection_on'] as $labColumn) {
            self::assertNull($row[$labColumn], $labColumn);
        }
        self::assertSame('2026-09-22 10:00:00', $row['sample_tested_datetime']);
        self::assertSame(RECEIVED_AT_TESTING_LAB, (int) $row['result_status']);
        // The version is made from the result, so it is held back with it.
        self::assertSame([null, false], [$this->answer['resultVersion'], isset($this->answer['resultKept'])]);
        // The request itself is saved.
        self::assertSame(['P-2', '3'], [$row['patient_id'], (string) $row['specimen_type']]);
    }

    /** A clinic corrects a request while the lab's result awaits approval. */
    #[RunInSeparateProcess]
    public function testAnUnapprovedResultLeavesNoTraceInTheAnswer(): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE form_tb SET result = 'lab', result_status = " . PENDING_APPROVAL);
        $row = $this->post('tb', 'form_tb', ['result' => 'clinic']);

        self::assertSame(['lab', PENDING_APPROVAL], [$row['result'], (int) $row['result_status']]);
        self::assertNull($this->answer['resultVersion']);
        self::assertArrayNotHasKey('resultKept', $this->answer);
    }

    /** @param array<string, mixed> $entries */
    #[DataProvider('labEntries')]
    #[RunInSeparateProcess]
    public function testANewRequestOfAClinicUserHasNoDecision(
        string $module,
        string $table,
        string $testTable,
        string $column,
        array $entries
    ): void {
        $row = $this->post($module, $table, ['appSampleCode' => 'NEW-1'] + $entries);

        self::assertSame(['lab'], self::results($testTable, $column));
        self::assertSame([null, null], [$row['result'], $row['is_sample_rejected']]);
        self::assertSame([RECEIVED_AT_CLINIC, 5], [(int) $row['result_status'], (int) $row['lab_id']]);
    }

    /** @param array<string, mixed> $entries */
    #[DataProvider('labEntries')]
    #[RunInSeparateProcess]
    public function testAnIntegrationAccountStillSavesItsResults(
        string $module,
        string $table,
        string $testTable,
        string $column,
        array $entries
    ): void {
        LegacyAppHarness::db()->rawQuery("UPDATE user_details SET api_integration_account = 'yes'");
        $row = $this->post($module, $table, ['sampleReceivedDate' => '2026-09-21 08:00:00'] + $entries);

        self::assertSame($entries['isSampleRejected'], $row['is_sample_rejected']);
        self::assertSame('u', $row['tested_by']);
        self::assertIsString($this->answer['resultVersion']);
        if ($entries['isSampleRejected'] === 'no') {
            self::assertSame('clinic', $row['result']);
            self::assertContains('clinic', self::results($testTable, $column));
        }
    }
}
