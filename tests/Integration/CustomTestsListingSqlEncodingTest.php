<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Services\CommonService;
use App\Registries\ContainerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\NamedSortProbe;
use Tests\Support\TestRun;
use App\Services\SampleAccessService;

/**
 * The Custom Tests request, result-entry, print, failed and approval listings,
 * driven with filter values that try to rewrite the query.
 *
 * These endpoints assemble WHERE clauses as strings. Each filter used to be
 * concatenated straight from $_POST, so a value that closes its quote and adds
 * `OR 1=1` listed every sample instead of none. Three samples are seeded; an
 * injected filter must list none of them (or only the one a cast leaves), and a
 * legitimate filter on the same field must still find its sample.
 *
 * LegacyRequestHandler requires a page with require_once, so a process can drive
 * it once: every test runs in its own process and drives exactly once.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class CustomTestsListingSqlEncodingTest extends TestCase
{
    private const DATABASE = 'intelis_custom_tests_listing_sql_test';

    private const FACILITY_ID = 11;
    private const OTHER_FACILITY_ID = 12;

    private const TEST_TYPE_ID = 1;
    private const OTHER_TEST_TYPE_ID = 2;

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

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'geographical_divisions',
            'roles', 'facility_details', 'r_sample_status', 'batch_details', 'user_details',
            'r_generic_sample_types', 'r_generic_sample_rejection_reasons', 'r_generic_test_reasons',
            'r_test_types', 'r_funding_sources', 'r_implementation_partners',
            'form_generic', 'activity_log', 'system_config', 'global_config',
        ]);
        LegacyAppHarness::withSession(['roleId' => 1, 'instance' => ['type' => 'vluser']]);

        $db->rawQuery(
            "INSERT INTO facility_details
                (facility_id, facility_name, facility_state, facility_state_id, facility_district,
                 facility_district_id, facility_type, vlsm_instance_id, status)
             VALUES (" . self::FACILITY_ID . ", 'Riverside Clinic', 'North', 21, 'Capital', 31, 1, 'test', 'active'),
                    (" . self::OTHER_FACILITY_ID . ", 'Hilltop Clinic', 'South', 22, 'Coast', 32, 1, 'test', 'active')"
        );
        $db->rawQuery(
            "INSERT INTO r_sample_status (status_id, status_name) VALUES
                (1, 'On Hold'), (4, 'Rejected'), (5, 'Test Failed'), (6, 'Received at Testing Lab'),
                (7, 'Accepted'), (9, 'Received at Clinic')"
        );
        $db->rawQuery(
            "INSERT INTO r_test_types
                (test_type_id, test_standard_name, test_generic_name, test_short_code, test_status)
             VALUES (" . self::TEST_TYPE_ID . ", 'Hepatitis E', 'HEV', 'HEV', 'active'),
                    (" . self::OTHER_TEST_TYPE_ID . ", 'Dengue', 'DENV', 'DENV', 'active')"
        );
        $db->rawQuery(
            "INSERT INTO r_generic_sample_types (sample_type_id, sample_type_name, sample_type_status)
             VALUES (1, 'Serum', 'active')"
        );
        $db->rawQuery(
            "INSERT INTO batch_details (batch_id, batch_code, test_type) VALUES (1, 'B-ONE', 'generic-tests')"
        );

        // Two accepted results with nothing printed yet, and one failed test.
        $this->seed([
            'sample_code' => 'GEN001', 'patient_id' => 'PT-7', 'patient_gender' => 'female',
            'sample_batch_id' => 1, 'sample_package_code' => 'MF-1',
        ]);
        $this->seed(['sample_code' => 'GEN002', 'patient_id' => 'PT-8', 'patient_gender' => 'male']);
        $this->seed([
            'sample_code' => 'GEN003', 'patient_id' => 'PT-9', 'patient_gender' => 'male',
            'test_type' => self::OTHER_TEST_TYPE_ID,
            'facility_id' => self::OTHER_FACILITY_ID, 'result' => 'invalid', 'result_status' => 5,
        ]);
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @param array<string, mixed> $columns */
    private function seed(array $columns): void
    {
        $row = $columns + [
            'vlsm_instance_id' => 'test',
            'unique_id' => bin2hex(random_bytes(8)),
            'facility_id' => self::FACILITY_ID,
            'test_type' => self::TEST_TYPE_ID,
            'specimen_type' => 1,
            'request_created_by' => '1',
            'sample_collection_date' => date('Y-m-d H:i:s', strtotime('-3 days')),
            'result' => 'negative',
            'result_status' => 7,
        ];
        $names = [];
        $values = [];
        foreach ($row as $name => $value) {
            $names[] = "`$name`";
            $values[] = $value === null ? 'NULL' : "'" . LegacyAppHarness::db()->escape((string) $value) . "'";
        }
        LegacyAppHarness::db()->rawQuery(
            "INSERT INTO form_generic (" . implode(', ', $names) . ") VALUES (" . implode(', ', $values) . ")"
        );
    }

    /**
     * @param array<string, mixed> $post
     * @return list<string> the sample codes listed, in order
     */
    private function listed(string $endpoint, array $post): array
    {
        $request = LegacyAppHarness::withPost($post + [
            'sEcho' => 1, 'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sSearch' => '',
        ], $endpoint);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $body = (string) $handler->handle($request)->getBody();
        $json = json_decode($body, true);
        self::assertIsArray($json, "Endpoint did not return JSON: $body");
        self::assertArrayHasKey('aaData', $json, $body);

        $codes = [];
        foreach ($json['aaData'] as $row) {
            foreach ($row as $cell) {
                if (preg_match('/GEN00\d/', strip_tags((string) $cell), $m) === 1) {
                    $codes[] = $m[0];
                    break;
                }
            }
        }
        sort($codes);
        return $codes;
    }

    #[RunInSeparateProcess]
    public function testRequestListQueryKeepsItsNoHashJoinHintAndKeyTiebreak(): void
    {
        // The key must be this table's own: a wrong name fails the whole query.
        $codes = $this->listed('/generic-tests/requests/get-request-list.php', [
            'iSortCol_0' => 0, 'sSortDir_0' => 'desc', 'iSortingCols' => 1, 'bSortable_0' => 'true',
            'hidesrcofreq' => '',
        ]);

        self::assertNotSame([], $codes);
        self::assertStringContainsString(
            'ORDER BY vl.sample_code DESC, vl.sample_id DESC',
            (string) ($_SESSION['genericRequestQuery'] ?? '')
        );
        // Without it MySQL hash-joins the tiny lookup tables and sorts every sample.
        self::assertStringStartsWith(
            'SELECT /*+ NO_BNL() */',
            ltrim((string) ($_SESSION['genericRequestQuery'] ?? ''))
        );
    }

    #[RunInSeparateProcess]
    public function testRequestListCastsTheTestTypeToAnId(): void
    {
        // "2 OR 1=1" used to follow `vl.test_type like` unquoted and list every sample.
        self::assertSame(['GEN003'], $this->listed('/generic-tests/requests/get-request-list.php', [
            'testType' => self::OTHER_TEST_TYPE_ID . ' OR 1=1',
        ]));
    }

    #[RunInSeparateProcess]
    public function testRequestListStillFiltersByTestType(): void
    {
        self::assertSame(['GEN001', 'GEN002'], $this->listed('/generic-tests/requests/get-request-list.php', [
            'testType' => (string) self::TEST_TYPE_ID,
        ]));
    }

    #[RunInSeparateProcess]
    public function testApprovalListTreatsAQuoteInTheBatchCodeAsPartOfTheCode(): void
    {
        self::assertSame([], $this->listed('/generic-tests/results/get-generic-results-for-approval.php', [
            'batchCode' => 'B-ONE" OR "1"="1',
        ]));
    }

    #[RunInSeparateProcess]
    public function testApprovalListStillFindsABatch(): void
    {
        self::assertSame(['GEN001'], $this->listed('/generic-tests/results/get-generic-results-for-approval.php', [
            'batchCode' => 'B-ONE',
        ]));
    }

    #[RunInSeparateProcess]
    public function testApprovalListKeepsOnlyTheNumbersOfAFacilityList(): void
    {
        self::assertSame(['GEN003'], $this->listed('/generic-tests/results/get-generic-results-for-approval.php', [
            'facilityName' => self::OTHER_FACILITY_ID . ',0) OR (1=1',
        ]));
    }

    #[RunInSeparateProcess]
    public function testApprovalListDiscardsAnythingButAscOrDescAsTheSortDirection(): void
    {
        $approval = '/generic-tests/results/get-generic-results-for-approval.php';
        self::assertSame(['GEN001', 'GEN002', 'GEN003'], $this->listed($approval, [
            'iSortCol_0' => 0, 'iSortingCols' => 1, 'bSortable_0' => 'true',
            'sSortDir_0' => 'asc, (SELECT 1 FROM form_generic WHERE 1=1 UNION SELECT 2)',
        ]));
    }

    #[RunInSeparateProcess]
    public function testFailedResultsKeepOnlyTheNumbersOfAStatusList(): void
    {
        // "7,0) OR (1=1" used to widen the status filter to every row; as an id
        // list it is 7, the two accepted samples.
        $failed = '/generic-tests/results/get-generic-failed-results-details.php';
        self::assertSame(['GEN001', 'GEN002'], $this->listed($failed, [
            'status' => '7,0) OR (1=1',
        ]));
    }

    #[RunInSeparateProcess]
    public function testFailedResultsTreatAQuoteInTheManifestCodeAsPartOfTheCode(): void
    {
        self::assertSame([], $this->listed('/generic-tests/results/get-generic-failed-results-details.php', [
            'status' => '7', 'manifestCode' => 'MF-1" OR "1"="1',
        ]));
    }

    #[RunInSeparateProcess]
    public function testManualResultEntryTreatsAQuoteInThePatientNameAsPartOfTheName(): void
    {
        self::assertSame([], $this->listed('/generic-tests/results/get-manual-results.php', [
            'patientName' => "x' OR 1=1 OR '", 'from' => 'enterresult',
        ]));
    }

    #[RunInSeparateProcess]
    public function testManualResultEntryStillFindsAPatientId(): void
    {
        self::assertSame(['GEN002'], $this->listed('/generic-tests/results/get-manual-results.php', [
            'patientId' => 'PT-8', 'from' => 'enterresult',
        ]));
    }

    #[RunInSeparateProcess]
    public function testManualResultEntryTreatsAQuoteInTheSexAsPartOfTheValue(): void
    {
        self::assertSame([], $this->listed('/generic-tests/results/get-manual-results.php', [
            'gender' => 'female" OR "1"="1', 'from' => 'enterresult',
        ]));
    }

    #[RunInSeparateProcess]
    public function testPrintListTreatsAQuoteInThePatientIdAsPartOfTheId(): void
    {
        self::assertSame([], $this->listed('/generic-tests/results/get-generic-test-result-details.php', [
            'artNo' => "PT' OR 1=1 OR '", 'vlPrint' => 'not-print',
        ]));
    }

    #[RunInSeparateProcess]
    public function testPrintListStillFindsABatch(): void
    {
        self::assertSame(['GEN001'], $this->listed('/generic-tests/results/get-generic-test-result-details.php', [
            'batchCode' => 'B-ONE', 'vlPrint' => 'not-print',
        ]));
    }

    #[RunInSeparateProcess]
    public function testRequestListEditLinkOpensItsOwnSample(): void
    {
        $this->assertLinksOpenTheirOwnSample(
            '/generic-tests/requests/get-request-list.php',
            ['hidesrcofreq' => ''],
            '/generic-tests/requests/edit-request.php',
        );
    }

    #[RunInSeparateProcess]
    public function testManualResultEntryLinkOpensItsOwnSample(): void
    {
        $this->assertLinksOpenTheirOwnSample(
            '/generic-tests/results/get-manual-results.php',
            ['hidesrcofreq' => ''],
            '/generic-tests/results/update-generic-test-result.php',
        );
    }

    /**
     * Every link to $page in the listing opens the sample its row shows. In #472
     * the result page read the id one way while its links wrote it another, and
     * the link for sample 123 opened sample 15948.
     *
     * @param array<string, mixed> $post
     */
    private function assertLinksOpenTheirOwnSample(string $endpoint, array $post, string $page): void
    {
        $request = LegacyAppHarness::withPost($post + [
            'sEcho' => 1, 'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sSearch' => '',
        ], $endpoint);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $body = (string) $handler->handle($request)->getBody();
        $json = json_decode($body, true);
        self::assertIsArray($json, "Endpoint did not return JSON: $body");

        $access = ContainerRegistry::get(SampleAccessService::class);
        $checked = 0;
        foreach ($json['aaData'] ?? [] as $row) {
            $cells = implode(' ', array_map('strval', $row));
            if (preg_match('/GEN00\d/', strip_tags($cells), $code) !== 1) {
                continue;
            }
            $pattern = '#href="' . preg_quote($page, '#') . '\?id=([^"]+)"#';
            self::assertSame(1, preg_match($pattern, $cells, $link), $cells);
            $id = $access->decode(rawurldecode($link[1]));
            $opened = LegacyAppHarness::db()->rawQueryOne(
                'SELECT sample_code FROM form_generic WHERE sample_id = ?',
                [$id]
            );
            self::assertSame(
                $code[0],
                $opened['sample_code'] ?? null,
                "the link in row {$code[0]} opens another sample"
            );
            $checked++;
        }
        self::assertGreaterThan(0, $checked, "no row of $endpoint linked to $page");
    }

    /** The print table's columns, as generic-print-result.php names them. */
    private const PRINT_COLUMNS = [
        'sample_code', 'remote_sample_code', 'batch_code', 'patient_id', 'patient_name', 'facility', 'lab',
        'state', 'district', 'sample_type', 'result', 'last_modified', 'status',
    ];

    /** The Export Data table's columns, as generic-export-data.php names them. */
    private const EXPORT_COLUMNS = [
        'sample_code', 'remote_sample_code', 'batch_code', 'patient_id', 'patient_name', 'facility', 'lab',
        'sample_collection_date', 'sample_type', 'sample_tested_on', 'result', 'status', 'funding_source',
        'implementing_partner', 'request_created', 'last_modified',
    ];

    #[RunInSeparateProcess]
    #[DataProvider('lastModifiedSorts')]
    public function testPrintListSortsByTheNamedColumnWhereverItIs(string $direction, array $expected): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery(
            "UPDATE form_generic SET last_modified_datetime = '2026-12-02 10:00:00' WHERE sample_code = 'GEN001'"
        );
        $db->rawQuery(
            "UPDATE form_generic SET last_modified_datetime = '2026-12-01 10:00:00' WHERE sample_code = 'GEN002'"
        );

        self::assertSame($expected, NamedSortProbe::codes(
            '/generic-tests/results/get-generic-test-result-details.php',
            self::PRINT_COLUMNS,
            'last_modified',
            $direction,
            '/GEN00\d/',
            ['vlPrint' => 'not-print']
        ));
    }

    /** The approval table's columns, as its page names them. */
    private const APPROVAL_COLUMNS = [
        'sample_code', 'remote_sample_code', 'sample_collection_date', 'batch_code', 'patient_id',
        'patient_name', 'facility', 'sample_type', 'result', 'last_modified',
    ];

    #[RunInSeparateProcess]
    #[DataProvider('lastModifiedSorts')]
    public function testApprovalListSortsByTheNamedColumnWhereverItIs(string $direction, array $expected): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery(
            "UPDATE form_generic SET last_modified_datetime = '2026-12-02 10:00:00' WHERE sample_code = 'GEN001'"
        );
        $db->rawQuery(
            "UPDATE form_generic SET last_modified_datetime = '2026-12-01 10:00:00' WHERE sample_code = 'GEN002'"
        );

        self::assertSame($expected, NamedSortProbe::codes(
            '/generic-tests/results/get-generic-results-for-approval.php',
            self::APPROVAL_COLUMNS,
            'last_modified',
            $direction,
            '/GEN00\d/',
            ['facilityName' => (string) self::FACILITY_ID]
        ));
    }

    #[RunInSeparateProcess]
    public function testApprovalListSortsByTheWholePatientName(): void
    {
        // Sorting by surname alone, by first name alone or without the middle
        // name gives another order than the whole name.
        $db = LegacyAppHarness::db();
        $db->rawQuery(
            "UPDATE form_generic SET patient_first_name = 'Alex', patient_middle_name = 'Bea',"
            . " patient_last_name = 'Adams' WHERE sample_code = 'GEN001'"
        );
        $db->rawQuery(
            "UPDATE form_generic SET patient_first_name = 'Alex', patient_middle_name = 'Ann',"
            . " patient_last_name = 'Zulu' WHERE sample_code = 'GEN002'"
        );
        $this->seed([
            'sample_code' => 'GEN005', 'patient_first_name' => 'Ben', 'patient_middle_name' => null,
            'patient_last_name' => 'Zed',
        ]);
        // Seeded last: without the surname the two Bens would keep id order.
        $this->seed([
            'sample_code' => 'GEN006', 'patient_first_name' => 'Ben', 'patient_middle_name' => null,
            'patient_last_name' => 'Aaron',
        ]);

        self::assertSame(['GEN002', 'GEN001', 'GEN006', 'GEN005'], NamedSortProbe::codes(
            '/generic-tests/results/get-generic-results-for-approval.php',
            self::APPROVAL_COLUMNS,
            'patient_name',
            'asc',
            '/GEN00\d/',
            ['facilityName' => (string) self::FACILITY_ID]
        ));
    }

    /**
     * Sample 001 is modified after 002, so neither order matches a sort by
     * sample code in both directions.
     *
     * @return array<string, array{string, list<string>}>
     */
    public static function lastModifiedSorts(): array
    {
        return [
            'newest first' => ['desc', ['GEN001', 'GEN002']],
            'oldest first' => ['asc', ['GEN002', 'GEN001']],
        ];
    }

    #[RunInSeparateProcess]
    public function testExportListSortsByTheNamedColumnAlongItsIndex(): void
    {
        self::assertSame(['GEN002', 'GEN001'], NamedSortProbe::codes(
            '/generic-tests/program-management/get-data-export.php',
            self::EXPORT_COLUMNS,
            'sample_code',
            'desc',
            '/GEN00\d/'
        ));
        $query = (string) ($_SESSION['genericResultQuery'] ?? '');
        self::assertStringStartsWith('SELECT /*+ NO_BNL() JOIN_PREFIX(vl) */', ltrim($query));
        self::assertStringEndsWith('ORDER BY vl.sample_code DESC, vl.facility_id DESC, vl.sample_id DESC', $query);
    }

    #[RunInSeparateProcess]
    public function testApprovalListCountsItsRowsAndShowsEachResultAsText(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery(
            "UPDATE form_generic SET result = '<0.5 & low', last_modified_datetime = '2026-12-02 10:00:00'"
            . " WHERE sample_code = 'GEN002'"
        );
        $db->rawQuery(
            "UPDATE form_generic SET last_modified_datetime = '2026-12-01 10:00:00' WHERE sample_code = 'GEN001'"
        );

        // Newest first, one row a page: GEN002 alone on the page, two in the list.
        $names = implode(',', ['', ...self::APPROVAL_COLUMNS]);
        $position = array_search('last_modified', explode(',', $names), true);
        $request = LegacyAppHarness::withPost([
            'sEcho' => 1, 'iDisplayStart' => 0, 'iDisplayLength' => 1, 'sSearch' => '',
            'sColumns' => $names, 'iSortingCols' => 1,
            'iSortCol_0' => $position, 'sSortDir_0' => 'desc', "bSortable_$position" => 'true',
            'facilityName' => (string) self::FACILITY_ID,
        ], '/generic-tests/results/get-generic-results-for-approval.php');
        $handler = new LegacyRequestHandler($db, ContainerRegistry::get(CommonService::class));
        $body = (string) $handler->handle($request)->getBody();
        $json = json_decode($body, true);
        self::assertIsArray($json, "Endpoint did not return JSON: $body");

        self::assertCount(1, $json['aaData'], $body);
        self::assertSame(2, (int) $json['iTotalRecords'], $body);
        self::assertSame(2, (int) $json['iTotalDisplayRecords'], $body);
        self::assertSame('GEN002', $json['aaData'][0][1], $body);
        // The grid renders each cell as HTML, so a bare < would hide the result.
        self::assertContains('&lt;0.5 &amp; low', $json['aaData'][0], $body);
    }
}
