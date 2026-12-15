<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Driving the InteLIS Mobile results endpoints under app/api/v1.1 end to end.
 *
 * These are the calls the app makes on every poll and every search, and until now
 * nothing ran them. They are procedural files, so the only way to run one is the
 * way the API runs it: LegacyRequestHandler requires the file with the request in
 * AppRegistry and output buffered. This drives that handler against a real
 * database built from sql/init.sql, with a bearer token the file resolves itself.
 *
 * One drive per test: the handler uses require_once, so a second drive of the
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

        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $response = $handler->handle($request);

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
     * A user with no facility map sees every facility, including requests
     * other users created: one integration account serves many sites.
     */
    #[RunInSeparateProcess]
    public function testSampleStatusForAnUnmappedUserReturnsEveryFacility(): void
    {
        LegacyAppHarness::db()->rawQuery('DELETE FROM user_facility_map WHERE user_id = ?', [self::USER]);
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
     * A user with no facility map sees every facility, including requests
     * other users created: one integration account serves many sites.
     */
    #[RunInSeparateProcess]
    public function testVlRecencyResultsForAnUnmappedUserReturnEveryFacility(): void
    {
        LegacyAppHarness::db()->rawQuery('DELETE FROM user_facility_map WHERE user_id = ?', [self::USER]);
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
