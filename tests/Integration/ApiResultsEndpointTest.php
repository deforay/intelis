<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Middlewares\Api\ApiLegacyFallbackMiddleware;
use App\Registries\AppRegistry;
use App\Utilities\ApiTrackingStorageUtility;
use App\Utilities\ArchiveUtility;
use App\Utilities\RenamedPages;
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
 * Driving the InteLIS Mobile results endpoints under app/api/v1.1 end to end.
 *
 * These are the calls the app makes on every poll and every search, and until now
 * nothing ran them. They are procedural files, so the only way to run one is the
 * way the API runs it: ApiLegacyFallbackMiddleware requires the file with the
 * request in AppRegistry and output buffered, and sets the response status. This
 * drives that fallback against a real database built from sql/init.sql, with a
 * bearer token the file resolves itself.
 *
 * One drive per test: the fallback uses require_once, so a second drive of the
 * same file in one process silently does nothing.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ApiResultsEndpointTest extends TestCase
{
    private const DATABASE = 'intelis_api_results_test';

    private const TOKEN = 'test-api-token';

    private const USER = 'user-api-1';

    /** How the web forms store what a lab typed, and what the API must return. */
    private const STORED = 'A &amp; B &lt;LDL';

    private const TYPED = 'A & B <LDL';

    private const TABLES = [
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
        return getenv('INTELIS_TEST_DB_HOST') !== false
            && getenv('INTELIS_TEST_DB_HOST') !== ''
            && getenv('INTELIS_TEST_DB_USER') !== false
            && getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        // ApiService reads VERSION at construction; the app defines it in bootstrap.
        require_once ROOT_PATH . '/app/system/version.php';

        // Config lookups are memoised on disk; a stale entry from an earlier run
        // would answer for this database.
        self::clearFileCache();

        LegacyAppHarness::boot(TestRun::database(self::DATABASE), self::TABLES);
        $this->seedInstanceAndUser();
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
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

    private function seedInstanceAndUser(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'test-instance']);
        // form_vl.result_status is a foreign key; the other form tables carry none.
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
        // The facility types a new install ships with.
        $db->rawQuery(
            "INSERT INTO facility_type (facility_type_id, facility_type_name)
             VALUES (1, 'Health Facility'), (2, 'Testing Lab'), (3, 'Collection Site')"
        );
        // The user sees facility 1 only; a row at facility 2 must never come back.
        $db->insert('user_facility_map', ['user_id' => self::USER, 'facility_id' => 1]);
        foreach ([1, 2] as $facilityId) {
            $db->insert('facility_details', [
                'facility_id' => $facilityId,
                'facility_name' => "Facility $facilityId",
                'status' => 'active',
            ]);
        }
    }

    /** @param array<string, mixed> $overrides */
    private function seedVl(string $artNo, int $facilityId, array $overrides = []): int
    {
        $db = LegacyAppHarness::db();
        $db->insert('form_vl', $overrides + [
            'vlsm_instance_id' => 'test-instance',
            'unique_id' => bin2hex(random_bytes(8)),
            'sample_code' => 'VL-' . $artNo,
            'app_sample_code' => 'APP-' . $artNo,
            'facility_id' => $facilityId,
            'lab_id' => 1,
            'patient_art_no' => $artNo,
            'result_status' => 7,
            'sample_collection_date' => '2026-08-01 09:00:00',
            'last_modified_datetime' => '2026-08-02 09:00:00',
            'request_created_by' => self::USER,
        ]);

        return (int) $db->getInsertId();
    }

    /** @param array<string, mixed> $overrides */
    private function seedEid(string $childId, int $facilityId, array $overrides = []): int
    {
        $db = LegacyAppHarness::db();
        $db->insert('form_eid', $overrides + [
            'vlsm_instance_id' => 'test-instance',
            'unique_id' => bin2hex(random_bytes(8)),
            'sample_code' => 'EID-' . $childId,
            'app_sample_code' => 'APP-' . $childId,
            'facility_id' => $facilityId,
            'lab_id' => 1,
            'child_id' => $childId,
            'result_status' => 7,
            'sample_collection_date' => '2026-08-01 09:00:00',
            'last_modified_datetime' => '2026-08-02 09:00:00',
            'request_created_by' => self::USER,
        ]);

        return (int) $db->getInsertId();
    }

    /** @param array<string, mixed> $overrides */
    private function seedCovid(string $patientId, int $facilityId, array $overrides = []): int
    {
        $db = LegacyAppHarness::db();
        $db->insert('form_covid19', $overrides + [
            'vlsm_instance_id' => 'test-instance',
            'unique_id' => bin2hex(random_bytes(8)),
            'sample_code' => 'C19-' . $patientId,
            'app_sample_code' => 'APP-' . $patientId,
            'facility_id' => $facilityId,
            'lab_id' => 1,
            'patient_id' => $patientId,
            'result' => 'negative',
            'result_status' => 7,
            'sample_collection_date' => '2026-08-01 09:00:00',
            'last_modified_datetime' => '2026-08-02 09:00:00',
            'request_created_by' => self::USER,
        ]);

        return (int) $db->getInsertId();
    }

    /** @param array<string, mixed> $overrides */
    private function seedTb(string $patientId, int $facilityId, array $overrides = []): int
    {
        $db = LegacyAppHarness::db();
        $db->insert('form_tb', $overrides + [
            'vlsm_instance_id' => 'test-instance',
            'unique_id' => bin2hex(random_bytes(8)),
            'sample_code' => 'TB-' . $patientId,
            'sample_code_key' => 1,
            'app_sample_code' => 'APP-' . $patientId,
            'facility_id' => $facilityId,
            'lab_id' => 1,
            'patient_id' => $patientId,
            'result_status' => 7,
            'sample_collection_date' => '2026-08-01 09:00:00',
            'last_modified_datetime' => '2026-08-02 09:00:00',
            'request_created_by' => self::USER,
        ]);

        return (int) $db->getInsertId();
    }

    /** @param array<string, mixed> $overrides */
    private function seedGeneric(string $patientId, int $facilityId, array $overrides = []): int
    {
        $db = LegacyAppHarness::db();
        $db->insert('form_generic', $overrides + [
            'vlsm_instance_id' => 'test-instance',
            'unique_id' => bin2hex(random_bytes(8)),
            'sample_code' => 'GEN-' . $patientId,
            'app_sample_code' => 'APP-' . $patientId,
            'facility_id' => $facilityId,
            'lab_id' => 1,
            'patient_id' => $patientId,
            'result_status' => 7,
            'sample_collection_date' => '2026-08-01 09:00:00',
            'last_modified_datetime' => '2026-08-02 09:00:00',
            'request_created_by' => self::USER,
        ]);

        return (int) $db->getInsertId();
    }

    /**
     * The body goes in as JSON and as the parsed body, so an endpoint that reads
     * $request->getParsedBody() (fetch-recency-vl-results) sees it too.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    /** The HTTP status of the last drive() response. */
    private int $lastStatus = 0;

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

        // The API's own path: the router finds no route for a legacy endpoint,
        // and the fallback runs the file and sets the response status.
        AppRegistry::set('request', $request);
        $noRoute = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new HttpNotFoundException($request);
            }
        };
        $response = (new ApiLegacyFallbackMiddleware())->process($request, $noRoute);
        $this->lastStatus = $response->getStatusCode();

        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private static function row(string $table, string $key, int $id): array
    {
        return LegacyAppHarness::db()->rawQueryOne("SELECT * FROM $table WHERE $key = ?", [$id]) ?? [];
    }

    /**
     * The app sends sampleCollectionDate: [] and sampleStatus: [] on every search.
     * The endpoint must treat that as "no filter", scope to the user's facilities,
     * and stamp what it returned as sent to the source, and only that.
     */
    #[RunInSeparateProcess]
    public function testVlFetchResultsWithEmptyFiltersReturnsFacilityScopedRowsAndStampsThem(): void
    {
        $mine = $this->seedVl('ART-1', 1);
        $mineToo = $this->seedVl('ART-2', 1);
        $elsewhere = $this->seedVl('ART-3', 2);

        $payload = $this->drive('/api/v1.1/vl/fetch-results.php', [
            'sampleCode' => [],
            'sampleCollectionDate' => [],
            'sampleStatus' => [],
        ]);

        self::assertSame('success', $payload['status']);
        self::assertEqualsCanonicalizing(['VL-ART-1', 'VL-ART-2'], array_column($payload['data'], 'sampleCode'));

        foreach ([$mine, $mineToo] as $id) {
            $row = self::row('form_vl', 'vl_sample_id', $id);
            self::assertSame('sent', $row['result_sent_to_source']);
            self::assertNotNull($row['result_sent_to_source_datetime']);
            self::assertNotNull($row['result_dispatched_datetime']);
            self::assertNotNull($row['result_pulled_via_api_datetime']);
        }
        $untouched = self::row('form_vl', 'vl_sample_id', $elsewhere);
        self::assertNull($untouched['result_sent_to_source_datetime']);
        self::assertNull($untouched['result_pulled_via_api_datetime']);
    }

    /**
     * A lab user on the STS signs in to the web with no facility map. The app API
     * reads the user's stored map, never the web session's, so their app still
     * gets their mapped facilities' results when a web session is open too.
     */
    #[RunInSeparateProcess]
    public function testALabUsersWebSessionDoesNotChangeTheirAppResults(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE system_config SET value = 'remoteuser' WHERE name = 'sc_user_type'");
        $db->insert('roles', [
            'role_id' => 3, 'role_name' => 'Lab Technician', 'role_code' => 'LABTECH', 'access_type' => 'testing-lab',
        ]);
        $db->rawQuery('UPDATE user_details SET role_id = 3, testing_lab_id = 1 WHERE user_id = ?', [self::USER]);
        ini_set('session.use_cookies', '0');
        session_start();
        LegacyAppHarness::withSession([
            'userId' => self::USER, 'roleId' => 3, 'roleCode' => 'LABTECH', 'accessType' => 'testing-lab',
            'labId' => 1, 'facilityMap' => null, 'instance' => ['type' => 'remoteuser'],
        ]);
        $this->seedEid('CH-1', 1);
        $this->seedEid('CH-3', 2);

        $payload = $this->drive('/api/v1.1/eid/fetch-results.php', [
            'sampleCode' => [], 'sampleCollectionDate' => [], 'sampleStatus' => [],
        ]);

        self::assertSame(['CH-1'], array_column($payload['data'] ?? [], 'childId'), (string) json_encode($payload));
    }

    /**
     * patientId is the cross-test-type name; on VL it filters patient_art_no. The
     * row the filter left out is in the same facility and must not be stamped:
     * the stamp covers what was returned, not what the user could see.
     */
    #[RunInSeparateProcess]
    public function testVlFetchResultsAcceptsPatientIdAsAliasOfPatientArtNo(): void
    {
        $filteredOut = $this->seedVl('ART-1', 1);
        $this->seedVl('ART-2', 1);

        $payload = $this->drive('/api/v1.1/vl/fetch-results.php', [
            'patientId' => ['ART-2'],
            'sampleCollectionDate' => [],
            'sampleStatus' => [],
        ]);

        self::assertCount(1, $payload['data']);
        self::assertSame('VL-ART-2', $payload['data'][0]['sampleCode']);
        self::assertSame('ART-2', $payload['data'][0]['patientArtNo']);
        self::assertSame('ART-2', $payload['data'][0]['artNo']);

        $row = self::row('form_vl', 'vl_sample_id', $filteredOut);
        self::assertNull($row['result_sent_to_source_datetime']);
        self::assertNull($row['result_dispatched_datetime']);
        self::assertNull($row['result_pulled_via_api_datetime']);
    }

    /**
     * A quote in a filter value is data, not SQL. Unescaped, this payload closes
     * the IN clause and ORs the facility predicate away, so every row in the
     * table comes back, including the one at a facility the user cannot see.
     */
    #[RunInSeparateProcess]
    public function testVlFetchResultsQuotesInFilterValuesAreData(): void
    {
        $this->seedVl('ART-1', 1);
        $this->seedVl('ART-2', 1);
        $this->seedVl('ART-3', 2);

        $payload = $this->drive('/api/v1.1/vl/fetch-results.php', [
            'patientId' => ["ART-1') OR ('1'='1"],
            'sampleCollectionDate' => [],
            'sampleStatus' => [],
        ]);

        self::assertSame('success', $payload['status']);
        self::assertSame([], $payload['data']);
    }

    /**
     * A search screen passes markAsSent: false so that browsing results does not
     * mark them as delivered. The rows come back; nothing is stamped.
     */
    #[RunInSeparateProcess]
    public function testVlFetchResultsWithMarkAsSentFalseReturnsRowsWithoutStampingThem(): void
    {
        $id = $this->seedVl('ART-1', 1);

        $payload = $this->drive('/api/v1.1/vl/fetch-results.php', [
            'sampleCode' => [],
            'sampleCollectionDate' => [],
            'sampleStatus' => [],
            'markAsSent' => false,
        ]);

        self::assertSame('success', $payload['status']);
        self::assertSame(['VL-ART-1'], array_column($payload['data'], 'sampleCode'));

        $row = self::row('form_vl', 'vl_sample_id', $id);
        self::assertNull($row['result_sent_to_source_datetime']);
        self::assertNull($row['result_dispatched_datetime']);
        self::assertNull($row['result_pulled_via_api_datetime']);
    }

    /**
     * limit and offset page through the newest-first list and total counts the
     * whole filtered set, so a client can tell it has not seen everything. The
     * defaults of 100 and 0 are what every deployed app gets without asking.
     */
    #[RunInSeparateProcess]
    public function testVlFetchResultsPagesWithLimitOffsetAndReportsTotal(): void
    {
        $this->seedVl('ART-1', 1, ['last_modified_datetime' => '2026-08-01 09:00:00']);
        $this->seedVl('ART-2', 1, ['last_modified_datetime' => '2026-08-02 09:00:00']);
        $this->seedVl('ART-3', 1, ['last_modified_datetime' => '2026-08-03 09:00:00']);
        $this->seedVl('ART-4', 2);

        $payload = $this->drive('/api/v1.1/vl/fetch-results.php', [
            'sampleCode' => [],
            'sampleCollectionDate' => [],
            'sampleStatus' => [],
            'limit' => 1,
            'offset' => 1,
            'markAsSent' => false,
        ]);

        self::assertSame('success', $payload['status']);
        self::assertSame(['VL-ART-2'], array_column($payload['data'], 'sampleCode'));
        self::assertSame(3, $payload['total']);
        self::assertSame(1, $payload['limit']);
        self::assertSame(1, $payload['offset']);
    }

    /** get-request is the read the app uses to browse; it must not stamp anything. */
    #[RunInSeparateProcess]
    public function testVlGetRequestReturnsRowsWithoutStampingThem(): void
    {
        $id = $this->seedVl('ART-1', 1);

        $payload = $this->drive('/api/v1.1/vl/get-request.php', [
            'patientId' => ['ART-1'],
            'sampleCollectionDate' => [],
            'sampleStatus' => [],
        ]);

        self::assertSame('success', $payload['status']);
        self::assertSame(['ART-1'], array_column($payload['data'], 'patientArtNo'));

        $row = self::row('form_vl', 'vl_sample_id', $id);
        self::assertNull($row['result_sent_to_source_datetime']);
        self::assertNull($row['result_pulled_via_api_datetime']);
    }

    /**
     * On EID, patientId filters child_id, the user's facilities still bound the
     * read, and a rejected sample carries both the reason id and its name.
     */
    #[RunInSeparateProcess]
    public function testEidFetchResultsAcceptsPatientIdAsAliasOfChildIdAndStamps(): void
    {
        LegacyAppHarness::db()->insert('r_eid_sample_rejection_reasons', [
            'rejection_reason_id' => 5,
            'rejection_reason_name' => 'Haemolysed',
            'rejection_reason_status' => 'active',
        ]);
        $this->seedEid('CH-1', 1);
        $wanted = $this->seedEid('CH-2', 1, ['is_sample_rejected' => 'yes', 'reason_for_sample_rejection' => 5]);
        $elsewhere = $this->seedEid('CH-2', 2, ['sample_code' => 'EID-CH-2-F2', 'app_sample_code' => 'APP-CH-2-F2']);

        $payload = $this->drive('/api/v1.1/eid/fetch-results.php', [
            'patientId' => ['CH-2'],
            'sampleCollectionDate' => [],
            'sampleStatus' => [],
        ]);

        self::assertSame('success', $payload['status']);
        self::assertCount(1, $payload['data']);
        self::assertSame('CH-2', $payload['data'][0]['childId']);
        self::assertSame('APP-CH-2', $payload['data'][0]['appSampleCode']);
        self::assertSame('5', (string) $payload['data'][0]['rejectionReasonId']);
        self::assertSame('Haemolysed', $payload['data'][0]['rejectionReason']);
        self::assertSame('sent', self::row('form_eid', 'eid_id', $wanted)['result_sent_to_source']);
        self::assertNull(self::row('form_eid', 'eid_id', $elsewhere)['result_sent_to_source_datetime']);
    }

    /**
     * get-request now takes the same filters as fetch-results on every test type.
     * COVID had only sampleCode, dates and facility, so a patient filter used to
     * return every request the token could see.
     */
    #[RunInSeparateProcess]
    public function testCovidGetRequestFiltersByPatientIdAndStatusWithoutStamping(): void
    {
        $wanted = $this->seedCovid('PT-1', 1);
        $this->seedCovid('PT-2', 1);
        $this->seedCovid('PT-1-F2', 2);

        $payload = $this->drive('/api/v1.1/covid-19/get-request.php', [
            'patientId' => ['PT-1', 'PT-1-F2'],
            'sampleStatus' => [7],
            'sampleCollectionDate' => [],
        ]);

        self::assertSame('success', $payload['status']);
        self::assertSame(['C19-PT-1'], array_column($payload['data'], 'sampleCode'));
        self::assertSame(1, $payload['total']);
        self::assertNull(self::row('form_covid19', 'covid19_id', $wanted)['result_sent_to_source_datetime']);
    }

    /** COVID rows expose the result under both names the app has used. */
    #[RunInSeparateProcess]
    public function testCovidFetchResultsReturnsTestResultAliasAndStamps(): void
    {
        $id = $this->seedCovid('PT-1', 1);
        $this->seedCovid('PT-2', 2);

        $payload = $this->drive('/api/v1.1/covid-19/fetch-results.php', [
            'sampleCode' => [],
            'sampleCollectionDate' => [],
            'sampleStatus' => [],
        ]);

        self::assertSame('success', $payload['status']);
        self::assertCount(1, $payload['data']);
        self::assertSame('negative', $payload['data'][0]['result']);
        self::assertSame('negative', $payload['data'][0]['testResult']);
        self::assertSame('sent', self::row('form_covid19', 'covid19_id', $id)['result_sent_to_source']);
    }

    /** TB stamps the samples it returned, and only those. */
    #[RunInSeparateProcess]
    public function testTbFetchResultsWithMarkAsSentStampsOnlyReturnedSamples(): void
    {
        $mine = $this->seedTb('PT-1', 1);
        $elsewhere = $this->seedTb('PT-2', 2, ['sample_code_key' => 2]);

        $payload = $this->drive('/api/v1.1/tb/fetch-results.php', [
            'sampleCode' => [], 'sampleCollectionDate' => [], 'sampleStatus' => [], 'markAsSent' => true,
        ]);

        self::assertSame('success', $payload['status']);
        self::assertSame(['TB-PT-1'], array_column($payload['data'], 'sampleCode'));
        $row = self::row('form_tb', 'tb_id', $mine);
        self::assertNotNull($row['result_sent_to_source_datetime']);
        self::assertNotNull($row['result_dispatched_datetime']);
        self::assertNotNull($row['result_pulled_via_api_datetime']);
        $untouched = self::row('form_tb', 'tb_id', $elsewhere);
        self::assertNull($untouched['result_sent_to_source_datetime']);
        self::assertNull($untouched['result_dispatched_datetime']);
        self::assertNull($untouched['result_pulled_via_api_datetime']);
    }

    /** Custom Tests stamp the samples they returned, and only those. */
    #[RunInSeparateProcess]
    public function testGenericFetchResultsWithMarkAsSentStampsOnlyReturnedSamples(): void
    {
        $mine = $this->seedGeneric('PT-1', 1);
        $elsewhere = $this->seedGeneric('PT-2', 2);

        $payload = $this->drive('/api/v1.1/generic-tests/fetch-results.php', [
            'sampleCode' => [], 'sampleCollectionDate' => [], 'sampleStatus' => [], 'markAsSent' => true,
        ]);

        self::assertSame('success', $payload['status']);
        self::assertSame(['GEN-PT-1'], array_column($payload['data'], 'sampleCode'));
        $row = self::row('form_generic', 'sample_id', $mine);
        self::assertNotNull($row['result_sent_to_source_datetime']);
        self::assertNotNull($row['result_dispatched_datetime']);
        self::assertNotNull($row['result_pulled_via_api_datetime']);
        $untouched = self::row('form_generic', 'sample_id', $elsewhere);
        self::assertNull($untouched['result_sent_to_source_datetime']);
        self::assertNull($untouched['result_dispatched_datetime']);
        self::assertNull($untouched['result_pulled_via_api_datetime']);
    }

    /**
     * Each stamp is set once: a sample fetched again keeps the time of its first
     * fetch. Other systems read this column.
     */
    #[RunInSeparateProcess]
    public function testVlFetchResultsKeepsTheFirstPulledViaApiTime(): void
    {
        $id = $this->seedVl('ART-1', 1, ['result_pulled_via_api_datetime' => '2020-01-01 00:00:00']);

        $payload = $this->drive('/api/v1.1/vl/fetch-results.php', [
            'sampleCode' => [], 'sampleCollectionDate' => [], 'sampleStatus' => [], 'markAsSent' => true,
        ]);

        self::assertSame('success', $payload['status']);
        self::assertSame(['VL-ART-1'], array_column($payload['data'], 'sampleCode'));
        $row = self::row('form_vl', 'vl_sample_id', $id);
        self::assertSame('2020-01-01 00:00:00', $row['result_pulled_via_api_datetime']);
        self::assertNotNull($row['result_dispatched_datetime']);
    }

    /**
     * The web form stores a lab's "< 40" as "&lt; 40". An API client gets the
     * text the lab typed, not the stored entity.
     */
    #[RunInSeparateProcess]
    public function testVlFetchResultsReturnsStoredTextAsTyped(): void
    {
        $this->seedVl('ART-1', 1, ['result' => '&lt; 40', 'lab_tech_comments' => 'Below &lt;LDL &amp; repeat']);

        $payload = $this->drive('/api/v1.1/vl/fetch-results.php', [
            'sampleCode' => [], 'sampleCollectionDate' => [], 'sampleStatus' => [],
        ]);

        self::assertSame('< 40', $payload['data'][0]['result']);
        self::assertSame('Below <LDL & repeat', $payload['data'][0]['labComments']);
    }

    /** The test rows nested under each COVID-19 sample come back as typed too. */
    #[RunInSeparateProcess]
    public function testCovidGetRequestReturnsNestedTestResultsAsTyped(): void
    {
        $id = $this->seedCovid('PT-1', 1);
        LegacyAppHarness::db()->insert('covid19_tests', [
            'covid19_id' => $id,
            'test_name' => 'Kit A &amp; B',
            'sample_tested_datetime' => '2026-08-02 09:00:00',
            'result' => 'negative',
        ]);

        $payload = $this->drive('/api/v1.1/covid-19/get-request.php', [
            'sampleCode' => [], 'sampleCollectionDate' => [], 'sampleStatus' => [],
        ]);

        self::assertSame('Kit A & B', $payload['data'][0]['c19Tests'][0]['testName'], (string) json_encode($payload));
    }

    /**
     * init fills the app's dropdowns. A facility the web form saved as
     * "R&amp;D Clinic" shows in the app as the name that was typed.
     */
    #[RunInSeparateProcess]
    public function testInitReturnsStoredNamesAsTyped(): void
    {
        // bootstrap.php defines this in the app; init reads the active modules from it.
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', ['modules' => ['vl' => true]]);
        }
        $db = LegacyAppHarness::db();
        $db->insert('geographical_divisions', ['geo_id' => 1, 'geo_name' => 'North', 'geo_status' => 'active']);
        $db->whereEq('facility_id', 1);
        $db->update('facility_details', [
            'facility_name' => 'R&amp;D Clinic',
            'facility_type' => 1,
            'facility_state_id' => 1,
        ]);
        $db->insert('health_facilities', ['test_type' => 'vl', 'facility_id' => 1]);
        $db->insert('r_funding_sources', [
            'funding_source_name' => 'PEPFAR &amp; GF',
            'funding_source_status' => 'active',
        ]);

        $payload = $this->drive('/api/v1.1/init.php', []);

        self::assertSame(1, $payload['status'], (string) json_encode($payload));
        $names = array_column($payload['data']['facilitiesList'] ?? [], 'facility_name');
        self::assertContains('R&D Clinic', $names, (string) json_encode($payload['data']['facilitiesList'] ?? null));
        self::assertNotContains('R&amp;D Clinic', $names);
        self::assertContains('PEPFAR & GF', array_column($payload['data']['fundingSourceList'], 'show'));
    }

    /*
     * Every results endpoint below decodes what the web forms stored. One test
     * each, so dropping the decoding from any of them fails a test.
     */

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function firstRow(array $payload): array
    {
        self::assertSame('success', $payload['status'] ?? null, (string) json_encode($payload));
        self::assertNotEmpty($payload['data'], (string) json_encode($payload));

        return $payload['data'][0];
    }

    #[RunInSeparateProcess]
    public function testVlGetRequestReturnsStoredTextAsTyped(): void
    {
        $this->seedVl('ART-1', 1, ['result' => '&lt; 40', 'lab_tech_comments' => self::STORED]);

        $row = self::firstRow($this->drive('/api/v1.1/vl/get-request.php', [
            'sampleCode' => [], 'sampleCollectionDate' => [], 'sampleStatus' => [],
        ]));

        self::assertSame('< 40', $row['result']);
        self::assertSame(self::TYPED, $row['labComments']);
    }

    #[RunInSeparateProcess]
    public function testCovidFetchResultsReturnsStoredTextAsTyped(): void
    {
        $this->seedCovid('PT-1', 1, ['result' => '&lt; 40', 'lab_tech_comments' => self::STORED]);

        $row = self::firstRow($this->drive('/api/v1.1/covid-19/fetch-results.php', [
            'sampleCode' => [], 'sampleCollectionDate' => [], 'sampleStatus' => [], 'markAsSent' => false,
        ]));

        self::assertSame('< 40', $row['result']);
        self::assertSame('< 40', $row['testResult']);
        self::assertSame(self::TYPED, $row['approverComments']);
    }

    #[RunInSeparateProcess]
    public function testEidFetchResultsReturnsStoredTextAsTyped(): void
    {
        $this->seedEid('CH-1', 1, ['lab_tech_comments' => self::STORED]);

        $row = self::firstRow($this->drive('/api/v1.1/eid/fetch-results.php', [
            'sampleCode' => [], 'sampleCollectionDate' => [], 'sampleStatus' => [], 'markAsSent' => false,
        ]));

        self::assertSame(self::TYPED, $row['approverComments']);
    }

    #[RunInSeparateProcess]
    public function testEidGetRequestReturnsStoredTextAsTyped(): void
    {
        $this->seedEid('CH-1', 1, ['lab_tech_comments' => self::STORED]);

        $row = self::firstRow($this->drive('/api/v1.1/eid/get-request.php', [
            'sampleCode' => [], 'sampleCollectionDate' => [], 'sampleStatus' => [],
        ]));

        self::assertSame(self::TYPED, $row['approverComments']);
    }

    /** @return array<string, array{string, string}> */
    public static function requestDownloads(): array
    {
        return [
            'VL get-request' => ['vl', 'get-request'],
            'VL fetch-results' => ['vl', 'fetch-results'],
            'EID get-request' => ['eid', 'get-request'],
            'EID fetch-results' => ['eid', 'fetch-results'],
        ];
    }

    /** The app decides by this date how long a sample stays on the phone. EID did not send it. */
    #[RunInSeparateProcess]
    #[DataProvider('requestDownloads')]
    public function testDownloadsSayWhenTheSampleChanged(string $test, string $page): void
    {
        $seed = $test === 'vl' ? $this->seedVl(...) : $this->seedEid(...);
        $seed('P-1', 1, ['last_modified_datetime' => '2026-08-01 10:00:00']);

        $payload = $this->drive("/api/v1.1/$test/$page.php", [
            'sampleCode' => [], 'sampleCollectionDate' => [], 'sampleStatus' => [], 'markAsSent' => false,
        ]);

        self::assertSame(['2026-08-01 10:00:00'], array_column($payload['data'], 'lastModifiedDatetime'));
    }

    /** save-request takes locationOfSampleCollection, so a download gives it back under the same name. */
    #[RunInSeparateProcess]
    #[DataProvider('requestDownloads')]
    public function testDownloadsReturnWhereTheSampleWasCollected(string $test, string $page): void
    {
        $seed = $test === 'vl' ? $this->seedVl(...) : $this->seedEid(...);
        $seed('P-1', 1, ['location_of_sample_collection' => 'community']);
        $seed('P-2', 1);

        $payload = $this->drive("/api/v1.1/$test/$page.php", [
            'sampleCode' => [], 'sampleCollectionDate' => [], 'sampleStatus' => [], 'markAsSent' => false,
        ]);

        self::assertSame('success', $payload['status'] ?? null, (string) json_encode($payload));
        self::assertCount(2, $payload['data']);
        $locations = array_column($payload['data'], 'locationOfSampleCollection', 'appSampleCode');
        ksort($locations);
        self::assertSame(['APP-P-1' => 'community', 'APP-P-2' => null], $locations);
    }

    /** save-request takes sampleReordered. A client that posts a downloaded sample without it resets the answer. */
    #[RunInSeparateProcess]
    #[DataProvider('downloadPages')]
    public function testVlDownloadsReturnSampleReordered(string $page): void
    {
        $this->seedVl('P-1', 1, ['sample_reordered' => 'yes']);
        $this->seedVl('P-2', 1, ['sample_reordered' => 'no']);

        $payload = $this->drive("/api/v1.1/vl/$page.php", [
            'sampleCode' => [], 'sampleCollectionDate' => [], 'sampleStatus' => [], 'markAsSent' => false,
        ]);

        self::assertSame('success', $payload['status'] ?? null, (string) json_encode($payload));
        $reordered = array_column($payload['data'], 'sampleReordered', 'appSampleCode');
        ksort($reordered);
        self::assertSame(['APP-P-1' => 'yes', 'APP-P-2' => 'no'], $reordered);
    }

    /** @return array<string, array{string}> */
    public static function downloadPages(): array
    {
        return ['get-request' => ['get-request'], 'fetch-results' => ['fetch-results']];
    }

    /** save-request takes both. Without them, a download shows a gap where the requester gave an answer. */
    #[RunInSeparateProcess]
    #[DataProvider('downloadPages')]
    public function testEidDownloadsReturnTheClinicianAndTheOtherPcrReason(string $page): void
    {
        $this->seedEid('P-1', 1, [
            'clinician_name' => 'Dr Smith',
            'reason_for_repeat_pcr_other' => 'Lost the first result',
        ]);

        $payload = $this->drive("/api/v1.1/eid/$page.php", [
            'sampleCode' => [], 'sampleCollectionDate' => [], 'sampleStatus' => [], 'markAsSent' => false,
        ]);

        self::assertSame('success', $payload['status'] ?? null, (string) json_encode($payload));
        self::assertSame('Dr Smith', $payload['data'][0]['clinicianName'] ?? null);
        self::assertSame('Lost the first result', $payload['data'][0]['reasonForRepeatPcrOther'] ?? null);
    }

    /** @return iterable<string, array{string, string}> */
    public static function everyDownload(): iterable
    {
        foreach (['vl', 'eid', 'covid-19', 'tb', 'generic-tests'] as $test) {
            foreach (['get-request', 'fetch-results'] as $page) {
                yield "$test $page" => [$test, $page];
            }
        }
    }

    /**
     * Two samples with the same lab entries: P-WAIT awaits approval, P-DONE is
     * approved. Every text a lab typed carries SECRET, so a field added to a
     * download later cannot give an unapproved result away unseen.
     *
     * @return array{string, string, array<string, int>} the table, its key and the IDs
     */
    private function seedWaitingAndApproved(string $test): array
    {
        $db = LegacyAppHarness::db();
        $db->insert('r_sample_status', ['status_id' => 8, 'status_name' => 'Awaiting Approval', 'status' => 'active']);
        $lab = [
            'result' => 'SECRET', 'lab_tech_comments' => 'SECRET', 'is_sample_rejected' => 'no',
            // Left from an earlier rejection.
            'reason_for_sample_rejection' => 5, 'rejection_on' => '2026-08-02',
        ];
        $reasons = $test === 'covid-19' ? 'covid19' : ($test === 'generic-tests' ? 'generic' : $test);
        $db->insert("r_{$reasons}_sample_rejection_reasons", [
            'rejection_reason_id' => 5, 'rejection_reason_name' => 'SECRET', 'rejection_type' => 'general',
            'rejection_reason_status' => 'active', 'rejection_reason_code' => 'SECRET',
        ] + ($test === 'generic-tests' ? ['contributed_by_lab_id' => 1] : []));
        [$seed, $table, $key, $more] = match ($test) {
            'vl' => [$this->seedVl(...), 'form_vl', 'vl_sample_id', [
                'result_value_log' => 'SECRET', 'result_value_absolute' => 'SECRET',
                'result_value_absolute_decimal' => 'SECRET', 'vl_result_category' => 'SECRET',
                'result_value_hiv_detection' => 'SECRET',
                'reason_for_result_changes' => 'SECRET', 'reason_for_failure' => 3,
            ]],
            'eid' => [$this->seedEid(...), 'form_eid', 'eid_id', ['reason_for_changing' => 'SECRET']],
            'covid-19' => [$this->seedCovid(...), 'form_covid19', 'covid19_id', [
                'reason_for_changing' => 'SECRET', 'other_diseases' => 'SECRET',
            ]],
            'tb' => [$this->seedTb(...), 'form_tb', 'tb_id', [
                'xpert_mtb_result' => 'SECRET', 'reason_for_changing' => 'SECRET',
            ]],
            'generic-tests' => [$this->seedGeneric(...), 'form_generic', 'sample_id', [
                'final_result_interpretation' => 'SECRET', 'result_unit' => '7',
                'sample_rejection_facility' => 1, 'reason_for_failure' => 3,
                'reason_for_test_result_changes' => 'SECRET', 'approver_comments' => 'SECRET',
                'repeat_sample_collection' => 'SECRET',
            ]],
        };
        $ids = [];
        foreach (['P-WAIT' => 8, 'P-DONE' => 7] as $patient => $status) {
            $codeKey = $test === 'tb' ? ['sample_code_key' => $status] : [];
            $ids[$patient] = $seed($patient, 1, ['result_status' => $status] + $lab + $more + $codeKey);
            match ($test) {
                'covid-19' => $db->insert('covid19_tests', [
                    'covid19_id' => $ids[$patient], 'test_name' => 'PCR', 'result' => 'SECRET',
                    'sample_tested_datetime' => '2026-08-02 09:00:00',
                ]),
                'tb' => $db->insert('tb_tests', [
                    'tb_id' => $ids[$patient], 'lab_id' => 1, 'actual_no' => '1', 'test_result' => 'SECRET',
                ]),
                'generic-tests' => $db->insert('generic_test_results', [
                    'generic_id' => $ids[$patient], 'test_name' => 'PCR', 'result' => 'SECRET',
                ]),
                default => true,
            };
        }
        return [$table, $key, $ids];
    }

    /** @return array<string, array<string, mixed>> the rows by appSampleCode */
    private function download(string $test, string $page): array
    {
        $payload = $this->drive("/api/v1.1/$test/$page.php", [
            'sampleCode' => [], 'sampleCollectionDate' => [], 'sampleStatus' => [],
        ]);
        self::assertSame('success', $payload['status'] ?? null, (string) json_encode($payload));
        self::assertCount(2, $payload['data']);
        return array_column($payload['data'], null, $test === 'generic-tests' && $page === 'get-request'
            ? 'app_sample_code' : 'appSampleCode');
    }

    /** A clinic sees that a result awaits approval, not the result. */
    #[RunInSeparateProcess]
    #[DataProvider('everyDownload')]
    public function testAClinicUserReceivesAResultOnlyOnceItIsApproved(string $test, string $page): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE roles SET access_type = 'collection-site'");
        [$table, $key, $ids] = $this->seedWaitingAndApproved($test);
        $rows = $this->download($test, $page);

        $waiting = $rows['APP-P-WAIT'];
        self::assertStringNotContainsString('SECRET', (string) json_encode($waiting));
        // Fields that hold an ID, a number or a fixed word, and no text of the lab.
        $inWords = [
            'resultUnit', 'result_unit', 'reasonForFailure', 'reason_for_failure', 'recommendedCorrectiveAction',
            'rejectionReasonId', 'sampleRejectionReason', 'rejectionReason', 'rejectionDate',
            'sampleRejectionFacility', 'reason_for_sample_rejection', 'rejection_on', 'sample_rejection_facility',
            'rejection_reason_id', 'rejection_reason_name', 'rejection_type', 'rejection_reason_status',
            'resultVersion', 'contributed_by_lab_id', 'isSampleRejected', 'sampleRejected', 'is_sample_rejected',
        ];
        $held = array_intersect_key($waiting, array_flip($inWords));
        self::assertNotEmpty($held);
        self::assertSame(array_fill_keys(array_keys($held), null), $held);
        // The approved sample still has them.
        self::assertNotContains(null, array_diff_key(
            array_intersect_key($rows['APP-P-DONE'], $held),
            ['recommendedCorrectiveAction' => 1]
        ), (string) json_encode(array_intersect_key($rows['APP-P-DONE'], $held)));
        self::assertEmpty($waiting['result']);
        self::assertSame(8, (int) ($waiting['resultStatus'] ?? $waiting['result_status'] ?? $waiting['status']));
        self::assertSame('SECRET', $rows['APP-P-DONE']['result']);
        // Both rows have the same fields.
        self::assertSame(array_keys($rows['APP-P-DONE']), array_keys($waiting));

        // Only a result the clinic received counts as sent.
        foreach (
            ['result_sent_to_source_datetime', 'result_dispatched_datetime', 'result_pulled_via_api_datetime'] as $date
        ) {
            self::assertSame($page === 'fetch-results' ? [null, 'sent'] : [null, null], array_map(
                static fn(int $id): ?string => self::row($table, $key, $id)[$date] === null ? null : 'sent',
                array_values($ids)
            ), $date);
        }
    }

    #[RunInSeparateProcess]
    public function testVlRecencyResultsGiveAClinicUserOnlyApprovedResults(): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE roles SET access_type = 'collection-site'");
        [, , $ids] = $this->seedWaitingAndApproved('vl');
        LegacyAppHarness::db()->rawQuery("UPDATE form_vl SET external_sample_code = CONCAT('REC-', result_status)");
        self::assertCount(2, $ids);

        $payload = $this->drive('/api/vl/fetch-recency-vl-results.php', ['r' => 'REC-7,REC-8']);
        $rows = array_column($payload['data'], null, 'recency_id');
        self::assertStringNotContainsString('SECRET', (string) json_encode($rows['REC-8']));
        self::assertSame(
            ['Awaiting Approval', null],
            [$rows['REC-8']['sample_status'], $rows['REC-8']['is_sample_rejected']]
        );
        self::assertSame(['SECRET', 'SECRET', 'SECRET'], [
            $rows['REC-7']['result'], $rows['REC-7']['result_value_log'], $rows['REC-7']['rejection_reason'],
        ]);
    }

    /** A lab user, and an integration account whatever its role, still receive every result. */
    #[RunInSeparateProcess]
    #[DataProvider('everyDownload')]
    public function testAnIntegrationAccountReceivesAResultBeforeItsApproval(string $test, string $page): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE roles SET access_type = 'collection-site'");
        LegacyAppHarness::db()->rawQuery("UPDATE user_details SET api_integration_account = 'yes'");
        [$table, $key, $ids] = $this->seedWaitingAndApproved($test);

        self::assertSame('SECRET', $this->download($test, $page)['APP-P-WAIT']['result']);
        $sentOn = self::row($table, $key, $ids['P-WAIT'])['result_sent_to_source_datetime'];
        self::assertSame($page === 'fetch-results', $sentOn !== null);
    }

    #[RunInSeparateProcess]
    #[DataProvider('everyDownload')]
    public function testALabUserReceivesAResultBeforeItsApproval(string $test, string $page): void
    {
        $this->seedWaitingAndApproved($test);
        self::assertSame('SECRET', $this->download($test, $page)['APP-P-WAIT']['result']);
    }

    /** sample-status returns only codes and the status, so the code carries the text. */
    #[RunInSeparateProcess]
    public function testSampleStatusReturnsStoredTextAsTyped(): void
    {
        $this->seedVl('ART-1', 1, ['unique_id' => 'uid-1', 'remote_sample_code' => self::STORED]);

        $row = self::firstRow($this->drive('/api/v1.1/sample-status.php', [
            'testType' => 'vl', 'uniqueId' => ['uid-1'],
        ]));

        self::assertSame(self::TYPED, $row['remoteSampleCode']);
    }

    /** A sample at a facility the user is not mapped to is not reported. */
    #[RunInSeparateProcess]
    public function testSampleStatusReturnsOnlyTheUsersMappedFacilities(): void
    {
        $this->seedVl('ART-1', 1, ['unique_id' => 'uid-1']);
        $this->seedVl('ART-2', 2, ['unique_id' => 'uid-2']);

        $payload = $this->drive('/api/v1.1/sample-status.php', [
            'testType' => 'vl', 'uniqueId' => ['uid-1', 'uid-2'],
        ]);

        self::assertSame('success', $payload['status'], (string) json_encode($payload));
        self::assertSame(['uid-1'], array_column($payload['data'], 'uniqueId'));
    }

    /**
     * An integration account sees every facility, including requests other
     * users created: one account serves many sites.
     */
    #[RunInSeparateProcess]
    public function testSampleStatusForAnIntegrationAccountReturnsEveryFacility(): void
    {
        LegacyAppHarness::db()->rawQuery('DELETE FROM user_facility_map WHERE user_id = ?', [self::USER]);
        LegacyAppHarness::db()->rawQuery(
            "UPDATE user_details SET api_integration_account = 'yes' WHERE user_id = ?",
            [self::USER]
        );
        $this->seedVl('ART-1', 1, ['unique_id' => 'uid-1']);
        $this->seedVl('ART-2', 2, ['unique_id' => 'uid-2', 'request_created_by' => 'someone-else']);

        $payload = $this->drive('/api/v1.1/sample-status.php', [
            'testType' => 'vl', 'uniqueId' => ['uid-1', 'uid-2'],
        ]);

        self::assertSame('success', $payload['status'], (string) json_encode($payload));
        self::assertEqualsCanonicalizing(['uid-1', 'uid-2'], array_column($payload['data'], 'uniqueId'));
    }

    #[RunInSeparateProcess]
    public function testVlRecencyResultsReturnStoredTextAsTyped(): void
    {
        $this->seedVl('ART-1', 1, ['external_sample_code' => 'REC-1', 'result' => '&lt; 40']);

        $row = self::firstRow($this->drive('/api/vl/fetch-recency-vl-results.php', ['r' => 'REC-1']));

        self::assertSame('REC-1', $row['recency_id']);
        self::assertSame('< 40', $row['result']);
    }

    #[RunInSeparateProcess]
    public function testVlRecencyResultsSortByLastModifiedInTheAskedDirection(): void
    {
        $this->seedVl('ART-1', 1, [
            'external_sample_code' => 'REC-1',
            'last_modified_datetime' => '2026-08-01 09:00:00',
        ]);
        $this->seedVl('ART-2', 1, [
            'external_sample_code' => 'REC-2',
            'last_modified_datetime' => '2026-08-03 09:00:00',
        ]);

        $payload = $this->drive('/api/vl/fetch-recency-vl-results.php', [
            'r' => 'REC-1,REC-2',
            'orderSortType' => 'desc',
        ]);

        self::assertSame('success', $payload['status'], (string) json_encode($payload));
        self::assertSame(['REC-2', 'REC-1'], array_column($payload['data'], 'recency_id'));
    }

    /**
     * The sort direction is written into ORDER BY, where escaping protects
     * nothing. Anything but DESC sorts ascending, and no SQL in it runs.
     */
    #[RunInSeparateProcess]
    public function testVlRecencyResultsRunNoSqlSentAsTheSortDirection(): void
    {
        $this->seedVl('ART-1', 1, [
            'external_sample_code' => 'REC-1',
            'last_modified_datetime' => '2026-08-01 09:00:00',
        ]);
        $this->seedVl('ART-2', 1, [
            'external_sample_code' => 'REC-2',
            'last_modified_datetime' => '2026-08-03 09:00:00',
        ]);

        // Run as SQL, the subquery fails with "Subquery returns more than 1 row".
        $payload = $this->drive('/api/vl/fetch-recency-vl-results.php', [
            'r' => 'REC-1,REC-2',
            'orderSortType' => 'DESC, (SELECT 1 UNION SELECT 2)',
        ]);

        self::assertSame('success', $payload['status'], (string) json_encode($payload));
        self::assertSame(['REC-1', 'REC-2'], array_column($payload['data'], 'recency_id'));
    }

    /** A recency ID from a facility the user is not mapped to returns nothing. */
    #[RunInSeparateProcess]
    public function testVlRecencyResultsReturnOnlyTheUsersMappedFacilities(): void
    {
        $this->seedVl('ART-1', 1, ['external_sample_code' => 'REC-1']);
        $this->seedVl('ART-2', 2, ['external_sample_code' => 'REC-2']);

        $payload = $this->drive('/api/vl/fetch-recency-vl-results.php', ['r' => 'REC-1,REC-2']);

        self::assertSame('success', $payload['status'], (string) json_encode($payload));
        self::assertSame(['REC-1'], array_column($payload['data'], 'recency_id'));
    }

    /**
     * An integration account sees every facility, including requests other
     * users created: one account serves many sites.
     */
    #[RunInSeparateProcess]
    public function testVlRecencyResultsForAnIntegrationAccountReturnEveryFacility(): void
    {
        LegacyAppHarness::db()->rawQuery('DELETE FROM user_facility_map WHERE user_id = ?', [self::USER]);
        LegacyAppHarness::db()->rawQuery(
            "UPDATE user_details SET api_integration_account = 'yes' WHERE user_id = ?",
            [self::USER]
        );
        $this->seedVl('ART-1', 1, ['external_sample_code' => 'REC-1']);
        $this->seedVl('ART-2', 2, ['external_sample_code' => 'REC-2', 'request_created_by' => 'someone-else']);

        $payload = $this->drive('/api/vl/fetch-recency-vl-results.php', ['r' => 'REC-1,REC-2']);

        self::assertSame('success', $payload['status'], (string) json_encode($payload));
        self::assertEqualsCanonicalizing(['REC-1', 'REC-2'], array_column($payload['data'], 'recency_id'));
    }

    /** @return array<string, mixed> A facility record with every required field. */
    private static function facilityRecord(string $code, array $overrides = []): array
    {
        return $overrides + [
            'facilityName' => "API Facility $code",
            'facilityCode' => $code,
            'facilityType' => 1,
        ];
    }

    /**
     * The codes of every facility the API saved: all but the two seeded ones, so
     * a facility saved with no code still shows up, as null.
     *
     * @return list<string|null>
     */
    private static function savedFacilityCodes(): array
    {
        $rows = LegacyAppHarness::db()->rawQuery(
            'SELECT facility_code FROM facility_details WHERE facility_id NOT IN (1, 2) ORDER BY facility_id'
        );
        return array_column($rows, 'facility_code');
    }

    /**
     * A record without its name, code or a known type is skipped, whether the
     * field is left out, empty or only spaces. Only the complete record is saved.
     */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesSkipsARecordMissingARequiredField(): void
    {
        $noName = self::facilityRecord('API-1');
        unset($noName['facilityName']);

        $payload = $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            $noName,
            self::facilityRecord('API-2', ['facilityCode' => '']),
            self::facilityRecord('API-3', ['facilityType' => null]),
            self::facilityRecord('API-5', ['facilityName' => '   ']),
            self::facilityRecord('API-6', ['facilityType' => 99]),
            self::facilityRecord('API-7', ['facilityType' => '1.5']),
            self::facilityRecord('API-8', ['facilityType' => true]),
            self::facilityRecord('API-9', ['facilityName' => ['Clinic']]),
            self::facilityRecord('API-10', ['facilityType' => [1]]),
            self::facilityRecord('API-4', ['facilityType' => 2]),
        ]]);

        self::assertSame(['API-4'], self::savedFacilityCodes());
        // An unknown type is reported as such, not as a missing field.
        self::assertSame('Unknown facility type', $payload['data'][5]['message'] ?? null);
        self::assertSame('Missing required fields', $payload['data'][0]['message'] ?? null);
        $saved = LegacyAppHarness::db()->rawQueryOne(
            "SELECT facility_name, facility_code, facility_type FROM facility_details WHERE facility_code = 'API-4'"
        );
        self::assertSame(
            ['facility_name' => 'API Facility API-4', 'facility_code' => 'API-4', 'facility_type' => 2],
            ['facility_name' => $saved['facility_name'], 'facility_code' => $saved['facility_code'],
                'facility_type' => (int) $saved['facility_type']]
        );
        // The response reports each record, the skipped ones included.
        self::assertSame(
            ['failed', 'failed', 'failed', 'failed', 'failed', 'failed', 'failed', 'failed', 'failed', 'success'],
            array_column($payload['data'] ?? [], 'status'),
            (string) json_encode($payload)
        );
    }

    /** With every record skipped, the answer says so for each record. */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesAnswersWhenEveryRecordIsSkipped(): void
    {
        $payload = $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityType' => '']),
        ]]);

        self::assertSame('failed', $payload['status'] ?? null, (string) json_encode($payload));
        self::assertSame('skipped', $payload['data'][0]['action'] ?? null);
        self::assertSame([], self::savedFacilityCodes());
    }

    /** @return list<array<string, mixed>> */
    private static function geoRows(): array
    {
        return LegacyAppHarness::db()->rawQuery(
            'SELECT geo_id, geo_name, geo_parent FROM geographical_divisions ORDER BY geo_id'
        );
    }

    /**
     * The documented facilityState and facilityDistrict are found or added: the
     * state at the top level, the district under it. A second facility in the
     * same state reuses the state.
     */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesAddsTheStateAndTheDistrictUnderIt(): void
    {
        $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => 'North', 'facilityDistrict' => 'Hillside']),
            self::facilityRecord('API-2', ['facilityState' => 'North', 'facilityDistrict' => 'Riverside']),
        ]]);

        $geo = array_column(self::geoRows(), null, 'geo_name');
        self::assertSame(['North', 'Hillside', 'Riverside'], array_keys($geo));
        // Added states and districts are active, so the lists show them.
        self::assertSame(['active', 'active', 'active'], array_column(
            LegacyAppHarness::db()->rawQuery('SELECT geo_status FROM geographical_divisions ORDER BY geo_id'),
            'geo_status'
        ));
        // Each division added is logged under the token user who added it.
        $logged = LegacyAppHarness::db()->rawQuery(
            "SELECT event_type, user_id FROM activity_log
              WHERE event_type IN ('add-province', 'add-district') ORDER BY 1"
        );
        self::assertSame(
            [['add-district', self::USER], ['add-district', self::USER], ['add-province', self::USER]],
            array_map(static fn(array $row): array => [$row['event_type'], $row['user_id']], $logged)
        );
        $northId = (int) $geo['North']['geo_id'];
        self::assertSame('0', (string) $geo['North']['geo_parent']);
        self::assertSame((string) $northId, (string) $geo['Hillside']['geo_parent']);
        self::assertSame((string) $northId, (string) $geo['Riverside']['geo_parent']);

        $saved = LegacyAppHarness::db()->rawQuery(
            'SELECT facility_code, facility_state, facility_district, facility_state_id, facility_district_id
               FROM facility_details WHERE facility_id NOT IN (1, 2) ORDER BY facility_code'
        );
        self::assertSame(
            [
                ['API-1', 'North', 'Hillside', $northId, (int) $geo['Hillside']['geo_id']],
                ['API-2', 'North', 'Riverside', $northId, (int) $geo['Riverside']['geo_id']],
            ],
            array_map(static fn(array $row): array => [
                $row['facility_code'], $row['facility_state'], $row['facility_district'],
                (int) $row['facility_state_id'], (int) $row['facility_district_id'],
            ], $saved)
        );
    }

    /**
     * A district name used in two states is two districts, and a state may
     * share its name with a district elsewhere: each is matched by its parent.
     */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesMatchesDivisionsByParentAsWellAsName(): void
    {
        $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => 'North', 'facilityDistrict' => 'Central']),
            self::facilityRecord('API-2', ['facilityState' => 'South', 'facilityDistrict' => 'Central']),
            self::facilityRecord('API-3', ['facilityState' => 'Central', 'facilityDistrict' => 'Lakeside']),
            self::facilityRecord('API-4', ['facilityState' => 'North', 'facilityDistrict' => 'Central']),
        ]]);

        $geo = self::geoRows();
        $idOf = static function (string $name, int $parent) use ($geo): int {
            $matches = array_values(array_filter(
                $geo,
                static fn(array $row): bool => $row['geo_name'] === $name && (int) $row['geo_parent'] === $parent
            ));
            self::assertCount(1, $matches, "$name under $parent");
            return (int) $matches[0]['geo_id'];
        };
        $north = $idOf('North', 0);
        $south = $idOf('South', 0);
        $centralState = $idOf('Central', 0);
        $centralNorth = $idOf('Central', $north);
        $centralSouth = $idOf('Central', $south);
        $idOf('Lakeside', $centralState);
        self::assertCount(6, $geo);
        self::assertCount(5, array_unique([$north, $south, $centralState, $centralNorth, $centralSouth]));

        $saved = LegacyAppHarness::db()->rawQuery(
            'SELECT facility_code, facility_state_id, facility_district_id FROM facility_details
              WHERE facility_id NOT IN (1, 2) ORDER BY facility_code'
        );
        self::assertSame(
            [[$north, $centralNorth], [$south, $centralSouth], [$centralState, $idOf('Lakeside', $centralState)],
                [$north, $centralNorth]],
            array_map(
                static fn(array $row): array => [(int) $row['facility_state_id'], (int) $row['facility_district_id']],
                $saved
            )
        );
    }

    /** @return array{0: ?string, 1: int} the facility's saved state name and id */
    private static function savedState(string $code): array
    {
        $row = LegacyAppHarness::db()->rawQueryOne(
            'SELECT facility_state, facility_state_id FROM facility_details WHERE facility_code = ?',
            [$code]
        );
        return [$row['facility_state'] ?? null, (int) ($row['facility_state_id'] ?? 0)];
    }

    /** A stored name with a run of spaces matches the same name sent with one. */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesMatchesADivisionStoredWithExtraSpaces(): void
    {
        LegacyAppHarness::db()->insert('geographical_divisions', [
            'geo_id' => 7, 'geo_name' => 'Green  Valley', 'geo_parent' => '0', 'geo_status' => 'active',
        ]);

        $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => 'Green  Valley']),
            self::facilityRecord('API-2', ['facilityState' => 'Green Valley']),
        ]]);

        self::assertCount(1, self::geoRows());
        self::assertSame(['Green  Valley', 7], self::savedState('API-1'));
        self::assertSame(['Green  Valley', 7], self::savedState('API-2'));
    }

    /**
     * When an inactive and an active division match the same name, as a merge
     * leaves them, the facility goes to the active one and the old one stays
     * inactive.
     */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesPrefersTheActiveDivisionOfTwoThatMatch(): void
    {
        $db = LegacyAppHarness::db();
        foreach ([[7, 'Green  Valley', 'inactive'], [8, 'Green Valley', 'active']] as [$id, $name, $status]) {
            $db->insert('geographical_divisions', [
                'geo_id' => $id, 'geo_name' => $name, 'geo_parent' => '0', 'geo_status' => $status,
            ]);
        }

        $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => 'Green Valley']),
        ]]);

        self::assertSame(['Green Valley', 8], self::savedState('API-1'));
        $old = $db->rawQueryOne('SELECT geo_status FROM geographical_divisions WHERE geo_id = 7');
        self::assertSame('inactive', $old['geo_status']);
    }

    /**
     * Starts another user's work in its own process. It runs $before in a
     * transaction and keeps the transaction open until this test's request
     * waits on one of its locks in this database, so the request meets the
     * change uncommitted.
     * It then runs $after and commits, or rolls back when $commit is false.
     *
     * @param list<string> $before
     * @param list<string> $after
     * @return array{0: resource, 1: array<int, resource>, 2: int} the process, its pipes and the insert id
     */
    private static function startOtherBatch(
        array $before,
        array $after = [],
        bool $commit = true,
        ?string $probe = null
    ): array {
        $database = (string) LegacyAppHarness::db()->rawQueryOne('SELECT DATABASE() AS d')['d'];
        $otherBatch = <<<'PHP'
            [, $database, $json] = $argv;
            $work = json_decode($json, true);
            $db = new mysqli(
                (string) getenv('INTELIS_TEST_DB_HOST'),
                (string) getenv('INTELIS_TEST_DB_USER'),
                (string) (getenv('INTELIS_TEST_DB_PASS') ?: ''),
                $database,
                (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306)
            );
            // The locks these tests rely on, gap locks among them, are those
            // of REPEATABLE READ, whatever level the server defaults to.
            $db->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $db->begin_transaction();
            $insertId = 0;
            foreach ($work['before'] as $sql) {
                $db->query($sql);
                $insertId = $insertId ?: (int) $db->insert_id;
            }
            echo $insertId, "\n";
            fflush(STDOUT);
            $waited = false;
            for ($try = 0; $try < 400 && !$waited; $try++) {
                usleep(50000);
                $waited = (int) $db->query(
                    "SELECT COUNT(*) FROM performance_schema.data_lock_waits w
                       JOIN performance_schema.data_locks l
                         ON l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID
                      WHERE l.OBJECT_SCHEMA = DATABASE()"
                )->fetch_row()[0] > 0;
            }
            if ($work['probe'] !== null) {
                echo (string) $db->query($work['probe'])->fetch_row()[0], "\n";
            }
            foreach ($work['after'] as $sql) {
                $db->query($sql);
            }
            $work['commit'] ? $db->commit() : $db->rollback();
            echo $waited ? 'waited' : 'not waited', "\n";
            PHP;
        $work = json_encode(
            ['before' => $before, 'after' => $after, 'commit' => $commit, 'probe' => $probe],
            JSON_THROW_ON_ERROR
        );
        $process = proc_open([PHP_BINARY, '-r', $otherBatch, $database, $work], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $insertId = (int) trim((string) fgets($pipes[1]));
        return [$process, $pipes, $insertId];
    }

    /**
     * Waits for the other batch to commit and checks that the request did wait
     * on its lock. Returns what the probe printed, if one was given.
     *
     * @param resource $process
     * @param array<int, resource> $pipes
     * @return list<string>
     */
    private static function finishOtherBatch($process, array $pipes): array
    {
        $lines = [];
        while (($line = fgets($pipes[1])) !== false) {
            $lines[] = trim($line);
        }
        fclose($pipes[1]);
        proc_close($process);
        $outcome = array_pop($lines);
        self::assertSame('waited', $outcome, 'the request never met the uncommitted change');
        return $lines;
    }

    /**
     * The lookup's guard against an equivalent name added meanwhile is the
     * gap lock of REPEATABLE READ. The batch asks for that level, so a
     * connection set to READ COMMITTED still takes next-key locks on the rows
     * it scanned, not locks on the rows alone.
     */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesLocksTheGapsItScansUnderReadCommittedToo(): void
    {
        $db = LegacyAppHarness::db();
        foreach ([[5, 'East'], [6, 'West'], [7, 'North']] as [$id, $name]) {
            $db->insert('geographical_divisions', [
                'geo_id' => $id, 'geo_name' => $name, 'geo_parent' => '0', 'geo_status' => 'active',
            ]);
        }
        $db->rawQuery('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        // Holding North makes the request's scan wait there, holding the rows
        // before it. The probe counts the request's locks on those rows that
        // cover the gap before the row as well.
        [$process, $pipes] = self::startOtherBatch(
            ['SELECT geo_id FROM geographical_divisions WHERE geo_id = 7 FOR UPDATE'],
            [],
            true,
            "SELECT COUNT(*) FROM performance_schema.data_locks
              WHERE OBJECT_SCHEMA = DATABASE() AND OBJECT_NAME = 'geographical_divisions'
                AND LOCK_TYPE = 'RECORD' AND LOCK_MODE NOT LIKE '%REC_NOT_GAP%'
                AND THREAD_ID <> PS_CURRENT_THREAD_ID()"
        );

        $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => 'South']),
        ]]);
        [$gapLocks] = self::finishOtherBatch($process, $pipes);

        self::assertGreaterThan(0, (int) $gapLocks, 'the lookup took no gap locks');
        self::assertSame(['API-1'], self::savedFacilityCodes());
    }

    /**
     * A merge another user saves while this batch runs makes the state this
     * batch found inactive. The batch reads the status under the row's lock,
     * so it sees the merge and skips that record. The other record saves.
     */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesSkipsAStateMergedAwayWhileItSaves(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('geographical_divisions', [
            'geo_id' => 7, 'geo_name' => 'North', 'geo_parent' => '0', 'geo_status' => 'active',
        ]);
        [$process, $pipes] = self::startOtherBatch(
            ["UPDATE geographical_divisions SET geo_status = 'inactive' WHERE geo_id = 7"]
        );

        $payload = $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-0', ['facilityState' => 'West']),
            self::facilityRecord('API-1', ['facilityState' => 'North']),
        ]]);
        self::finishOtherBatch($process, $pipes);

        self::assertSame('skipped', $payload['data'][1]['action'] ?? null, (string) json_encode($payload));
        self::assertSame('Inactive province or district', $payload['data'][1]['message'] ?? null);
        self::assertSame(['API-0'], self::savedFacilityCodes());
        $state = $db->rawQueryOne('SELECT geo_status FROM geographical_divisions WHERE geo_id = 7');
        self::assertSame('inactive', $state['geo_status']);
    }

    /** @return array<string, array{string}> */
    public static function districtEdits(): array
    {
        return [
            'moved to another state' => ['UPDATE geographical_divisions SET geo_parent = 9 WHERE geo_id = 8'],
            'renamed' => ["UPDATE geographical_divisions SET geo_name = 'Hillside West' WHERE geo_id = 8"],
        ];
    }

    /**
     * Another user moves the district to another state, or renames it, while
     * this batch runs. The batch waits for that change and reads the district
     * as it now is: no Hillside is left under North, so it adds one there rather
     * than pair North with another state's district. The earlier record
     * saves as usual.
     */
    #[RunInSeparateProcess]
    #[DataProvider('districtEdits')]
    public function testSaveFacilitiesReadsADistrictEditedWhileItSavesAsItNowIs(string $edit): void
    {
        $db = LegacyAppHarness::db();
        foreach ([[7, 'North', '0'], [8, 'Hillside', '7'], [9, 'South', '0']] as [$id, $name, $parent]) {
            $db->insert('geographical_divisions', [
                'geo_id' => $id, 'geo_name' => $name, 'geo_parent' => $parent, 'geo_status' => 'active',
            ]);
        }
        [$process, $pipes] = self::startOtherBatch([$edit]);

        $payload = $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-0', ['facilityState' => 'West']),
            self::facilityRecord('API-1', ['facilityState' => 'North', 'facilityDistrict' => 'Hillside']),
        ]]);
        self::finishOtherBatch($process, $pipes);

        self::assertSame('success', $payload['status'] ?? null, (string) json_encode($payload));
        self::assertSame(['API-0', 'API-1'], self::savedFacilityCodes());
        $saved = $db->rawQueryOne(
            'SELECT facility_state_id, facility_district_id FROM facility_details WHERE facility_code = ?',
            ['API-1']
        );
        $district = $db->rawQueryOne(
            'SELECT geo_name, geo_parent FROM geographical_divisions WHERE geo_id = ?',
            [(int) $saved['facility_district_id']]
        );
        self::assertSame(7, (int) $saved['facility_state_id']);
        self::assertNotSame(8, (int) $saved['facility_district_id']);
        self::assertSame(['Hillside', '7'], [$district['geo_name'], (string) $district['geo_parent']]);
    }

    /**
     * Another user adds "New  Town" (two spaces) while this batch adds "New
     * Town". The unique key tells the two spellings apart, so only the
     * locking lookup keeps them from becoming two divisions: the batch waits
     * for that insert and reuses the row.
     */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesReusesAnEquivalentNameAnotherUserAddsAtTheSameTime(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('geographical_divisions', [
            'geo_id' => 7, 'geo_name' => 'North', 'geo_parent' => '0', 'geo_status' => 'active',
        ]);
        [$process, $pipes, $otherId] = self::startOtherBatch(
            [
                "INSERT INTO geographical_divisions (geo_name, geo_parent, geo_status)
                 VALUES ('New  Town', '7', 'active')",
            ]
        );

        $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => 'North', 'facilityDistrict' => 'New Town']),
        ]]);
        self::finishOtherBatch($process, $pipes);

        self::assertCount(2, self::geoRows());
        $saved = $db->rawQueryOne(
            'SELECT facility_district, facility_district_id FROM facility_details WHERE facility_code = ?',
            ['API-1']
        );
        self::assertSame(['New  Town', $otherId], [$saved['facility_district'], (int) $saved['facility_district_id']]);
    }

    /**
     * A lock wait that times out fails one statement, not the transaction, so
     * the batch rolls itself back. Nothing it did before survives: not the
     * earlier facility, nor the state it added, nor that state's log entry.
     */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesRollsBackTheBatchAfterALockWaitTimeout(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery('SET SESSION innodb_lock_wait_timeout = 1');
        // The other user's uncommitted facility holds the code the second
        // record uses, so that record's insert waits until it times out.
        [$process, $pipes] = self::startOtherBatch(
            [
                "INSERT INTO facility_details (facility_name, facility_code, facility_type, status)
                 VALUES ('Other', 'API-1', 1, 'active')",
            ],
            ['SELECT SLEEP(3)'],
            false
        );

        $payload = $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-0', ['facilityState' => 'West']),
            self::facilityRecord('API-1'),
        ]]);
        self::finishOtherBatch($process, $pipes);

        self::assertSame(200, $this->lastStatus);
        self::assertSame(
            'Another change was being saved at the same time, so nothing was saved. Send the request again.',
            $payload['error'] ?? null,
            (string) json_encode($payload)
        );
        self::assertSame([], self::savedFacilityCodes());
        self::assertSame([], self::geoRows());
        self::assertSame(0, (int) $db->rawQueryOne(
            "SELECT COUNT(*) AS n FROM activity_log WHERE event_type = 'add-province'"
        )['n']);
    }

    /**
     * The activity log entry for a division added is part of the batch. When
     * its insert times out on another user's lock, the batch rolls back with
     * it rather than save the division and facility without their entry.
     */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesRollsBackWhenTheDivisionLogEntryTimesOut(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery('SET SESSION innodb_lock_wait_timeout = 1');
        [$process, $pipes] = self::startOtherBatch(
            ['SELECT COUNT(*) FROM activity_log FOR UPDATE'],
            ['SELECT SLEEP(3)'],
            false
        );

        $payload = $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => 'West']),
        ]]);
        self::finishOtherBatch($process, $pipes);

        self::assertSame(
            'Another change was being saved at the same time, so nothing was saved. Send the request again.',
            $payload['error'] ?? null,
            (string) json_encode($payload)
        );
        self::assertSame([], self::savedFacilityCodes());
        self::assertSame([], self::geoRows());
    }

    /**
     * A deadlock with another user's change, such as a merge that locks the
     * divisions in another order, saves nothing. The answer, still HTTP 200,
     * asks for the request to be sent again.
     */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesAsksForARetryAfterADeadlock(): void
    {
        $db = LegacyAppHarness::db();
        foreach ([[7, 'North'], [8, 'South']] as [$id, $name]) {
            $db->insert('geographical_divisions', [
                'geo_id' => $id, 'geo_name' => $name, 'geo_parent' => '0', 'geo_status' => 'active',
            ]);
        }
        // The other user's transaction writes more rows, so MySQL ends this
        // request's transaction, the smaller one, to break the deadlock.
        $before = [];
        for ($n = 1; $n <= 200; $n++) {
            $before[] = "INSERT INTO geographical_divisions (geo_name, geo_parent, geo_status)
                         VALUES ('Filler $n', '999', 'active')";
        }
        $before[] = 'SELECT geo_id FROM geographical_divisions WHERE geo_id = 8 FOR UPDATE';
        [$process, $pipes] = self::startOtherBatch(
            $before,
            ['SELECT geo_id FROM geographical_divisions WHERE geo_id = 7 FOR UPDATE'],
            false
        );

        $payload = $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => 'North']),
        ]]);
        self::finishOtherBatch($process, $pipes);

        self::assertSame(200, $this->lastStatus);
        self::assertSame('failed', $payload['status'] ?? null, (string) json_encode($payload));
        self::assertSame(
            'Another change was being saved at the same time, so nothing was saved. Send the request again.',
            $payload['error'] ?? null
        );
        self::assertSame([], self::savedFacilityCodes());
    }

    /**
     * Another batch adds the same new state while this one runs. Its insert is
     * not yet committed, so this batch's lookup misses it and its insert waits
     * on the row. The batch then reuses that row instead of failing on the
     * unique name and parent, keeps that row's spelling, and logs no addition
     * of its own.
     */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesReusesAStateAnotherBatchAddsAtTheSameTime(): void
    {
        [$process, $pipes, $otherId] = self::startOtherBatch(
            ["INSERT INTO geographical_divisions (geo_name, geo_parent, geo_status) VALUES ('Côte', '0', 'active')"]
        );
        self::assertGreaterThan(0, $otherId, 'the other batch added no row');

        $payload = $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => 'cote']),
        ]]);
        self::finishOtherBatch($process, $pipes);

        self::assertSame('success', $payload['status'] ?? null, (string) json_encode($payload));
        self::assertCount(1, self::geoRows());
        self::assertSame(['Côte', $otherId], self::savedState('API-1'));
        self::assertSame(0, (int) LegacyAppHarness::db()->rawQueryOne(
            "SELECT COUNT(*) AS n FROM activity_log WHERE event_type = 'add-province'"
        )['n']);
    }

    /**
     * Names arrive HTML-encoded. A division stored before that, in plain text,
     * is still matched, not added again with the encoded spelling.
     */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesMatchesADivisionStoredAsPlainText(): void
    {
        LegacyAppHarness::db()->insert('geographical_divisions', [
            'geo_id' => 7, 'geo_name' => 'A & B', 'geo_parent' => '0', 'geo_status' => 'active',
        ]);

        $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => 'A & B']),
        ]]);

        self::assertCount(1, self::geoRows());
        self::assertSame(['A & B', 7], self::savedState('API-1'));
    }

    /** A state of no-break spaces alone is no state: no unnamed division is added. */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesAddsNoDivisionForAStateOfSpacesAlone(): void
    {
        $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => '&nbsp;', 'facilityDistrict' => "\u{00A0}"]),
        ]]);

        self::assertSame(['API-1'], self::savedFacilityCodes());
        self::assertSame([], self::geoRows());
    }

    /** A district id sent with a state but no district does not survive. */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesDropsADistrictIdSentWithoutADistrict(): void
    {
        $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', [
                'facilityState' => 'North', 'facilityStateId' => 99, 'facilityDistrictId' => 98,
            ]),
        ]]);

        $north = (int) self::geoRows()[0]['geo_id'];
        $saved = LegacyAppHarness::db()->rawQueryOne(
            'SELECT facility_state_id, facility_district_id FROM facility_details WHERE facility_code = ?',
            ['API-1']
        );
        self::assertSame([$north, null], [(int) $saved['facility_state_id'], $saved['facility_district_id']]);
    }

    /**
     * A name longer than the 255 characters its columns hold is not cut short
     * into another division's name: the record is skipped.
     */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesSkipsADivisionNameTooLongToStore(): void
    {
        $long = str_repeat('a', 256);
        $payload = $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => $long . 'x']),
            self::facilityRecord('API-2', ['facilityState' => 'North', 'facilityDistrict' => $long . 'y']),
            self::facilityRecord('API-3', ['facilityState' => str_repeat('b', 255)]),
        ]]);

        foreach ([0, 1] as $index) {
            self::assertSame('Province or district name is too long', $payload['data'][$index]['message'] ?? null);
        }
        self::assertSame(['API-3'], self::savedFacilityCodes());
        self::assertSame([str_repeat('b', 255)], array_column(self::geoRows(), 'geo_name'));
    }

    /**
     * A stored name with a double space matches the same name sent with one,
     * but its spelling is a character longer. When that spelling cannot fit
     * the facility's column, the record is skipped, not saved cut short.
     */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesSkipsAStoredSpellingTooLongForTheFacility(): void
    {
        $half = str_repeat('a', 127);
        LegacyAppHarness::db()->insert('geographical_divisions', [
            'geo_id' => 7, 'geo_name' => $half . '  ' . $half, 'geo_parent' => '0', 'geo_status' => 'active',
        ]);

        $payload = $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => $half . ' ' . $half, 'facilityDistrict' => 'Hillside']),
        ]]);

        self::assertSame('Province or district name is too long', $payload['data'][0]['message'] ?? null);
        self::assertSame([], self::savedFacilityCodes());
        self::assertCount(1, self::geoRows());
        self::assertSame(0, (int) LegacyAppHarness::db()->rawQueryOne(
            "SELECT COUNT(*) AS n FROM activity_log WHERE event_type IN ('add-province', 'add-district')"
        )['n']);
    }

    /**
     * A skipped record leaves nothing behind: the state it added before its
     * district was found too long is undone, with that state's log entry.
     * What the records before and after it saved is kept: their facilities,
     * the states they added and those states' log entries.
     */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesUndoesTheDivisionsOfASkippedRecord(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('geographical_divisions', [
            'geo_id' => 7, 'geo_name' => 'North', 'geo_parent' => '0', 'geo_status' => 'active',
        ]);
        $db->insert('geographical_divisions', [
            'geo_id' => 8, 'geo_name' => 'Hillside', 'geo_parent' => '7', 'geo_status' => 'inactive',
        ]);

        $payload = $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-0', ['facilityState' => 'East']),
            self::facilityRecord('API-1', ['facilityState' => 'West', 'facilityDistrict' => str_repeat('d', 256)]),
            self::facilityRecord('API-2', ['facilityState' => 'South']),
        ]]);

        self::assertSame('Province or district name is too long', $payload['data'][1]['message'] ?? null);
        self::assertSame(['API-0', 'API-2'], self::savedFacilityCodes());
        self::assertSame(['North', 'Hillside', 'East', 'South'], array_column(self::geoRows(), 'geo_name'));
        self::assertSame(2, (int) $db->rawQueryOne(
            "SELECT COUNT(*) AS n FROM activity_log WHERE event_type IN ('add-province', 'add-district')"
        )['n']);
    }

    /**
     * A name stored in plain text matches even when the encoded name sent is
     * over 255 characters: only the stored spelling has to fit.
     */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesMatchesAPlainTextNameWhoseEncodedFormIsLonger(): void
    {
        $name = str_repeat('a', 250) . ' & B';
        LegacyAppHarness::db()->insert('geographical_divisions', [
            'geo_id' => 7, 'geo_name' => $name, 'geo_parent' => '0', 'geo_status' => 'active',
        ]);

        $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => $name]),
        ]]);

        self::assertSame([$name, 7], self::savedState('API-1'));
    }

    /** @return array<string, array{string, bool}> */
    public static function legacyTopLevelStatuses(): array
    {
        return ['active' => ['active', true], 'inactive' => ['inactive', false]];
    }

    /**
     * A province saved with an empty parent, the form from before the parent
     * defaulted to 0, is still a top-level province. It is reused when active
     * and skips the record when inactive, never added a second time.
     */
    #[RunInSeparateProcess]
    #[DataProvider('legacyTopLevelStatuses')]
    public function testSaveFacilitiesMatchesAProvinceStoredWithAnEmptyParent(string $status, bool $saved): void
    {
        LegacyAppHarness::db()->insert('geographical_divisions', [
            'geo_id' => 7, 'geo_name' => 'North', 'geo_parent' => '', 'geo_status' => $status,
        ]);

        $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => 'North']),
        ]]);

        self::assertCount(1, self::geoRows());
        self::assertSame($saved ? ['API-1'] : [], self::savedFacilityCodes());
        if ($saved) {
            self::assertSame(['North', 7], self::savedState('API-1'));
        }
    }

    /**
     * A no-break space between the words of a division name is a space, not
     * deleted as the input cleaner deletes it elsewhere: "Green Valley" sent
     * with one still matches the stored "Green Valley", active or inactive.
     */
    #[RunInSeparateProcess]
    #[DataProvider('legacyTopLevelStatuses')]
    public function testSaveFacilitiesMatchesANameSentWithANoBreakSpace(string $status, bool $saved): void
    {
        LegacyAppHarness::db()->insert('geographical_divisions', [
            'geo_id' => 7, 'geo_name' => 'Green Valley', 'geo_parent' => '0', 'geo_status' => $status,
        ]);

        $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => "Green\u{00A0}Valley"]),
        ]]);

        self::assertSame(['Green Valley'], array_column(self::geoRows(), 'geo_name'));
        self::assertSame($saved ? ['API-1'] : [], self::savedFacilityCodes());
    }

    /**
     * The tracked request records the division name this request used, not
     * the one the input cleaner joined.
     */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesTracksTheCorrectedDivisionName(): void
    {
        $payload = $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => "Green\u{00A0}Valley"]),
        ]]);

        $transactionId = (string) ($payload['transactionId'] ?? '');
        self::assertNotSame('', $transactionId);
        $directory = ApiTrackingStorageUtility::dayDirectory('requests', date('Y-m-d H:i:s'));
        try {
            $tracked = json_decode(ArchiveUtility::findAndDecompressArchive($directory, "$transactionId.json"), true);
        } finally {
            foreach (glob("$directory/$transactionId.json*") ?: [] as $file) {
                unlink($file);
            }
        }
        self::assertSame('Green Valley', $tracked['data'][0]['facilityState'] ?? null);
    }

    /**
     * The facility keeps a matched division's name exactly as stored, a
     * leading space included, so pages that compare it with the division's
     * own name character for character still find it.
     */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesKeepsTheStoredNameUntrimmed(): void
    {
        LegacyAppHarness::db()->insert('geographical_divisions', [
            'geo_id' => 7, 'geo_name' => ' North', 'geo_parent' => '0', 'geo_status' => 'active',
        ]);

        $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => 'North']),
        ]]);

        self::assertSame([' North', 7], self::savedState('API-1'));
    }

    /** A stored status in another case counts as active, as it does in the lists. */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesTreatsAStatusInAnotherCaseAsActive(): void
    {
        LegacyAppHarness::db()->insert('geographical_divisions', [
            'geo_id' => 7, 'geo_name' => 'North', 'geo_parent' => '0', 'geo_status' => 'Active',
        ]);

        $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => 'North']),
        ]]);

        self::assertSame(['North', 7], self::savedState('API-1'));
    }

    /** A district of no-break spaces alone, under a real state, is no district. */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesAddsNoDistrictOfSpacesAlone(): void
    {
        $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => 'North', 'facilityDistrict' => '&nbsp;']),
        ]]);

        self::assertSame(['North'], array_column(self::geoRows(), 'geo_name'));
        $saved = LegacyAppHarness::db()->rawQueryOne(
            'SELECT facility_district, facility_district_id FROM facility_details WHERE facility_code = ?',
            ['API-1']
        );
        self::assertSame([null, null], [$saved['facility_district'], $saved['facility_district_id']]);
    }

    /**
     * A district sent without a state is kept as text, so it too must fit
     * its column. An over-long one skips its record. The next record saves.
     */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesSkipsAnOverLongDistrictWithoutAState(): void
    {
        $payload = $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityDistrict' => str_repeat('d', 256)]),
            self::facilityRecord('API-2', ['facilityDistrict' => str_repeat('d', 255)]),
        ]]);

        self::assertSame('Province or district name is too long', $payload['data'][0]['message'] ?? null);
        self::assertSame(['API-2'], self::savedFacilityCodes());
    }

    /** A district sent without a state is kept as text, with no division added. */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesKeepsADistrictWithoutAStateAsText(): void
    {
        $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', [
                'facilityDistrict' => 'Hillside', 'facilityStateId' => 99, 'facilityDistrictId' => 98,
            ]),
        ]]);

        self::assertSame([], self::geoRows());
        $saved = LegacyAppHarness::db()->rawQueryOne(
            'SELECT facility_district, facility_district_id, facility_state_id FROM facility_details
              WHERE facility_code = ?',
            ['API-1']
        );
        self::assertSame(
            ['Hillside', null, null],
            [$saved['facility_district'], $saved['facility_district_id'], $saved['facility_state_id']]
        );
    }

    /** A state named "0" is a name, not a missing value. */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesKeepsAStateNamedZero(): void
    {
        $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => '0', 'state' => 'North']),
        ]]);

        $geo = self::geoRows();
        self::assertSame(['0'], array_column($geo, 'geo_name'));
        self::assertSame(['0', (int) $geo[0]['geo_id']], self::savedState('API-1'));
    }

    /** A caller that sends the old state key is saved, not refused with an error. */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesStillReadsTheOldStateKey(): void
    {
        $payload = $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['state' => 'North']),
        ]]);

        self::assertSame('success', $payload['status'] ?? null, (string) json_encode($payload));
        $geo = self::geoRows();
        self::assertSame([['North', '0']], array_map(
            static fn(array $row): array => [$row['geo_name'], (string) $row['geo_parent']],
            $geo
        ));
        self::assertSame(['North', (int) $geo[0]['geo_id']], self::savedState('API-1'));
    }

    /** A facility sent without a state adds no unnamed state or district. */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesWithoutAStateAddsNoDivision(): void
    {
        $this->drive('/api/v1.1/save-facilities.php', ['data' => [self::facilityRecord('API-1')]]);

        self::assertSame(['API-1'], self::savedFacilityCodes());
        self::assertSame([], self::geoRows());
    }

    /** A user whose role lacks the add-facility privilege saves nothing. */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesRefusesAUserWithoutTheAddFacilityPrivilege(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('roles', [
            'role_id' => 4, 'role_name' => 'API User', 'role_code' => 'API', 'access_type' => 'testing-lab',
        ]);
        $db->rawQuery('UPDATE user_details SET role_id = 4 WHERE user_id = ?', [self::USER]);

        $payload = $this->drive('/api/v1.1/save-facilities.php', ['data' => [self::facilityRecord('API-1')]]);

        self::assertSame(200, $this->lastStatus);
        self::assertSame('failed', $payload['status'] ?? null, (string) json_encode($payload));
        self::assertSame('You do not have permission to perform this action.', $payload['error'] ?? null);
        self::assertSame([], self::savedFacilityCodes());
    }

    /** @return array<string, array{string}> both instance types the app treats as an STS */
    public static function stsInstanceTypes(): array
    {
        return ['remoteuser' => ['remoteuser'], 'stsmode' => ['stsmode']];
    }

    /** Gives role 4 the add-facility privilege and moves the test user to it. */
    private static function grantAddFacilityToRole(
        string $roleCode,
        ?string $accessType,
        string $privilegeName = '/facilities/add-facility.php'
    ): void {
        $db = LegacyAppHarness::db();
        $db->insert('roles', [
            'role_id' => 4, 'role_name' => 'Role 4', 'role_code' => $roleCode, 'access_type' => $accessType,
        ]);
        $db->insert('resources', ['resource_id' => 'facilities', 'module' => 'admin', 'display_name' => 'Facilities']);
        $db->insert('privileges', [
            'privilege_id' => 5, 'resource_id' => 'facilities',
            'privilege_name' => $privilegeName, 'display_name' => 'Add',
        ]);
        $db->insert('roles_privileges_map', ['role_id' => 4, 'privilege_id' => 5]);
        $db->rawQuery('UPDATE user_details SET role_id = 4 WHERE user_id = ?', [self::USER]);
    }

    /**
     * On an STS working as a lab, a lab operator may not add facilities even
     * when their role grants the page: the web app limits them to users and
     * instruments.
     */
    #[RunInSeparateProcess]
    #[DataProvider('stsInstanceTypes')]
    public function testSaveFacilitiesRefusesALabOperatorOnAnSts(string $stsType): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE system_config SET value = ? WHERE name = 'sc_user_type'", [$stsType]);
        self::grantAddFacilityToRole('LABTECH', 'testing-lab');

        $payload = $this->drive('/api/v1.1/save-facilities.php', ['data' => [self::facilityRecord('API-1')]]);

        self::assertSame('You do not have permission to perform this action.', $payload['error'] ?? null);
        self::assertSame([], self::savedFacilityCodes());
    }

    /** An API account granted the privilege is not a lab operator, on an STS too. */
    #[RunInSeparateProcess]
    #[DataProvider('stsInstanceTypes')]
    public function testSaveFacilitiesAllowsAnApiAccountOnAnSts(string $stsType): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE system_config SET value = ? WHERE name = 'sc_user_type'", [$stsType]);
        self::grantAddFacilityToRole('API', 'testing-lab');

        $this->drive('/api/v1.1/save-facilities.php', ['data' => [self::facilityRecord('API-1')]]);

        self::assertSame(['API-1'], self::savedFacilityCodes());
    }

    /**
     * The bearer token decides, not a browser session sent along with it: an
     * admin's session does not lend its access to a token without the privilege.
     */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesIgnoresAnAdminSessionSentWithTheToken(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('roles', [
            'role_id' => 4, 'role_name' => 'API User', 'role_code' => 'API', 'access_type' => 'testing-lab',
        ]);
        $db->rawQuery('UPDATE user_details SET role_id = 4 WHERE user_id = ?', [self::USER]);
        $_SESSION['roleId'] = 1;
        $_SESSION['privileges'] = ['/facilities/add-facility.php' => '/facilities/add-facility.php'];
        $_SESSION['acl'][hash('sha256', '/facilities/add-facility.php')] = true;

        $payload = $this->drive('/api/v1.1/save-facilities.php', ['data' => [self::facilityRecord('API-1')]]);

        self::assertSame('You do not have permission to perform this action.', $payload['error'] ?? null);
        self::assertSame([], self::savedFacilityCodes());
    }

    /**
     * The STS check reads the instance type from the system config. A session
     * made before the instance became an STS does not let a lab operator in.
     */
    #[RunInSeparateProcess]
    #[DataProvider('stsInstanceTypes')]
    public function testSaveFacilitiesRefusesALabOperatorWhoseSessionPredatesTheSts(string $stsType): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE system_config SET value = ? WHERE name = 'sc_user_type'", [$stsType]);
        self::grantAddFacilityToRole('LABTECH', 'testing-lab');
        $_SESSION['instance']['type'] = 'lismode';

        $payload = $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => 'North']),
        ]]);

        self::assertSame('You do not have permission to perform this action.', $payload['error'] ?? null);
        self::assertSame([], self::savedFacilityCodes());
        self::assertSame([], self::geoRows());
    }

    /**
     * A role with no access type takes the default the system config gives,
     * not the one a session made before the instance became an STS gives.
     */
    #[RunInSeparateProcess]
    #[DataProvider('stsInstanceTypes')]
    public function testSaveFacilitiesReadsAMissingAccessTypeFromTheConfig(string $stsType): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE system_config SET value = ? WHERE name = 'sc_user_type'", [$stsType]);
        self::grantAddFacilityToRole('LABTECH', null);
        $_SESSION['instance']['type'] = 'lismode';

        $this->drive('/api/v1.1/save-facilities.php', ['data' => [self::facilityRecord('API-1')]]);

        self::assertSame(['API-1'], self::savedFacilityCodes());
    }

    /** @return array<string, array{string}> */
    public static function addFacilityPrivilegeNames(): array
    {
        return [
            'full path' => ['/facilities/add-facility.php'],
            'file name' => ['add-facility.php'],
            'old full path' => [RenamedPages::previousPaths('/facilities/add-facility.php')[0] ?? 'none'],
        ];
    }

    /**
     * The web ACL maps the old page's full path to the new page, not its file
     * name alone, so that spelling grants nothing here either.
     */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesRefusesTheOldFileNameAlone(): void
    {
        self::grantAddFacilityToRole('LABTECH', 'testing-lab', 'addFacility.php');

        $payload = $this->drive('/api/v1.1/save-facilities.php', ['data' => [self::facilityRecord('API-1')]]);

        self::assertSame('You do not have permission to perform this action.', $payload['error'] ?? null);
        self::assertSame([], self::savedFacilityCodes());
    }

    /**
     * As in the web ACL, the privilege counts stored as the full path or the
     * file name, or as the old page's full path.
     */
    #[RunInSeparateProcess]
    #[DataProvider('addFacilityPrivilegeNames')]
    public function testSaveFacilitiesAllowsEachStoredFormOfThePrivilege(string $privilegeName): void
    {
        self::grantAddFacilityToRole('LABTECH', 'testing-lab', $privilegeName);

        $this->drive('/api/v1.1/save-facilities.php', ['data' => [self::facilityRecord('API-1')]]);

        self::assertSame(['API-1'], self::savedFacilityCodes());
    }

    /**
     * A record that names an inactive state, or an inactive district of an
     * active state, is skipped and the division stays inactive: an admin
     * turned it off or merged it away. The other records save.
     */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesSkipsARecordThatNamesAnInactiveDivision(): void
    {
        $db = LegacyAppHarness::db();
        $rows = [[7, 'North', '0', 'inactive'], [8, 'South', '0', 'active'], [9, 'Hillside', '8', 'inactive']];
        foreach ($rows as $row) {
            [$id, $name, $parent, $status] = $row;
            $db->insert('geographical_divisions', [
                'geo_id' => $id, 'geo_name' => $name, 'geo_parent' => $parent, 'geo_status' => $status,
            ]);
        }

        $payload = $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => 'North']),
            self::facilityRecord('API-2', ['facilityState' => 'South', 'facilityDistrict' => 'Hillside']),
            self::facilityRecord('API-3', ['facilityState' => 'South']),
        ]]);

        foreach ([0, 1] as $index) {
            self::assertSame('skipped', $payload['data'][$index]['action'] ?? null, (string) json_encode($payload));
            self::assertSame('Inactive province or district', $payload['data'][$index]['message'] ?? null);
        }
        self::assertSame(['API-3'], self::savedFacilityCodes());
        self::assertSame(
            [['7', 'inactive'], ['8', 'active'], ['9', 'inactive']],
            array_map(
                static fn(array $row): array => [(string) $row['geo_id'], $row['geo_status']],
                $db->rawQuery('SELECT geo_id, geo_status FROM geographical_divisions ORDER BY geo_id')
            )
        );
    }

    /**
     * When the collation matches a stored name spelt differently, the facility
     * keeps the stored name, so its name and id agree.
     */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesSavesTheStoredSpellingOfADivision(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('geographical_divisions', [
            'geo_id' => 7, 'geo_name' => 'Côte', 'geo_parent' => '0', 'geo_status' => 'active',
        ]);

        $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityState' => 'cote']),
        ]]);

        self::assertCount(1, self::geoRows());
        $saved = $db->rawQueryOne(
            'SELECT facility_state, facility_state_id FROM facility_details WHERE facility_code = ?',
            ['API-1']
        );
        self::assertSame(['Côte', 7], [$saved['facility_state'], (int) $saved['facility_state_id']]);
    }

    /** A user whose role has the add-facility privilege saves the facility. */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesAllowsAUserWithTheAddFacilityPrivilege(): void
    {
        self::grantAddFacilityToRole('LABTECH', 'testing-lab');

        $this->drive('/api/v1.1/save-facilities.php', ['data' => [self::facilityRecord('API-1')]]);

        self::assertSame(['API-1'], self::savedFacilityCodes());
    }

    /** A number sent as the facility name or code is saved and answered as text. */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesAnswersANumericNameAndCodeAsText(): void
    {
        $payload = $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['facilityName' => 5678, 'facilityCode' => 1234]),
        ]]);

        self::assertSame('5678', $payload['facilityName'] ?? null, (string) json_encode($payload));
        self::assertSame('1234', $payload['facilityCode'] ?? null);
        $saved = LegacyAppHarness::db()->rawQueryOne(
            'SELECT facility_name, facility_code FROM facility_details WHERE facility_id NOT IN (1, 2)'
        );
        self::assertSame(['facility_name' => '5678', 'facility_code' => '1234'], $saved);
    }

    /** A facility sent without a report email does not get the previous record's. */
    #[RunInSeparateProcess]
    public function testSaveFacilitiesGivesEachFacilityOnlyItsOwnReportEmail(): void
    {
        $this->drive('/api/v1.1/save-facilities.php', ['data' => [
            self::facilityRecord('API-1', ['reportEmail' => 'lab-one@example.org']),
            self::facilityRecord('API-2'),
        ]]);

        $emails = LegacyAppHarness::db()->rawQuery(
            'SELECT facility_code, report_email FROM facility_details WHERE facility_id NOT IN (1, 2)'
        );
        self::assertSame(
            ['API-1' => 'lab-one@example.org', 'API-2' => ''],
            array_column($emails, 'report_email', 'facility_code')
        );
    }

    #[RunInSeparateProcess]
    public function testTbFetchResultsReturnsStoredTextAsTyped(): void
    {
        $this->seedTb('PT-1', 1, ['result' => '&lt; 40', 'lab_tech_comments' => self::STORED]);

        $row = self::firstRow($this->drive('/api/v1.1/tb/fetch-results.php', [
            'sampleCode' => [], 'sampleCollectionDate' => [], 'sampleStatus' => [], 'markAsSent' => false,
        ]));

        self::assertSame('< 40', $row['result']);
        self::assertSame(self::TYPED, $row['approverComments']);
    }

    #[RunInSeparateProcess]
    public function testTbGetRequestReturnsStoredTextAsTyped(): void
    {
        $this->seedTb('PT-1', 1, ['result' => '&lt; 40', 'lab_tech_comments' => self::STORED]);

        $row = self::firstRow($this->drive('/api/v1.1/tb/get-request.php', [
            'sampleCode' => [], 'sampleCollectionDate' => [], 'sampleStatus' => [],
        ]));

        self::assertSame('< 40', $row['result']);
        self::assertSame(self::TYPED, $row['approverComments']);
    }

    /**
     * approverComments is aliased twice in this SELECT, so the result column
     * carries the text here. The nested test rows are this sample's only.
     */
    #[RunInSeparateProcess]
    public function testGenericFetchResultsReturnsStoredTextAsTyped(): void
    {
        $id = $this->seedGeneric('PT-1', 1, ['result' => '&lt; 40']);
        $this->seedGenericTestsForTwoSamples($id);

        $row = self::firstRow($this->drive('/api/v1.1/generic-tests/fetch-results.php', [
            'sampleCode' => [], 'sampleCollectionDate' => [], 'sampleStatus' => [], 'markAsSent' => false,
        ]));

        self::assertSame('< 40', $row['result']);
        self::assertSame([self::TYPED], array_column($row['genericTests'], 'test_name'));
    }

    /** The sample still holds the province it was first saved with; its district has moved to another one. */
    #[RunInSeparateProcess]
    public function testAnOutreachSampleReturnsTheProvinceOfItsDistrict(): void
    {
        $db = LegacyAppHarness::db();
        foreach ([[801, 'Old Province', '0'], [802, 'New Province', '0'], [812, 'Lakeside', '802']] as $area) {
            $db->insert('geographical_divisions', array_combine(['geo_id', 'geo_name', 'geo_parent'], $area));
        }
        $id = $this->seedGeneric('PT-1', 1);
        $db->rawQuery(
            'UPDATE form_generic SET province_id = 801, collection_district_id = 812 WHERE sample_id = ?',
            [$id]
        );
        $db->rawQuery('UPDATE facility_details SET facility_district_id = NULL, facility_state_id = NULL,
            facility_district = NULL, facility_state = NULL');

        $row = self::firstRow($this->drive('/api/v1.1/generic-tests/fetch-results.php', [
            'sampleCode' => [], 'sampleCollectionDate' => [], 'sampleStatus' => [], 'markAsSent' => false,
        ]));

        self::assertSame(['New Province', 'Lakeside'], [$row['province'], $row['district']]);
    }

    /**
     * get-request selects every column, so the keys are the column names. The
     * nested test rows are this sample's only.
     */
    #[RunInSeparateProcess]
    public function testGenericGetRequestReturnsStoredTextAsTyped(): void
    {
        $id = $this->seedGeneric('PT-1', 1, ['result' => '&lt; 40', 'lab_tech_comments' => self::STORED]);
        $this->seedGenericTestsForTwoSamples($id);

        $row = self::firstRow($this->drive('/api/v1.1/generic-tests/get-request.php', [
            'sampleCode' => [], 'sampleCollectionDate' => [], 'sampleStatus' => [],
        ]));

        self::assertSame('< 40', $row['result']);
        self::assertSame(self::TYPED, $row['lab_tech_comments']);
        self::assertSame([self::TYPED], array_column($row['genericTests'], 'test_name'));
    }

    /**
     * Staff accounts and facilities hold passwords and tokens. The answer names who
     * tested the sample and its lab, and has nothing else of the account.
     */
    #[RunInSeparateProcess]
    public function testGenericGetRequestSendsNoPasswordOrToken(): void
    {
        $db = LegacyAppHarness::db();
        $signers = ['tested_by', 'result_reviewed_by', 'result_approved_by', 'revised_by', 'lab_technician'];
        foreach ($signers as $signer) {
            $db->insert('user_details', [
                'user_id' => "id-$signer", 'user_name' => "Name $signer", 'login_id' => "SECRET-login-$signer",
                'password' => "SECRET-hash-$signer", 'api_token' => "SECRET-token-$signer",
                'api_token_previous' => "SECRET-previous-$signer", 'email' => "SECRET-$signer@example.org",
                'phone_number' => "SECRET-phone-$signer", 'user_signature' => "SECRET-signature-$signer",
                'status' => 'active',
            ]);
        }
        $db->rawQuery(
            "UPDATE facility_details SET sts_token = 'SECRET-sts', facility_attributes = ?",
            ['{"previousToken": "SECRET-previous-sts"}']
        );
        $this->seedGeneric('PT-1', 1, array_combine($signers, array_map(static fn($s) => "id-$s", $signers)));

        $row = self::firstRow($this->drive('/api/v1.1/generic-tests/get-request.php', [
            'sampleCode' => [], 'sampleCollectionDate' => [], 'sampleStatus' => [],
        ]));

        self::assertStringNotContainsString('SECRET', (string) json_encode($row));
        foreach (['password', 'login_id', 'api_token', 'api_token_previous', 'sts_token'] as $column) {
            self::assertArrayNotHasKey($column, $row);
        }
        self::assertSame('Name tested_by', $row['user_name']);
        self::assertSame('id-result_approved_by', $row['result_approved_by']);
        self::assertSame(1, (int) $row['facility_id']);
        self::assertNotEmpty($row['facility_name']);
    }

    /**
     * One test row for the sample, and one for a sample at a facility the user
     * cannot see. Each sample must carry only its own tests: the endpoints once
     * looked them up by a key their query did not return, which fetched every
     * row in the table.
     */
    private function seedGenericTestsForTwoSamples(int $sampleId): void
    {
        $other = $this->seedGeneric('PT-9', 2);
        $db = LegacyAppHarness::db();
        $db->insert('generic_test_results', [
            'generic_id' => $sampleId, 'test_name' => self::STORED, 'result' => 'positive',
        ]);
        $db->insert('generic_test_results', [
            'generic_id' => $other, 'test_name' => 'Elsewhere', 'result' => 'negative',
        ]);
    }
}
