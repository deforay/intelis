<?php

declare(strict_types=1);

namespace Tests\Integration;

use mysqli;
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

use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;

/**
 * What a post to api/v1.1 changes besides its own record.
 *
 * Each save-request endpoint updates the sample it was sent, and replaces that
 * sample's test, symptom, reason and comorbidity rows. user/save-user-profile.php
 * updates the user it was sent. Every table here also holds a neighbour record,
 * which a post must leave exactly as it was.
 *
 * LegacyRequestHandler requires a page with require_once, so every test runs in
 * its own process.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ApiUpdateScopeTest extends TestCase
{
    private const DATABASE = 'intelis_api_update_scope_test';
    private const TOKEN = 'emr-token';
    private const PROFILE_PATH = '/api/v1.1/user/save-user-profile.php';
    private const COLLECTED = '2026-09-20 09:00:00';

    private string $database;

    protected function setUp(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        require_once ROOT_PATH . '/app/system/version.php';
        $_SERVER['HTTP_HOST'] ??= 'localhost';
        $_SERVER['REQUEST_URI'] ??= '/api/v1.1/vl/save-request.php';

        $this->database = TestRun::database(self::DATABASE);
        $db = LegacyAppHarness::boot($this->database, [
            's_vlsm_instance', 'system_config', 'global_config', 'roles', 'user_details', 'facility_details',
            'user_facility_map', 'geographical_divisions', 'r_sample_status', 'batch_details',
            'r_funding_sources', 'r_implementation_partners', 'r_countries', 'activity_log', 'audit_log',
            'test_result_attempts', 'track_api_requests',
            'r_vl_art_regimen', 'r_vl_test_reasons', 'r_vl_sample_type', 'r_vl_sample_rejection_reasons',
            'r_eid_test_reasons', 'r_eid_sample_type', 'r_eid_sample_rejection_reasons',
            'r_tb_sample_type', 'r_tb_sample_rejection_reasons', 'r_tb_test_reasons',
            'form_vl', 'form_eid', 'form_tb', 'tb_tests',
            'form_covid19', 'covid19_tests', 'covid19_patient_symptoms', 'covid19_reasons_for_testing',
            'covid19_patient_comorbidities', 'form_generic', 'generic_test_results',
        ]);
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
            // Passes on the results of another system, which a clinic user may not.
            'api_integration_account' => 'yes',
        ]);

        // A sample the client posts, and its neighbour, in every module.
        foreach (
            [
                ['form_vl', 'vl_sample_id', 40, 41],
                ['form_eid', 'eid_id', 50, 51],
                ['form_tb', 'tb_id', 30, 31],
                ['form_covid19', 'covid19_id', 60, 61],
                ['form_generic', 'sample_id', 70, 71],
            ] as [$table, $key, $posted, $neighbour]
        ) {
            foreach ([$posted => 'APP-POSTED', $neighbour => 'APP-NEIGHBOUR'] as $id => $code) {
                $row = [
                    $key => $id, 'unique_id' => "$table-$id", 'app_sample_code' => $code,
                    'lab_id' => 5, 'facility_id' => 1, 'sample_collection_date' => self::COLLECTED,
                    'result_status' => RECEIVED_AT_CLINIC, 'locked' => 'no',
                    'request_created_by' => 'emr-user', 'last_modified_datetime' => '2026-09-20 10:00:00',
                ];
                if ($table === 'form_generic') {
                    $row['test_type'] = 3;
                }
                $db->insert($table, $row);
            }
        }
        $db->insert('covid19_tests', [
            'covid19_id' => 61, 'facility_id' => 5, 'test_name' => 'PCR', 'result' => 'negative',
        ]);
        $db->insert('covid19_patient_symptoms', ['covid19_id' => 61, 'symptom_id' => 3, 'symptom_detected' => 'yes']);
        $db->insert('covid19_reasons_for_testing', [
            'covid19_id' => 61, 'reasons_id' => 4, 'reasons_detected' => 'yes', 'reason_details' => '[]',
        ]);
        $db->insert('covid19_patient_comorbidities', [
            'covid19_id' => 61, 'comorbidity_id' => 5, 'comorbidity_detected' => 'yes',
        ]);
        $db->insert('generic_test_results', [
            'generic_id' => 71, 'facility_id' => 5, 'test_name' => 'ELISA', 'result' => 'reactive',
        ]);

        // A user the profile endpoint is sent, and its neighbour. The neighbour
        // sorts first, so an unscoped lookup finds it instead.
        $db->insert('user_details', [
            'user_id' => 'a-neighbour', 'user_name' => 'Neighbour', 'email' => 'neighbour@example.org',
            'phone_number' => '111', 'status' => 'active', 'role_id' => 2,
        ]);
        $db->insert('user_details', [
            'user_id' => 'b-posted', 'user_name' => 'Posted', 'email' => "o'brien@example.org",
            'phone_number' => '222', 'status' => 'active', 'role_id' => 2,
        ]);
    }

    protected function tearDown(): void
    {
        if (getenv('INTELIS_TEST_DB_HOST') && getenv('INTELIS_TEST_DB_USER')) {
            LegacyAppHarness::shutdown();
        }
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function call(string $path, array $body, ?string $token = self::TOKEN): array
    {
        return $this->callRaw($path, json_encode($body, JSON_THROW_ON_ERROR), $body, $token);
    }

    /**
     * @param array<string, mixed>|null $parsed
     * @return array<string, mixed>
     */
    private function callRaw(string $path, string $body, ?array $parsed = null, ?string $token = self::TOKEN): array
    {
        $_SERVER['REQUEST_URI'] = $path;
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', $path)
            ->withHeader('Content-Type', 'application/json')
            ->withParsedBody($parsed)
            ->withBody((new StreamFactory())->createStream($body));
        if ($token !== null) {
            $request = $request->withHeader('Authorization', "Bearer $token");
        }
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        return json_decode((string) $handler->handle($request)->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $sample
     * @return array<string, mixed>
     */
    private function postSample(string $module, array $sample): array
    {
        $response = $this->call("/api/v1.1/$module/save-request.php", ['appVersion' => '1.5.1', 'data' => [[
            'appSampleCode' => 'APP-POSTED',
            'labId' => '5',
            'facilityId' => '1',
            'sampleCollectionDate' => self::COLLECTED,
            'instanceId' => 'test-instance',
            'patientId' => 'P-POSTED',
        ] + $sample]]);
        self::assertSame('success', $response['data'][0]['status'] ?? null, (string) json_encode($response));
        return $response;
    }

    /**
     * Rows read on a connection of their own.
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

    /** @return array<string, list<array<string, mixed>>> */
    private function covidNeighbour(): array
    {
        $neighbour = [];
        foreach (
            [
                'form_covid19', 'covid19_tests', 'covid19_patient_symptoms', 'covid19_reasons_for_testing',
                'covid19_patient_comorbidities',
            ] as $table
        ) {
            $neighbour[$table] = $this->rows("SELECT * FROM $table WHERE covid19_id = 61");
        }
        return $neighbour;
    }


    #[RunInSeparateProcess]
    public function testAVlPostChangesOnlyItsSample(): void
    {
        $this->assertOnlyThePostedSampleChanges(
            'vl',
            'form_vl',
            'vl_sample_id',
            40,
            41,
            'patientArtNo',
            'patient_art_no'
        );
    }

    /** @return iterable<string, array{string, ?string}> remote_sample, saved name and ID */
    public static function markedSamples(): iterable
    {
        yield 'registered in the lab' => ['no', null];
        yield 'registered on the STS' => ['yes', 'P-POSTED'];
    }

    /** The lab withholds the name and ID of this patient, so a post does not bring them to the STS. */
    #[DataProvider('markedSamples')]
    #[RunInSeparateProcess]
    public function testAVlPostStoresNoPatientTheLabWithholds(string $registeredOnSts, ?string $expected): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('global_config', ['display_name' => 'Form', 'name' => 'vl_form', 'value' => '4']);
        $db->rawQuery(
            "UPDATE form_vl SET is_encrypted = 'yes', remote_sample = ? WHERE vl_sample_id = 40",
            [$registeredOnSts]
        );

        $this->postSample('vl', ['patientArtNo' => 'P-POSTED', 'patientFirstName' => 'P-POSTED']);

        $row = $this->rows('SELECT * FROM form_vl WHERE vl_sample_id = 40')[0];
        self::assertSame($expected, $row['patient_art_no']);
        self::assertSame($expected, $row['patient_first_name']);
        self::assertSame('yes', $row['is_encrypted']);
    }

    #[RunInSeparateProcess]
    public function testAnEidPostChangesOnlyItsSample(): void
    {
        $this->assertOnlyThePostedSampleChanges('eid', 'form_eid', 'eid_id', 50, 51, 'childId', 'child_id');
    }

    #[RunInSeparateProcess]
    public function testATbPostChangesOnlyItsSample(): void
    {
        $this->assertOnlyThePostedSampleChanges('tb', 'form_tb', 'tb_id', 30, 31, 'patientId', 'patient_id');
    }

    private function assertOnlyThePostedSampleChanges(
        string $module,
        string $table,
        string $key,
        int $posted,
        int $neighbour,
        string $patientKey,
        string $patientColumn
    ): void {
        $before = $this->rows("SELECT * FROM $table WHERE $key = $neighbour");

        $this->postSample($module, [$patientKey => 'P-POSTED']);

        self::assertSame('P-POSTED', $this->rows("SELECT * FROM $table WHERE $key = $posted")[0][$patientColumn]);
        self::assertSame($before, $this->rows("SELECT * FROM $table WHERE $key = $neighbour"));
    }

    /**
     * The post replaces the sample's tests, symptoms, reason and comorbidities,
     * and the neighbour keeps its own.
     */
    #[RunInSeparateProcess]
    public function testACovidPostReplacesOnlyItsOwnRows(): void
    {
        $before = $this->covidNeighbour();

        $this->postSample('covid-19', [
            'isSampleRejected' => 'no',
            'asymptomatic' => 'no',
            'covid19PatientSymptomsArray' => [['id' => 1, 'symptom' => 'yes', 'detail' => null]],
            'reasonForCovid19Test' => 2,
            'reasonDetails' => ['contact'],
            'comorbidityDetected' => ['yes'],
            'comorbidityId' => [3],
            'c19Tests' => [[
                'testName' => 'RDT', 'testDate' => '2026-09-21 11:00:00', 'testingPlatform' => 'abbott',
                'testResult' => 'positive', 'kitLotNo' => 'L1', 'kitExpiryDate' => '2027-01-01',
            ]],
        ]);

        $posted = $this->rows('SELECT patient_id FROM form_covid19 WHERE covid19_id = 60');
        self::assertSame('P-POSTED', $posted[0]['patient_id']);
        self::assertCount(1, $this->rows('SELECT * FROM covid19_tests WHERE covid19_id = 60'));
        self::assertCount(1, $this->rows('SELECT * FROM covid19_patient_symptoms WHERE covid19_id = 60'));
        self::assertCount(1, $this->rows('SELECT * FROM covid19_reasons_for_testing WHERE covid19_id = 60'));
        self::assertCount(1, $this->rows('SELECT * FROM covid19_patient_comorbidities WHERE covid19_id = 60'));
        self::assertSame($before, $this->covidNeighbour());
    }

    /** A rejected sample has no tests. The neighbour keeps its tests. */
    #[RunInSeparateProcess]
    public function testACovidRejectionClearsOnlyItsOwnTests(): void
    {
        LegacyAppHarness::db()->insert('covid19_tests', [
            'covid19_id' => 60, 'facility_id' => 5, 'test_name' => 'PCR', 'result' => 'negative',
        ]);
        $before = $this->covidNeighbour();

        $this->postSample('covid-19', ['isSampleRejected' => 'yes']);

        self::assertSame([], $this->rows('SELECT * FROM covid19_tests WHERE covid19_id = 60'));
        self::assertSame($before, $this->covidNeighbour());
    }

    #[RunInSeparateProcess]
    public function testACustomTestRejectionClearsOnlyItsOwnTests(): void
    {
        LegacyAppHarness::db()->insert('generic_test_results', [
            'generic_id' => 70, 'facility_id' => 5, 'test_name' => 'ELISA', 'result' => 'reactive',
        ]);
        $form = 'SELECT * FROM form_generic WHERE sample_id = 71';
        $tests = 'SELECT * FROM generic_test_results WHERE generic_id = 71';
        [$formBefore, $testsBefore] = [$this->rows($form), $this->rows($tests)];

        $this->postSample('generic-tests', ['testType' => 3, 'testTypeForm' => [], 'isSampleRejected' => 'yes']);

        $posted = $this->rows('SELECT patient_id FROM form_generic WHERE sample_id = 70');
        self::assertSame('P-POSTED', $posted[0]['patient_id']);
        self::assertSame([], $this->rows('SELECT * FROM generic_test_results WHERE generic_id = 70'));
        self::assertSame($formBefore, $this->rows($form));
        self::assertSame($testsBefore, $this->rows($tests));
    }

    /** @return iterable<string, array{string, string}> */
    public static function saveRequestEndpoints(): iterable
    {
        yield 'VL' => ['vl', 'form_vl'];
        yield 'EID' => ['eid', 'form_eid'];
        yield 'COVID-19' => ['covid-19', 'form_covid19'];
        yield 'TB' => ['tb', 'form_tb'];
        yield 'Custom Tests' => ['generic-tests', 'form_generic'];
    }

    /**
     * A body that is not JSON is the client's mistake, not the server's. It used
     * to be answered 500.
     */
    #[RunInSeparateProcess]
    #[DataProvider('saveRequestEndpoints')]
    public function testABodyThatIsNotJsonIsABadRequest(string $module, string $table): void
    {
        $before = $this->rows("SELECT * FROM $table");

        $response = $this->callRaw("/api/v1.1/$module/save-request.php", 'this is not JSON');

        self::assertSame(400, http_response_code());
        self::assertSame('failed', $response['status'] ?? null, (string) json_encode($response));
        self::assertSame($before, $this->rows("SELECT * FROM $table"));
    }

    /** The sample is valid, so a save the database refuses is still the server's failure. */
    #[RunInSeparateProcess]
    public function testAnInsertTheDatabaseRefusesIsAServerError(): void
    {
        LegacyAppHarness::db()->mysqli()->query(
            "CREATE TRIGGER refuse_covid_tests BEFORE INSERT ON covid19_tests FOR EACH ROW
             SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'"
        );
        $before = $this->rows('SELECT * FROM form_covid19');

        $response = $this->call('/api/v1.1/covid-19/save-request.php', ['appVersion' => '1.5.1', 'data' => [[
            'appSampleCode' => 'APP-POSTED',
            'labId' => '5',
            'facilityId' => '1',
            'sampleCollectionDate' => self::COLLECTED,
            'instanceId' => 'test-instance',
            'patientId' => 'P-POSTED',
            'isSampleRejected' => 'no',
            'c19Tests' => [[
                'testName' => 'RDT', 'testDate' => '2026-09-21 11:00:00', 'testingPlatform' => 'abbott',
                'testResult' => 'positive', 'kitLotNo' => 'L1', 'kitExpiryDate' => '2027-01-01',
            ]],
        ]]]);

        self::assertSame(500, http_response_code());
        self::assertSame('failed', $response['status'] ?? null, (string) json_encode($response));
        self::assertSame($before, $this->rows('SELECT * FROM form_covid19'), 'Rolled back');
    }

    /**
     * @param array<string, mixed> $profile
     * @return array<string, mixed>
     */
    private function postProfile(array $profile): array
    {
        $profile += ['userName' => 'Posted', 'phoneNo' => '333'];
        $response = $this->call(self::PROFILE_PATH, $profile);
        self::assertSame('success', $response['status'] ?? null, (string) json_encode($response));
        return $response;
    }

    /** @return array<string, array<string, mixed>> */
    private function users(): array
    {
        $users = [];
        foreach ($this->rows("SELECT * FROM user_details WHERE user_id != 'emr-user'") as $user) {
            $users[$user['user_id']] = $user;
        }
        return $users;
    }

    #[RunInSeparateProcess]
    public function testAProfilePostIsTheFirstUseOfARenewedToken(): void
    {
        // Renewed: a phone may still be on the token before.
        LegacyAppHarness::db()->rawQuery(
            "UPDATE user_details SET api_token_previous = 'token-before' WHERE user_id = 'emr-user'"
        );

        $response = $this->postProfile(['userId' => 'b-posted', 'userName' => 'Renamed']);

        self::assertSame('success', $response['status']);
        $row = LegacyAppHarness::db()->rawQueryOne(
            "SELECT api_token_previous_until FROM user_details WHERE user_id = 'emr-user'"
        );
        self::assertNotNull($row['api_token_previous_until'], 'The token before had no end set');
    }

    /** A profile post renews a token that is due and sends the new one, as other API answers do. */
    #[RunInSeparateProcess]
    public function testAProfilePostSendsTheRenewedToken(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('global_config', [
            'display_name' => 'Renew API Tokens After Days', 'name' => 'api_token_renewal_days', 'value' => '30',
            'category' => 'api', 'remote_sync_needed' => 'no', 'status' => 'active',
        ]);
        $db->rawQuery(
            "UPDATE user_details SET api_token_generated_datetime = ? WHERE user_id = 'emr-user'",
            [date('Y-m-d H:i:s', time() - 40 * 86400)]
        );

        $response = $this->postProfile(['userId' => 'b-posted', 'userName' => 'Renamed']);

        $stored = $db->rawQueryOne("SELECT api_token FROM user_details WHERE user_id = 'emr-user'")['api_token'];
        self::assertNotSame(self::TOKEN, $stored, 'Renewed');
        self::assertSame($stored, $response['token'] ?? null, 'The answer carries the new token');
        self::assertTrue($response['token_updated'] ?? null);
    }

    #[RunInSeparateProcess]
    public function testAProfilePostByUserIdChangesOnlyThatUser(): void
    {
        $neighbour = $this->users()['a-neighbour'];

        $this->postProfile(['userId' => 'b-posted', 'email' => "o'brien@example.org", 'userName' => "O'Brien"]);

        $users = $this->users();
        self::assertCount(2, $users);
        self::assertSame("O'Brien", $users['b-posted']['user_name']);
        self::assertSame('333', $users['b-posted']['phone_number']);
        self::assertSame($neighbour, $users['a-neighbour']);
    }

    /**
     * A post without a user id finds the user by email. An email with a quote
     * found no one, and the post added a second user with that email. A user it
     * found was given a new random user id, which every row naming the user
     * still pointed at.
     */
    #[RunInSeparateProcess]
    public function testAProfilePostByEmailFindsAUserWhoseEmailHasAQuote(): void
    {
        $neighbour = $this->users()['a-neighbour'];

        $this->postProfile(['email' => "o'brien@example.org"]);

        $users = $this->users();
        self::assertSame(['a-neighbour', 'b-posted'], array_keys($users));
        self::assertSame("o'brien@example.org", $users['b-posted']['email']);
        self::assertSame('333', $users['b-posted']['phone_number']);
        self::assertSame($neighbour, $users['a-neighbour']);
    }

    /** @return array<string, array{array<string, string>, bool}> */
    public static function facilityContactPosts(): array
    {
        $byId = ['userId' => 'b-posted', 'email' => 'changed@example.org'];
        $byEmail = ['userId' => '', 'email' => "o'brien@example.org"];
        $noRow = ['userId' => 'ghost', 'email' => 'ghost@example.org'];
        return [
            'a lab, no row' => [$noRow, false],
            'a lab, by id' => [$byId, false],
            'a lab, by email' => [$byEmail, false],
            'another user, no row' => [$noRow, true],
            'another user, by id' => [$byId, true],
            'another user, by email' => [$byEmail, true],
        ];
    }

    /**
     * A facility's contact is the STS's, which sends it to every lab: a post
     * neither adds one the STS has no row for nor changes one it has. A lab on
     * an older release posts with an x-api-key and no token.
     *
     * @param array<string, string> $profile
     */
    #[RunInSeparateProcess]
    #[DataProvider('facilityContactPosts')]
    public function testAProfilePostCannotAddOrChangeAFacilitysContact(array $profile, bool $withToken): void
    {
        foreach (['ghost', 'b-posted'] as $i => $contact) {
            LegacyAppHarness::db()->insert('facility_details', [
                'facility_id' => 20 + $i, 'facility_name' => "Clinic $i", 'contact_person' => $contact,
            ]);
        }
        $before = $this->users();
        $profile += ['userName' => 'Hijacked', 'phoneNo' => '999'];

        $response = $withToken
            ? $this->call(self::PROFILE_PATH, $profile)
            : $this->call(self::PROFILE_PATH, ['x-api-key' => 'key', 'post' => json_encode($profile)], null);

        self::assertSame('failed', $response['status'] ?? null, (string) json_encode($response));
        self::assertSame($before, $this->users());
    }

    /** A lab's post still adds a user no facility names. */
    #[RunInSeparateProcess]
    public function testAProfilePostStillAddsAUserNoFacilityNames(): void
    {
        $response = $this->call(self::PROFILE_PATH, [
            'x-api-key' => 'key', 'post' => json_encode(['userId' => 'new-user', 'userName' => 'New']),
        ], null);

        self::assertSame('success', $response['status'] ?? null, (string) json_encode($response));
        self::assertSame('New', $this->users()['new-user']['user_name'] ?? null);
    }

    /** Any x-api-key reaches this route, so it never adds a user who can be active. */
    #[RunInSeparateProcess]
    public function testAProfilePostAddsAUserInactiveWhateverItAsks(): void
    {
        $response = $this->call(self::PROFILE_PATH, [
            'x-api-key' => 'key',
            'post' => json_encode(['userId' => 'new-user', 'userName' => 'New', 'status' => 'active']),
        ], null);

        self::assertSame('success', $response['status'] ?? null, (string) json_encode($response));
        self::assertSame('inactive', $this->users()['new-user']['status'] ?? null);
    }

    /** @return array<string, array{string}> */
    public static function madeUserIds(): array
    {
        $uuid = 'cd6cde2c-c2e9-51ef-a9dd-060a9ae6967a';
        return [
            'as stored' => ["lab7-$uuid"],
            'in capitals' => [strtoupper("lab7-$uuid")],
            'accented, the same ID to MySQL' => ["l\u{00E1}b7-$uuid"],
            'with a dot, the same signature file' => ["lab7-$uuid."],
            'of a user not here yet' => ["lab8-$uuid"],
        ];
    }

    /** Anyone can work out the ID made from a lab and a name, so a post with no token may not use it. */
    #[RunInSeparateProcess]
    #[DataProvider('madeUserIds')]
    public function testAProfilePostNeverChangesAUserWhoseIdCanBeWorkedOut(string $userId): void
    {
        LegacyAppHarness::db()->insert('user_details', [
            'user_id' => 'lab7-cd6cde2c-c2e9-51ef-a9dd-060a9ae6967a', 'user_name' => 'Ann Tester',
            'testing_lab_id' => 7, 'status' => 'active',
        ]);
        $before = $this->users();

        $response = $this->call(self::PROFILE_PATH, [
            'x-api-key' => 'key', 'post' => json_encode(['userId' => $userId, 'userName' => 'Someone Else']),
        ], null);

        self::assertSame('failed', $response['status'] ?? null, (string) json_encode($response));
        self::assertSame($before, $this->users());
    }

    #[RunInSeparateProcess]
    public function testAFacilitysContactPostsTheirOwnProfile(): void
    {
        LegacyAppHarness::db()->insert('facility_details', [
            'facility_id' => 20, 'facility_name' => 'Clinic', 'contact_person' => 'emr-user',
        ]);

        $this->postProfile(['userId' => 'emr-user', 'userName' => 'EMR Renamed']);

        $row = $this->rows("SELECT user_name FROM user_details WHERE user_id = 'emr-user'")[0];
        self::assertSame('EMR Renamed', $row['user_name']);
    }
}
