<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Utilities\FileCacheUtility;
use App\Utilities\MemoUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\CANCELLED;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;

/**
 * What each kind of API user gets from the API of an STS (see ApiUserScope):
 * an integration account everything, a mapped user their facilities, a user with
 * no map their testing lab, and a user with neither the requests they created.
 *
 * There are four samples, one for each pair of two clinics and two labs, so each
 * kind of user gets a different set. Only the last was created by the user.
 *
 *            lab 5   lab 6
 * clinic 1    S1      S2
 * clinic 2    S3      S4
 *
 * One drive of an endpoint per test: the handler uses require_once. Set
 * INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ApiUserScopeTest extends TestCase
{
    private const string DATABASE = 'intelis_api_user_scope_test';
    private const string TOKEN = 'scope-test-token';
    private const string USER = 'caller';
    private const array SAMPLES = ['S1' => [1, 5], 'S2' => [1, 6], 'S3' => [2, 5], 'S4' => [2, 6]];
    private const array ALL = ['S1', 'S2', 'S3', 'S4'];
    private const array EVERYONE = ['caller', 'clinic-1-user', 'lab-5-user', 'lab-6-user'];
    private const array MODULES = ['vl' => true, 'eid' => true, 'covid19' => true, 'tb' => true];

    /** API folder => form table */
    private const array FORMS = [
        'vl' => 'form_vl', 'eid' => 'form_eid', 'tb' => 'form_tb', 'covid-19' => 'form_covid19',
        'generic-tests' => 'form_generic',
    ];

    private const array TABLES = [
        's_vlsm_instance', 'system_config', 'global_config', 'track_api_requests', 'activity_log', 'audit_log',
        'resources', 'privileges', 'roles', 'roles_privileges_map', 'user_details', 'user_facility_map',
        'geographical_divisions', 'facility_details', 'facility_type', 'health_facilities', 'testing_labs',
        'instruments', 'batch_details', 'specimen_manifests', 'test_result_attempts', 'sequence_counter',
        'queue_sample_code_generation',
        'r_countries', 'r_funding_sources', 'r_implementation_partners', 'r_sample_status',
        'form_vl', 'r_vl_art_regimen', 'r_vl_results', 'r_vl_sample_type', 'r_vl_test_failure_reasons',
        'r_vl_sample_rejection_reasons', 'r_vl_test_reasons',
        'form_eid', 'r_eid_results', 'r_eid_sample_type', 'r_eid_sample_rejection_reasons', 'r_eid_test_reasons',
        'form_covid19', 'covid19_tests', 'covid19_patient_symptoms', 'covid19_patient_comorbidities',
        'covid19_reasons_for_testing', 'r_covid19_results', 'r_covid19_sample_type', 'r_covid19_test_reasons',
        'r_covid19_symptoms', 'r_covid19_comorbidities', 'r_covid19_sample_rejection_reasons',
        'form_tb', 'tb_tests', 'r_tb_results', 'r_tb_sample_type', 'r_tb_sample_rejection_reasons', 'r_tb_test_reasons',
        'form_generic', 'generic_test_results', 'r_generic_sample_types', 'r_generic_sample_rejection_reasons',
        'r_generic_test_reasons', 'r_test_types',
    ];

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        require_once ROOT_PATH . '/app/system/version.php';
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', ['modules' => self::MODULES, 'system' => ['debug_mode' => false]]);
        }

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), self::TABLES, ['modules' => self::MODULES]);
        self::forgetCachedReads();
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'test-instance']);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        foreach (['api_facility_scope_enforce' => 'yes', 'vl_form' => '7'] as $name => $value) {
            $db->insert('global_config', ['display_name' => $name, 'name' => $name, 'value' => $value]);
        }
        foreach ([RECEIVED_AT_CLINIC, RECEIVED_AT_TESTING_LAB, ACCEPTED, CANCELLED] as $status) {
            $db->insert('r_sample_status', ['status_id' => $status, 'status_name' => "S$status", 'status' => 'active']);
        }
        $db->insert('roles', [
            'role_id' => 2, 'role_name' => 'Any', 'role_code' => 'any', 'access_type' => 'collection-site',
        ]);
        foreach ([1 => 1, 2 => 1, 5 => 2, 6 => 2] as $id => $type) {
            $db->insert('facility_details', [
                'facility_id' => $id, 'facility_name' => "Facility $id", 'facility_code' => "F$id",
                'facility_type' => $type, 'status' => 'active',
            ]);
        }
        $others = ['clinic-1-user' => null, 'lab-5-user' => 5, 'lab-6-user' => 6];
        foreach ([self::USER => null] + $others as $id => $lab) {
            $db->insert('user_details', [
                'user_id' => $id, 'user_name' => $id, 'login_id' => $id, 'status' => 'active', 'role_id' => 2,
                'app_access' => 'yes', 'testing_lab_id' => $lab, 'api_token' => $id === self::USER ? self::TOKEN : null,
            ]);
        }
        $db->insert('user_facility_map', ['user_id' => 'clinic-1-user', 'facility_id' => 1]);
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function forgetCachedReads(): void
    {
        MemoUtility::clear();
        ContainerRegistry::get(FileCacheUtility::class)->clear();
    }

    /** @param list<int> $facilities */
    private static function caller(string $integration, array $facilities, ?int $lab): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery(
            'UPDATE user_details SET api_integration_account = ?, testing_lab_id = ? WHERE user_id = ?',
            [$integration, $lab, self::USER]
        );
        foreach ($facilities as $facility) {
            $db->insert('user_facility_map', ['user_id' => self::USER, 'facility_id' => $facility]);
        }
    }

    private static function dropTheSetting(): void
    {
        LegacyAppHarness::db()->rawQuery('ALTER TABLE user_details DROP COLUMN api_integration_account');
        self::forgetCachedReads();
    }

    private static function seedSamples(string $test = 'vl'): void
    {
        foreach (self::SAMPLES as $code => [$facility, $lab]) {
            LegacyAppHarness::db()->insert(self::FORMS[$test], [
                'vlsm_instance_id' => 'test-instance', 'unique_id' => "uid-$code", 'sample_code' => $code,
                'app_sample_code' => "APP-$code", 'facility_id' => $facility, 'lab_id' => $lab,
                'result_status' => ACCEPTED, 'sample_collection_date' => '2026-08-01 09:00:00',
                'last_modified_datetime' => '2026-08-02 09:00:00',
                'request_created_by' => $code === 'S4' ? self::USER : 'someone-else',
            ] + ($test === 'tb' ? ['sample_code_key' => (int) substr($code, 1)] : []));
        }
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private static function drive(string $path, array $body): array
    {
        $_SERVER['HTTP_HOST'] = 'tests.local';
        $_SERVER['REQUEST_URI'] = $path;
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', $path)
            ->withHeader('Authorization', 'Bearer ' . self::TOKEN)
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream(json_encode($body, JSON_THROW_ON_ERROR)))
            ->withParsedBody($body);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));

        return json_decode((string) $handler->handle($request)->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<string>
     */
    private static function codes(array $payload, string $key): array
    {
        self::assertSame('success', $payload['status'] ?? null, (string) json_encode($payload));
        $codes = array_column($payload['data'], $key);
        sort($codes);
        return $codes;
    }

    /** @return list<string> */
    private static function statusOfAll(): array
    {
        return self::codes(
            self::drive('/api/v1.1/sample-status.php', ['testType' => 'vl', 'sampleCode' => self::ALL]),
            'sampleCode'
        );
    }

    /** @return list<string> the samples that are now in a manifest */
    private static function manifestOfAll(): array
    {
        $payload = self::drive('/api/v1.1/generate-manifest.php', [
            'testType' => 'vl', 'labId' => 5, 'sampleCode' => self::ALL,
        ]);
        self::assertSame('success', $payload['status'], (string) json_encode($payload));
        return array_column(LegacyAppHarness::db()->rawQuery(
            'SELECT sample_code FROM form_vl WHERE sample_package_code IS NOT NULL ORDER BY sample_code'
        ), 'sample_code');
    }

    /** @return list<string> */
    private static function usersFromInit(): array
    {
        $payload = self::drive('/api/v1.1/init.php', ['appVersion' => '1.0']);
        self::assertSame(1, $payload['status'] ?? null, substr((string) json_encode($payload), 0, 500));
        $users = array_column($payload['data']['userList'], 'user_id');
        sort($users);
        return $users;
    }

    /** @return array<string, array{array{string, list<int>, ?int}, list<string>, list<string>, list<string>}> */
    public static function users(): array
    {
        // user => [setting, facilities, testing lab], samples, users, fetch-results
        return [
            'integration account' => [['yes', [], null], self::ALL, self::EVERYONE, ['S4']],
            'integration account with a lab' => [['yes', [], 5], self::ALL, self::EVERYONE, ['S4']],
            'integration account with facilities' => [
                ['yes', [1, 5], null], self::ALL, self::EVERYONE, ['S1', 'S2'],
            ],
            'facilities' => [['no', [1, 5], null], ['S1', 'S2'], ['caller', 'clinic-1-user'], ['S1', 'S2']],
            'facilities and a lab' => [['no', [1, 5], 6], ['S1', 'S2'], ['caller', 'clinic-1-user'], ['S1', 'S2']],
            'a lab' => [['no', [], 5], ['S1', 'S3'], ['caller', 'lab-5-user'], ['S1', 'S3']],
            'neither' => [['no', [], null], ['S4'], ['caller'], ['S4']],
        ];
    }

    /** @return array<string, list<mixed>> each user with the samples they see */
    public static function usersAndSamples(): array
    {
        return array_map(static fn(array $case): array => [$case[0], $case[1]], self::users());
    }

    /** @return array<string, list<mixed>> each user with the users they see */
    public static function usersAndUsers(): array
    {
        return array_map(static fn(array $case): array => [$case[0], $case[2]], self::users());
    }

    /** @return array<string, list<mixed>> each user with the results they get */
    public static function usersAndResults(): array
    {
        return array_map(static fn(array $case): array => [$case[0], $case[3]], self::users());
    }

    /**
     * @param array{string, list<int>, ?int} $user
     * @param list<string> $samples
     */
    #[RunInSeparateProcess]
    #[DataProvider('usersAndSamples')]
    public function testSampleStatus(array $user, array $samples): void
    {
        self::caller(...$user);
        self::seedSamples();

        self::assertSame($samples, self::statusOfAll());
    }

    /**
     * @param array{string, list<int>, ?int} $user
     * @param list<string> $samples
     */
    #[RunInSeparateProcess]
    #[DataProvider('usersAndSamples')]
    public function testManifest(array $user, array $samples): void
    {
        self::caller(...$user);
        self::seedSamples();

        self::assertSame($samples, self::manifestOfAll(), 'manifest');
    }

    /**
     * @param array{string, list<int>, ?int} $user
     * @param list<string> $users
     */
    #[RunInSeparateProcess]
    #[DataProvider('usersAndUsers')]
    public function testInitListsTheUsersInScope(array $user, array $users): void
    {
        self::caller(...$user);

        self::assertSame($users, self::usersFromInit());
    }

    /**
     * An integration account with no map keeps getting only the requests it
     * created here.
     *
     * @param array{string, list<int>, ?int} $user
     * @param list<string> $results
     */
    #[RunInSeparateProcess]
    #[DataProvider('usersAndResults')]
    public function testFetchResultsAndGetRequestOfEveryTest(array $user, array $results): void
    {
        self::caller(...$user);

        foreach (array_keys(self::FORMS) as $test) {
            self::seedSamples($test);
            foreach (['fetch-results', 'get-request'] as $endpoint) {
                $payload = self::drive("/api/v1.1/$test/$endpoint.php", ['markAsSent' => false]);
                // The Custom Tests get-request sends the columns under their own names.
                $key = "$test/$endpoint" === 'generic-tests/get-request' ? 'sample_code' : 'sampleCode';
                self::assertSame($results, self::codes($payload, $key), "$test $endpoint");
                self::assertSame(count($results), $payload['total'] ?? count($results), "$test $endpoint total");
            }
        }
    }

    /** A lab adds a result weeks after the request, so the filter goes by the day of the last change. */
    #[RunInSeparateProcess]
    public function testTheChangedSinceFilterGoesByTheLastChangeInEveryTest(): void
    {
        self::caller('no', [1, 2], null);

        foreach (self::FORMS as $test => $table) {
            self::seedSamples($test);
            $changes = [
                'S1' => '2026-08-01 23:59:59', 'S2' => '2026-08-02 00:00:00',
                'S3' => '2026-08-02 23:59:59', 'S4' => '2026-08-03 09:00:00',
            ];
            foreach ($changes as $code => $changed) {
                LegacyAppHarness::db()->rawQuery(
                    "UPDATE $table SET request_created_datetime = '2026-07-01 09:00:00', last_modified_datetime = ?"
                        . ' WHERE sample_code = ?',
                    [$changed, $code]
                );
            }
            foreach (['fetch-results', 'get-request'] as $endpoint) {
                $payload = self::drive("/api/v1.1/$test/$endpoint.php", [
                    'markAsSent' => false, 'lastModifiedDateTime' => '2026-08-02 15:00:00',
                ]);
                $key = "$test/$endpoint" === 'generic-tests/get-request' ? 'sample_code' : 'sampleCode';
                self::assertSame(['S2', 'S3', 'S4'], self::codes($payload, $key), "$test $endpoint");
            }
        }
    }

    /**
     * @param array<string, ?string> $answers more of the sample
     * @return array<string, ?string>
     */
    private static function sample(int $facility, array $answers = []): array
    {
        return $answers + [
            'appSampleCode' => 'NEW-1', 'labId' => '5', 'facilityId' => (string) $facility,
            'sampleCollectionDate' => '2026-08-01 09:00:00', 'instanceId' => 'test-instance',
            'patientId' => 'P-1', 'artNo' => 'P-1', 'childId' => 'P-1', 'testType' => '1',
        ];
    }

    /**
     * @param list<array<string, string>> $samples
     * @return list<array<string, mixed>> the answer for each sample
     */
    private static function save(string $test, array $samples): array
    {
        $payload = self::drive("/api/v1.1/$test/save-request.php", ['appVersion' => '1.0', 'data' => $samples]);
        self::assertCount(count($samples), $payload['data'] ?? [], (string) json_encode($payload));
        return array_values($payload['data']);
    }

    /**
     * @param array<string, string> $answers more of the sample
     * @return array<string, mixed> the answer for one sample of this clinic
     */
    private static function saveAt(int $facility, array $answers = [], string $test = 'vl'): array
    {
        return self::save($test, [self::sample($facility, $answers)])[0];
    }

    private static function assertSaved(int $facility): void
    {
        $answer = self::saveAt($facility);
        self::assertSame('success', $answer['status'], (string) json_encode($answer));
        $saved = LegacyAppHarness::db()->rawQuery('SELECT facility_id FROM form_vl');
        self::assertSame([$facility], array_map(intval(...), array_column($saved, 'facility_id')));
    }

    private static function assertRefused(int $facility): void
    {
        $answer = self::saveAt($facility);
        self::assertSame(
            ['failed', 'skipped', 'Facility not in your scope'],
            [$answer['status'], $answer['action'], $answer['message']]
        );
        self::assertSame([], LegacyAppHarness::db()->rawQuery('SELECT vl_sample_id FROM form_vl') ?: []);
    }

    /** @return array<string, array{array{string, list<int>, ?int}, list<int>, list<int>}> */
    public static function usersAndLists(): array
    {
        return [
            'integration account' => [['yes', [], null], [1, 2], [5, 6]],
            'integration account with facilities and a lab' => [['yes', [1, 5], 5], [1, 2], [5, 6]],
            'facilities' => [['no', [1, 5], null], [1], [5]],
        ];
    }

    /**
     * @param array{string, list<int>, ?int} $user
     * @param list<int> $clinics
     * @param list<int> $labs
     */
    #[RunInSeparateProcess]
    #[DataProvider('usersAndLists')]
    public function testInitListsTheClinicsAndLabsInScope(array $user, array $clinics, array $labs): void
    {
        self::caller(...$user);
        $db = LegacyAppHarness::db();
        // Clinic 1 and lab 5 are in one province and its district, clinic 2 and lab 6 in another.
        foreach ([[1, 'North', 0], [2, 'South', 0], [11, 'North A', 1], [22, 'South A', 2]] as [$id, $name, $parent]) {
            $db->insert('geographical_divisions', [
                'geo_id' => $id, 'geo_name' => $name, 'geo_parent' => (string) $parent, 'geo_status' => 'active',
            ]);
        }
        $db->rawQuery('UPDATE facility_details SET facility_state_id = IF(facility_id IN (1, 5), 1, 2)');
        $db->rawQuery('UPDATE facility_details SET facility_district_id = facility_state_id * 11');
        foreach ([1, 2] as $clinic) {
            $db->insert('health_facilities', ['facility_id' => $clinic, 'test_type' => 'vl']);
        }
        foreach ([5, 6] as $lab) {
            $db->insert('testing_labs', ['facility_id' => $lab, 'test_type' => 'vl']);
        }

        $data = self::drive('/api/v1.1/init.php', ['appVersion' => '1.0'])['data'];

        $ids = static fn(string $list, string $key): array => array_map(intval(...), array_column($data[$list], $key));
        self::assertSame($clinics, $ids('healthFacilitiesList', 'facility_id'));
        self::assertSame($clinics, $ids('facilitiesList', 'facility_id'));
        self::assertSame($labs, $ids('testingLabsList', 'value'));
        self::assertSame($clinics, $ids('provinceList', 'value'), 'clinic 1 is in province 1');
        self::assertSame(array_map(fn(int $id): int => $id * 11, $clinics), $ids('districtList', 'value'));
        self::assertArrayNotHasKey('ownLabId', $data);
    }

    /** @return array<string, array{array{string, list<int>, ?int}, ?string}> */
    public static function usersAndSigners(): array
    {
        return [
            'integration account with a lab' => [['yes', [], 5], 'lab-6-user'],
            "a lab's user" => [['no', [], 5], null],
        ];
    }

    /** @param array{string, list<int>, ?int} $user */
    #[RunInSeparateProcess]
    #[DataProvider('usersAndSigners')]
    public function testOnlyALabsUserIsHeldToTheSignersOfThatLab(array $user, ?string $savedSigner): void
    {
        self::caller(...$user);

        self::saveAt(5, ['testedBy' => 'lab-6-user']);

        $saved = LegacyAppHarness::db()->rawQuery('SELECT tested_by FROM form_vl');
        self::assertSame([$savedSigner], array_column($saved, 'tested_by'));
    }

    #[RunInSeparateProcess]
    public function testAnIntegrationAccountSavesARequestForAnyFacility(): void
    {
        self::caller('yes', [], null);
        self::assertSaved(2);
    }

    #[RunInSeparateProcess]
    public function testALabsUserSavesARequestForTheirLab(): void
    {
        self::caller('no', [], 5);
        self::assertSaved(5);
    }

    #[RunInSeparateProcess]
    public function testALabsUserSavesARequestOfAnyClinicForTheirLab(): void
    {
        self::caller('no', [], 5);
        self::assertSaved(2);
    }

    #[RunInSeparateProcess]
    public function testALabsUserSavesNoRequestForAnotherLab(): void
    {
        self::caller('no', [], 6);
        self::assertRefused(6);
    }

    /** @return array<string, array{string, array{string, list<int>, ?int}, array<string, ?string>}> */
    public static function newSamplesOutOfScope(): array
    {
        $cases = [];
        foreach (array_keys(self::FORMS) as $test) {
            $cases += [
                "$test, a clinic's user for another clinic" => [$test, ['no', [1], null], ['facilityId' => '2']],
                "$test, a lab's user for another lab" => [$test, ['no', [], 5], ['labId' => '6']],
                // MySQL saves 5.9 as 6
                "$test, a lab that is no whole number" => [$test, ['no', [], 5], ['labId' => '5.9']],
                "$test, a lab's user without a clinic" => [$test, ['no', [], 5], ['facilityId' => null]],
            ];
        }
        return $cases;
    }

    /**
     * @param array{string, list<int>, ?int} $user
     * @param array<string, ?string> $answers null: the client leaves the field out
     */
    #[RunInSeparateProcess]
    #[DataProvider('newSamplesOutOfScope')]
    public function testANewSampleOutOfScopeIsRefused(string $test, array $user, array $answers): void
    {
        self::caller(...$user);

        $sample = array_filter(self::sample(1, $answers), is_string(...));
        $answer = self::save($test, [$sample])[0];

        self::assertSame(
            ['failed', 'Facility not in your scope'],
            [$answer['status'], $answer['message'] ?? null],
            (string) json_encode($answer)
        );
        self::assertSame([], LegacyAppHarness::db()->rawQuery('SELECT unique_id FROM ' . self::FORMS[$test]) ?: []);
    }

    /** @return array<string, array{string, array{string, list<int>, ?int}, int, int, bool}> */
    public static function savedSamples(): array
    {
        $cases = [];
        foreach (array_keys(self::FORMS) as $test) {
            // user, the clinic of the saved sample, the clinic they post, may they change it
            $cases += [
                "$test, another clinic's sample" => [$test, ['no', [1], null], 2, 1, false],
                "$test, their clinic's sample" => [$test, ['no', [1], null], 1, 1, true],
                "$test, their lab's sample" => [$test, ['no', [], 5], 2, 1, true],
                "$test, integration account" => [$test, ['yes', [], null], 2, 1, true],
            ];
        }
        return $cases;
    }

    /**
     * A client names a saved sample by its lab and appSampleCode, so the clinic it
     * posts does not show whose sample it changes.
     *
     * @param array{string, list<int>, ?int} $user
     */
    #[RunInSeparateProcess]
    #[DataProvider('savedSamples')]
    public function testOnlyASampleInScopeIsChanged(string $test, array $user, int $saved, int $posted, bool $may): void
    {
        self::caller(...$user);
        $form = self::FORMS[$test];
        LegacyAppHarness::db()->insert($form, [
            'vlsm_instance_id' => 'test-instance', 'unique_id' => 'uid-1', 'app_sample_code' => 'NEW-1',
            'sample_code' => 'S1', 'remote_sample_code' => 'R1', 'facility_id' => $saved, 'lab_id' => 5,
            'result_status' => RECEIVED_AT_CLINIC, 'locked' => 'no', 'sample_collection_date' => '2026-07-01 09:00:00',
            'request_created_by' => 'someone-else',
        ]);

        $answer = self::saveAt($posted, [], $test);

        self::assertSame($may ? 'success' : 'failed', $answer['status'], (string) json_encode($answer));
        $rows = LegacyAppHarness::db()->rawQuery("SELECT facility_id, sample_collection_date FROM $form");
        self::assertCount(1, $rows);
        self::assertSame($may ? $posted : $saved, (int) $rows[0]['facility_id']);
        self::assertSame($may ? '2026-08-01 09:00:00' : '2026-07-01 09:00:00', $rows[0]['sample_collection_date']);
    }

    /** The second copy finds the sample that the first one saved. */
    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testASampleSentTwiceInOneRequestIsSavedOnce(string $test): void
    {
        self::caller('no', [1], null);

        $answers = self::save($test, [self::sample(1), self::sample(1)]);

        self::assertSame(['success', 'success'], array_column($answers, 'status'), (string) json_encode($answers));
        self::assertCount(1, LegacyAppHarness::db()->rawQuery('SELECT unique_id FROM ' . self::FORMS[$test]));
    }

    /** @return array<string, array{string}> */
    public static function forms(): array
    {
        return array_map(static fn(string $test): array => [$test], array_combine(
            array_keys(self::FORMS),
            array_keys(self::FORMS)
        ));
    }

    /** @return array<string, array{array{string, list<int>, ?int}, list<string>}> */
    public static function usersAndCancelled(): array
    {
        return [
            'integration account' => [['yes', [], null], self::ALL],
            'a clinic' => [['no', [1], null], ['S1', 'S2']],
            'a lab' => [['no', [], 5], ['S1', 'S3']],
            'neither' => [['no', [], null], []],
        ];
    }

    /**
     * @param array{string, list<int>, ?int} $user
     * @param list<string> $cancelled
     */
    #[RunInSeparateProcess]
    #[DataProvider('usersAndCancelled')]
    public function testOnlySamplesInScopeAreCancelled(array $user, array $cancelled): void
    {
        self::caller(...$user);
        self::seedSamples();
        LegacyAppHarness::db()->rawQuery('UPDATE form_vl SET result_status = ?', [RECEIVED_AT_CLINIC]);

        self::drive('/api/v1.1/cancel-requests.php', ['testType' => 'vl', 'sampleCode' => self::ALL]);

        self::assertSame($cancelled, array_column(LegacyAppHarness::db()->rawQuery(
            'SELECT sample_code FROM form_vl WHERE result_status = ? ORDER BY sample_code',
            [CANCELLED]
        ) ?: [], 'sample_code'));
    }

    /** With the setting on 'no', a server logs the refusal and saves. */
    #[RunInSeparateProcess]
    public function testAServerThatOnlyWarnsSavesTheRequest(): void
    {
        self::caller('no', [1], null);
        LegacyAppHarness::db()->rawQuery(
            "UPDATE global_config SET value = 'no' WHERE name = 'api_facility_scope_enforce'"
        );
        self::forgetCachedReads();
        self::assertSaved(2);
    }

    #[RunInSeparateProcess]
    public function testAMappedUserSavesNoRequestOutsideTheirFacilities(): void
    {
        self::caller('no', [1], null);
        self::assertRefused(2);
    }

    #[RunInSeparateProcess]
    public function testAUserWithNeitherSavesNoRequest(): void
    {
        self::caller('no', [], null);
        self::assertRefused(1);
    }

    /** @return array<string, array{list<int>, ?int, list<string>, list<string>, list<string>}> */
    public static function usersBeforeTheMigration(): array
    {
        // user => facilities, testing lab, samples, users, fetch-results
        return [
            'facilities' => [[1, 5], null, ['S1', 'S2'], ['caller', 'clinic-1-user'], ['S1', 'S2']],
            'a lab' => [[], 5, self::ALL, self::EVERYONE, ['S4']],
            'neither' => [[], null, self::ALL, self::EVERYONE, ['S4']],
        ];
    }

    /**
     * A server whose code is updated first answers as it did until it is migrated.
     *
     * @param list<int> $facilities
     * @param list<string> $samples
     * @param list<string> $users
     * @param list<string> $results
     */
    #[RunInSeparateProcess]
    #[DataProvider('usersBeforeTheMigration')]
    public function testBeforeTheMigrationTheReadsAnswerAsTheyDid(
        array $facilities,
        ?int $lab,
        array $samples,
        array $users,
        array $results
    ): void {
        self::caller('no', $facilities, $lab);
        self::dropTheSetting();
        self::seedSamples();

        self::assertSame($samples, self::statusOfAll(), 'sample-status');
        self::assertSame($users, self::usersFromInit(), 'init');
        $fetched = self::drive('/api/v1.1/vl/fetch-results.php', ['markAsSent' => false]);
        self::assertSame($results, self::codes($fetched, 'sampleCode'), 'fetch-results');
        self::assertSame($samples, self::manifestOfAll(), 'manifest');
    }

    #[RunInSeparateProcess]
    public function testBeforeTheMigrationAMappedUserSavesForTheirFacility(): void
    {
        self::caller('no', [1], null);
        self::dropTheSetting();
        self::assertSaved(1);
    }

    #[RunInSeparateProcess]
    public function testBeforeTheMigrationAUserWithNoMapSavesNoRequest(): void
    {
        self::caller('no', [], 5);
        self::dropTheSetting();
        self::assertRefused(5);
    }
}
