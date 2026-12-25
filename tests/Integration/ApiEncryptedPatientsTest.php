<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Middlewares\Api\ApiLegacyFallbackMiddleware;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\ApiPatientReader;
use App\Services\CommonService;
use App\Services\PatientKeyService;
use App\Utilities\ApiTrackingStorageUtility;
use App\Utilities\ArchiveUtility;
use App\Utilities\FileCacheUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * get-request and fetch-results open encrypted patient details for the user who may read the
 * sample. The key stays on the server, and the API log keeps the encrypted text.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ApiEncryptedPatientsTest extends TestCase
{
    private const string TOKEN = 'test-api-token';
    private const string KEY = '0123456789abcdef0123456789abcdef';

    /** The patient ID and first name columns, and the fields that carry them. */
    private const array TESTS = [
        'vl' => ['form_vl', 'patient_art_no', 'patient_first_name', 'patientArtNo', 'patientFirstName'],
        'eid' => ['form_eid', 'child_id', 'child_name', 'childId', 'childName'],
        'covid-19' => ['form_covid19', 'patient_id', 'patient_name', 'patientId', 'firstName'],
        'tb' => ['form_tb', 'patient_id', 'patient_name', 'patientId', 'firstName'],
        'generic-tests' => ['form_generic', 'patient_id', 'patient_first_name', 'patientId', 'firstName'],
    ];

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        require_once ROOT_PATH . '/app/system/version.php';
        $db = LegacyAppHarness::boot(TestRun::database('intelis_api_encrypted_patients_test'), [
            's_vlsm_instance', 'system_config', 'global_config',
            'roles', 'user_details', 'user_facility_map', 'facility_details',
            'geographical_divisions', 'batch_details', 'r_sample_status',
            'r_funding_sources', 'r_implementation_partners', 'track_api_requests',
            'form_vl', 'r_vl_sample_rejection_reasons', 'r_vl_sample_type', 'r_vl_test_reasons',
            'form_eid', 'r_eid_sample_rejection_reasons', 'r_eid_sample_type', 'r_eid_test_reasons',
            'form_covid19', 'covid19_tests', 'covid19_patient_symptoms', 'covid19_patient_comorbidities',
            'covid19_reasons_for_testing', 'r_covid19_test_reasons', 'r_covid19_sample_rejection_reasons',
            'r_covid19_sample_type', 'r_countries', 'health_facilities', 'testing_labs',
            'form_tb', 'tb_tests', 'r_tb_sample_type', 'r_tb_sample_rejection_reasons',
            'form_generic', 'generic_test_results', 'r_generic_sample_types',
            'r_generic_sample_rejection_reasons', 'specimen_manifests', 'facility_type',
            'privileges', 'resources', 'roles_privileges_map', 'activity_log',
        ]);
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'test-instance']);
        $db->insert('r_sample_status', ['status_id' => 7, 'status_name' => 'Accepted', 'status' => 'active']);
        $db->insert('system_config', ['display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'vlsm']);
        $db->insert('roles', [
            'role_id' => 1, 'role_name' => 'Lab', 'role_code' => 'lab', 'access_type' => 'testing-lab',
        ]);
        $db->insert('user_details', [
            'user_id' => 'api-user', 'user_name' => 'API User', 'login_id' => 'api', 'api_token' => self::TOKEN,
            'status' => 'active', 'role_id' => 1, 'app_access' => 'yes',
        ]);
        $db->insert('user_facility_map', ['user_id' => 'api-user', 'facility_id' => 1]);
        $db->insert('facility_details', ['facility_id' => 1, 'facility_name' => 'One', 'status' => 'active']);
        $db->insert('facility_details', ['facility_id' => 2, 'facility_name' => 'Two', 'status' => 'active']);
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return array<string, array{string, string}> */
    public static function endpoints(): array
    {
        $endpoints = [];
        foreach (array_keys(self::TESTS) as $test) {
            foreach (['get-request', 'fetch-results'] as $page) {
                $endpoints["$test $page"] = [$test, $page];
            }
        }
        return $endpoints;
    }

    #[RunInSeparateProcess]
    #[DataProvider('endpoints')]
    public function testThePatientIdFindsAnEncryptedPatientAndSendsItOpened(string $test, string $page): void
    {
        [$table, $id, $name, $idField, $nameField] = self::TESTS[$test];
        if ("$test $page" === 'generic-tests get-request') {
            [$idField, $nameField] = [$id, $name];
        }
        self::useKey(self::KEY);
        $sealed = self::seal([$id => 'P-1', $name => 'Ann &lt;B&gt;']);
        self::sample($table, 'S1', 1, ['is_encrypted' => 'yes'] + $sealed);
        self::sample($table, 'S2', 1, ['is_encrypted' => 'yes'] + self::seal([$id => 'P-2', $name => 'Other']));
        self::sample($table, 'S3', 1, [$id => 'p-1', $name => 'Plain']);
        // The same patient at a facility this user may not read
        self::sample($table, 'S4', 2, ['is_encrypted' => 'yes'] + $sealed);

        $payload = $this->drive("/api/v1.1/$test/$page.php", ['patientId' => ['P-1'], 'markAsSent' => false]);

        self::assertSame('success', $payload['status'], (string) json_encode($payload));
        self::assertSame(2, $payload['total']);
        $names = array_column($payload['data'], $nameField, $idField);
        ksort($names);
        self::assertSame(['P-1' => 'Ann <B>', 'p-1' => 'Plain'], $names);
        self::assertStringNotContainsString($sealed[$id], (string) json_encode($payload));
        self::assertArrayNotHasKey('patientDetailsEncrypted', $payload['data'][0]);

        $log = self::loggedAnswer($payload['transactionId']);
        self::assertStringContainsString($sealed[$name], $log);
        self::assertStringNotContainsString('Ann', $log);
        self::assertStringNotContainsString(base64_encode(self::KEY), $log . json_encode($payload));
    }

    /** @return array<string, array{?string}> */
    public static function keysThatDoNotOpenIt(): array
    {
        return ['no key' => [null], 'another key' => [str_repeat('x', 32)]];
    }

    #[RunInSeparateProcess]
    #[DataProvider('keysThatDoNotOpenIt')]
    public function testADetailThatTheKeyDoesNotOpenIsSentBlankAndKeptWhenPostedBack(?string $key): void
    {
        self::useKey($key);
        $sealed = self::seal(['patient_art_no' => 'P-1', 'patient_first_name' => 'Ann']);
        $saved = ['is_encrypted' => 'yes'] + $sealed;
        self::sample('form_vl', 'S1', 1, $saved);

        $row = $this->drive('/api/v1.1/vl/get-request.php', ['sampleCode' => ['S1']])['data'][0];

        self::assertSame(['', ''], [$row['patientArtNo'], $row['patientFirstName']]);
        $posted = [
            'patient_art_no' => $row['patientArtNo'], 'patient_first_name' => null, 'patient_mobile_number' => '1',
        ];
        self::assertSame(
            ['patient_mobile_number' => '1'],
            ContainerRegistry::get(CommonService::class)->keepPatientEncrypted($posted, $saved, 'form_vl')
        );
    }

    /** A blank for a detail that the client did read is the client's own change. */
    #[RunInSeparateProcess]
    public function testABlankForAnOpenedDetailStillClearsIt(): void
    {
        self::useKey(self::KEY);
        $saved = ['is_encrypted' => 'yes'] + self::seal(['patient_first_name' => 'Ann']);
        self::assertSame(
            ['patient_first_name' => ''],
            ContainerRegistry::get(CommonService::class)
                ->keepPatientEncrypted(['patient_first_name' => ''], $saved, 'form_vl')
        );
    }

    /** With no encrypted sample the answer and the log are the same text, and no key is read. */
    #[RunInSeparateProcess]
    public function testAPlainAnswerIsLoggedAsItIsSent(): void
    {
        [$answer, $log] = ContainerRegistry::get(ApiPatientReader::class)
            ->answerAndLog(['data' => [['patientDetailsEncrypted' => 'no', 'patientArtNo' => 'P-1']]]);
        self::assertSame('{"data":[{"patientArtNo":"P-1"}]}', $answer);
        self::assertSame($answer, $log);
    }

    private static function useKey(?string $key): void
    {
        if ($key !== null) {
            LegacyAppHarness::db()->insert('global_config', [
                'display_name' => 'Key', 'name' => PatientKeyService::SETTING, 'value' => base64_encode($key),
            ]);
        }
        ContainerRegistry::get(FileCacheUtility::class)->clear();
    }

    /**
     * @param array<string, string> $patient
     * @return array<string, string>
     */
    private static function seal(array $patient): array
    {
        return array_map(static fn(string $text): string => CommonService::encryptOrFail($text, self::KEY), $patient);
    }

    /** @param array<string, mixed> $patient */
    private static function sample(string $table, string $code, int $facility, array $patient): void
    {
        LegacyAppHarness::db()->insert($table, $patient + [
            'vlsm_instance_id' => 'test-instance', 'unique_id' => "u-$code", 'app_sample_code' => "APP-$code",
            'sample_code' => $code, 'facility_id' => $facility, 'lab_id' => $facility, 'result_status' => 7,
            'sample_collection_date' => '2026-08-01 09:00:00', 'last_modified_datetime' => '2026-08-02 09:00:00',
        ]);
    }

    private static function loggedAnswer(string $transactionId): string
    {
        $directory = ApiTrackingStorageUtility::dayDirectory('responses', date('Y-m-d H:i:s'));
        $files = glob("$directory/" . ApiTrackingStorageUtility::safeTransactionId($transactionId) . '.json*') ?: [];
        self::assertCount(1, $files);
        $log = ArchiveUtility::decompressToString($files[0]);
        unlink($files[0]);
        return $log;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function drive(string $path, array $body): array
    {
        $_SERVER['HTTP_HOST'] = 'tests.local';
        $_SERVER['REQUEST_URI'] = $path;
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', $path)
            ->withHeader('Authorization', 'Bearer ' . self::TOKEN)
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream(json_encode($body, JSON_THROW_ON_ERROR)))
            ->withParsedBody($body);
        AppRegistry::set('request', $request);
        $noRoute = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new HttpNotFoundException($request);
            }
        };
        $response = (new ApiLegacyFallbackMiddleware())->process($request, $noRoute);
        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
}
