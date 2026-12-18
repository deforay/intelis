<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Middlewares\Api\ApiLegacyFallbackMiddleware;
use App\Registries\AppRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Each fetch-results endpoint answers with the fields its example in
 * docs/api/openapi.yaml shows, no more and no fewer. The spec says the example
 * shows the full set of fields, and clients build against it. A field the code
 * stops sending breaks them. A field only the code sends is one they cannot know
 * about. Nested lists, such as a COVID-19 sample's tests, are compared the same way.
 *
 * Each endpoint runs in its own process: the API requires the page with
 * require_once, so a second call in one process does nothing.
 */
final class ApiFetchResultsSpecTest extends TestCase
{
    private const string DATABASE = 'intelis_api_fetch_spec_test';
    private const string SPEC = __DIR__ . '/../../docs/api/openapi.yaml';
    private const string TOKEN = 'test-api-token';
    private const string USER = 'user-api-1';

    private const array TABLES = [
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
    ];

    private static function booted(): bool
    {
        return (string) getenv('INTELIS_TEST_DB_HOST') !== ''
            && (string) getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        // ApiService reads VERSION at construction. The app defines it in bootstrap.
        require_once ROOT_PATH . '/app/system/version.php';
        LegacyAppHarness::boot(TestRun::database(self::DATABASE), self::TABLES);
        $this->seedInstanceAndUser();
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return array<string, array{string}> */
    public static function endpoints(): array
    {
        return [
            'VL' => ['vl'],
            'EID' => ['eid'],
            'TB' => ['tb'],
            'COVID-19' => ['covid-19'],
            'Custom Tests' => ['generic-tests'],
        ];
    }

    #[RunInSeparateProcess]
    #[DataProvider('endpoints')]
    public function testFetchResultsSendsExactlyTheFieldsItsSpecExampleShows(string $test): void
    {
        $this->seed($test);

        $payload = $this->drive("/api/v1.1/$test/fetch-results.php", ['markAsSent' => false]);
        self::assertSame('success', $payload['status'] ?? null, (string) json_encode($payload));
        self::assertNotEmpty($payload['data'], 'The seeded sample did not come back');

        $example = self::specExampleRow($test);
        self::assertNotNull($example, "docs/api/openapi.yaml has no example row for /$test/fetch-results.php");

        self::assertSame([], self::differences($example, $payload['data'][0], ''));
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>, list<string>}> */
    public static function comparisons(): array
    {
        $objects = [['id' => 1, 'name' => 'a']];
        return [
            'same fields' => [['a' => 1, 'b' => null], ['b' => 2, 'a' => 'x'], []],
            'a field only sent' => [['a' => 1], ['a' => 1, 'b' => 2], ['sent but not in the example: b']],
            'a field only in the example' => [['a' => 1, 'b' => 2], ['a' => 1], ['in the example but not sent: b']],
            'an empty array sent for a value' => [
                ['result' => 'negative'],
                ['result' => []],
                ['the example shows a value where the API sends empty: result'],
            ],
            'an empty array shown for a value' => [
                ['result' => []],
                ['result' => 'negative'],
                ['the example shows empty where the API sends a value: result'],
            ],
            'an empty list sent where the example shows objects' => [
                ['tests' => $objects],
                ['tests' => []],
                ['the example shows objects the seeded sample did not get: tests'],
            ],
            'objects sent where the example list is empty' => [
                ['tests' => []],
                ['tests' => $objects],
                ['sent a list of objects the example leaves empty: tests'],
            ],
            'a field differing inside a nested object' => [
                ['lab' => ['id' => 1]],
                ['lab' => ['name' => 'A']],
                ['in the example but not sent: lab.id', 'sent but not in the example: lab.name'],
            ],
            'an object shown for a list' => [
                ['tests' => ['id' => 1]],
                ['tests' => $objects],
                ['the example shows an object where the API sends a list: tests'],
            ],
            'a later example object missing a nested field' => [
                ['tests' => [['id' => 1, 'name' => 'a'], ['id' => 2]]],
                ['tests' => $objects],
                ['sent but not in the example: tests[].name'],
            ],
            'an empty list on both sides' => [['tests' => []], ['tests' => []], []],
            'a list of values' => [['codes' => ['A', 'B']], ['codes' => ['C']], []],
        ];
    }

    /**
     * @param array<string, mixed> $example
     * @param array<string, mixed> $sent
     * @param list<string> $expected
     */
    #[DataProvider('comparisons')]
    public function testComparesFieldsAndShapes(array $example, array $sent, array $expected): void
    {
        self::assertSame($expected, self::differences($example, $sent, ''));
    }

    /**
     * Fields that differ between the spec's example row and the row the API sent,
     * here and in each nested list of objects.
     *
     * @param array<string, mixed> $example
     * @param array<string, mixed> $sent
     * @return list<string>
     */
    private static function differences(array $example, array $sent, string $where): array
    {
        $found = [];
        foreach (array_diff(array_keys($sent), array_keys($example)) as $field) {
            $found[] = "sent but not in the example: $where$field";
        }
        foreach (array_diff(array_keys($example), array_keys($sent)) as $field) {
            $found[] = "in the example but not sent: $where$field";
        }
        foreach (array_intersect(array_keys($example), array_keys($sent)) as $field) {
            $exampleShape = self::shape($example[$field]);
            $sentShape = self::shape($sent[$field]);
            // An empty array can stand for an empty list or object, never for a value
            $emptyCollection = ($exampleShape === 'empty' && $sentShape !== 'a value')
                || ($sentShape === 'empty' && $exampleShape !== 'a value');
            if ($exampleShape !== $sentShape && !$emptyCollection) {
                $found[] = "the example shows $exampleShape where the API sends $sentShape: $where$field";
                continue;
            }
            if ($exampleShape === 'an object' && $sentShape === 'an object') {
                array_push($found, ...self::differences($example[$field], $sent[$field], $where . $field . '.'));
                continue;
            }
            $exampleRows = self::objects($example[$field]);
            $sentRows = self::objects($sent[$field]);
            if ($exampleRows === [] && $sentRows === []) {
                continue;
            }
            if ($exampleRows === [] || $sentRows === []) {
                $found[] = $exampleRows === []
                    ? "sent a list of objects the example leaves empty: $where$field"
                    : "the example shows objects the seeded sample did not get: $where$field";
                continue;
            }
            // Every object the example shows has the fields the API sends
            foreach ($exampleRows as $exampleRow) {
                array_push($found, ...self::differences($exampleRow, $sentRows[0], $where . $field . '[].'));
            }
        }
        $found = array_values(array_unique($found));
        sort($found);
        return $found;
    }

    /** What a value is, in words, for the shapes that hold fields. */
    private static function shape(mixed $value): string
    {
        return match (true) {
            !is_array($value) => 'a value',
            $value === [] => 'empty',
            !array_is_list($value) => 'an object',
            default => 'a list',
        };
    }

    /** @return list<array<string, mixed>> the objects of a list of objects, or none */
    private static function objects(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || $value === []) {
            return [];
        }
        foreach ($value as $item) {
            if (!is_array($item) || $item === [] || array_is_list($item)) {
                return [];
            }
        }
        return $value;
    }

