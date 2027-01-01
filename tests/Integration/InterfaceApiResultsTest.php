<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\InterfaceApi\SubmitResultsHandler;
use App\Middlewares\Api\InterfaceInstallationAuthMiddleware;
use App\Registries\ContainerRegistry;
use App\Repositories\InterfaceApi\MySqlInterfaceInstallationRepository;
use App\Services\InterfaceApi\InterfaceCredentialService;
use App\Services\InterfaceApi\InterfaceInstallationService;
use App\Services\InterfacingService;
use App\Services\TestResultsService;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionClass;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const COUNTRY\RWANDA;

/**
 * POST /api/v1/interface/results as the route wires it: the installation credential
 * middleware with the results:write scope in front of SubmitResultsHandler, against
 * the real MySQL installation repository and real samples.
 *
 * The lab is the one the credential belongs to. On a server shared by several labs
 * one sample code is used by more than one of them, and a result one lab's analyzer
 * sends must reach that lab's sample and never another lab's.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class InterfaceApiResultsTest extends TestCase
{
    private const DATABASE = 'intelis_interface_api_results_test';

    private InterfaceInstallationService $installations;

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'r_sample_status', 'global_config', 'form_vl', 'roles', 'user_details', 'instruments',
            'instrument_machines', 'test_result_attempts', 'result_import_stats', 'facility_details',
            'interface_installations', 'interface_activation_codes', 'form_generic', 'generic_test_results',
            'r_test_types', 'r_generic_test_methods', 'r_generic_test_result_units', 'generic_test_result_units_map',
            'form_tb', 'tb_tests', 'r_tb_results', 'batch_details',
        ]);
        LegacyAppHarness::addMigrationColumns('5.7.82', ['form_vl']);
        LegacyAppHarness::addMigrationColumns('5.7.85', ['form_vl']);

        $db->rawQuery("INSERT INTO roles (role_id, role_name, status) VALUES (4, 'Lab Technician', 'active')");
        $db->rawQuery(
            "INSERT INTO r_sample_status (status_id, status_name)
             VALUES (5, 'Failed'), (6, 'Received at lab'), (7, 'Accepted'), (8, 'Awaiting approval')"
        );
        $db->rawQuery(
            "INSERT INTO facility_details (facility_id, facility_name, facility_type, status)
             VALUES (1, 'Lab One', 2, 'active'), (2, 'Lab Two', 2, 'active')"
        );

        $this->installations = new InterfaceInstallationService(
            new MySqlInterfaceInstallationRepository($db),
            new InterfaceCredentialService()
        );
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    private function sample(string $code, int $labId): int
    {
        LegacyAppHarness::db()->insert('form_vl', [
            'vlsm_instance_id' => 'test',
            'unique_id' => uniqid('u', true),
            'sample_code' => $code,
            'facility_id' => 10,
            'lab_id' => $labId,
            'result_status' => 6,
        ]);
        return (int) LegacyAppHarness::db()->getInsertId();
    }

    private function savedResult(int $sampleId): ?string
    {
        $row = LegacyAppHarness::db()->rawQueryOne(
            'SELECT result_value_absolute FROM form_vl WHERE vl_sample_id = ?',
            [$sampleId]
        );
        return $row['result_value_absolute'] ?? null;
    }

    /** A credential issued to an installation of the given lab, as an administrator pairs one. */
    private function credentialFor(int $labId, string $source): array
    {
        $now = new DateTimeImmutable();
        $code = $this->installations->createActivationCode($labId, 30, 'test', $now)['activationCode'];
        return $this->installations->activate($code, $source, "Bench of lab $labId", $now);
    }

    private function interfacing(): InterfacingService
    {
        $service = ContainerRegistry::get(InterfacingService::class);
        $reflection = new ReflectionClass(InterfacingService::class);
        // Active modules and the form come from the instance config; pinned to what is seeded.
        $reflection->getProperty('activeModules')->setValue(
            $service,
            ['vl_sample_id' => 'form_vl', 'tb_id' => 'form_tb', 'sample_id' => 'form_generic']
        );
        $reflection->getProperty('formId')->setValue($service, RWANDA);
        $reflection->getProperty('autoApprove')->setValue($service, false);
        return $service;
    }

    private function handler(): SubmitResultsHandler
    {
        return new SubmitResultsHandler($this->interfacing(), ContainerRegistry::get(TestResultsService::class));
    }

    /** @param list<array<string, mixed>> $rows */
    private function request(array $rows, ?string $authorization): ServerRequestInterface
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/v1/interface/results')
            ->withHeader('Content-Type', 'application/json')
            ->withParsedBody(['results' => $rows]);
        return $authorization === null ? $request : $request->withHeader('Authorization', $authorization);
    }

    /**
     * The route: credential middleware, then the handler.
     *
     * @return array{0: int, 1: array<string, mixed>, 2: bool} status, body, whether the handler ran
     */
    private function post(ServerRequestInterface $request, string $scope = 'results:write'): array
    {
        $inner = new class ($this->handler()) implements RequestHandlerInterface {
            public bool $reached = false;

            public function __construct(private readonly SubmitResultsHandler $handler)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->reached = true;
                return ($this->handler)($request);
            }
        };

        $response = new InterfaceInstallationAuthMiddleware($this->installations, $scope)->process($request, $inner);
        return [
            $response->getStatusCode(),
            json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR),
            $inner->reached,
        ];
    }

    /** @return array<string, mixed> */
    private static function row(int $id, string $code, string $result): array
    {
        return [
            'id' => $id,
            'order_id' => $code,
            'test_id' => $code,
            'test_type' => 'HIV0.6ml',
            'results' => $result,
            'test_unit' => 'cp/mL',
            'machine_used' => 'Abbott m2000',
            'tested_by' => 'Example Operator',
            'authorised_date_time' => null,
            'result_accepted_date_time' => '2026-10-01 10:00:00',
        ];
    }

    #[RunInSeparateProcess]
    public function testAResultReachesTheSampleOfTheCredentialsLabOnly(): void
    {
        // Lab One's sample comes first, so an unscoped lookup would find it first.
        $labOne = $this->sample('SHARED-1', 1);
        $labTwo = $this->sample('SHARED-1', 2);
        $credential = $this->credentialFor(2, 'source-lab-two-01')['credential'];

        [$status, $body, $reached] = $this->post(
            $this->request([self::row(7, 'SHARED-1', '1250')], "Bearer $credential")
        );

        self::assertSame(200, $status);
        self::assertTrue($reached);
        self::assertSame('accepted', $body['results'][0]['outcome']);
        self::assertSame(1, $body['imported']);
        self::assertSame('1250', $this->savedResult($labTwo), "the result reached Lab Two's own sample");
        self::assertNull($this->savedResult($labOne), "Lab One's sample with the same code is untouched");
    }

    /**
     * The optional fields may be left out. A result that carries only the
     * required fields is saved, and leaving them out raises no warning.
     */
    #[RunInSeparateProcess]
    public function testAResultWithOnlyTheRequiredFieldsIsSaved(): void
    {
        $sample = $this->sample('BARE-1', 2);
        $credential = $this->credentialFor(2, 'source-lab-two-03')['credential'];
        $row = array_diff_key(
            self::row(9, 'BARE-1', '640'),
            array_flip(['tested_by', 'authorised_date_time', 'result_accepted_date_time'])
        );

        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        }, E_WARNING | E_NOTICE);
        try {
            [$status, $body] = $this->post($this->request([$row], "Bearer $credential"));
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings, 'a missing optional field raises no warning');
        self::assertSame(200, $status);
        self::assertSame('accepted', $body['results'][0]['outcome']);
        self::assertSame('640', $this->savedResult($sample));
    }

    /** The analyzer's name for the test tells the results of a panel apart. */
    #[RunInSeparateProcess]
    public function testEachResultOfAPanelReachesItsOwnTestOfACustomTest(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("INSERT INTO r_generic_test_methods (test_method_id, test_method_name, test_method_status)
            VALUES (1, 'HPV 16', 'active'), (2, 'HPV 18/45', 'active')");
        $answers = ['1' => 'Positive', '2' => 'Negative'];
        $db->insert('r_test_types', [
            'test_type_id' => 31, 'test_standard_name' => 'HPV', 'test_status' => 'active',
            'test_results_config' => json_encode([
                'sub_test_name' => ['1' => 'HPV 16', '2' => 'HPV 18/45'],
                'methods' => ['1' => [1], '2' => [2]],
                'result_type' => ['1' => 'qualitative', '2' => 'qualitative'],
                'analyzer_names' => ['1' => 'HPV16', '2' => 'HPV18_45'],
                'qualitative' => ['expectedResult' => ['1' => $answers, '2' => $answers]],
            ]),
        ]);
        $db->insert('form_generic', [
            'vlsm_instance_id' => 'test', 'test_type' => 31, 'sample_code' => 'PANEL-1', 'sample_code_key' => 1,
            'facility_id' => 1, 'lab_id' => 2, 'request_created_by' => 'u1', 'result_status' => 6,
            'sample_collection_date' => '2026-09-30 09:00:00',
        ]);
        $credential = $this->credentialFor(2, 'source-lab-two-04')['credential'];
        $run = [
            'test_unit' => null, 'result_accepted_date_time' => null, 'analysed_date_time' => '2026-10-01 10:00:00',
        ];

        [$status, $body] = $this->post($this->request([
            ['test_type' => 'HPV16'] + $run + self::row(11, 'PANEL-1', 'Positive'),
            ['test_type' => 'HPV18_45'] + $run + self::row(12, 'PANEL-1', 'Negative'),
        ], "Bearer $credential"));

        self::assertSame(200, $status);
        self::assertSame(['updated', 'updated'], array_column($body['results'], 'reason'));
        self::assertSame(
            [['HPV 16', 'Positive', '2026-10-01 10:00:00'], ['HPV 18/45', 'Negative', '2026-10-01 10:00:00']],
            array_map(array_values(...), $db->rawQuery(
                'SELECT test_name, result, sample_tested_datetime FROM generic_test_results ORDER BY test_id'
            ))
        );
    }

    /** The test name and the notes decide where a TB result goes and how it reads. */
    #[RunInSeparateProcess]
    public function testADetectedTbResultReachesTheTbSampleAndNotAViralLoadSampleWithTheSameCode(): void
    {
        $db = LegacyAppHarness::db();
        $viralLoad = $this->sample('SAME-CODE', 2);
        $db->insert('form_tb', [
            'vlsm_instance_id' => 'test', 'sample_code' => 'SAME-CODE', 'sample_code_key' => 1,
            'sample_collection_date' => '2026-09-30 09:00:00', 'facility_id' => 10, 'lab_id' => 2,
            'result_status' => 6,
        ]);
        $credential = $this->credentialFor(2, 'source-lab-two-06')['credential'];

        [$status, $body] = $this->post($this->request([[
            'test_type' => 'UV2', 'test_unit' => '', 'notes' => 'Rif Resistance NOT DETECTED',
        ] + self::row(31, 'SAME-CODE', 'DETECTED LOW')], "Bearer $credential"));

        self::assertSame(200, $status);
        self::assertSame('updated', $body['results'][0]['reason']);
        self::assertSame(
            ['MTB Detected Low/RIF not detected'],
            array_column($db->rawQuery('SELECT test_result FROM tb_tests'), 'test_result')
        );
        $untouched = $db->rawQueryOne('SELECT result, result_status FROM form_vl WHERE vl_sample_id = ?', [$viralLoad]);
        self::assertSame([null, '6'], [$untouched['result'], (string) $untouched['result_status']]);
    }

    /** Two labs of one server can give their instruments the same name. */
    #[RunInSeparateProcess]
    public function testAResultIsReadWithTheLimitsOfTheLabsOwnInstrument(): void
    {
        $db = LegacyAppHarness::db();
        // Lab One's come first, so an unscoped lookup would find them first.
        foreach ([['a-lab-1', 1, 999], ['b-lab-2', 2, 40]] as [$id, $labId, $limit]) {
            $db->insert('instruments', [
                'instrument_id' => $id, 'machine_name' => 'Abbott m2000', 'lab_id' => $labId,
                'lower_limit' => $limit, 'max_no_of_samples_in_a_batch' => 96, 'status' => 'active',
            ]);
        }
        $db->insert('instruments', [
            'instrument_id' => 'c-lab-1', 'machine_name' => 'Only in Lab One', 'lab_id' => 1,
            'lower_limit' => 999, 'max_no_of_samples_in_a_batch' => 96, 'status' => 'active',
        ]);
        foreach (['a-lab-1', 'b-lab-2'] as $id) {
            $db->insert('instrument_machines', ['instrument_id' => $id, 'config_machine_name' => 'Second name']);
        }
        $db->insert('instrument_machines', ['instrument_id' => 'c-lab-1', 'config_machine_name' => 'Lab One alias']);
        $sample = $this->sample('LIMIT-1', 2);
        $byOtherAlias = $this->sample('LIMIT-4', 2);
        $byAlias = $this->sample('LIMIT-3', 2);
        $other = $this->sample('LIMIT-2', 2);
        $credential = $this->credentialFor(2, 'source-lab-two-05')['credential'];

        $this->post($this->request([
            self::row(21, 'LIMIT-1', 'Detected'),
            ['machine_used' => 'Only in Lab One'] + self::row(22, 'LIMIT-2', '1250'),
            ['machine_used' => 'Second name'] + self::row(23, 'LIMIT-3', 'Detected'),
            ['machine_used' => 'Lab One alias'] + self::row(24, 'LIMIT-4', '1250'),
        ], "Bearer $credential"));

        $saved = array_column($db->rawQuery(
            'SELECT vl_sample_id, instrument_id, result_value_absolute FROM form_vl WHERE lab_id = 2'
        ), null, 'vl_sample_id');
        self::assertSame('b-lab-2', $saved[$sample]['instrument_id']);
        self::assertSame('40', $saved[$sample]['result_value_absolute']);
        self::assertSame('b-lab-2', $saved[$byAlias]['instrument_id']);
        self::assertSame('40', $saved[$byAlias]['result_value_absolute']);
        self::assertNull($saved[$byOtherAlias]['instrument_id']);
        self::assertNull($saved[$other]['instrument_id'], "another lab's instrument is never used");
        self::assertSame('1250', $saved[$other]['result_value_absolute']);
    }

    #[RunInSeparateProcess]
    public function testAResultForAnotherLabsSampleIsRejectedWithoutTouchingIt(): void
    {
        $labOne = $this->sample('ONLY-LAB-ONE', 1);
        $credential = $this->credentialFor(2, 'source-lab-two-02')['credential'];

        [$status, $body] = $this->post($this->request([self::row(8, 'ONLY-LAB-ONE', '900')], "Bearer $credential"));

        self::assertSame(200, $status, 'one unmatched row does not fail the request');
        self::assertSame('rejected', $body['results'][0]['outcome']);
        self::assertSame(
            'no_matching_sample',
            $body['results'][0]['reason'],
            'the reply does not reveal that another lab has the code'
        );
        self::assertSame(0, $body['imported']);
        self::assertNull($this->savedResult($labOne));
    }

    #[RunInSeparateProcess]
    public function testTheRequestIsRefusedWithoutAUsableCredential(): void
    {
        $labOne = $this->sample('S-1', 1);
        $issued = $this->credentialFor(1, 'source-lab-one-01');
        $credential = $issued['credential'];
        $rows = [self::row(1, 'S-1', '400')];

        // No header, a header that is not a bearer token, and a malformed token.
        foreach ([null, "Basic $credential", 'Bearer not-a-credential'] as $header) {
            [$status, $body, $reached] = $this->post($this->request($rows, $header));
            self::assertSame(401, $status, 'header: ' . var_export($header, true));
            self::assertSame('invalid_credential', $body['error']['code']);
            self::assertFalse($reached);
        }

        // The right installation with the wrong secret.
        $wrongSecret = substr($credential, 0, -1) . (str_ends_with($credential, 'A') ? 'B' : 'A');
        [$status, , $reached] = $this->post($this->request($rows, "Bearer $wrongSecret"));
        self::assertSame(401, $status);
        self::assertFalse($reached);

        // A valid credential without the scope this route needs.
        LegacyAppHarness::db()->rawQuery(
            "UPDATE interface_installations SET credential_scopes = '[\"connection:read\"]' WHERE installation_id = ?",
            [$issued['installationId']]
        );
        [$status, $body, $reached] = $this->post($this->request($rows, "Bearer $credential"));
        self::assertSame(403, $status);
        self::assertSame('insufficient_scope', $body['error']['code']);
        self::assertFalse($reached);

        // Revoked: the credential that worked no longer does.
        LegacyAppHarness::db()->rawQuery(
            "UPDATE interface_installations SET credential_scopes = ? WHERE installation_id = ?",
            [json_encode(InterfaceInstallationService::SCOPES), $issued['installationId']]
        );
        self::assertTrue($this->installations->revoke($issued['installationId']));
        [$status, , $reached] = $this->post($this->request($rows, "Bearer $credential"));
        self::assertSame(401, $status);
        self::assertFalse($reached);

        // Back to observed, as a tool the importer registered: it holds nothing.
        LegacyAppHarness::db()->rawQuery(
            "UPDATE interface_installations SET status = 'observed', revoked_at = NULL WHERE installation_id = ?",
            [$issued['installationId']]
        );
        [$status, , $reached] = $this->post($this->request($rows, "Bearer $credential"));
        self::assertSame(401, $status);
        self::assertFalse($reached);

        self::assertNull($this->savedResult($labOne), 'no refused request wrote a result');
    }

    #[RunInSeparateProcess]
    public function testAValidCredentialPassesTheInstallationToTheHandler(): void
    {
        $labOne = $this->sample('S-2', 1);
        $issued = $this->credentialFor(1, 'source-lab-one-02');

        [$status, $body, $reached] = $this->post(
            $this->request([self::row(1, 'S-2', '400')], 'Bearer ' . $issued['credential'])
        );

        self::assertSame(200, $status);
        self::assertTrue($reached);
        self::assertSame('accepted', $body['results'][0]['outcome']);
        self::assertSame('400', $this->savedResult($labOne));
        $seen = LegacyAppHarness::db()->rawQueryOne(
            'SELECT last_seen_at FROM interface_installations WHERE installation_id = ?',
            [$issued['installationId']]
        );
        self::assertNotNull($seen['last_seen_at'], 'the use is recorded');
    }

    #[RunInSeparateProcess]
    public function testAnInstallationWithNoLabWritesNothing(): void
    {
        $labOne = $this->sample('S-3', 1);

        foreach ([0, null] as $facilityId) {
            $request = $this->request([self::row(1, 'S-3', '400')], null)
                ->withAttribute('interfaceInstallation', ['installation_id' => 'x', 'facility_id' => $facilityId]);
            $response = ($this->handler())($request);
            $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

            self::assertSame(404, $response->getStatusCode());
            self::assertSame('facility_unavailable', $body['error']['code']);
        }

        self::assertNull($this->savedResult($labOne), 'a credential with no lab reaches no sample');
        self::assertSame(
            0,
            (int) LegacyAppHarness::db()->rawQueryOne('SELECT COUNT(*) AS n FROM result_import_stats')['n']
        );
    }
}
