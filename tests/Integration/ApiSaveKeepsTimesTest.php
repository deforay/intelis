<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use mysqli;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;

/**
 * The time of a posted date and time is saved, not only its day
 * (api/v1.1/eid, tb and generic-tests/save-request.php).
 *
 * The endpoints left the time out before saving to a datetime column, so a
 * review at 14:01 was saved as 00:00.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ApiSaveKeepsTimesTest extends TestCase
{
    private const DATABASE = 'intelis_api_save_keeps_times_test';
    private const TOKEN = 'client-app-token';

    /** Posted field => the datetime column it is saved in. */
    private const LAB_DATES = [
        'sampleReceivedDate' => 'sample_received_at_lab_datetime',
        'sampleTestedDateTime' => 'sample_tested_datetime',
        'sampleDispatchedOn' => 'sample_dispatched_datetime',
        'resultDispatchedOn' => 'result_dispatched_datetime',
        'reviewedOn' => 'result_reviewed_datetime',
        'approvedOn' => 'result_approved_datetime',
        'revisedOn' => 'revised_on',
    ];
    private const HUB_DATE = ['sampleReceivedHubDate' => 'sample_received_at_hub_datetime'];

    private string $database;

    protected function setUp(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        require_once ROOT_PATH . '/app/system/version.php';
        $_SERVER['HTTP_HOST'] ??= 'localhost';
        $_SERVER['REQUEST_URI'] ??= '/api/v1.1/eid/save-request.php';

        $this->database = TestRun::database(self::DATABASE);
        $db = LegacyAppHarness::boot($this->database, [
            's_vlsm_instance', 'system_config', 'global_config', 'roles', 'user_details', 'facility_details',
            'user_facility_map', 'form_eid', 'form_tb', 'tb_tests', 'form_generic', 'generic_test_results',
            'activity_log', 'audit_log', 'test_result_attempts', 'r_sample_status', 'track_api_requests',
            'geographical_divisions', 'r_funding_sources', 'r_implementation_partners',
        ]);
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'test-instance']);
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
            'user_id' => 'client-user', 'user_name' => 'Client User', 'login_id' => 'client',
            'api_token' => self::TOKEN, 'status' => 'active', 'role_id' => 2,
            // Passes on the results of another system, which a clinic user may not.
            'api_integration_account' => 'yes',
        ]);
        $sample = [
            'unique_id' => 'u-1', 'app_sample_code' => 'APP-1', 'sample_code' => 'S-1',
            'vlsm_instance_id' => 'test-instance', 'lab_id' => 5, 'facility_id' => 1,
            'sample_collection_date' => '2021-09-20 09:00:00', 'result_status' => RECEIVED_AT_CLINIC,
            'locked' => 'no', 'request_created_by' => 'client-user',
        ];
        $db->insert('form_eid', ['eid_id' => 1] + $sample);
        $db->insert('form_tb', ['tb_id' => 1] + $sample);
        $db->insert('form_generic', ['sample_id' => 1, 'test_type' => 3] + $sample);
    }

    protected function tearDown(): void
    {
        if (getenv('INTELIS_TEST_DB_HOST') && getenv('INTELIS_TEST_DB_USER')) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @param array<string, mixed> $fields */
    private function post(string $module, array $fields): void
    {
        $path = "/api/v1.1/$module/save-request.php";
        $_SERVER['REQUEST_URI'] = $path;
        $body = json_encode(['appVersion' => '1.5.1', 'data' => [$fields + [
            'appSampleCode' => 'APP-1',
            'labId' => '5',
            'facilityId' => '1',
            'sampleCollectionDate' => '2021-09-20 09:00:00',
            'instanceId' => 'test-instance',
            'testType' => 3,
            'testTypeForm' => [],
            'isSampleRejected' => 'no',
        ]]], JSON_THROW_ON_ERROR);
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', $path)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Authorization', 'Bearer ' . self::TOKEN)
            ->withBody((new StreamFactory())->createStream($body));
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $answer = (string) $handler->handle($request)->getBody();
        $response = json_decode($answer, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('success', $response['data'][0]['status'] ?? null, $answer);
    }

    /**
     * Read on a connection of its own, so only what was committed is seen.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql): array
    {
        $mysqli = new mysqli(
            (string) getenv('INTELIS_TEST_DB_HOST'),
            (string) getenv('INTELIS_TEST_DB_USER'),
            (string) (getenv('INTELIS_TEST_DB_PASS') ?: ''),
            $this->database,
            (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306)
        );
        $rows = $mysqli->query($sql)->fetch_all(MYSQLI_ASSOC);
        $mysqli->close();
        return $rows;
    }

    /** @return array<string, array{string, string, array<string, string>}> */
    public static function modules(): array
    {
        return [
            'EID' => ['eid', 'form_eid', self::LAB_DATES],
            'TB' => ['tb', 'form_tb', self::LAB_DATES + self::HUB_DATE],
            'Custom Tests' => ['generic-tests', 'form_generic', self::LAB_DATES + self::HUB_DATE],
        ];
    }

    /** @param array<string, string> $dates */
    #[DataProvider('modules')]
    #[RunInSeparateProcess]
    public function testThePostedTimeIsSaved(string $module, string $table, array $dates): void
    {
        // Another minute for each field, so that one saved in the column of another is noticed
        $posted = $expected = [];
        foreach (array_keys($dates) as $i => $field) {
            $posted[$field] = sprintf('23-Sep-2021 14:%02d', $i + 1);
            $expected[$dates[$field]] = sprintf('2021-09-23 14:%02d:00', $i + 1);
        }
        $this->post($module, $posted);

        self::assertSame(
            $expected,
            $this->rows('SELECT ' . implode(', ', $dates) . " FROM $table")[0]
        );
    }

    /** @param array<string, string> $dates */
    #[DataProvider('modules')]
    #[RunInSeparateProcess]
    public function testADateWithoutATimeIsSavedAsMidnight(string $module, string $table, array $dates): void
    {
        $this->post($module, array_fill_keys(array_keys($dates), '23-Sep-2021'));

        self::assertSame(
            array_fill_keys(array_values($dates), '2021-09-23 00:00:00'),
            $this->rows('SELECT ' . implode(', ', $dates) . " FROM $table")[0]
        );
    }

    /** @return array<string, mixed> */
    private static function customTest(string $testedOn): array
    {
        return [
            'testName' => [['ELISA']],
            'testDate' => [[$testedOn]],
            'testResult' => [['reactive']],
            'finalResult' => ['reactive'],
        ];
    }

    #[RunInSeparateProcess]
    public function testTheTimeOfACustomTestIsSaved(): void
    {
        $this->post('generic-tests', self::customTest('23-Sep-2021 14:01'));

        self::assertSame(
            [['sample_tested_datetime' => '2021-09-23 14:01:00']],
            $this->rows('SELECT sample_tested_datetime FROM generic_test_results')
        );
    }

    #[RunInSeparateProcess]
    public function testTheTimeOfACustomTestWithSubTestsIsSaved(): void
    {
        $this->post('generic-tests', [
            'subTestResult' => ['HIV'],
            'resultType' => ['HIV' => 'qualitative'],
            'testName' => ['HIV' => ['ELISA']],
            'testDate' => ['HIV' => ['23-Sep-2021 14:01']],
            'testResult' => ['HIV' => ['reactive']],
            'testResultUnit' => ['HIV' => [null]],
            'finalResult' => ['HIV' => 'reactive'],
            'finalTestResultUnit' => ['HIV' => null],
            'resultInterpretation' => ['HIV' => null],
        ]);

        self::assertSame(
            [['sample_tested_datetime' => '2021-09-23 14:01:00']],
            $this->rows('SELECT sample_tested_datetime FROM generic_test_results')
        );
    }

    private function saveCustomTest(string $testedOn): void
    {
        LegacyAppHarness::db()->insert('generic_test_results', [
            'generic_id' => 1, 'facility_id' => 5, 'test_name' => 'ELISA',
            'sample_tested_datetime' => $testedOn, 'result' => 'reactive', 'final_result' => 'reactive',
        ]);
    }

    /** @return array<string, array{list<string>, string, list<string>}> */
    public static function reposts(): array
    {
        return [
            // Saved before the API kept the time: the test gets it now.
            'saved without a time' => [['2021-09-23 00:00:00'], '23-Sep-2021 14:01', ['2021-09-23 14:01:00']],
            'posted without a time' => [['2021-09-23 14:01:00'], '23-Sep-2021', ['2021-09-23 14:01:00']],
            'neither has a time' => [['2021-09-23 00:00:00'], '23-Sep-2021', ['2021-09-23 00:00:00']],
            // The web form saves the time without its seconds.
            'other seconds' => [['2021-09-23 14:01:00'], '23-Sep-2021 14:01:37', ['2021-09-23 14:01:00']],
            // The test with the posted time is the match, not the one without a time.
            'both saved' => [
                ['2021-09-23 00:00:00', '2021-09-23 14:01:00'],
                '23-Sep-2021 14:01',
                ['2021-09-23 00:00:00', '2021-09-23 14:01:00'],
            ],
            // Two runs of a test at different times are two tests.
            'another time' => [
                ['2021-09-23 09:30:00'],
                '23-Sep-2021 14:01',
                ['2021-09-23 09:30:00', '2021-09-23 14:01:00'],
            ],
            'another day' => [
                ['2021-09-22 00:00:00'],
                '23-Sep-2021 14:01',
                ['2021-09-22 00:00:00', '2021-09-23 14:01:00'],
            ],
        ];
    }

    /**
     * @param list<string> $saved
     * @param list<string> $expected
     */
    #[DataProvider('reposts')]
    #[RunInSeparateProcess]
    public function testARepostedCustomTestIsMatchedByItsTime(array $saved, string $posted, array $expected): void
    {
        array_map($this->saveCustomTest(...), $saved);

        $this->post('generic-tests', self::customTest($posted));

        self::assertSame($expected, array_column($this->rows(
            'SELECT sample_tested_datetime FROM generic_test_results ORDER BY sample_tested_datetime'
        ), 'sample_tested_datetime'));
    }
}
