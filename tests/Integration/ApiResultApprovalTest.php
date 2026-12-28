<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\ApiResultApproval;
use App\Services\CommonService;
use App\Utilities\FileCacheUtility;
use App\Utilities\SavedResultGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\PENDING_APPROVAL;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;

/**
 * A user who may approve on the web may approve from the app: a post that names its own sender under
 * Approved By (api/v1.1/{vl,eid}/save-request.php).
 *
 * LegacyRequestHandler runs a page once per process, so every test runs in its own process.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ApiResultApprovalTest extends TestCase
{
    private const DATABASE = 'intelis_api_result_approval_test';
    private const TOKEN = 'lab-app-token';
    private const TESTS = [
        'vl' => ['form_vl', 'vl_sample_id', 'vlResult', 'approvedOnDateTime', '1500'],
        'eid' => ['form_eid', 'eid_id', 'result', 'approvedOn', 'positive'],
    ];
    private const PAGES = [
        'vl' => '/vl/results/vl-result-approval.php',
        'eid' => '/eid/results/eid-result-status.php',
    ];

    protected function setUp(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        require_once ROOT_PATH . '/app/system/version.php';
        $_SERVER['HTTP_HOST'] ??= 'localhost';

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'roles', 'user_details', 'facility_details',
            'geographical_divisions', 'r_sample_status', 'user_facility_map', 'r_vl_art_regimen',
            'batch_details', 'r_vl_test_reasons', 'r_vl_sample_type', 'r_vl_sample_rejection_reasons',
            'r_eid_test_reasons', 'r_eid_sample_type', 'r_eid_sample_rejection_reasons',
            'r_funding_sources', 'r_implementation_partners', 'privileges', 'roles_privileges_map', 'resources',
            'form_vl', 'form_eid', 'activity_log', 'audit_log', 'test_result_attempts', 'track_api_requests',
            'queue_sample_code_generation', 'sequence_counter',
        ]);
        // Global config is file-cached across processes.
        ContainerRegistry::get(FileCacheUtility::class)->clear();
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
            'role_id' => 4, 'role_name' => 'Laboratory', 'role_code' => 'lab', 'access_type' => 'testing-lab',
        ]);
        foreach (self::PAGES as $test => $page) {
            $id = $test === 'vl' ? 31 : 84;
            $db->insert('resources', ['resource_id' => "$test-results", 'module' => $test, 'display_name' => $test]);
            $db->insert('privileges', [
                'privilege_id' => $id, 'resource_id' => "$test-results",
                'privilege_name' => $page, 'display_name' => 'Manage Result Status',
            ]);
            $db->insert('roles_privileges_map', ['role_id' => 4, 'privilege_id' => $id]);
        }
        $db->insert('facility_details', [
            'facility_id' => 5, 'facility_name' => 'Lab Five', 'facility_type' => 2, 'status' => 'active',
        ]);
        $db->insert('facility_details', [
            'facility_id' => 1, 'facility_name' => 'Clinic One', 'facility_type' => 1, 'status' => 'active',
        ]);
        $db->insert('user_details', [
            'user_id' => 'approver', 'user_name' => 'Approver', 'login_id' => 'approver', 'testing_lab_id' => 5,
            'api_token' => self::TOKEN, 'status' => 'active', 'role_id' => 4, 'api_integration_account' => 'no',
        ]);
        $db->insert('user_details', [
            'user_id' => 'colleague', 'user_name' => 'Colleague', 'login_id' => 'colleague', 'testing_lab_id' => 5,
            'status' => 'active', 'role_id' => 4, 'api_integration_account' => 'no',
        ]);
        foreach (self::TESTS as $test => [$table, $key]) {
            $db->insert($table, [
                $key => 40, 'unique_id' => "$test-u-1", 'app_sample_code' => 'APP-1', 'sample_code' => "$test-1",
                'lab_id' => 5, 'facility_id' => 1, 'sample_collection_date' => '2026-09-20 09:00:00',
                'result_status' => RECEIVED_AT_TESTING_LAB, 'locked' => 'no', 'request_created_by' => 'colleague',
            ]);
        }
    }

    protected function tearDown(): void
    {
        if (getenv('INTELIS_TEST_DB_HOST') && getenv('INTELIS_TEST_DB_USER')) {
            LegacyAppHarness::shutdown();
        }
    }

    /** The saved sample after a post of a result, approved by its sender unless $extra says otherwise. */
    private function saved(string $test, array $extra = [], ?array $again = null): array
    {
        [$table, $key, $resultField, $dateField, $result] = self::TESTS[$test];
        $sample = $extra + [
            'appSampleCode' => 'APP-1', 'labId' => '5', 'facilityId' => '1',
            'sampleCollectionDate' => '2026-09-20 09:00:00', 'isSampleRejected' => 'no',
            $resultField => $result, 'approvedBy' => 'approver', $dateField => '2026-09-22 10:30:00',
        ];
        $path = "/api/v1.1/$test/save-request.php";
        $_SERVER['REQUEST_URI'] = $path;
        $body = [
            'appVersion' => '3.0.0', 'data' => $again === null ? [$sample] : [$sample, $again + $sample],
            'capabilities' => ['supports' => [SavedResultGuard::RESULT_VERSION]],
        ];
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', $path)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Authorization', 'Bearer ' . self::TOKEN)
            ->withBody((new StreamFactory())->createStream(json_encode($body, JSON_THROW_ON_ERROR)));
        $answer = json_decode($this->load($request, ROOT_PATH . "/app$path"), true);
        self::assertSame($again === null ? 'success' : 'partial', $answer['status'] ?? null, json_encode($answer));

        return LegacyAppHarness::db()->rawQueryOne("SELECT * FROM $table WHERE $key = 40");
    }

    /** The handler loads a page once per process, so a second post loads it here. */
    private function load(ServerRequestInterface $request, string $page): string
    {
        if (!in_array(realpath($page), get_included_files(), true)) {
            $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
            return (string) $handler->handle($request)->getBody();
        }
        AppRegistry::set('request', $request);
        ob_start();
        (static function () use ($page): void {
            require $page;
        })();
        return (string) ob_get_clean();
    }

    /** The lab's result waits, as entered by a colleague. Returns its version. */
    private function resultWaits(string $test): string
    {
        [$table, $key, , , $result] = self::TESTS[$test];
        $db = LegacyAppHarness::db();
        $db->rawQuery(
            "UPDATE $table SET result = ?, result_status = ?, is_sample_rejected = 'no', tested_by = 'colleague',
                result_approved_by = 'colleague' WHERE $key = 40",
            [$result, PENDING_APPROVAL]
        );

        return (string) SavedResultGuard::currentVersion($db, $test, 40);
    }

    #[RunInSeparateProcess]
    #[TestWith(['vl'])]
    #[TestWith(['eid'])]
    public function testAnApproverWhoNamesThemselvesApprovesAsTheyEnterTheResult(string $test): void
    {
        $row = $this->saved($test);

        self::assertSame(ACCEPTED, (int) $row['result_status']);
        self::assertSame('approver', $row['result_approved_by']);
        self::assertSame('2026-09-22 10:30:00', $row['result_approved_datetime']);
        self::assertSame(0, (int) $row['data_sync']);
    }

    #[RunInSeparateProcess]
    #[TestWith(['vl'])]
    #[TestWith(['eid'])]
    public function testAnApproverApprovesAResultThatWaits(string $test): void
    {
        $row = $this->saved($test, ['resultVersion' => $this->resultWaits($test)]);

        self::assertSame(ACCEPTED, (int) $row['result_status']);
        self::assertSame('approver', $row['result_approved_by']);
        self::assertSame('colleague', $row['tested_by']);
        self::assertSame(self::TESTS[$test][4], $row['result']);
    }

    #[RunInSeparateProcess]
    #[TestWith(['vl', "result = 'since'", 'result', 'since'])]
    #[TestWith(['eid', "result = 'since'", 'result', 'since'])]
    #[TestWith(['vl', "tested_by = 'since'", 'tested_by', 'since'])]
    #[TestWith(['eid', "tested_by = 'since'", 'tested_by', 'since'])]
    public function testAnApprovalOfAnOlderResultWaits(
        string $test,
        string $change,
        string $column,
        string $value
    ): void {
        $version = $this->resultWaits($test);
        [$table, $key] = self::TESTS[$test];
        LegacyAppHarness::db()->rawQuery("UPDATE $table SET $change WHERE $key = 40");

        $row = $this->saved($test, ['resultVersion' => $version]);

        self::assertSame(PENDING_APPROVAL, (int) $row['result_status']);
        self::assertSame($value, $row[$column]);
        self::assertSame('colleague', $row['result_approved_by']);
    }

    #[RunInSeparateProcess]
    #[DataProvider('postsThatWait')]
    public function testTheResultWaits(string $test, array $posted, ?string $change = null): void
    {
        if ($change !== null) {
            LegacyAppHarness::db()->rawQuery($change);
        }

        self::assertSame(PENDING_APPROVAL, (int) $this->saved($test, $posted)['result_status']);
    }

    /** @return iterable<string, array{0: string, 1: array<string, mixed>, 2?: string}> */
    public static function postsThatWait(): iterable
    {
        $user = 'UPDATE user_details SET %s WHERE user_id = "approver"';
        foreach (['vl' => 31, 'eid' => 84] as $test => $privilege) {
            yield "$test, another approver" => [$test, ['approvedBy' => 'colleague']];
            yield "$test, no approver" => [$test, ['approvedBy' => '']];
            yield "$test, entered by a colleague" => [$test, ['createdBy' => 'colleague']];
            yield "$test, no right to approve this test" => [
                $test, [], "DELETE FROM roles_privileges_map WHERE privilege_id = $privilege",
            ];
            yield "$test, an integration account" => [$test, [], sprintf($user, 'api_integration_account = "yes"')];
            yield "$test, a user of another lab" => [$test, [], sprintf($user, 'testing_lab_id = 6')];
            yield "$test, a user without a lab" => [$test, [], sprintf($user, 'testing_lab_id = NULL')];
        }
    }

    /** Such a post saves the request only, whoever it names. */
    #[RunInSeparateProcess]
    #[TestWith(['vl'])]
    #[TestWith(['eid'])]
    public function testACorrectionOfTheRequestApprovesNothing(string $test): void
    {
        $row = $this->saved($test, [
            'resultVersion' => $this->resultWaits($test), self::TESTS[$test][2] => '', 'isSampleRejected' => '',
        ]);

        self::assertSame(PENDING_APPROVAL, (int) $row['result_status']);
        self::assertSame('colleague', $row['result_approved_by']);
    }

    #[RunInSeparateProcess]
    #[TestWith(['vl', '5', ACCEPTED])]
    #[TestWith(['vl', '6', PENDING_APPROVAL])]
    #[TestWith(['eid', '6', PENDING_APPROVAL])]
    public function testAServerOfOneLabApprovesTheSamplesOfThatLab(string $test, string $lab, int $status): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE system_config SET value = 'vluser' WHERE name = 'sc_user_type'");
        $db->insert('system_config', ['display_name' => 'Lab', 'name' => 'sc_testing_lab_id', 'value' => $lab]);

        self::assertSame($status, (int) $this->saved($test)['result_status']);
    }

    #[RunInSeparateProcess]
    #[TestWith(['vl', ['patientGender' => 'female'], ['patientGender' => 'male'], 'patient_gender'])]
    #[TestWith(['eid', ['childGender' => 'female'], ['childGender' => 'male'], 'child_gender'])]
    public function testTheSameSampleAgainInOnePostChangesNothing(
        string $test,
        array $first,
        array $again,
        string $column
    ): void {
        $row = $this->saved($test, $first, $again);

        self::assertSame(ACCEPTED, (int) $row['result_status']);
        self::assertSame('female', $row[$column]);
    }

    /** The lab changed after the sample was looked up, and the post still names the old lab. */
    #[RunInSeparateProcess]
    public function testTheLabSavedOnTheSampleDecidesAndNotThePostedOne(): void
    {
        $user = LegacyAppHarness::db()->rawQueryOne(
            "SELECT u.*, r.access_type FROM user_details AS u JOIN roles AS r ON r.role_id = u.role_id
                WHERE u.user_id = 'approver'"
        );
        $update = ['result' => '1500', 'result_status' => PENDING_APPROVAL, 'lab_id' => 5];
        $approval = ContainerRegistry::get(ApiResultApproval::class);
        $statusFor = static fn(int $savedLab): int => (int) $approval->approve(
            $update,
            ['lab_id' => $savedLab],
            ['approvedBy' => 'approver'],
            '1500',
            'vl',
            $user
        )['result_status'];

        self::assertSame(PENDING_APPROVAL, $statusFor(6));
        self::assertSame(ACCEPTED, $statusFor(5));
    }

    /** With this setting, a post that changes no column is not saved. */
    #[RunInSeparateProcess]
    public function testAnApprovalIsNotSkippedAsUnchanged(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('global_config', [
            'display_name' => 'Skip', 'name' => 'api_skip_unchanged_updates', 'value' => 'yes',
        ]);
        $waits = $this->saved('vl', ['createdBy' => 'colleague']);
        self::assertSame(PENDING_APPROVAL, (int) $waits['result_status']);
        $version = (string) SavedResultGuard::currentVersion($db, 'vl', 40);

        self::assertSame(ACCEPTED, (int) $this->saved('vl', ['resultVersion' => $version])['result_status']);
    }

    /** Such a user cannot send a result. The name must not approve the lab's either. */
    #[RunInSeparateProcess]
    #[TestWith(['vl'])]
    #[TestWith(['eid'])]
    public function testAUserOfACollectionSiteApprovesNothing(string $test): void
    {
        $version = $this->resultWaits($test);
        LegacyAppHarness::db()->rawQuery("UPDATE roles SET access_type = 'collection-site'");

        self::assertSame(
            PENDING_APPROVAL,
            (int) $this->saved($test, ['resultVersion' => $version])['result_status']
        );
    }

    #[RunInSeparateProcess]
    public function testAFailedTestIsNotAccepted(): void
    {
        self::assertNotSame(ACCEPTED, (int) $this->saved('vl', ['vlResult' => 'Failed'])['result_status']);
    }
}