    /** @return ?array<string, mixed> */
    private static function specExampleRow(string $test): ?array
    {
        $content = Yaml::parseFile(self::SPEC)['paths']["/$test/fetch-results.php"]['post']['responses']['200']
            ['content']['application/json'] ?? [];
        $row = $content['example']['data'][0] ?? null;
        return is_array($row) ? $row : null;
    }

    private function seedInstanceAndUser(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'test-instance']);
        $db->insert('r_sample_status', ['status_id' => 7, 'status_name' => 'Accepted', 'status' => 'active']);
        $db->insert('system_config', ['display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'vlsm']);
        $db->insert('roles', [
            'role_id' => 1,
            'role_name' => 'Lab',
            'role_code' => 'lab',
            'access_type' => 'testing-lab',
        ]);
        $db->insert('user_details', [
            'user_id' => self::USER,
            'user_name' => 'API User',
            'login_id' => 'api',
            'api_token' => self::TOKEN,
            'status' => 'active',
            'role_id' => 1,
            'app_access' => 'yes',
        ]);
        $db->insert('user_facility_map', ['user_id' => self::USER, 'facility_id' => 1]);
        $db->insert('facility_details', ['facility_id' => 1, 'facility_name' => 'Facility 1', 'status' => 'active']);
    }

    /** One sample, with one row in each list nested under it. */
    private function seed(string $test): void
    {
        $db = LegacyAppHarness::db();
        $sample = [
            'vlsm_instance_id' => 'test-instance',
            'unique_id' => bin2hex(random_bytes(8)),
            'app_sample_code' => 'APP-1',
            'facility_id' => 1,
            'lab_id' => 1,
            'result_status' => 7,
            'sample_collection_date' => '2026-08-01 09:00:00',
            'last_modified_datetime' => '2026-08-02 09:00:00',
            'request_created_by' => self::USER,
        ];

        switch ($test) {
            case 'vl':
                $db->insert('form_vl', $sample + ['sample_code' => 'VL-1', 'patient_art_no' => 'ART-1']);
                break;
            case 'eid':
                $db->insert('form_eid', $sample + ['sample_code' => 'EID-1', 'child_id' => 'CH-1']);
                break;
            case 'tb':
                $db->insert('form_tb', $sample + [
                    'sample_code' => 'TB-1',
                    'sample_code_key' => 1,
                    'patient_id' => 'P-1',
                ]);
                $db->insert('tb_tests', ['tb_id' => (int) $db->getInsertId(), 'test_result' => 'negative']);
                break;
            case 'covid-19':
                $db->insert('form_covid19', $sample + [
                    'sample_code' => 'C19-1',
                    'patient_id' => 'P-1',
                    'result' => 'negative',
                ]);
                $id = (int) $db->getInsertId();
                $db->insert('covid19_tests', [
                    'covid19_id' => $id,
                    'test_name' => 'PCR',
                    'sample_tested_datetime' => '2026-08-02 09:00:00',
                    'result' => 'negative',
                ]);
                $db->insert('covid19_patient_symptoms', [
                    'covid19_id' => $id,
                    'symptom_id' => 1,
                    'symptom_detected' => 'yes',
                ]);
                $db->insert('covid19_patient_comorbidities', [
                    'covid19_id' => $id,
                    'comorbidity_id' => 1,
                    'comorbidity_detected' => 'yes',
                ]);
                // c19ReasonDetails comes back only for a reason the reference table knows
                $db->insert('r_covid19_test_reasons', [
                    'test_reason_id' => 1,
                    'test_reason_name' => 'Contact with a case',
                    'test_reason_status' => 'active',
                ]);
                $db->insert('covid19_reasons_for_testing', [
                    'covid19_id' => $id,
                    'reasons_id' => 1,
                    'reasons_detected' => 'yes',
                    'reason_details' => '["Household contact"]',
                ]);
                break;
            case 'generic-tests':
                $db->insert('form_generic', $sample + ['sample_code' => 'GEN-1', 'patient_id' => 'P-1']);
                $db->insert('generic_test_results', [
                    'generic_id' => (int) $db->getInsertId(),
                    'test_name' => 'Test',
                    'result' => 'negative',
                ]);
                break;
        }
    }

    /**
     * Runs the page the way the API does: the router finds no route for a v1.1
     * page, and the fallback requires the file.
     *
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
